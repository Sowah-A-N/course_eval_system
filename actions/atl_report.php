<?php
/**
 * Appraisal of Teaching and Learning (ATL) report — one department, one semester
 * (ISO policy items 10–11): evaluation findings per course, the corrective
 * actions taken, and the updates given to students through the class advisors.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/audit.php';
require_once '../includes/export.php';
require_once '../includes/student_updates.php';
start_secure_session();
check_login();

$role = (int)$_SESSION['role_id'];
$uid = (int)$_SESSION['user_id'];
if (!in_array($role, [ROLE_HOD, ROLE_DEAN, ROLE_ADMIN, ROLE_QUALITY, ROLE_PROVOST, ROLE_VC], true)) {
    $_SESSION['flash_message'] = 'Access denied.';
    $_SESSION['flash_type'] = 'error';
    header('Location: index.php');
    exit();
}
$f = ces_metrics_filters($conn);
[$years, $sems] = ces_car_periods($conn);
$have_period = $f['year_id'] > 0 && $f['semester_id'] > 0;

// Departments this user may open.
if ($role === ROLE_HOD) {
    $stmt = mysqli_prepare($conn, 'SELECT t_id, dep_name FROM department WHERE t_id = ?');
    $d = (int)$_SESSION['department_id'];
    mysqli_stmt_bind_param($stmt, 'i', $d);
} elseif ($role === ROLE_DEAN) {
    $stmt = mysqli_prepare($conn, 'SELECT d.t_id, d.dep_name FROM department d JOIN faculties fa ON fa.t_id = d.faculty_id WHERE fa.dean_user_id = ? ORDER BY d.dep_name');
    mysqli_stmt_bind_param($stmt, 'i', $uid);
} else {
    $stmt = mysqli_prepare($conn, 'SELECT t_id, dep_name FROM department ORDER BY dep_name');
}
mysqli_stmt_execute($stmt);
$departments = [];
foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $r) {
    $departments[(int)$r['t_id']] = $r['dep_name'];
}
mysqli_stmt_close($stmt);
$dep_id = (int)($_GET['department_id'] ?? 0);
if (!isset($departments[$dep_id])) {
    $dep_id = count($departments) === 1 ? (int)key($departments) : 0;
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

$ready = $dep_id > 0 && $have_period;
$courses = [];
$total = null;
$cars_by_course = [];
$cars = [];
$updates = [];
$lecturers = [];
if ($ready) {
    $scope = ['top' => 'department', 'where' => 'c.department_id = ?', 'types' => 'i', 'params' => [$dep_id]];
    $mf = $f;
    $mf['lecturer_id'] = 0;
    $mf['qid'] = 0;
    $mf['level_id'] = 0;
    $mf['course_type'] = '';
    $courses = array_map('ces_metrics_finish', ces_metrics_courses($conn, $mf, $scope));
    $total = ces_metrics_rollup($courses)[0] ?? null;
    if ($courses) {
        [$in, $in_types] = ces_metrics_in(array_keys($courses));
        $stmt = mysqli_prepare($conn, "SELECT DISTINCT cl.course_id, TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) AS name
                                       FROM course_lecturers cl JOIN user_details u ON u.user_id = cl.lecturer_user_id
                                       WHERE cl.academic_year_id = ? AND cl.semester_id = ? AND cl.course_id IN ($in) ORDER BY name");
        $p = array_merge([$f['year_id'], $f['semester_id']], array_keys($courses));
        mysqli_stmt_bind_param($stmt, 'ii' . $in_types, ...$p);
        mysqli_stmt_execute($stmt);
        foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $r) {
            $lecturers[(int)$r['course_id']][] = $r['name'];
        }
        mysqli_stmt_close($stmt);
    }
    $cars = ces_car_list($conn, 'AND ca.department_id = ? AND ca.academic_year_id = ? AND ca.semester_id = ?', 'iii', [$dep_id, $f['year_id'], $f['semester_id']]);
    foreach ($cars as $c) {
        $cars_by_course[(int)$c['course_id']] = $c;
    }
    $updates = ces_su_list($conn, 'AND su.department_id = ? AND su.academic_year_id = ? AND su.semester_id = ?', 'iii', [$dep_id, $f['year_id'], $f['semester_id']]);
}
$below = array_filter($courses, function ($c) {
    return $c['low'];
});
$hidden = array_filter($courses, function ($c) {
    return $c['responses'] > 0 && !$c['visible'];
});

/** Plain status of the follow-up for a course row. */
function atl_follow_up(array $c, array $cars_by_course)
{
    if (isset($cars_by_course[$c['id']])) {
        return CAR_STATUS[$cars_by_course[$c['id']]['status']][0];
    }
    return $c['low'] ? 'Needs a corrective action' : '';
}

