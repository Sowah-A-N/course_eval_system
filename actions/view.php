<?php
/**
 * One Corrective Action Request: details, timeline, and the next step for
 * whoever is signed in (lecturer responds / marks done; HOD edits, verifies
 * or sends back). Everyone else in scope can read it.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/audit.php';
require_once '../includes/corrective.php';
start_secure_session();
check_login();
ces_car_require_access();

$car_id = (int)($_GET['id'] ?? 0);
$car = ces_car_load($conn, $car_id);
if (!$car) {
    $_SESSION['flash_message'] = 'That corrective action does not exist or is outside your area.';
    $_SESSION['flash_type'] = 'error';
    header('Location: index.php');
    exit();
}
$is_hod = ces_car_is_hod($car);
$is_lecturer = ces_car_is_lecturer($car);
$uid = (int)$_SESSION['user_id'];
$errors = [];

/** Update columns on the CAR (column names are fixed by this page, never user input). */
function car_update($conn, $car_id, array $cols)
{
    $sets = [];
    $types = '';
    $vals = [];
    foreach ($cols as $k => $v) {
        $sets[] = "`$k` = ?";
        $types .= is_int($v) ? 'i' : 's';
        $vals[] = $v;
    }
    $sets[] = '`updated_at` = NOW()';
    $vals[] = $car_id;
    $stmt = mysqli_prepare($conn, 'UPDATE corrective_actions SET ' . implode(', ', $sets) . ' WHERE car_id = ?');
    mysqli_stmt_bind_param($stmt, $types . 'i', ...$vals);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = $_POST['do'] ?? '';
    $note = trim($_POST['note'] ?? '');
    $open = in_array($car['status'], ['open', 'in_progress'], true);
    $msg = null;

    if (!validate_csrf_token()) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif ($is_lecturer && $open && in_array($do, ['save', 'submit'], true)) {
        $response = trim($_POST['lecturer_response'] ?? '');
        if ($response === '') {
            $errors[] = 'Describe what you have done or plan to do.';
        } else {
            $changed = $response !== (string)$car['lecturer_response'];
            if ($do === 'submit') {
                car_update($conn, $car_id, ['lecturer_response' => $response, 'status' => 'awaiting_verification']);
                ces_car_log($conn, $car_id, 'submitted', $response);
                log_audit($conn, $uid, 'CAR_SUBMITTED', 'corrective_actions', $car_id);
                ces_car_notify(ces_car_hods($conn, (int)$car['department_id']), 'Corrective action ready to verify: ' . $car['course_code'],
                    "The lecturer has marked the corrective action for {$car['course_code']} {$car['course_name']} as done.\n\n"
                    . "Please check it and either verify it or send it back:\n{link}/actions/view.php?id={$car_id}\n");
                $msg = 'Sent to your Head of Department for verification.';
            } elseif ($changed) {
                car_update($conn, $car_id, ['lecturer_response' => $response, 'status' => 'in_progress']);
                ces_car_log($conn, $car_id, $car['status'] === 'open' ? 'started' : 'response', $response);
                log_audit($conn, $uid, 'CAR_RESPONSE', 'corrective_actions', $car_id);
                $msg = 'Your update was saved.';
            } else {
                $msg = 'Nothing changed.';
            }
        }
    } elseif ($is_hod && $car['status'] !== 'closed' && $do === 'edit') {
        $findings = trim($_POST['findings'] ?? '');
        $plan = trim($_POST['action_plan'] ?? '');
        $due = trim($_POST['due_date'] ?? '');
        if ($findings === '' || $plan === '') {
            $errors[] = 'Findings and the action to be taken cannot be empty.';
        } elseif ($due !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
            $errors[] = 'Enter a valid due date.';
        } else {
            car_update($conn, $car_id, ['findings' => $findings, 'action_plan' => $plan]);
            $stmt = mysqli_prepare($conn, 'UPDATE corrective_actions SET due_date = ? WHERE car_id = ?');
            $due_val = $due !== '' ? $due : null;
            mysqli_stmt_bind_param($stmt, 'si', $due_val, $car_id);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
            ces_car_log($conn, $car_id, 'edited', $note !== '' ? $note : null);
            log_audit($conn, $uid, 'CAR_EDITED', 'corrective_actions', $car_id);
            $msg = 'Corrective action updated.';
        }
    } elseif ($is_hod && $car['status'] === 'awaiting_verification' && in_array($do, ['verify', 'return'], true)) {
        if ($note === '') {
            $errors[] = $do === 'verify' ? 'Say how you confirmed the action was carried out.' : 'Say what still needs to be done.';
        } elseif ($do === 'verify') {
            car_update($conn, $car_id, ['status' => 'closed', 'verification_note' => $note, 'verified_by' => $uid]);
            mysqli_query($conn, 'UPDATE corrective_actions SET verified_at = NOW() WHERE car_id = ' . $car_id);
            ces_car_log($conn, $car_id, 'verified', $note);
            log_audit($conn, $uid, 'CAR_VERIFIED', 'corrective_actions', $car_id);
            ces_car_notify($car['lecturers'], 'Corrective action closed: ' . $car['course_code'],
                "Your Head of Department has verified and closed the corrective action for {$car['course_code']} {$car['course_name']}.\n\n{link}/actions/view.php?id={$car_id}\n");
            $msg = 'Verified and closed.';
        } else {
            car_update($conn, $car_id, ['status' => 'in_progress']);
            ces_car_log($conn, $car_id, 'returned', $note);
            log_audit($conn, $uid, 'CAR_RETURNED', 'corrective_actions', $car_id);
            ces_car_notify($car['lecturers'], 'Corrective action sent back: ' . $car['course_code'],
                "Your Head of Department has sent back the corrective action for {$car['course_code']} {$car['course_name']}:\n\n{$note}\n\n{link}/actions/view.php?id={$car_id}\n");
            $msg = 'Sent back to the lecturer.';
        }
    } else {
        $errors[] = 'That step is not available to you at this stage.';
    }

    if (!$errors) {
        $_SESSION['flash_message'] = $msg;
        $_SESSION['flash_type'] = 'success';
        header('Location: view.php?id=' . $car_id);
        exit();
    }
}

