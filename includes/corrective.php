<?php
/**
 * Corrective-action loop (feature 3.6, ISO policy items 10–14).
 *
 *   1. A course scores below LOW_SCORE_PCT (with >= MIN_RESPONSE_COUNT responses).
 *   2. The HOD raises a Corrective Action Request (CAR): findings + plan + due date.
 *   3. The lecturer(s) respond and mark it done -> "awaiting verification".
 *   4. The HOD verifies it (closed) or sends it back (in progress).
 *   5. The Dean compiles the faculty's CARs into the ACA/RP/12 report and submits it.
 *   6. The Provost / Vice-Chancellor record the decision taken on that report.
 *
 * Only summary figures are stored on a CAR — never individual answers.
 */

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/metrics.php';

const CAR_STATUS = [
    'open'                  => ['Raised', 'Waiting for the lecturer to respond'],
    'in_progress'           => ['In progress', 'The lecturer is working on it'],
    'awaiting_verification' => ['Awaiting verification', 'The lecturer reports it done; the HOD must check'],
    'closed'                => ['Verified & closed', 'The HOD confirmed the action was carried out'],
];

/** Roles that can open the corrective-action pages at all. */
function ces_car_roles()
{
    return [ROLE_ADMIN, ROLE_QUALITY, ROLE_PROVOST, ROLE_VC, ROLE_DEAN, ROLE_HOD, ROLE_ADVISOR];
}

/** Stop unless the signed-in user may use the corrective-action pages. */
function ces_car_require_access($login_path = '../login.php')
{
    if (!in_array((int)($_SESSION['role_id'] ?? 0), ces_car_roles(), true)) {
        $_SESSION['flash_message'] = 'Access denied.';
        $_SESSION['flash_type'] = 'error';
        header('Location: ' . $login_path);
        exit();
    }
}

/**
 * Which CARs the user may see: SQL on corrective_actions ca + department d.
 * Returns [where, types, params].
 */
function ces_car_scope()
{
    $role = (int)($_SESSION['role_id'] ?? 0);
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (in_array($role, [ROLE_ADMIN, ROLE_QUALITY, ROLE_PROVOST, ROLE_VC], true)) {
        return ['1=1', '', []];
    }
    if ($role === ROLE_DEAN) {
        return ['d.faculty_id IN (SELECT f.t_id FROM faculties f WHERE f.dean_user_id = ?)', 'i', [$uid]];
    }
    if ($role === ROLE_HOD) {
        return ['ca.department_id = ?', 'i', [(int)($_SESSION['department_id'] ?? 0)]];
    }
    if ($role === ROLE_ADVISOR) {
        return ['EXISTS (SELECT 1 FROM course_lecturers cl WHERE cl.course_id = ca.course_id AND cl.lecturer_user_id = ?
                         AND cl.academic_year_id = ca.academic_year_id AND cl.semester_id = ca.semester_id)', 'i', [$uid]];
    }
    return ['1=0', '', []];
}

/** CARs visible to the user, optionally narrowed by extra SQL. Newest first. */
function ces_car_list($conn, $extra = '', $extra_types = '', array $extra_params = [])
{
    [$where, $types, $params] = ces_car_scope();
    $sql = "SELECT ca.*, c.course_code, c.name AS course_name, d.dep_name, d.faculty_id,
                   ay.year_label, s.semester_name,
                   TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) AS raised_by_name
            FROM corrective_actions ca
            JOIN courses c ON c.id = ca.course_id
            JOIN department d ON d.t_id = ca.department_id
            JOIN academic_year ay ON ay.academic_year_id = ca.academic_year_id
            JOIN semesters s ON s.semester_id = ca.semester_id
            LEFT JOIN user_details u ON u.user_id = ca.raised_by
            WHERE ($where) $extra
            ORDER BY ay.start_year DESC, s.semester_value DESC, d.dep_name, c.course_code";
    $stmt = mysqli_prepare($conn, $sql);
    $all = array_merge($params, $extra_params);
    if ($all) {
        mysqli_stmt_bind_param($stmt, $types . $extra_types, ...$all);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    while ($r = mysqli_fetch_assoc($res)) {
        $rows[(int)$r['car_id']] = $r;
    }
    mysqli_stmt_close($stmt);
    return ces_car_attach_lecturers($conn, $rows);
}

/** One CAR the user may see, or null. */
function ces_car_load($conn, $car_id)
{
    $rows = ces_car_list($conn, 'AND ca.car_id = ?', 'i', [(int)$car_id]);
    return $rows ? reset($rows) : null;
}

