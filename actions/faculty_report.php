<?php
/**
 * ACA/RP/12 — Corrective Actions Report on Appraisal of Teaching (ISO policy item 13).
 *
 * One per faculty per semester. The Dean reviews the HODs' corrective actions,
 * adds a summary and resource needs, and submits it. The Provost and
 * Vice-Chancellor read it and record the decision taken (item 14).
 * Quality Assurance and Admin can read every faculty's report.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/audit.php';
require_once '../includes/export.php';
require_once '../includes/corrective.php';
start_secure_session();
check_login();

$role = (int)$_SESSION['role_id'];
$uid = (int)$_SESSION['user_id'];
$is_dean = $role === ROLE_DEAN;
$can_decide = in_array($role, [ROLE_PROVOST, ROLE_VC], true);
if (!$is_dean && !in_array($role, [ROLE_ADMIN, ROLE_QUALITY, ROLE_PROVOST, ROLE_VC], true)) {
    $_SESSION['flash_message'] = 'Access denied.';
    $_SESSION['flash_type'] = 'error';
    header('Location: index.php');
    exit();
}

$f = ces_metrics_filters($conn);
[$years, $sems] = ces_car_periods($conn);
$have_period = $f['year_id'] > 0 && $f['semester_id'] > 0;

// Faculties this user may open.
if ($is_dean) {
    $stmt = mysqli_prepare($conn, "SELECT t_id, faculty_name, faculty_code FROM faculties WHERE dean_user_id = ? ORDER BY faculty_name");
    mysqli_stmt_bind_param($stmt, 'i', $uid);
    mysqli_stmt_execute($stmt);
    $faculties = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
} else {
    $faculties = mysqli_fetch_all(mysqli_query($conn, "SELECT t_id, faculty_name, faculty_code FROM faculties ORDER BY faculty_name"), MYSQLI_ASSOC);
}
$faculty = null;
$want = (int)($_GET['faculty_id'] ?? 0);
foreach ($faculties as $fa) {
    if ((int)$fa['t_id'] === $want || ($is_dean && $want === 0 && $faculty === null)) {
        $faculty = $fa;
    }
}

$period_label = '';
foreach ($sems as $s) {
    if ((int)$s['semester_id'] === $f['semester_id']) {
        foreach ($years as $y) {
            if ((int)$y['academic_year_id'] === $f['year_id']) {
                $period_label = $s['semester_name'] . ' semester, ' . $y['year_label'];
            }
        }
    }
}

/** The saved report row for a faculty + period, or null. */
function far_load($conn, $faculty_id, $f)
{
    $stmt = mysqli_prepare($conn, "SELECT r.*, TRIM(CONCAT(COALESCE(p.f_name,''),' ',COALESCE(p.l_name,''))) AS prepared_by_name,
                                          TRIM(CONCAT(COALESCE(dd.f_name,''),' ',COALESCE(dd.l_name,''))) AS decided_by_name
                                   FROM faculty_action_reports r
                                   LEFT JOIN user_details p ON p.user_id = r.prepared_by
                                   LEFT JOIN user_details dd ON dd.user_id = r.decided_by
                                   WHERE r.faculty_id = ? AND r.academic_year_id = ? AND r.semester_id = ?");
    mysqli_stmt_bind_param($stmt, 'iii', $faculty_id, $f['year_id'], $f['semester_id']);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

$errors = [];
$report = ($faculty && $have_period) ? far_load($conn, (int)$faculty['t_id'], $f) : null;
$self = 'faculty_report.php?' . http_build_query(['faculty_id' => $faculty['t_id'] ?? 0, 'year_id' => $f['year_id'], 'semester_id' => $f['semester_id']]);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $faculty && $have_period) {
    $do = $_POST['do'] ?? '';
    $fid = (int)$faculty['t_id'];
    if (!validate_csrf_token()) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif ($is_dean && in_array($do, ['save', 'submit'], true) && ($report['status'] ?? 'draft') === 'draft') {
        $summary = trim($_POST['summary'] ?? '');
        $needs = trim($_POST['resource_needs'] ?? '');
        if ($do === 'submit' && $summary === '') {
            $errors[] = 'Write the faculty summary before submitting.';
        } else {
            $st = $do === 'submit' ? 'submitted' : 'draft';
            if ($report) {
                $stmt = mysqli_prepare($conn, "UPDATE faculty_action_reports SET summary = ?, resource_needs = ?, status = ?, prepared_by = ?,
                                               submitted_at = IF(? = 'submitted', NOW(), NULL) WHERE report_id = ?");
                mysqli_stmt_bind_param($stmt, 'sssisi', $summary, $needs, $st, $uid, $st, $report['report_id']);
            } else {
                $stmt = mysqli_prepare($conn, "INSERT INTO faculty_action_reports (faculty_id, academic_year_id, semester_id, summary, resource_needs, status, prepared_by, submitted_at)
                                               VALUES (?, ?, ?, ?, ?, ?, ?, IF(? = 'submitted', NOW(), NULL))");
                mysqli_stmt_bind_param($stmt, 'iiisssis', $fid, $f['year_id'], $f['semester_id'], $summary, $needs, $st, $uid, $st);
            }
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            log_audit($conn, $uid, $st === 'submitted' ? 'ACA_RP12_SUBMITTED' : 'ACA_RP12_SAVED', 'faculty_action_reports', $report['report_id'] ?? mysqli_insert_id($conn));
            $_SESSION['flash_message'] = $st === 'submitted' ? 'Report submitted to the Provost and Vice-Chancellor.' : 'Draft saved.';
        }
    } elseif ($can_decide && $do === 'decide' && ($report['status'] ?? '') === 'submitted') {
        $decision = trim($_POST['decision'] ?? '');
        if ($decision === '') {
            $errors[] = 'Write the decision taken.';
        } else {
            $stmt = mysqli_prepare($conn, "UPDATE faculty_action_reports SET decision = ?, decided_by = ?, decided_at = NOW() WHERE report_id = ?");
            mysqli_stmt_bind_param($stmt, 'sii', $decision, $uid, $report['report_id']);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            log_audit($conn, $uid, 'ACA_RP12_DECISION', 'faculty_action_reports', $report['report_id']);
            $_SESSION['flash_message'] = 'Decision recorded.';
        }
    } else {
        $errors[] = 'That step is not available to you at this stage.';
    }
    if (!$errors) {
        $_SESSION['flash_type'] = 'success';
        header('Location: ' . $self);
        exit();
    }
}

// Build the report body.
$departments = [];
$cars = [];
$pending = [];
if ($faculty && $have_period) {
    $fid = (int)$faculty['t_id'];
    $stmt = mysqli_prepare($conn, "SELECT t_id, dep_name FROM department WHERE faculty_id = ? ORDER BY dep_name");
    mysqli_stmt_bind_param($stmt, 'i', $fid);
    mysqli_stmt_execute($stmt);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $d) {
        $departments[(int)$d['t_id']] = ['name' => $d['dep_name'], 'raised' => 0, 'closed' => 0, 'awaiting' => 0, 'open' => 0, 'overdue' => 0, 'not_raised' => 0];
    }
    mysqli_stmt_close($stmt);
    $cars = ces_car_list($conn, 'AND d.faculty_id = ? AND ca.academic_year_id = ? AND ca.semester_id = ?', 'iii', [$fid, $f['year_id'], $f['semester_id']]);
    foreach ($cars as $c) {
        $d = &$departments[(int)$c['department_id']];
        $d['raised']++;
        if ($c['status'] === 'closed') {
            $d['closed']++;
        } elseif ($c['status'] === 'awaiting_verification') {
            $d['awaiting']++;
        } else {
            $d['open']++;
        }
        $d['overdue'] += ces_car_overdue($c) ? 1 : 0;
        unset($d);
    }
    foreach (ces_car_flagged($conn, $f) as $id => $m) {
        if ((int)$m['faculty_id'] === $fid && isset($departments[(int)$m['department_id']])) {
            $departments[(int)$m['department_id']]['not_raised']++;
            $pending[$id] = $m + ['dep_name' => $departments[(int)$m['department_id']]['name']];
        }
    }
}
$tot = array_fill_keys(['raised', 'closed', 'awaiting', 'open', 'overdue', 'not_raised'], 0);
foreach ($departments as $d) {
    foreach ($tot as $k => $_) {
        $tot[$k] += $d[$k];
    }
}

if ($faculty && $have_period && ces_export_requested()) {
    $dep_sheet = [['Department', 'Courses below ' . LOW_SCORE_PCT . '%', 'Corrective actions raised', 'Verified & closed', 'Awaiting verification', 'Still open', 'Overdue', 'Not yet raised']];
    foreach ($departments as $d) {
        $dep_sheet[] = [$d['name'], ces_x($d['raised'] + $d['not_raised'], 'int'), ces_x($d['raised'], 'int'), ces_x($d['closed'], 'int'),
            ces_x($d['awaiting'], 'int'), ces_x($d['open'], 'int'), ces_x($d['overdue'], 'int'), ces_x($d['not_raised'], 'int')];
    }
    $dep_sheet[] = ['Whole faculty', ces_x($tot['raised'] + $tot['not_raised'], 'int'), ces_x($tot['raised'], 'int'), ces_x($tot['closed'], 'int'),
        ces_x($tot['awaiting'], 'int'), ces_x($tot['open'], 'int'), ces_x($tot['overdue'], 'int'), ces_x($tot['not_raised'], 'int')];
    $car_sheet = [['Department', 'Course code', 'Course', 'Lecturer(s)', 'Score (%)', 'Responses', 'Findings', 'Action taken', 'Lecturer response', 'Status', 'Due date', 'Verification']];
    foreach ($cars as $c) {
        $car_sheet[] = [$c['dep_name'], ces_x($c['course_code'], 's'), $c['course_name'], ces_car_lecturer_names($c), ces_x((float)$c['score_pct'], 'pct'),
            ces_x((int)$c['responses'], 'int'), $c['findings'], $c['action_plan'], (string)$c['lecturer_response'], CAR_STATUS[$c['status']][0],
            $c['due_date'] ? date('j M Y', strtotime($c['due_date'])) : '', (string)$c['verification_note']];
    }
    foreach ($pending as $m) {
        $car_sheet[] = [$m['dep_name'], ces_x($m['course_code'], 's'), $m['name'], '', ces_x($m['score'], 'pct'), ces_x($m['responses'], 'int'),
            '', '', '', 'Not yet raised by HOD', '', ''];
    }
    $dean_sheet = [['Section', 'Text'],
        ["Dean's summary", (string)($report['summary'] ?? '')],
        ['Resource needs', (string)($report['resource_needs'] ?? '')],
        ['Decision (Provost / VC)', (string)($report['decision'] ?? '')]];
    ces_export_report($conn, 'aca_rp_12', 'ACA/RP/12 Corrective Actions Report', [
        ['Faculty', $faculty['faculty_name']],
        ['Period', $period_label],
        ['Report status', $report ? ($report['status'] === 'submitted' ? 'Submitted ' . date('j M Y', strtotime($report['submitted_at'])) : 'Draft') : 'Not started'],
    ], ['Departments' => $dep_sheet, 'Corrective actions' => $car_sheet, 'Dean and decision' => $dean_sheet],
    [['Threshold', 'Courses scoring below ' . LOW_SCORE_PCT . '% with at least ' . MIN_RESPONSE_COUNT . ' responses need a corrective action.']]);
}

// Institution roles: report status of every faculty for the period.
$overview = [];
if (!$is_dean && $have_period) {
    $res = mysqli_query($conn, "SELECT faculty_id, status, submitted_at, decided_at FROM faculty_action_reports
                                WHERE academic_year_id = " . (int)$f['year_id'] . " AND semester_id = " . (int)$f['semester_id']);
    while ($r = mysqli_fetch_assoc($res)) {
        $overview[(int)$r['faculty_id']] = $r;
    }
}

$page_title = 'ACA/RP/12 Corrective Actions Report';
require_once '../includes/header.php';
ces_car_styles();
$editable = $is_dean && $faculty && $have_period && ($report['status'] ?? 'draft') === 'draft';
?>
<div class="page-header">
    <h1>Corrective Actions Report (ACA/RP/12)</h1>
    <p><?php echo $faculty ? htmlspecialchars($faculty['faculty_name']) : 'Faculty reports'; ?><?php echo $period_label ? ' — ' . htmlspecialchars($period_label) : ''; ?></p>
</div>
<p><a href="index.php?year_id=<?php echo $f['year_id']; ?>&amp;semester_id=<?php echo $f['semester_id']; ?>">← Corrective actions</a></p>

<?php if ($errors): ?>
    <div class="alert alert-error"><?php echo implode('<br>', array_map('htmlspecialchars', $errors)); ?></div>
<?php endif; ?>

<form method="get" class="car-filter">
    <?php if (count($faculties) > 1 || !$is_dean): ?>
        <div><label for="faculty_id">Faculty</label>
            <select name="faculty_id" id="faculty_id">
                <?php if (!$is_dean): ?><option value="0">— Choose —</option><?php endif; ?>
                <?php foreach ($faculties as $fa): ?>
                    <option value="<?php echo (int)$fa['t_id']; ?>"<?php echo $faculty && (int)$faculty['t_id'] === (int)$fa['t_id'] ? ' selected' : ''; ?>><?php echo htmlspecialchars($fa['faculty_name']); ?></option>
                <?php endforeach; ?>
            </select></div>
    <?php elseif ($faculty): ?>
        <input type="hidden" name="faculty_id" value="<?php echo (int)$faculty['t_id']; ?>">
    <?php endif; ?>
    <?php ces_car_period_picker($f, $years, $sems); ?>
    <div><button class="car-btn" type="submit">Show</button></div>
</form>

<?php if (!$faculties): ?>
    <div class="car-card"><p class="car-muted"><?php echo $is_dean ? 'You are not yet assigned to a faculty. Ask an administrator to set you as the Dean of a faculty.' : 'No faculties have been set up yet.'; ?></p></div>
<?php elseif (!$have_period): ?>
    <div class="car-card"><p class="car-muted">Choose an academic year and a semester.</p></div>
<?php elseif (!$faculty): ?>
    <div class="car-card">
        <h2>Faculty reports for <?php echo htmlspecialchars($period_label); ?></h2>
        <table class="car-table">
            <thead><tr><th>Faculty</th><th>Report</th><th>Decision</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($faculties as $fa): $o = $overview[(int)$fa['t_id']] ?? null; ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars($fa['faculty_name']); ?></strong></td>
                    <td><?php if (!$o): ?><span class="car-muted">Not started by the Dean</span>
                        <?php elseif ($o['status'] === 'draft'): ?><span class="car-pill car-in_progress">Draft</span>
                        <?php else: ?><span class="car-pill car-closed">Submitted <?php echo date('j M Y', strtotime($o['submitted_at'])); ?></span><?php endif; ?></td>
                    <td><?php echo $o && $o['decided_at'] ? 'Recorded ' . date('j M Y', strtotime($o['decided_at'])) : '<span class="car-muted">—</span>'; ?></td>
                    <td style="text-align:right"><a href="?faculty_id=<?php echo (int)$fa['t_id']; ?>&amp;year_id=<?php echo $f['year_id']; ?>&amp;semester_id=<?php echo $f['semester_id']; ?>">Open →</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php else: ?>
    <?php ces_export_buttons(); ?>
    <div class="car-card">
        <h2>Report status:
            <?php if (!$report): ?><span class="car-pill car-open">Not started</span>
            <?php elseif ($report['status'] === 'draft'): ?><span class="car-pill car-in_progress">Draft</span>
            <?php else: ?><span class="car-pill car-closed">Submitted</span><?php endif; ?>
        </h2>
        <p class="lead">
            <?php if ($report && $report['status'] === 'submitted'): ?>
                Submitted by <?php echo htmlspecialchars($report['prepared_by_name']); ?> on <?php echo date('j M Y', strtotime($report['submitted_at'])); ?> to the Provost and Vice-Chancellor.
            <?php elseif ($is_dean): ?>
                Review your departments' corrective actions below, write the faculty summary and any resource needs, then submit it to the Provost and Vice-Chancellor.
            <?php else: ?>
                The Dean has not submitted this report yet. The figures below are live.
            <?php endif; ?>
        </p>
        <table class="car-table">
            <thead><tr><th>Department</th><th class="num" title="Courses scoring below <?php echo LOW_SCORE_PCT; ?>% with at least <?php echo MIN_RESPONSE_COUNT; ?> responses">Courses below <?php echo LOW_SCORE_PCT; ?>%</th><th class="num">Actions raised</th><th class="num">Verified &amp; closed</th><th class="num">Awaiting verification</th><th class="num">Still open</th><th class="num">Overdue</th><th class="num">Not yet raised</th></tr></thead>
            <tbody>
            <?php foreach ($departments as $d): ?>
                <tr><td><?php echo htmlspecialchars($d['name']); ?></td>
                    <td class="num"><?php echo $d['raised'] + $d['not_raised']; ?></td><td class="num"><?php echo $d['raised']; ?></td>
                    <td class="num"><?php echo $d['closed']; ?></td><td class="num"><?php echo $d['awaiting']; ?></td><td class="num"><?php echo $d['open']; ?></td>
                    <td class="num"><?php echo $d['overdue'] ? '<span class="car-pill car-overdue">' . $d['overdue'] . '</span>' : 0; ?></td>
                    <td class="num"><?php echo $d['not_raised'] ? '<span class="car-pill car-open">' . $d['not_raised'] . '</span>' : 0; ?></td></tr>
            <?php endforeach; ?>
                <tr style="font-weight:700"><td>Whole faculty</td><td class="num"><?php echo $tot['raised'] + $tot['not_raised']; ?></td><td class="num"><?php echo $tot['raised']; ?></td>
                    <td class="num"><?php echo $tot['closed']; ?></td><td class="num"><?php echo $tot['awaiting']; ?></td><td class="num"><?php echo $tot['open']; ?></td>
                    <td class="num"><?php echo $tot['overdue']; ?></td><td class="num"><?php echo $tot['not_raised']; ?></td></tr>
            </tbody>
        </table>
    </div>

    <div class="car-card">
        <h2>Corrective actions by the HODs</h2>
        <?php if (!$cars && !$pending): ?>
            <p class="car-muted">No course in this faculty scored below <?php echo LOW_SCORE_PCT; ?>% this semester.</p>
        <?php else: ?>
            <table class="car-table">
                <thead><tr><th>Department</th><th>Course</th><th>Lecturer(s)</th><th class="num">Score</th><th>Action taken</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($cars as $c): ?>
                    <tr><td><?php echo htmlspecialchars($c['dep_name']); ?></td>
                        <td><strong><?php echo htmlspecialchars($c['course_code']); ?></strong> <?php echo htmlspecialchars($c['course_name']); ?></td>
                        <td><?php echo htmlspecialchars(ces_car_lecturer_names($c)); ?></td>
                        <td class="num"><?php echo number_format((float)$c['score_pct'], 1); ?>%</td>
                        <td style="white-space:pre-wrap;max-width:320px"><?php echo htmlspecialchars($c['action_plan']); ?></td>
                        <td><?php echo ces_car_status_pill($c['status']); ?><?php if (ces_car_overdue($c)): ?> <span class="car-pill car-overdue">Overdue</span><?php endif; ?></td>
                        <td><a href="view.php?id=<?php echo (int)$c['car_id']; ?>">Open →</a></td></tr>
                <?php endforeach; ?>
                <?php foreach ($pending as $m): ?>
                    <tr><td><?php echo htmlspecialchars($m['dep_name']); ?></td>
                        <td><strong><?php echo htmlspecialchars($m['course_code']); ?></strong> <?php echo htmlspecialchars($m['name']); ?></td>
                        <td class="car-muted">—</td>
                        <td class="num"><?php echo number_format($m['score'], 1); ?>%</td>
                        <td class="car-muted">The HOD has not raised a corrective action yet.</td>
                        <td><span class="car-pill car-open">Not yet raised</span></td><td></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="car-card">
        <h2>Dean's summary</h2>
        <?php if ($editable): ?>
            <form method="post" class="car-form">
                <?php csrf_token_input(); ?>
                <label for="summary">Summary of corrective actions in the faculty <span class="hint">— overall picture, common problems, what worked</span></label>
                <textarea id="summary" name="summary"><?php echo htmlspecialchars($_POST['summary'] ?? (string)($report['summary'] ?? '')); ?></textarea>
                <label for="resource_needs">Resource needs and recommendations <span class="hint">— support the faculty needs from the Provost / VC (optional)</span></label>
                <textarea id="resource_needs" name="resource_needs"><?php echo htmlspecialchars($_POST['resource_needs'] ?? (string)($report['resource_needs'] ?? '')); ?></textarea>
                <div class="car-actions">
                    <button class="car-btn secondary" type="submit" name="do" value="save">Save draft</button>
                    <button class="car-btn ok" type="submit" name="do" value="submit">Submit to Provost and VC</button>
                </div>
                <p class="car-muted">Once submitted, the report can no longer be edited.</p>
            </form>
        <?php elseif ($report && ($report['status'] === 'submitted' || $is_dean)): ?>
            <dl class="car-dl">
                <dt>Summary</dt><dd><?php echo htmlspecialchars((string)$report['summary']); ?></dd>
                <dt>Resource needs</dt><dd><?php echo $report['resource_needs'] ? htmlspecialchars($report['resource_needs']) : '<span class="car-muted">None stated</span>'; ?></dd>
            </dl>
        <?php else: ?>
            <p class="car-muted">The Dean has not submitted the summary yet.</p>
        <?php endif; ?>
    </div>

    <?php if ($report && $report['status'] === 'submitted'): ?>
    <div class="car-card">
        <h2>Decision by the Provost / Vice-Chancellor</h2>
        <?php if ($report['decided_at']): ?>
            <dl class="car-dl">
                <dt>Decision</dt><dd><?php echo htmlspecialchars((string)$report['decision']); ?></dd>
                <dt>Recorded by</dt><dd><?php echo htmlspecialchars($report['decided_by_name']); ?> on <?php echo date('j M Y', strtotime($report['decided_at'])); ?></dd>
            </dl>
        <?php elseif (!$can_decide): ?>
            <p class="car-muted">No decision recorded yet.</p>
        <?php endif; ?>
        <?php if ($can_decide): ?>
            <form method="post" class="car-form">
                <?php csrf_token_input(); ?>
                <input type="hidden" name="do" value="decide">
                <label for="decision"><?php echo $report['decided_at'] ? 'Update the decision' : 'Decision taken'; ?> <span class="hint">— what the HODs, Dean and Provost are to implement</span></label>
                <textarea id="decision" name="decision" required><?php echo htmlspecialchars((string)$report['decision']); ?></textarea>
                <div class="car-actions"><button class="car-btn" type="submit">Record decision</button></div>
            </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>
<?php endif; ?>
<?php require_once '../includes/footer.php'; ?>
