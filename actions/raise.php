<?php
/**
 * Raise a Corrective Action Request (HOD only) for a course in the HOD's
 * department that scored below LOW_SCORE_PCT in the chosen semester.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/audit.php';
require_once '../includes/corrective.php';
start_secure_session();
check_login();

if ((int)$_SESSION['role_id'] !== ROLE_HOD) {
    $_SESSION['flash_message'] = 'Only a Head of Department can raise a corrective action.';
    $_SESSION['flash_type'] = 'error';
    header('Location: index.php');
    exit();
}

$course_id = (int)($_GET['course_id'] ?? 0);
$f = ces_metrics_filters($conn);
$back = 'index.php?year_id=' . $f['year_id'] . '&semester_id=' . $f['semester_id'];

$flagged = ces_car_flagged($conn, $f);
if (!isset($flagged[$course_id])) {
    $_SESSION['flash_message'] = 'That course does not need a corrective action for this semester (it is not below '
        . LOW_SCORE_PCT . '%, is outside your department, or already has one).';
    $_SESSION['flash_type'] = 'warning';
    header('Location: ' . $back);
    exit();
}
$course = $flagged[$course_id];

// Weakest questions, to help the HOD write the findings.
$weak = array_filter(ces_metrics_questions($conn, [$course_id], $f), function ($q) {
    return $q['visible'];
});
uasort($weak, function ($a, $b) {
    return $a['score'] <=> $b['score'];
});
$weak = array_slice($weak, 0, 5, true);

$period = mysqli_fetch_assoc(mysqli_query($conn, "SELECT ay.year_label, s.semester_name FROM semesters s
    JOIN academic_year ay ON ay.academic_year_id = s.academic_year_id WHERE s.semester_id = " . (int)$f['semester_id']));

$errors = [];
$findings = '';
foreach ($weak as $q) {
    if ($q['low']) {
        $findings .= '- ' . $q['name'] . ' (' . number_format($q['score'], 0) . "%)\n";
    }
}
$findings = $findings !== '' ? "Lowest-rated areas:\n" . $findings : '';
$plan = '';
$due = date('Y-m-d', strtotime('+6 weeks'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validate_csrf_token()) {
        $errors[] = 'Your session expired. Please try again.';
    }
    $findings = trim($_POST['findings'] ?? '');
    $plan = trim($_POST['action_plan'] ?? '');
    $due = trim($_POST['due_date'] ?? '');
    if ($findings === '') {
        $errors[] = 'Describe what the evaluation showed (the findings).';
    }
    if ($plan === '') {
        $errors[] = 'Describe the corrective action to be taken.';
    }
    if ($due !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) || $due < date('Y-m-d'))) {
        $errors[] = 'The due date must be today or later.';
    }
    if (!$errors) {
        $due_val = $due !== '' ? $due : null;
        $score = round($course['score'], 2);
        $responses = (int)$course['responses'];
        $dept = (int)$_SESSION['department_id'];
        $uid = (int)$_SESSION['user_id'];
        $stmt = mysqli_prepare($conn, "INSERT INTO corrective_actions
            (course_id, department_id, academic_year_id, semester_id, score_pct, responses, findings, action_plan, due_date, raised_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        mysqli_stmt_bind_param($stmt, 'iiiidisssi', $course_id, $dept, $f['year_id'], $f['semester_id'], $score, $responses, $findings, $plan, $due_val, $uid);
        $ok = mysqli_stmt_execute($stmt);
        $car_id = (int)mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);
        if (!$ok) {
            $errors[] = 'A corrective action already exists for this course and semester.';
        } else {
            ces_car_log($conn, $car_id, 'raised', null);
            log_audit($conn, $uid, 'CAR_RAISED', 'corrective_actions', $car_id, null, ['course_id' => $course_id, 'score_pct' => $score]);
            $car = ces_car_load($conn, $car_id);
            ces_car_notify($car['lecturers'], 'Corrective action raised: ' . $car['course_code'],
                "Your Head of Department has raised a corrective action for {$car['course_code']} {$car['course_name']} "
                . "({$car['semester_name']} semester, {$car['year_label']}), which scored " . number_format($score, 1) . "% in the course evaluation.\n\n"
                . "Please sign in, read the plan and add your response:\n{link}/actions/view.php?id={$car_id}\n");
            $_SESSION['flash_message'] = 'Corrective action raised. The lecturer(s) have been notified.';
            $_SESSION['flash_type'] = 'success';
            header('Location: view.php?id=' . $car_id);
            exit();
        }
    }
}

$page_title = 'Raise Corrective Action';
require_once '../includes/header.php';
ces_car_styles();
?>
<div class="page-header">
    <h1>Raise Corrective Action</h1>
    <p><?php echo htmlspecialchars($course['course_code'] . ' ' . $course['name']); ?> — <?php echo htmlspecialchars(($period['semester_name'] ?? '') . ' semester, ' . ($period['year_label'] ?? '')); ?></p>
</div>

<?php if ($errors): ?>
    <div class="alert alert-error"><?php echo implode('<br>', array_map('htmlspecialchars', $errors)); ?></div>
<?php endif; ?>

<div class="car-card">
    <h2>Why this course is flagged</h2>
    <dl class="car-dl">
        <dt>Overall score</dt><dd><span class="car-pill car-open"><?php echo number_format($course['score'], 1); ?>%</span> (below the <?php echo LOW_SCORE_PCT; ?>% threshold)</dd>
        <dt>Average rating</dt><dd><?php echo number_format($course['avg'], 2); ?> out of <?php echo RATING_MAX; ?></dd>
        <dt>Responses</dt><dd><?php echo (int)$course['responses']; ?> of <?php echo (int)$course['eligible']; ?> students</dd>
    </dl>
    <?php if ($weak): ?>
        <h3 style="font-size:15px;margin:18px 0 8px">Lowest-rated questions</h3>
        <table class="car-table">
            <thead><tr><th>Question</th><th class="num">Score</th><th class="num">Ratings</th></tr></thead>
            <tbody>
            <?php foreach ($weak as $q): ?>
                <tr><td><?php echo htmlspecialchars($q['name']); ?></td>
                    <td class="num"><span class="car-pill <?php echo $q['low'] ? 'car-open' : 'car-closed'; ?>"><?php echo number_format($q['score'], 1); ?>%</span></td>
                    <td class="num"><?php echo (int)$q['ratings']; ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    <p class="car-muted" style="margin-top:12px"><a href="../reports/explore.php?view=course&amp;id=<?php echo $course_id; ?>&amp;year_id=<?php echo $f['year_id']; ?>&amp;semester_id=<?php echo $f['semester_id']; ?>">See the full results and student comments →</a></p>
</div>

<div class="car-card">
    <h2>Corrective action</h2>
    <form method="post" class="car-form">
        <?php csrf_token_input(); ?>
        <label for="findings">Findings <span class="hint">— what the evaluation showed</span></label>
        <textarea id="findings" name="findings" required><?php echo htmlspecialchars($findings); ?></textarea>
        <label for="action_plan">Action to be taken <span class="hint">— what the lecturer should do, and any support the department will give</span></label>
        <textarea id="action_plan" name="action_plan" required><?php echo htmlspecialchars($plan); ?></textarea>
        <label for="due_date">Due date <span class="hint">— when it should be done (optional)</span></label>
        <input type="date" id="due_date" name="due_date" value="<?php echo htmlspecialchars($due); ?>" min="<?php echo date('Y-m-d'); ?>">
        <div class="car-actions">
            <button class="car-btn" type="submit">Raise corrective action</button>
            <a class="car-btn secondary" href="<?php echo htmlspecialchars($back); ?>">Cancel</a>
        </div>
        <p class="car-muted">The lecturer(s) teaching this course will be emailed and can respond in the system.</p>
    </form>
</div>
<?php require_once '../includes/footer.php'; ?>