/** Add 'lecturers' => [[user_id, name, email], ...] (who taught the course that semester). */
function ces_car_attach_lecturers($conn, array $rows)
{
    if (!$rows) {
        return $rows;
    }
    [$in, $in_types] = ces_metrics_in(array_keys($rows));
    $stmt = mysqli_prepare($conn,
        "SELECT DISTINCT ca.car_id, u.user_id, u.email,
                TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) AS name
         FROM corrective_actions ca
         JOIN course_lecturers cl ON cl.course_id = ca.course_id
              AND cl.academic_year_id = ca.academic_year_id AND cl.semester_id = ca.semester_id
         JOIN user_details u ON u.user_id = cl.lecturer_user_id
         WHERE ca.car_id IN ($in) ORDER BY name");
    $ids = array_keys($rows);
    mysqli_stmt_bind_param($stmt, $in_types, ...$ids);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    foreach ($rows as &$r) {
        $r['lecturers'] = [];
    }
    unset($r);
    while ($l = mysqli_fetch_assoc($res)) {
        $rows[(int)$l['car_id']]['lecturers'][] = ['user_id' => (int)$l['user_id'], 'name' => $l['name'], 'email' => $l['email']];
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

/** Lecturer names as one string. */
function ces_car_lecturer_names(array $car)
{
    $names = array_column($car['lecturers'] ?? [], 'name');
    return $names ? implode(', ', $names) : 'No lecturer assigned';
}

/** True if the signed-in user teaches the CAR's course in that semester. */
function ces_car_is_lecturer(array $car)
{
    return in_array((int)($_SESSION['user_id'] ?? 0), array_column($car['lecturers'] ?? [], 'user_id'), true);
}

/** True if the signed-in user is the HOD responsible for the CAR. */
function ces_car_is_hod(array $car)
{
    return (int)($_SESSION['role_id'] ?? 0) === ROLE_HOD && (int)($_SESSION['department_id'] ?? 0) === (int)$car['department_id'];
}

/** Courses in the user's scope that scored below the threshold in the period and have no CAR yet. */
function ces_car_flagged($conn, array $f)
{
    if ($f['year_id'] <= 0 || $f['semester_id'] <= 0) {
        return [];
    }
    $scope = ces_metrics_scope($conn);
    if ($scope === null) {
        return [];
    }
    $f['lecturer_id'] = 0;
    $f['qid'] = 0;
    $f['level_id'] = 0;
    $f['course_type'] = '';
    $flagged = [];
    foreach (ces_metrics_courses($conn, $f, $scope) as $c) {
        $m = ces_metrics_finish($c);
        if ($m['low']) {
            $flagged[$c['id']] = $m;
        }
    }
    if (!$flagged) {
        return [];
    }
    [$in, $in_types] = ces_metrics_in(array_keys($flagged));
    $stmt = mysqli_prepare($conn, "SELECT course_id FROM corrective_actions
                                   WHERE academic_year_id = ? AND semester_id = ? AND course_id IN ($in)");
    $params = array_merge([$f['year_id'], $f['semester_id']], array_keys($flagged));
    mysqli_stmt_bind_param($stmt, 'ii' . $in_types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($r = mysqli_fetch_row($res)) {
        unset($flagged[(int)$r[0]]);
    }
    mysqli_stmt_close($stmt);
    return $flagged;
}

/** Add a timeline entry. */
function ces_car_log($conn, $car_id, $event, $note = null)
{
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $stmt = mysqli_prepare($conn, "INSERT INTO corrective_action_log (car_id, user_id, event, note) VALUES (?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, 'iiss', $car_id, $uid, $event, $note);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

/** Timeline of a CAR, oldest first. */
function ces_car_timeline($conn, $car_id)
{
    $stmt = mysqli_prepare($conn,
        "SELECT l.event, l.note, l.created_at, TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) AS who
         FROM corrective_action_log l LEFT JOIN user_details u ON u.user_id = l.user_id
         WHERE l.car_id = ? ORDER BY l.log_id");
    mysqli_stmt_bind_param($stmt, 'i', $car_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

/** Plain-English label for a timeline event. */
function ces_car_event_label($event)
{
    return [
        'raised'    => 'Corrective action raised',
        'edited'    => 'Plan updated by HOD',
        'response'  => 'Lecturer added an update',
        'started'   => 'Lecturer started work',
        'submitted' => 'Marked as done — sent for verification',
        'verified'  => 'Verified and closed by HOD',
        'returned'  => 'Sent back by HOD — more work needed',
    ][$event] ?? ucfirst($event);
}

/** Email, best effort: never blocks the action if mail is not configured. */
function ces_car_notify(array $recipients, $subject, $body)
{
    if (!$recipients) {
        return;
    }
    require_once __DIR__ . '/mailer.php';
    $link = rtrim(ces_absolute_base_url(), '/');
    foreach ($recipients as $r) {
        if (!empty($r['email'])) {
            ces_deliver_mail($r['email'], $r['name'] ?? '', $subject, str_replace('{link}', $link, $body));
        }
    }
}

/** The HOD(s) of a department, for notifications. */
function ces_car_hods($conn, $department_id)
{
    $stmt = mysqli_prepare($conn, "SELECT user_id, email, TRIM(CONCAT(COALESCE(f_name,''),' ',COALESCE(l_name,''))) AS name
                                   FROM user_details WHERE role_id = ? AND department_id = ? AND is_active = 1");
    $role = ROLE_HOD;
    mysqli_stmt_bind_param($stmt, 'ii', $role, $department_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

/** Status pill. */
function ces_car_status_pill($status)
{
    [$label, $hint] = CAR_STATUS[$status] ?? [$status, ''];
    return '<span class="car-pill car-' . htmlspecialchars($status) . '" title="' . htmlspecialchars($hint) . '">' . htmlspecialchars($label) . '</span>';
}

/** Overdue = past the due date and not yet done. */
function ces_car_overdue(array $car)
{
    return !empty($car['due_date']) && in_array($car['status'], ['open', 'in_progress'], true) && $car['due_date'] < date('Y-m-d');
}

/** Shared look for the corrective-action pages. */
function ces_car_styles()
{
    ?>
<style>
.car-card{background:#fff;border-radius:10px;box-shadow:0 2px 8px rgba(0,0,0,.08);padding:22px;margin-bottom:20px}
.car-card h2{margin:0 0 6px;font-size:18px}
.car-card .lead{color:#666;font-size:14px;margin:0 0 14px}
.car-table{width:100%;border-collapse:collapse;font-size:14px}
.car-table th{background:#f8f9fa;padding:10px 12px;text-align:left;font-weight:600;border-bottom:2px solid #e0e0e0}
.car-table td{padding:10px 12px;border-bottom:1px solid #f0f0f0;vertical-align:top}
.car-table .num{text-align:right;font-variant-numeric:tabular-nums}
.car-pill{display:inline-block;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;white-space:nowrap}
.car-open{background:#f8d7da;color:#721c24}
.car-in_progress{background:#fff3cd;color:#856404}
.car-awaiting_verification{background:#d1ecf1;color:#0c5460}
.car-closed{background:#d4edda;color:#155724}
.car-overdue{background:#721c24;color:#fff}
.car-muted{color:#777;font-size:13px}
.car-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:20px}
.car-stat{background:#fff;border-radius:10px;box-shadow:0 2px 8px rgba(0,0,0,.08);padding:16px;text-align:center}
.car-stat b{display:block;font-size:28px;color:#333}
.car-stat span{font-size:13px;color:#666}
.car-form label{display:block;font-weight:600;margin:14px 0 6px}
.car-form textarea,.car-form input[type=date],.car-form select{width:100%;padding:9px;border:1px solid #ccc;border-radius:6px;font:inherit;box-sizing:border-box}
.car-form textarea{min-height:110px}
.car-form .hint{font-weight:400;color:#777;font-size:13px}
.car-btn{display:inline-block;padding:9px 18px;border-radius:6px;border:0;background:#667eea;color:#fff;font-weight:600;cursor:pointer;text-decoration:none;font-size:14px}
.car-btn.secondary{background:#e9ecef;color:#333}
.car-btn.danger{background:#c0392b}
.car-btn.ok{background:#28a745}
.car-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:14px}
.car-filter{display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-bottom:16px}
.car-filter label{font-size:13px;color:#555;display:block;margin-bottom:4px}
.car-filter select{padding:7px;border:1px solid #ccc;border-radius:6px}
.car-dl{display:grid;grid-template-columns:180px 1fr;gap:8px 16px;font-size:14px;margin:0}
.car-dl dt{color:#666}
.car-dl dd{margin:0;white-space:pre-wrap}
.car-timeline{list-style:none;padding:0;margin:0}
.car-timeline li{border-left:3px solid #667eea;padding:4px 0 12px 14px;margin-left:4px}
.car-timeline .when{color:#888;font-size:12px}
.car-timeline .note{white-space:pre-wrap;margin-top:4px;font-size:14px}
.alert-error{background:#fef2f2;border:1px solid #fca5a5;color:#b91c1c;border-radius:8px;padding:12px 16px;margin-bottom:18px}
.car-help{background:#f4f6fb;border-radius:8px;padding:12px 16px;font-size:13px;color:#444;margin-bottom:18px}
@media (max-width:700px){.car-dl{grid-template-columns:1fr}.car-table{display:block;overflow-x:auto}}
</style>
    <?php
}

/**
 * Dashboard banner: what needs the signed-in user's attention in the loop.
 * $base is the path from the dashboard to the site root (e.g. '..').
 */
function ces_car_dashboard_notice($conn, $base = '..')
{
    require_once __DIR__ . '/student_updates.php';
    $role = (int)($_SESSION['role_id'] ?? 0);
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $items = [];
    $links = [];
    $f = ces_metrics_filters($conn);
    if ($role === ROLE_HOD) {
        $n = count(ces_car_flagged($conn, $f));
        if ($n) {
            $items[] = $n . ' course' . ($n > 1 ? 's' : '') . ' scored below ' . LOW_SCORE_PCT . '% and need' . ($n > 1 ? '' : 's') . ' a corrective action';
        }
        $n = count(ces_car_list($conn, "AND ca.status = 'awaiting_verification'"));
        if ($n) {
            $items[] = $n . ' corrective action' . ($n > 1 ? 's are' : ' is') . ' waiting for you to verify';
        }
        $n = count(ces_su_unreported_cars($conn));
        if ($n) {
            $items[] = $n . ' corrective action' . ($n > 1 ? 's have' : ' has') . ' not yet been reported to students';
            $links['updates'] = 'Tell students';
        }
    } elseif ($role === ROLE_ADVISOR) {
        $mine = array_filter(ces_car_list($conn, "AND ca.status IN ('open','in_progress')"), 'ces_car_is_lecturer');
        if ($mine) {
            $n = count($mine);
            $items[] = $n . ' corrective action' . ($n > 1 ? 's' : '') . ' on your courses need' . ($n > 1 ? '' : 's') . ' your response';
        }
        $n = ces_su_pending_for_advisor($conn, $uid);
        if ($n) {
            $items[] = $n . ' update' . ($n > 1 ? 's' : '') . ' from your HOD to share with your class' . ($n > 1 ? 'es' : '');
            $links['updates'] = 'Share updates';
        }
    } elseif ($role === ROLE_DEAN) {
        $n = count(ces_car_list($conn, "AND ca.status <> 'closed'"));
        if ($n) {
            $items[] = $n . ' corrective action' . ($n > 1 ? 's' : '') . ' in your faculty ' . ($n > 1 ? 'are' : 'is') . ' not yet closed';
        }
    }
    if (!$items) {
        return;
    }
    $html = '<a href="' . htmlspecialchars($base) . '/actions/index.php" style="font-weight:600">Corrective actions →</a>';
    if (isset($links['updates'])) {
        $html .= ' &nbsp; <a href="' . htmlspecialchars($base) . '/actions/updates.php" style="font-weight:600">' . $links['updates'] . ' →</a>';
    }
    echo '<div style="background:#fff3cd;border:1px solid #ffeaa7;color:#856404;border-radius:8px;padding:14px 18px;margin-bottom:20px">'
        . '<strong>Needs your attention:</strong> ' . htmlspecialchars(implode('; ', $items)) . '. ' . $html . '</div>';
}

/** Academic years and semesters for the period pickers. */
function ces_car_periods($conn)
{
    $years = mysqli_fetch_all(mysqli_query($conn, "SELECT academic_year_id, year_label FROM academic_year ORDER BY start_year DESC"), MYSQLI_ASSOC);
    $sems = mysqli_fetch_all(mysqli_query($conn, "SELECT semester_id, academic_year_id, semester_name FROM semesters ORDER BY semester_value"), MYSQLI_ASSOC);
    return [$years, $sems];
}

/** Period picker (year + semester) as GET form fields. */
function ces_car_period_picker(array $f, array $years, array $sems, $all_label = '')
{
    echo '<div><label for="year_id">Academic year</label><select name="year_id" id="year_id">';
    if ($all_label !== '') {
        echo '<option value="0">' . htmlspecialchars($all_label) . '</option>';
    }
    foreach ($years as $y) {
        $sel = (int)$y['academic_year_id'] === (int)$f['year_id'] ? ' selected' : '';
        echo '<option value="' . (int)$y['academic_year_id'] . '"' . $sel . '>' . htmlspecialchars($y['year_label']) . '</option>';
    }
    echo '</select></div><div><label for="semester_id">Semester</label><select name="semester_id" id="semester_id">';
    if ($all_label !== '') {
        echo '<option value="0">All semesters</option>';
    }
    foreach ($sems as $s) {
        if ($f['year_id'] > 0 && (int)$s['academic_year_id'] !== (int)$f['year_id']) {
            continue;
        }
        $sel = (int)$s['semester_id'] === (int)$f['semester_id'] ? ' selected' : '';
        echo '<option value="' . (int)$s['semester_id'] . '"' . $sel . '>' . htmlspecialchars($s['semester_name']) . '</option>';
    }
    echo '</select></div>';
}