if ($ready && ces_export_requested()) {
    $course_sheet = [['Course code', 'Course', 'Lecturer(s)', 'Responses', 'Students expected', 'Response rate (%)', 'Average (1–5)', 'Score (%)', 'Below ' . LOW_SCORE_PCT . '%', 'Corrective action']];
    foreach ($courses as $c) {
        $course_sheet[] = [ces_x($c['course_code'], 's'), $c['name'], implode(', ', $lecturers[$c['id']] ?? []), ces_x($c['responses'], 'int'), ces_x($c['eligible'], 'int'),
            ces_x($c['rate'], 'pct'), ces_x($c['avg'], 'dec'), ces_x($c['score'], 'pct'), $c['low'] ? 'Yes' : ($c['visible'] ? 'No' : 'Too few responses'), atl_follow_up($c, $cars_by_course)];
    }
    $car_sheet = [['Course code', 'Course', 'Score when raised (%)', 'Findings', 'Action taken', 'Lecturer response', 'Status', 'Verification']];
    foreach ($cars as $c) {
        $car_sheet[] = [ces_x($c['course_code'], 's'), $c['course_name'], ces_x((float)$c['score_pct'], 'pct'), $c['findings'], $c['action_plan'],
            (string)$c['lecturer_response'], CAR_STATUS[$c['status']][0], (string)$c['verification_note']];
    }
    $upd_sheet = [['Title', 'Message', 'Class', 'Shared with students', 'Shared on', 'How it was shared']];
    foreach ($updates as $u) {
        foreach ($u['classes'] as $c) {
            $upd_sheet[] = [$u['title'], $u['body'], $c['class_name'], $c['status'] === 'shared' ? 'Yes' : 'Not yet',
                $c['shared_at'] ? date('j M Y', strtotime($c['shared_at'])) : '', (string)$c['share_note']];
        }
    }
    ces_export_report($conn, 'atl_report', 'Appraisal of Teaching and Learning Report', [
        ['Department', $departments[$dep_id]],
        ['Period', $period_label],
        ['Courses listed', ces_x(count($courses), 'int')],
        ['Responses', ces_x($total['responses'] ?? 0, 'int')],
        ['Response rate (%)', ces_x($total['rate'] ?? null, 'pct')],
        ['Department score (%)', ces_x($total['score'] ?? null, 'pct')],
        ['Courses below ' . LOW_SCORE_PCT . '%', ces_x(count($below), 'int')],
        ['Corrective actions raised', ces_x(count($cars), 'int')],
        ['Updates to students', ces_x(count($updates), 'int')],
    ], ['Courses' => $course_sheet, 'Corrective actions' => $car_sheet, 'Updates to students' => $upd_sheet],
    [['Scores', 'Shown only for courses with at least ' . MIN_RESPONSE_COUNT . ' responses, to protect anonymity.']]);
}

$page_title = 'ATL Report';
require_once '../includes/header.php';
ces_car_styles();
?>
<div class="page-header">
    <h1>Appraisal of Teaching and Learning Report</h1>
    <p><?php echo $dep_id ? htmlspecialchars($departments[$dep_id]) : 'Choose a department'; ?><?php echo $period_label ? ' — ' . htmlspecialchars($period_label) : ''; ?></p>
</div>

<form method="get" class="car-filter">
    <?php if (count($departments) > 1): ?>
        <div><label for="department_id">Department</label>
            <select name="department_id" id="department_id">
                <option value="0">— Choose —</option>
                <?php foreach ($departments as $id => $name): ?>
                    <option value="<?php echo $id; ?>"<?php echo $id === $dep_id ? ' selected' : ''; ?>><?php echo htmlspecialchars($name); ?></option>
                <?php endforeach; ?>
            </select></div>
    <?php endif; ?>
    <?php ces_car_period_picker($f, $years, $sems); ?>
    <div><button class="car-btn" type="submit">Show</button></div>
</form>

<?php if (!$departments): ?>
    <div class="car-card"><p class="car-muted">There are no departments you can report on.</p></div>
<?php elseif (!$ready): ?>
    <div class="car-card"><p class="car-muted">Choose a department, an academic year and a semester.</p></div>
