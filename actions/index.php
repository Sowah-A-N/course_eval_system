<?php
/**
 * Corrective Actions (feature 3.6) — list of Corrective Action Requests (CARs)
 * for every role that takes part in the ISO corrective-action loop, plus the
 * courses that scored below the threshold and still need one.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/audit.php';
require_once '../includes/export.php';
require_once '../includes/corrective.php';
start_secure_session();
check_login();
ces_car_require_access();

$role = (int)$_SESSION['role_id'];
$is_hod = $role === ROLE_HOD;
$is_lecturer = $role === ROLE_ADVISOR;
$f = ces_metrics_filters($conn);
[$years, $sems] = ces_car_periods($conn);
$status = array_key_exists($_GET['status'] ?? '', CAR_STATUS) || ($_GET['status'] ?? '') === 'overdue' ? $_GET['status'] : '';

$extra = '';
$types = '';
$params = [];
if ($f['year_id'] > 0) {
    $extra .= ' AND ca.academic_year_id = ?';
    $types .= 'i';
    $params[] = $f['year_id'];
}
if ($f['semester_id'] > 0) {
    $extra .= ' AND ca.semester_id = ?';
    $types .= 'i';
    $params[] = $f['semester_id'];
}
$all = ces_car_list($conn, $extra, $types, $params);
$counts = array_fill_keys(array_keys(CAR_STATUS), 0);
$overdue = 0;
foreach ($all as $c) {
    $counts[$c['status']]++;
    $overdue += ces_car_overdue($c) ? 1 : 0;
}
$cars = array_filter($all, function ($c) use ($status) {
    return $status === '' || ($status === 'overdue' ? ces_car_overdue($c) : $c['status'] === $status);
});

// Courses below the threshold with no CAR yet (not shown to lecturers: the HOD raises CARs).
$flagged = $is_lecturer ? [] : ces_car_flagged($conn, $f);
$flag_info = [];
if ($flagged) {
    [$in, $in_types] = ces_metrics_in(array_keys($flagged));
    $stmt = mysqli_prepare($conn, "SELECT c.id, d.dep_name FROM courses c JOIN department d ON d.t_id = c.department_id WHERE c.id IN ($in)");
    $ids = array_keys($flagged);
    mysqli_stmt_bind_param($stmt, $in_types, ...$ids);
    mysqli_stmt_execute($stmt);
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $r) {
        $flag_info[(int)$r['id']] = $r['dep_name'];
    }
    mysqli_stmt_close($stmt);
}

$period_label = 'All semesters';
foreach ($years as $y) {
    if ((int)$y['academic_year_id'] === $f['year_id']) {
        $period_label = $y['year_label'];
        foreach ($sems as $s) {
            if ((int)$s['semester_id'] === $f['semester_id']) {
                $period_label = $s['semester_name'] . ' semester, ' . $y['year_label'];
            }
        }
    }
}

if (ces_export_requested()) {
    $sheet = [['Course code', 'Course', 'Department', 'Semester', 'Lecturer(s)', 'Score (%)', 'Responses', 'Status', 'Due date', 'Overdue', 'Findings', 'Action plan', 'Lecturer response', 'Verification note', 'Verified on']];
    foreach ($cars as $c) {
        $sheet[] = [ces_x($c['course_code'], 's'), $c['course_name'], $c['dep_name'], $c['semester_name'] . ' semester, ' . $c['year_label'],
            ces_car_lecturer_names($c), ces_x((float)$c['score_pct'], 'pct'), ces_x((int)$c['responses'], 'int'), CAR_STATUS[$c['status']][0],
            $c['due_date'] ? date('j M Y', strtotime($c['due_date'])) : '', ces_car_overdue($c) ? 'Yes' : 'No',
            $c['findings'], $c['action_plan'], (string)$c['lecturer_response'], (string)$c['verification_note'],
            $c['verified_at'] ? date('j M Y', strtotime($c['verified_at'])) : ''];
    }
    $flag_sheet = [['Course code', 'Course', 'Department', 'Score (%)', 'Responses']];
    foreach ($flagged as $id => $m) {
        $flag_sheet[] = [ces_x($m['course_code'], 's'), $m['name'], $flag_info[$id] ?? '', ces_x($m['score'], 'pct'), ces_x($m['responses'], 'int')];
    }
    $sheets = ['Corrective actions' => $sheet];
    if (!$is_lecturer) {
        $sheets['Still to be raised'] = $flag_sheet;
    }
    ces_export_report($conn, 'corrective_actions', 'Corrective Actions', [
        ['Period', $period_label],
        ['Status', $status === '' ? 'All' : ($status === 'overdue' ? 'Overdue' : CAR_STATUS[$status][0])],
    ], $sheets, [['Threshold', 'A course needs a corrective action when its score is below ' . LOW_SCORE_PCT . '% with at least ' . MIN_RESPONSE_COUNT . ' responses.']]);
}

$page_title = 'Corrective Actions';
require_once '../includes/header.php';
ces_car_styles();
$qs = function (array $over) use ($f, $status) {
    return '?' . http_build_query(array_merge(['year_id' => $f['year_id'], 'semester_id' => $f['semester_id'], 'status' => $status], $over));
};
?>
<div class="page-header">
    <h1>Corrective Actions</h1>
    <p>Follow-up on courses that scored below <?php echo LOW_SCORE_PCT; ?>% — <?php echo htmlspecialchars($period_label); ?></p>
</div>

<div class="car-help">
    <strong>How this works:</strong> when a course scores below <?php echo LOW_SCORE_PCT; ?>% (with at least <?php echo MIN_RESPONSE_COUNT; ?> responses),
    the Head of Department raises a corrective action with a plan and a due date. The lecturer responds and marks it done;
    the HOD then checks it and closes it. Each semester the Dean summarises the faculty's actions in the
    <strong>ACA/RP/12 report</strong> for the Provost and Vice-Chancellor.
</div>

<form method="get" class="car-filter">
    <?php ces_car_period_picker($f, $years, $sems, 'All years'); ?>
    <div><label for="status">Status</label>
        <select name="status" id="status">
            <option value="">All</option>
            <?php foreach (CAR_STATUS as $k => [$label]): ?>
                <option value="<?php echo $k; ?>"<?php echo $status === $k ? ' selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
            <?php endforeach; ?>
            <option value="overdue"<?php echo $status === 'overdue' ? ' selected' : ''; ?>>Overdue</option>
        </select>
    </div>
    <div><button class="car-btn" type="submit">Show</button></div>
    <?php if (in_array($role, [ROLE_DEAN, ROLE_QUALITY, ROLE_ADMIN, ROLE_PROVOST, ROLE_VC], true)): ?>
        <div style="margin-left:auto"><a class="car-btn secondary" href="faculty_report.php?year_id=<?php echo $f['year_id']; ?>&amp;semester_id=<?php echo $f['semester_id']; ?>">ACA/RP/12 faculty reports →</a></div>
    <?php endif; ?>
</form>
<?php ces_export_buttons(); ?>

<div class="car-grid">
    <?php foreach (CAR_STATUS as $k => [$label, $hint]): ?>
        <a class="car-stat" style="text-decoration:none" href="<?php echo htmlspecialchars($qs(['status' => $k])); ?>" title="<?php echo htmlspecialchars($hint); ?>"><b><?php echo $counts[$k]; ?></b><span><?php echo htmlspecialchars($label); ?></span></a>
    <?php endforeach; ?>
    <a class="car-stat" style="text-decoration:none" href="<?php echo htmlspecialchars($qs(['status' => 'overdue'])); ?>" title="Past the due date and not yet marked done"><b style="color:<?php echo $overdue ? '#c0392b' : '#333'; ?>"><?php echo $overdue; ?></b><span>Overdue</span></a>
</div>

<?php if (!$is_lecturer): ?>
<div class="car-card">
    <h2>Courses that still need a corrective action</h2>
    <?php if ($f['year_id'] <= 0 || $f['semester_id'] <= 0): ?>
        <p class="car-muted">Choose an academic year and a semester to see which courses scored below <?php echo LOW_SCORE_PCT; ?>%.</p>
    <?php elseif (!$flagged): ?>
        <p class="car-muted">None — every course below <?php echo LOW_SCORE_PCT; ?>% this semester already has a corrective action (or no course scored that low).</p>
    <?php else: ?>
        <p class="lead">These courses scored below <?php echo LOW_SCORE_PCT; ?>% with at least <?php echo MIN_RESPONSE_COUNT; ?> responses.
            <?php echo $is_hod ? 'Raise a corrective action for each one.' : 'Only the Head of Department can raise the corrective action.'; ?></p>
        <table class="car-table">
            <thead><tr><th>Course</th><th>Department</th><th class="num">Score</th><th class="num">Responses</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($flagged as $id => $m): ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars($m['course_code']); ?></strong> <?php echo htmlspecialchars($m['name']); ?></td>
                    <td><?php echo htmlspecialchars($flag_info[$id] ?? ''); ?></td>
                    <td class="num"><span class="car-pill car-open"><?php echo number_format($m['score'], 1); ?>%</span></td>
                    <td class="num"><?php echo (int)$m['responses']; ?></td>
                    <td style="text-align:right">
                        <?php if ($is_hod): ?>
                            <a class="car-btn" href="raise.php?course_id=<?php echo $id; ?>&amp;year_id=<?php echo $f['year_id']; ?>&amp;semester_id=<?php echo $f['semester_id']; ?>">Raise corrective action</a>
                        <?php else: ?>
                            <a href="../reports/explore.php?view=course&amp;id=<?php echo $id; ?>&amp;year_id=<?php echo $f['year_id']; ?>&amp;semester_id=<?php echo $f['semester_id']; ?>">See results →</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="car-card">
    <h2><?php echo $is_lecturer ? 'Corrective actions on my courses' : 'Corrective actions'; ?></h2>
    <?php if (!$cars): ?>
        <p class="car-muted">No corrective actions<?php echo $status !== '' ? ' with this status' : ''; ?> for <?php echo htmlspecialchars($period_label); ?>.</p>
    <?php else: ?>
        <table class="car-table">
            <thead><tr><th>Course</th><th>Department</th><th>Semester</th><th>Lecturer(s)</th><th class="num">Score</th><th>Status</th><th>Due</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($cars as $c): ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars($c['course_code']); ?></strong> <?php echo htmlspecialchars($c['course_name']); ?></td>
                    <td><?php echo htmlspecialchars($c['dep_name']); ?></td>
                    <td><?php echo htmlspecialchars($c['semester_name'] . ', ' . $c['year_label']); ?></td>
                    <td><?php echo htmlspecialchars(ces_car_lecturer_names($c)); ?></td>
                    <td class="num"><?php echo number_format((float)$c['score_pct'], 1); ?>%</td>
                    <td><?php echo ces_car_status_pill($c['status']); ?><?php if (ces_car_overdue($c)): ?> <span class="car-pill car-overdue">Overdue</span><?php endif; ?></td>
                    <td><?php echo $c['due_date'] ? date('j M Y', strtotime($c['due_date'])) : '—'; ?></td>
                    <td style="text-align:right"><a href="view.php?id=<?php echo (int)$c['car_id']; ?>">Open →</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php require_once '../includes/footer.php'; ?>
