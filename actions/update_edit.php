<?php
/**
 * Write or edit an update to students (HOD only). Once any class has shared
 * it, the text is frozen; more classes and links can still be added.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/audit.php';
require_once '../includes/student_updates.php';
start_secure_session();
check_login();

if ((int)$_SESSION['role_id'] !== ROLE_HOD) {
    $_SESSION['flash_message'] = 'Only a Head of Department can write updates to students.';
    $_SESSION['flash_type'] = 'error';
    header('Location: updates.php');
    exit();
}
$dept = (int)$_SESSION['department_id'];
$uid = (int)$_SESSION['user_id'];
[$years, $sems] = ces_car_periods($conn);

$update = null;
$id = (int)($_GET['id'] ?? 0);
if ($id > 0) {
    $update = ces_su_load($conn, $id);
    if (!$update) {
        $_SESSION['flash_message'] = 'That update does not exist or is outside your department.';
        $_SESSION['flash_type'] = 'error';
        header('Location: updates.php');
        exit();
    }
    $f = ['year_id' => (int)$update['academic_year_id'], 'semester_id' => (int)$update['semester_id']];
} else {
    $f = ces_metrics_filters($conn);
}
$frozen = $update && ces_su_any_shared($update);

// Prefill from one corrective action ("Tell students" link).
$title = $update['title'] ?? '';
$body = $update['body'] ?? '';
$picked_classes = $update ? array_keys($update['classes']) : [];
$picked_cars = $update['car_ids'] ?? [];
$from_car = (int)($_GET['car_id'] ?? 0);
if (!$update && $from_car > 0 && ($car = ces_car_load($conn, $from_car)) && ces_car_is_hod($car)) {
    $f = ['year_id' => (int)$car['academic_year_id'], 'semester_id' => (int)$car['semester_id']];
    $title = 'What we did about your feedback on ' . $car['course_code'];
    $body = "You told us:\n" . $car['findings'] . "\n\nWhat we are doing:\n" . $car['action_plan'];
    $picked_cars = [$from_car];
}

$classes = ces_su_department_classes($conn, $dept);
if (!$update && $from_car > 0 && isset($car) && !$picked_classes) {
    // Default to the classes at the course's level.
    $lvl = (int)mysqli_fetch_row(mysqli_query($conn, 'SELECT level_id FROM courses WHERE id = ' . (int)$car['course_id']))[0];
    foreach ($classes as $cid => $c) {
        if ((int)$c['level_id'] === $lvl) {
            $picked_classes[] = $cid;
        }
    }
}
$have_period = $f['year_id'] > 0 && $f['semester_id'] > 0;
$cars = $have_period ? ces_car_list($conn, 'AND ca.academic_year_id = ? AND ca.semester_id = ?', 'ii', [$f['year_id'], $f['semester_id']]) : [];

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token()) {
        $errors[] = 'Your session expired. Please try again.';
    }
    if (!$frozen) {
        $title = trim($_POST['title'] ?? '');
        $body = trim($_POST['body'] ?? '');
    }
    $picked_classes = array_values(array_intersect(array_map('intval', (array)($_POST['classes'] ?? [])), array_keys($classes)));
    $picked_cars = array_values(array_intersect(array_map('intval', (array)($_POST['cars'] ?? [])), array_keys($cars)));
    if ($update) {
        // Classes that already shared it stay on it.
        foreach ($update['classes'] as $cid => $c) {
            if ($c['status'] === 'shared' && !in_array($cid, $picked_classes, true)) {
                $picked_classes[] = $cid;
            }
        }
    }
    if (!$have_period) {
        $errors[] = 'Choose the academic year and semester the update is about.';
    }
    if ($title === '' || mb_strlen($title) > 150) {
        $errors[] = 'Give the update a title (up to 150 characters).';
    }
    if ($body === '') {
        $errors[] = 'Write the message to students.';
    }
    if (!$picked_classes) {
        $errors[] = 'Choose at least one class.';
    }
    if (!$errors) {
        if ($update) {
            $stmt = mysqli_prepare($conn, 'UPDATE student_updates SET title = ?, body = ?, updated_at = NOW() WHERE update_id = ?');
            mysqli_stmt_bind_param($stmt, 'ssi', $title, $body, $id);
        } else {
            $stmt = mysqli_prepare($conn, 'INSERT INTO student_updates (department_id, academic_year_id, semester_id, title, body, created_by) VALUES (?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'iiissi', $dept, $f['year_id'], $f['semester_id'], $title, $body, $uid);
        }
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        if (!$update) {
            $id = (int)mysqli_insert_id($conn);
        }
        $before = $update ? array_keys($update['classes']) : [];
        $added = array_values(array_diff($picked_classes, $before));
        $removed = array_values(array_diff($before, $picked_classes)); // only pending ones can be here
        foreach ($added as $cid) {
            $stmt = mysqli_prepare($conn, 'INSERT INTO student_update_classes (update_id, class_id) VALUES (?, ?)');
            mysqli_stmt_bind_param($stmt, 'ii', $id, $cid);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
        foreach ($removed as $cid) {
            $stmt = mysqli_prepare($conn, "DELETE FROM student_update_classes WHERE update_id = ? AND class_id = ? AND status = 'pending'");
            mysqli_stmt_bind_param($stmt, 'ii', $id, $cid);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
        mysqli_query($conn, 'DELETE FROM student_update_actions WHERE update_id = ' . $id);
        foreach ($picked_cars as $car_id) {
            $stmt = mysqli_prepare($conn, 'INSERT INTO student_update_actions (update_id, car_id) VALUES (?, ?)');
            mysqli_stmt_bind_param($stmt, 'ii', $id, $car_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        }
        log_audit($conn, $uid, $update ? 'STUDENT_UPDATE_EDITED' : 'STUDENT_UPDATE_CREATED', 'student_updates', $id, null, ['classes' => $picked_classes]);
        if ($added) {
            ces_car_notify(ces_su_class_advisors($conn, $added), 'Update to share with your class: ' . $title,
                "Your Head of Department has written an update for your class about what was done following the course evaluations.\n\n"
                . "Please share it with your class, then mark it as shared:\n{link}/actions/update.php?id={$id}\n");
        }
        $_SESSION['flash_message'] = $update ? 'Update saved.' : 'Update created. The class advisors have been asked to share it.';
        $_SESSION['flash_type'] = 'success';
        header('Location: update.php?id=' . $id);
        exit();
    }
}

$page_title = $update ? 'Edit Update to Students' : 'New Update to Students';
require_once '../includes/header.php';
ces_car_styles();
?>
<div class="page-header">
    <h1><?php echo $update ? 'Edit Update to Students' : 'New Update to Students'; ?></h1>
    <p>Tell students what was done about their evaluation feedback</p>
</div>
<p><a href="updates.php">← Updates to students</a></p>

<?php if ($errors): ?>
    <div class="alert alert-error"><?php echo implode('<br>', array_map('htmlspecialchars', $errors)); ?></div>
<?php endif; ?>

<?php if (!$update): ?>
<form method="get" class="car-filter">
    <?php if ($from_car): ?><input type="hidden" name="car_id" value="<?php echo $from_car; ?>"><?php endif; ?>
    <?php ces_car_period_picker($f, $years, $sems); ?>
    <div><button class="car-btn secondary" type="submit">Change semester</button></div>
</form>
<?php endif; ?>

<form method="post" class="car-form">
    <?php csrf_token_input(); ?>
    <div class="car-card">
        <h2>Message</h2>
        <?php if ($frozen): ?>
            <p class="lead">At least one class advisor has already shared this update, so its text can no longer change. You can still send it to more classes.</p>
            <dl class="car-dl"><dt>Title</dt><dd><?php echo htmlspecialchars($title); ?></dd><dt>Message</dt><dd><?php echo htmlspecialchars($body); ?></dd></dl>
        <?php else: ?>
            <p class="lead">Write in plain language for students. Say what they told you and what has changed. Do not name lecturers' scores or any student.</p>
            <label for="title">Title</label>
            <input type="text" id="title" name="title" maxlength="150" required value="<?php echo htmlspecialchars($title); ?>" style="width:100%;padding:9px;border:1px solid #ccc;border-radius:6px;box-sizing:border-box">
            <label for="body">Message</label>
            <textarea id="body" name="body" required style="min-height:180px"><?php echo htmlspecialchars($body); ?></textarea>
        <?php endif; ?>
    </div>

    <div class="car-card">
        <h2>Classes</h2>
        <p class="lead">The class advisor of each class you tick is asked to share the update with that class.</p>
        <?php if (!$classes): ?>
            <p class="car-muted">Your department has no classes yet.</p>
        <?php endif; ?>
        <?php foreach ($classes as $cid => $c):
            $locked = $update && isset($update['classes'][$cid]) && $update['classes'][$cid]['status'] === 'shared'; ?>
            <label style="font-weight:400;margin:6px 0">
                <input type="checkbox" name="classes[]" value="<?php echo $cid; ?>"<?php echo in_array($cid, $picked_classes, true) ? ' checked' : ''; ?><?php echo $locked ? ' disabled' : ''; ?>>
                <strong><?php echo htmlspecialchars($c['class_name']); ?></strong> <span class="car-muted"><?php echo htmlspecialchars((string)$c['level_name']); ?> · Advisor: <?php echo htmlspecialchars($c['advisor_names'] ?: 'none assigned'); ?><?php echo $locked ? ' · already shared' : ''; ?></span>
            </label>
        <?php endforeach; ?>
    </div>

    <div class="car-card">
        <h2>Corrective actions this update reports on <span class="car-muted" style="font-weight:400">(optional)</span></h2>
        <?php if (!$have_period): ?>
            <p class="car-muted">Choose a semester first.</p>
        <?php elseif (!$cars): ?>
            <p class="car-muted">No corrective actions in your department for this semester.</p>
        <?php else: foreach ($cars as $car_id => $c): ?>
            <label style="font-weight:400;margin:6px 0">
                <input type="checkbox" name="cars[]" value="<?php echo $car_id; ?>"<?php echo in_array($car_id, $picked_cars, true) ? ' checked' : ''; ?>>
                <strong><?php echo htmlspecialchars($c['course_code']); ?></strong> <?php echo htmlspecialchars($c['course_name']); ?> — <?php echo ces_car_status_pill($c['status']); ?>
            </label>
        <?php endforeach; endif; ?>
    </div>

    <div class="car-actions">
        <button class="car-btn" type="submit"<?php echo $have_period ? '' : ' disabled'; ?>><?php echo $update ? 'Save changes' : 'Send to class advisors'; ?></button>
        <a class="car-btn secondary" href="<?php echo $update ? 'update.php?id=' . $id : 'updates.php'; ?>">Cancel</a>
    </div>
</form>
<?php require_once '../includes/footer.php'; ?>
