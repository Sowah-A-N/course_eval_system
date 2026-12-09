<?php
/**
 * Updates to students (feature 3.7): "you said, we did" messages from the HOD,
 * shared with each class by its class advisor.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/audit.php';
require_once '../includes/export.php';
require_once '../includes/student_updates.php';
start_secure_session();
check_login();
ces_car_require_access();

$role = (int)$_SESSION['role_id'];
$is_hod = $role === ROLE_HOD;
$is_advisor = $role === ROLE_ADVISOR;
$f = ces_metrics_filters($conn);
[$years, $sems] = ces_car_periods($conn);

$extra = '';
$types = '';
$params = [];
if ($f['year_id'] > 0) {
    $extra .= ' AND su.academic_year_id = ?';
    $types .= 'i';
    $params[] = $f['year_id'];
}
if ($f['semester_id'] > 0) {
    $extra .= ' AND su.semester_id = ?';
    $types .= 'i';
    $params[] = $f['semester_id'];
}
$updates = ces_su_list($conn, $extra, $types, $params);
$unreported = $is_hod ? ces_su_unreported_cars($conn) : [];

if (ces_export_requested()) {
    $sheet = [['Semester', 'Department', 'Title', 'Message', 'Class', 'Shared with students', 'Shared on', 'How it was shared', 'Written by']];
    foreach ($updates as $u) {
        foreach ($u['classes'] as $c) {
            if ($is_advisor && !$c['is_mine']) {
                continue;
            }
            $sheet[] = [$u['semester_name'] . ' semester, ' . $u['year_label'], $u['dep_name'], $u['title'], $u['body'], $c['class_name'],
                $c['status'] === 'shared' ? 'Yes' : 'Not yet', $c['shared_at'] ? date('j M Y', strtotime($c['shared_at'])) : '',
                (string)$c['share_note'], $u['author']];
        }
    }
    ces_export_report($conn, 'student_updates', 'Updates to Students', [['Academic year', ces_export_pick($years, 'academic_year_id', $f['year_id'], 'year_label', 'All years')]],
        ['Updates by class' => $sheet], [['How this works', 'The HOD writes the update; each class advisor shares it with the class and marks it shared. Students see it only after that.']]);
}

$page_title = 'Updates to Students';
require_once '../includes/header.php';
ces_car_styles();
?>
<div class="page-header">
    <h1>Updates to Students</h1>
    <p>Telling students what was done about their evaluation feedback</p>
</div>

<div class="car-help">
    <strong>How this works:</strong> the Head of Department writes a short "you said, we did" update for the semester and chooses the classes it goes to.
    Each class advisor shares it with their class (for example at a class meeting) and marks it as shared.
    Students then also see it on their dashboard. The update never names or identifies any student.
</div>

<form method="get" class="car-filter">
    <?php ces_car_period_picker($f, $years, $sems, 'All years'); ?>
    <div><button class="car-btn" type="submit">Show</button></div>
    <?php if ($is_hod): ?>
        <div style="margin-left:auto"><a class="car-btn" href="update_edit.php?year_id=<?php echo $f['year_id']; ?>&amp;semester_id=<?php echo $f['semester_id']; ?>">+ New update</a></div>
    <?php endif; ?>
</form>
<?php ces_export_buttons(); ?>

<?php if ($is_hod && $unreported): ?>
<div class="car-card">
    <h2>Corrective actions not yet reported to students</h2>
    <p class="lead">Students should hear what was done about their feedback. Write an update for each of these (one update can cover several).</p>
    <table class="car-table">
        <thead><tr><th>Course</th><th>Semester</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($unreported as $c): ?>
            <tr><td><strong><?php echo htmlspecialchars($c['course_code']); ?></strong> <?php echo htmlspecialchars($c['course_name']); ?></td>
                <td><?php echo htmlspecialchars($c['semester_name'] . ', ' . $c['year_label']); ?></td>
                <td><?php echo ces_car_status_pill($c['status']); ?></td>
                <td style="text-align:right"><a class="car-btn secondary" href="update_edit.php?car_id=<?php echo (int)$c['car_id']; ?>">Tell students</a></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div class="car-card">
    <h2><?php echo $is_advisor ? 'Updates for my classes' : 'Updates'; ?></h2>
    <?php if (!$updates): ?>
        <p class="car-muted">No updates for this period yet.</p>
    <?php else: ?>
        <table class="car-table">
            <thead><tr><th>Update</th><th>Department</th><th>Semester</th><th>Classes</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($updates as $u): ?>
                <tr>
                    <td><strong><?php echo htmlspecialchars($u['title']); ?></strong><div class="car-muted">by <?php echo htmlspecialchars($u['author']); ?></div></td>
                    <td><?php echo htmlspecialchars($u['dep_name']); ?></td>
                    <td><?php echo htmlspecialchars($u['semester_name'] . ', ' . $u['year_label']); ?></td>
                    <td>
                        <?php if ($is_advisor): ?>
                            <?php foreach ($u['classes'] as $c): if (!$c['is_mine']) continue; ?>
                                <div><?php echo htmlspecialchars($c['class_name']); ?>:
                                    <?php echo $c['status'] === 'shared' ? '<span class="car-pill car-closed">Shared</span>' : '<span class="car-pill car-open">To share</span>'; ?></div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <?php echo ces_su_share_pill($u); ?>
                        <?php endif; ?>
                    </td>
                    <td style="text-align:right"><a href="update.php?id=<?php echo (int)$u['update_id']; ?>">Open →</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php require_once '../includes/footer.php'; ?>