$timeline = ces_car_timeline($conn, $car_id);
$page_title = 'Corrective Action — ' . $car['course_code'];
require_once '../includes/header.php';
ces_car_styles();
$fmt = function ($d) {
    return $d ? date('j M Y', strtotime($d)) : '—';
};
?>
<div class="page-header">
    <h1>Corrective Action — <?php echo htmlspecialchars($car['course_code']); ?></h1>
    <p><?php echo htmlspecialchars($car['course_name'] . ' · ' . $car['dep_name'] . ' · ' . $car['semester_name'] . ' semester, ' . $car['year_label']); ?></p>
</div>
<p><a href="index.php?year_id=<?php echo (int)$car['academic_year_id']; ?>&amp;semester_id=<?php echo (int)$car['semester_id']; ?>">← All corrective actions</a></p>

<?php if ($errors): ?>
    <div class="alert alert-error"><?php echo implode('<br>', array_map('htmlspecialchars', $errors)); ?></div>
<?php endif; ?>

<div class="car-card">
    <h2>Status: <?php echo ces_car_status_pill($car['status']); ?><?php if (ces_car_overdue($car)): ?> <span class="car-pill car-overdue">Overdue</span><?php endif; ?></h2>
    <p class="lead"><?php echo htmlspecialchars(CAR_STATUS[$car['status']][1]); ?>.</p>
    <dl class="car-dl">
        <dt>Score when raised</dt><dd><?php echo number_format((float)$car['score_pct'], 1); ?>% from <?php echo (int)$car['responses']; ?> responses (threshold <?php echo LOW_SCORE_PCT; ?>%)</dd>
        <dt>Lecturer(s)</dt><dd><?php echo htmlspecialchars(ces_car_lecturer_names($car)); ?></dd>
        <dt>Raised by</dt><dd><?php echo htmlspecialchars($car['raised_by_name']); ?> on <?php echo $fmt($car['raised_at']); ?></dd>
        <dt>Due date</dt><dd><?php echo $fmt($car['due_date']); ?></dd>
        <dt>Findings</dt><dd><?php echo htmlspecialchars($car['findings']); ?></dd>
        <dt>Action to be taken</dt><dd><?php echo htmlspecialchars($car['action_plan']); ?></dd>
        <dt>Lecturer's response</dt><dd><?php echo $car['lecturer_response'] !== null && $car['lecturer_response'] !== '' ? htmlspecialchars($car['lecturer_response']) : '<span class="car-muted">None yet</span>'; ?></dd>
        <?php if ($car['status'] === 'closed'): ?>
            <dt>Verification</dt><dd><?php echo htmlspecialchars((string)$car['verification_note']); ?> <span class="car-muted">(<?php echo $fmt($car['verified_at']); ?>)</span></dd>
        <?php endif; ?>
    </dl>
    <p class="car-muted" style="margin-top:14px"><a href="../reports/explore.php?view=course&amp;id=<?php echo (int)$car['course_id']; ?>&amp;year_id=<?php echo (int)$car['academic_year_id']; ?>&amp;semester_id=<?php echo (int)$car['semester_id']; ?>">See this course's results for the semester →</a></p>
