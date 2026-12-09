<?php
/**
 * "What changed after your feedback" — updates from the department that the
 * student's class advisor has shared with the class (feature 3.7).
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/student_updates.php';
start_secure_session();
check_login();
if ((int)$_SESSION['role_id'] !== ROLE_STUDENT) {
    $_SESSION['flash_message'] = 'Access denied.';
    $_SESSION['flash_type'] = 'error';
    header('Location: ../login.php');
    exit();
}
$updates = ces_su_for_student($conn, (int)$_SESSION['user_id']);
$page_title = 'What Changed After Your Feedback';
require_once '../includes/header.php';
ces_car_styles();
?>
<div class="page-header">
    <h1>What Changed After Your Feedback</h1>
    <p>Updates from your department on what was done about the course evaluations</p>
</div>
<?php if (!$updates): ?>
    <div class="car-card"><p class="car-muted">No updates yet. When your department acts on the evaluation results, your class advisor will share what was done, and it will appear here.</p></div>
<?php endif; ?>
<?php foreach ($updates as $u): ?>
    <div class="car-card">
        <h2><?php echo htmlspecialchars($u['title']); ?></h2>
        <p class="car-muted"><?php echo htmlspecialchars($u['semester_name'] . ' semester, ' . $u['year_label']); ?> · shared <?php echo date('j M Y', strtotime($u['shared_at'])); ?></p>
        <div style="white-space:pre-wrap;line-height:1.6"><?php echo htmlspecialchars($u['body']); ?></div>
    </div>
<?php endforeach; ?>
<?php require_once '../includes/footer.php'; ?>