<?php else: ?>
    <?php ces_export_buttons(); ?>
    <div class="car-grid">
        <div class="car-stat"><b><?php echo count($courses); ?></b><span>Courses</span></div>
        <div class="car-stat"><b><?php echo (int)($total['responses'] ?? 0); ?></b><span>Responses</span></div>
        <div class="car-stat"><b><?php echo isset($total['rate']) ? number_format($total['rate'], 0) . '%' : '—'; ?></b><span>Response rate</span></div>
        <div class="car-stat"><b><?php echo isset($total['score']) ? number_format($total['score'], 1) . '%' : '—'; ?></b><span>Department score</span></div>
        <div class="car-stat"><b style="color:<?php echo $below ? '#c0392b' : '#333'; ?>"><?php echo count($below); ?></b><span>Below <?php echo LOW_SCORE_PCT; ?>%</span></div>
        <div class="car-stat"><b><?php echo count($updates); ?></b><span>Updates to students</span></div>
    </div>

    <div class="car-card">
        <h2>1. What students said — course results</h2>
        <p class="lead">Score = average rating as a percentage of the 5-point maximum. Scores are hidden for courses with fewer than <?php echo MIN_RESPONSE_COUNT; ?> responses.</p>
        <?php if (!$courses): ?>
            <p class="car-muted">No courses evaluated or scheduled this semester.</p>
        <?php else: ?>
        <table class="car-table">
            <thead><tr><th>Course</th><th>Lecturer(s)</th><th class="num">Responses</th><th class="num">Rate</th><th class="num">Score</th><th>Follow-up</th></tr></thead>
            <tbody>
            <?php foreach ($courses as $c): $fu = atl_follow_up($c, $cars_by_course); ?>
                <tr><td><strong><?php echo htmlspecialchars($c['course_code']); ?></strong> <?php echo htmlspecialchars($c['name']); ?></td>
                    <td><?php echo htmlspecialchars(implode(', ', $lecturers[$c['id']] ?? []) ?: '—'); ?></td>
                    <td class="num"><?php echo $c['responses']; ?> / <?php echo $c['eligible']; ?></td>
                    <td class="num"><?php echo $c['rate'] !== null ? number_format($c['rate'], 0) . '%' : '—'; ?></td>
                    <td class="num"><?php echo $c['visible'] ? '<span class="car-pill ' . ($c['low'] ? 'car-open' : 'car-closed') . '">' . number_format($c['score'], 1) . '%</span>' : '<span class="car-muted">' . ($c['responses'] ? 'too few' : '—') . '</span>'; ?></td>
                    <td><?php if (isset($cars_by_course[$c['id']])): ?><a href="view.php?id=<?php echo (int)$cars_by_course[$c['id']]['car_id']; ?>"><?php echo htmlspecialchars($fu); ?></a><?php else: echo htmlspecialchars($fu); endif; ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($hidden): ?><p class="car-muted" style="margin-top:10px"><?php echo count($hidden); ?> course(s) had too few responses to show a score.</p><?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="car-card">
        <h2>2. What we did — corrective actions</h2>
        <?php if (!$cars): ?>
            <p class="car-muted"><?php echo $below ? 'No corrective action has been raised yet for the courses below ' . LOW_SCORE_PCT . '%.' : 'None needed — no course scored below ' . LOW_SCORE_PCT . '%.'; ?></p>
        <?php else: ?>
            <table class="car-table">
                <thead><tr><th>Course</th><th>Findings</th><th>Action taken</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($cars as $c): ?>
                    <tr><td><strong><?php echo htmlspecialchars($c['course_code']); ?></strong><div class="car-muted"><?php echo number_format((float)$c['score_pct'], 1); ?>%</div></td>
                        <td style="white-space:pre-wrap;max-width:300px"><?php echo htmlspecialchars($c['findings']); ?></td>
                        <td style="white-space:pre-wrap;max-width:300px"><?php echo htmlspecialchars($c['action_plan']); ?></td>
                        <td><?php echo ces_car_status_pill($c['status']); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="car-card">
        <h2>3. What we told students — updates through the class advisors</h2>
        <?php if (!$updates): ?>
            <p class="car-muted">No update has been sent to students for this semester yet.</p>
        <?php else: ?>
            <table class="car-table">
                <thead><tr><th>Update</th><th>Classes</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($updates as $u): ?>
                    <tr><td><strong><?php echo htmlspecialchars($u['title']); ?></strong></td>
                        <td><?php echo ces_su_share_pill($u); ?></td>
                        <td style="text-align:right"><a href="update.php?id=<?php echo (int)$u['update_id']; ?>">Open →</a></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php require_once '../includes/footer.php'; ?>