</div>

<?php if ($is_lecturer && in_array($car['status'], ['open', 'in_progress'], true)): ?>
<div class="car-card">
    <h2>Your response</h2>
    <p class="lead">Explain what you have done (or are doing) about the findings. Save as you go; when the action is complete, mark it as done so your HOD can verify it.</p>
    <form method="post" class="car-form">
        <?php csrf_token_input(); ?>
        <label for="lecturer_response">What you have done</label>
        <textarea id="lecturer_response" name="lecturer_response" required><?php echo htmlspecialchars($_POST['lecturer_response'] ?? (string)$car['lecturer_response']); ?></textarea>
        <div class="car-actions">
            <button class="car-btn secondary" type="submit" name="do" value="save">Save update</button>
            <button class="car-btn ok" type="submit" name="do" value="submit">Save and mark as done</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($is_hod && $car['status'] === 'awaiting_verification'): ?>
<div class="car-card">
    <h2>Verify the corrective action</h2>
    <p class="lead">The lecturer reports this is done. Check that it was actually carried out, then close it — or send it back with what is still missing.</p>
    <form method="post" class="car-form">
        <?php csrf_token_input(); ?>
        <label for="note">Your note <span class="hint">— how you checked it, or what is still needed</span></label>
        <textarea id="note" name="note" required></textarea>
        <div class="car-actions">
            <button class="car-btn ok" type="submit" name="do" value="verify">Verify and close</button>
            <button class="car-btn danger" type="submit" name="do" value="return">Send back</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($is_hod):
    $reported = (int)mysqli_fetch_row(mysqli_query($conn, 'SELECT COUNT(*) FROM student_update_actions WHERE car_id = ' . $car_id))[0]; ?>
<div class="car-card">
    <h2>Tell students</h2>
    <p class="lead"><?php echo $reported ? 'This action is covered by ' . $reported . ' update' . ($reported > 1 ? 's' : '') . ' to students.' : 'Students have not yet been told what was done about this feedback. Write an update; the class advisors will share it with their classes.'; ?></p>
    <div class="car-actions"><a class="car-btn<?php echo $reported ? ' secondary' : ''; ?>" href="update_edit.php?car_id=<?php echo $car_id; ?>"><?php echo $reported ? 'Write another update' : 'Write an update to students'; ?></a>
        <?php if ($reported): ?><a class="car-btn secondary" href="updates.php?year_id=<?php echo (int)$car['academic_year_id']; ?>&amp;semester_id=<?php echo (int)$car['semester_id']; ?>">See updates</a><?php endif; ?></div>
</div>
<?php endif; ?>

<?php if ($is_hod && $car['status'] !== 'closed'): ?>
<div class="car-card">
    <details>
        <summary style="cursor:pointer;font-weight:600">Edit the findings, plan or due date</summary>
        <form method="post" class="car-form">
            <?php csrf_token_input(); ?>
            <input type="hidden" name="do" value="edit">
            <label for="e_findings">Findings</label>
            <textarea id="e_findings" name="findings" required><?php echo htmlspecialchars($car['findings']); ?></textarea>
            <label for="e_plan">Action to be taken</label>
            <textarea id="e_plan" name="action_plan" required><?php echo htmlspecialchars($car['action_plan']); ?></textarea>
            <label for="e_due">Due date</label>
            <input type="date" id="e_due" name="due_date" value="<?php echo htmlspecialchars((string)$car['due_date']); ?>">
            <label for="e_note">Reason for the change <span class="hint">(optional, shown in the history)</span></label>
            <textarea id="e_note" name="note" style="min-height:60px"></textarea>
            <div class="car-actions"><button class="car-btn" type="submit">Save changes</button></div>
        </form>
    </details>
</div>
<?php endif; ?>

<div class="car-card">
    <h2>History</h2>
    <ul class="car-timeline">
        <?php foreach ($timeline as $t): ?>
            <li>
                <strong><?php echo htmlspecialchars(ces_car_event_label($t['event'])); ?></strong>
                <div class="when"><?php echo htmlspecialchars($t['who']); ?> · <?php echo date('j M Y, H:i', strtotime($t['created_at'])); ?></div>
                <?php if ($t['note'] !== null && $t['note'] !== ''): ?><div class="note"><?php echo htmlspecialchars($t['note']); ?></div><?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php require_once '../includes/footer.php'; ?>
