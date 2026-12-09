<?php
/**
 * One update to students: the message, the classes it goes to and whether
 * each class advisor has shared it. A class advisor marks their class(es) shared.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/audit.php';
require_once '../includes/student_updates.php';
start_secure_session();
check_login();
ces_car_require_access();

$id = (int)($_GET['id'] ?? 0);
$u = ces_su_load($conn, $id);
if (!$u) {
    $_SESSION['flash_message'] = 'That update does not exist or is outside your area.';
    $_SESSION['flash_type'] = 'error';
    header('Location: updates.php');
    exit();
}
$uid = (int)$_SESSION['user_id'];
$is_hod = (int)$_SESSION['role_id'] === ROLE_HOD && (int)$_SESSION['department_id'] === (int)$u['department_id'];
$my_pending = array_filter($u['classes'], function ($c) {
    return $c['is_mine'] && $c['status'] === 'pending';
});
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $note = trim($_POST['share_note'] ?? '');
    $picked = array_values(array_intersect(array_map('intval', (array)($_POST['classes'] ?? [])), array_keys($my_pending)));
    if (!validate_csrf_token()) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif (!$picked) {
        $errors[] = 'Tick the class(es) you shared it with.';
    } elseif ($note === '') {
        $errors[] = 'Say how and when you shared it (for example "Read out at the class meeting on 12 March").';
    } else {
        foreach ($picked as $cid) {
            $stmt = mysqli_prepare($conn, "UPDATE student_update_classes SET status = 'shared', share_note = ?, shared_by = ?, shared_at = NOW()
                                           WHERE update_id = ? AND class_id = ? AND status = 'pending'");
            mysqli_stmt_bind_param($stmt, 'siii', $note, $uid, $id, $cid);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
        log_audit($conn, $uid, 'STUDENT_UPDATE_SHARED', 'student_updates', $id, null, ['classes' => $picked]);
        $_SESSION['flash_message'] = 'Marked as shared. Students in ' . (count($picked) === 1 ? 'that class' : 'those classes') . ' can now also see it on their dashboard.';
        $_SESSION['flash_type'] = 'success';
        header('Location: update.php?id=' . $id);
        exit();
    }
}

$cars = $u['car_ids'] ? ces_car_list($conn, 'AND ca.car_id IN (' . implode(',', array_map('intval', $u['car_ids'])) . ')') : [];
$page_title = 'Update to Students';
require_once '../includes/header.php';
ces_car_styles();
?>
<div class="page-header">
    <h1><?php echo htmlspecialchars($u['title']); ?></h1>
    <p><?php echo htmlspecialchars($u['dep_name'] . ' · ' . $u['semester_name'] . ' semester, ' . $u['year_label']); ?></p>
</div>
<p><a href="updates.php">← Updates to students</a></p>

<?php if ($errors): ?>
    <div class="alert alert-error"><?php echo implode('<br>', array_map('htmlspecialchars', $errors)); ?></div>
<?php endif; ?>

<div class="car-card">
    <h2>Message to students</h2>
    <p class="car-muted">Written by <?php echo htmlspecialchars($u['author']); ?> on <?php echo date('j M Y', strtotime($u['created_at'])); ?><?php echo $u['updated_at'] ? ' · edited ' . date('j M Y', strtotime($u['updated_at'])) : ''; ?></p>
    <div style="white-space:pre-wrap;font-size:15px;line-height:1.6;background:#f8f9fb;border-radius:8px;padding:16px"><?php echo htmlspecialchars($u['body']); ?></div>
    <?php if ($is_hod): ?>
        <div class="car-actions"><a class="car-btn secondary" href="update_edit.php?id=<?php echo $id; ?>"><?php echo ces_su_any_shared($u) ? 'Send to more classes' : 'Edit'; ?></a></div>
    <?php endif; ?>
</div>

<?php if ($my_pending): ?>
<div class="car-card">
    <h2>Share with your class</h2>
    <p class="lead">Share this message with your class — read it out at a class meeting, post it in the class group, or similar — then record it here.
        Students will then also see it on their dashboard.</p>
    <form method="post" class="car-form">
        <?php csrf_token_input(); ?>
        <?php foreach ($my_pending as $cid => $c): ?>
            <label style="font-weight:400;margin:6px 0"><input type="checkbox" name="classes[]" value="<?php echo $cid; ?>" checked> <?php echo htmlspecialchars($c['class_name']); ?></label>
        <?php endforeach; ?>
        <label for="share_note">How and when you shared it</label>
        <textarea id="share_note" name="share_note" required style="min-height:70px" placeholder="e.g. Read out at the class meeting on 12 March"></textarea>
        <div class="car-actions"><button class="car-btn ok" type="submit">Mark as shared</button></div>
    </form>
</div>
<?php endif; ?>

<div class="car-card">
    <h2>Classes <?php echo ces_su_share_pill($u); ?></h2>
    <table class="car-table">
        <thead><tr><th>Class</th><th>Status</th><th>Shared by</th><th>How it was shared</th></tr></thead>
        <tbody>
        <?php foreach ($u['classes'] as $c): ?>
            <tr><td><strong><?php echo htmlspecialchars($c['class_name']); ?></strong></td>
                <td><?php echo $c['status'] === 'shared' ? '<span class="car-pill car-closed">Shared ' . date('j M Y', strtotime($c['shared_at'])) . '</span>' : '<span class="car-pill car-in_progress">Waiting for the class advisor</span>'; ?></td>
                <td><?php echo htmlspecialchars((string)$c['shared_by_name']); ?></td>
                <td style="white-space:pre-wrap"><?php echo htmlspecialchars((string)$c['share_note']); ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php if ($cars): ?>
<div class="car-card">
    <h2>Corrective actions this reports on</h2>
    <table class="car-table">
        <tbody>
        <?php foreach ($cars as $c): ?>
            <tr><td><strong><?php echo htmlspecialchars($c['course_code']); ?></strong> <?php echo htmlspecialchars($c['course_name']); ?></td>
                <td><?php echo ces_car_status_pill($c['status']); ?></td>
                <td style="text-align:right"><a href="view.php?id=<?php echo (int)$c['car_id']; ?>">Open →</a></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php require_once '../includes/footer.php'; ?>
