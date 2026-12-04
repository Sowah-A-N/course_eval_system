<?php
/**
 * Institutional Services Report
 *
 * Institution-wide analysis of the once-per-semester administrative evaluation:
 * how students rate central services (Registry, Accounts, Library, etc.) and
 * how each class rates its class advisor.
 *
 * Data source: anonymous responses attached to administrative-scope evaluations
 * (evaluations.scope = 'administrative'). These are answered once per student
 * per semester, independently of course evaluations.
 *
 * Features:
 * - Service ratings grouped by category (side-by-side summary cards)
 * - Per-question breakdown within each service category
 * - Class advisor ratings by class, with per-class anonymity protection
 * - Filter by academic year / semester
 * - Anonymity protection (minimum response threshold)
 *
 * Role Required: ROLE_QUALITY or ROLE_ADMIN
 */

require_once '../../config/database.php';
require_once '../../config/constants.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/open_answers.php';
require_once '../../includes/export.php';
require_once '../../includes/audit.php';

start_secure_session();
check_login();

if (!defined('ROLE_QUALITY')) {
    define('ROLE_QUALITY', 6);
}

if (!in_array($_SESSION['role_id'], [ROLE_ADMIN, ROLE_QUALITY, ROLE_PROVOST, ROLE_VC], true)) {
    $_SESSION['flash_message'] = 'Access denied.';
    $_SESSION['flash_type'] = 'error';
    header("Location: ../../login.php");
    exit();
}

$page_title = 'Institutional Services Report';

// -- Filters ---------------------------------------------------------------
$filter_academic_year = isset($_GET['academic_year_id']) ? intval($_GET['academic_year_id']) : 0;
$filter_semester      = isset($_GET['semester_id']) ? intval($_GET['semester_id']) : 0;

$academic_years = [];
$result_years = mysqli_query($conn, "SELECT * FROM academic_year ORDER BY start_year DESC");
while ($row = mysqli_fetch_assoc($result_years)) {
    $academic_years[] = $row;
}

$semesters = [];
$result_semesters = mysqli_query($conn, "SELECT * FROM semesters ORDER BY semester_value");
while ($row = mysqli_fetch_assoc($result_semesters)) {
    $semesters[] = $row;
}

// Build a period clause fragment (applied to the evaluations table, alias e)
// plus a shared parameter list, so every query in this report scopes to the
// same academic year / semester selection.
$period_sql    = '';
$period_types  = '';
$period_params = [];

if ($filter_academic_year > 0) {
    $period_sql .= " AND e.academic_year_id = ?";
    $period_types .= 'i';
    $period_params[] = $filter_academic_year;
}
if ($filter_semester > 0) {
    $period_sql .= " AND e.semester_id = ?";
    $period_types .= 'i';
    $period_params[] = $filter_semester;
}

/**
 * Run a report query with the shared period parameters and return all rows.
 * Uses a prepared statement when parameters are present; a plain query
 * otherwise (MYSQLI_REPORT_OFF, so return values are checked).
 */
function ces_run_report($conn, $sql, $types, $params)
{
    $rows = [];
    if (!empty($params)) {
        $stmt = mysqli_prepare($conn, $sql);
        if ($stmt === false) {
            return $rows;
        }
        mysqli_stmt_bind_param($stmt, $types, ...$params);
        if (mysqli_stmt_execute($stmt)) {
            $res = mysqli_stmt_get_result($stmt);
            while ($row = mysqli_fetch_assoc($res)) {
                $rows[] = $row;
            }
        }
        mysqli_stmt_close($stmt);
    } else {
        $res = mysqli_query($conn, $sql);
        if ($res) {
            while ($row = mysqli_fetch_assoc($res)) {
                $rows[] = $row;
            }
        }
    }
    return $rows;
}

// -- Number of respondents (administrative submissions in scope) -----------
// Each administrative evaluation row represents one student's once-per-semester
// submission, so this doubles as the respondent count.
$respondent_rows = ces_run_report(
    $conn,
    "SELECT COUNT(*) AS n FROM evaluations e WHERE e.scope = 'administrative'" . $period_sql,
    $period_types,
    $period_params
);
$total_respondents = !empty($respondent_rows) ? intval($respondent_rows[0]['n']) : 0;

// -- Service ratings (all administrative questions except the advisor one) --
$service_rows = ces_run_report(
    $conn,
    "SELECT eq.category, eq.question_id, eq.question_text, eq.display_order,
            AVG(r.response_value) AS avg_rating, COUNT(r.id) AS response_count
     FROM responses r
     JOIN evaluations e ON r.evaluation_id = e.evaluation_id
     JOIN evaluation_questions eq ON r.question_id = eq.question_id
     WHERE e.scope = 'administrative'
       AND eq.scope = 'administrative'
       AND eq.question_text NOT LIKE '%advisor%'" . $period_sql . "
     GROUP BY eq.question_id, eq.category, eq.question_text, eq.display_order
     ORDER BY eq.category, eq.display_order",
    $period_types,
    $period_params
);

// Group service questions by category and compute a weighted category average.
$categories = [];
foreach ($service_rows as $row) {
    $cat = $row['category'] !== null && $row['category'] !== '' ? $row['category'] : 'Other';
    if (!isset($categories[$cat])) {
        $categories[$cat] = array('questions' => array(), 'weighted_sum' => 0, 'responses' => 0);
    }
    $categories[$cat]['questions'][] = $row;
    $categories[$cat]['weighted_sum'] += floatval($row['avg_rating']) * intval($row['response_count']);
    $categories[$cat]['responses']   += intval($row['response_count']);
}
foreach ($categories as $cat => $data) {
    $categories[$cat]['avg'] = $data['responses'] > 0
        ? $data['weighted_sum'] / $data['responses']
        : 0;
}

// -- Class advisor ratings (grouped by class) ------------------------------
$advisor_rows = ces_run_report(
    $conn,
    "SELECT cl.t_id AS class_id, cl.class_name,
            TRIM(CONCAT(COALESCE(adv.f_name, ''), ' ', COALESCE(adv.l_name, ''))) AS advisor_name,
            AVG(r.response_value) AS avg_rating, COUNT(r.id) AS response_count
     FROM responses r
     JOIN evaluations e ON r.evaluation_id = e.evaluation_id
     JOIN evaluation_questions eq ON r.question_id = eq.question_id
     JOIN classes cl ON e.class_id = cl.t_id
     LEFT JOIN user_details adv ON cl.advisor_user_id = adv.user_id
     WHERE e.scope = 'administrative'
       AND eq.question_text LIKE '%advisor%'" . $period_sql . "
     GROUP BY cl.t_id, cl.class_name, advisor_name
     ORDER BY cl.class_name",
    $period_types,
    $period_params
);

// -- Class advisor meetings (3.3) ------------------------------------------
// Per class: % who met their advisor, average meetings among those who did,
// and the advisor names students typed (grouped, case-insensitive). A class is
// shown only once it has COMMENT_RELEASE_MIN administrative evaluations.
$meeting_classes = [];
foreach (ces_run_report($conn,
    "SELECT cl.t_id AS class_id, cl.class_name, COUNT(*) AS evals,
            TRIM(CONCAT(COALESCE(adv.f_name, ''), ' ', COALESCE(adv.l_name, ''))) AS assigned_advisor
     FROM evaluations e
     JOIN classes cl ON e.class_id = cl.t_id
     LEFT JOIN user_details adv ON cl.advisor_user_id = adv.user_id
     WHERE e.scope = 'administrative'" . $period_sql . "
     GROUP BY cl.t_id, cl.class_name, assigned_advisor
     ORDER BY cl.class_name",
    $period_types, $period_params) as $row) {
    $row['met_yes'] = 0;
    $row['met_answered'] = 0;
    $row['meet_sum'] = 0;
    $row['meet_n'] = 0;
    $row['names'] = [];
    $meeting_classes[(int)$row['class_id']] = $row;
}
foreach (ces_run_report($conn,
    "SELECT e.class_id, eq.question_key, ra.answer_number, ra.answer_text
     FROM response_answers ra
     JOIN evaluations e ON ra.evaluation_id = e.evaluation_id
     JOIN evaluation_questions eq ON ra.question_id = eq.question_id
     WHERE e.scope = 'administrative'
       AND eq.question_key IN ('advisor_name', 'advisor_met', 'advisor_meetings')" . $period_sql,
    $period_types, $period_params) as $a) {
    $cid = (int)$a['class_id'];
    if (!isset($meeting_classes[$cid])) {
        continue;
    }
    $mc = &$meeting_classes[$cid];
    if ($a['question_key'] === 'advisor_met') {
        $mc['met_answered']++;
        $mc['met_yes'] += (int)$a['answer_number'];
    } elseif ($a['question_key'] === 'advisor_meetings') {
        $mc['meet_n']++;
        $mc['meet_sum'] += (int)$a['answer_number'];
    } else {
        $name = preg_replace('/\s+/u', ' ', trim((string)$a['answer_text']));
        if ($name !== '') {
            $k = mb_strtolower($name);
            if (!isset($mc['names'][$k])) {
                $mc['names'][$k] = ['label' => mb_convert_case($k, MB_CASE_TITLE), 'n' => 0];
            }
            $mc['names'][$k]['n']++;
        }
    }
    unset($mc);
}
foreach ($meeting_classes as &$mc) {
    uasort($mc['names'], function ($x, $y) { return $y['n'] - $x['n']; });
}
unset($mc);

// Services comments and any other non-rating services questions.
$services_open = ces_open_answers($conn, "e.scope = 'administrative'" . $period_sql, $period_types, $period_params,
    ['advisor_name', 'advisor_met', 'advisor_meetings']);

$has_enough = $total_respondents >= MIN_RESPONSE_COUNT;

// -- Downloads (3.4b): the same figures as the page, one sheet per section --
$export = $_GET['export'] ?? '';
if (($export === 'csv' || $export === 'xlsx') && $has_enough) {
    $period_label = 'All years';
    foreach ($academic_years as $y) {
        if ((int)$y['academic_year_id'] === $filter_academic_year) $period_label = $y['year_label'];
    }
    foreach ($semesters as $s) {
        if ((int)$s['semester_id'] === $filter_semester) $period_label = $s['semester_name'] . ' semester, ' . $period_label;
    }
    $num = function ($v, $t) { return ['v' => $v, 't' => $t]; };

    $q_sheet = [['Service', 'Question', 'Average (1–5)', 'Score (%)', 'Responses']];
    $c_sheet = [['Service', 'Average (1–5)', 'Score (%)', 'Responses']];
    foreach ($categories as $cat => $data) {
        $c_sheet[] = [$cat, $num($data['avg'], 'dec'), $num($data['avg'] / RATING_MAX * 100, 'pct'), $num($data['responses'], 'int')];
        foreach ($data['questions'] as $qq) {
            $q_sheet[] = [$cat, $qq['question_text'], $num((float)$qq['avg_rating'], 'dec'),
                $num((float)$qq['avg_rating'] / RATING_MAX * 100, 'pct'), $num((int)$qq['response_count'], 'int')];
        }
    }
    $a_sheet = [['Class', 'Assigned advisor', 'Average (1–5)', 'Responses', 'Note']];
    foreach ($advisor_rows as $ar) {
        $ok = (int)$ar['response_count'] >= MIN_RESPONSE_COUNT;
        $a_sheet[] = [$ar['class_name'], $ar['advisor_name'], $num($ok ? (float)$ar['avg_rating'] : null, 'dec'),
            $num($ok ? (int)$ar['response_count'] : null, 'int'), $ok ? '' : 'Hidden — fewer than ' . MIN_RESPONSE_COUNT . ' responses'];
    }
    $m_sheet = [['Class', 'Assigned advisor', 'Met advisor (%)', 'Said yes', 'Answered', 'Average meetings (of those who met)', 'Advisor named by students', 'Note']];
    foreach ($meeting_classes as $mc) {
        $ok = (int)$mc['evals'] >= COMMENT_RELEASE_MIN;
        $names = [];
        foreach ($mc['names'] as $nm) $names[] = $nm['label'] . ' (' . $nm['n'] . ')';
        $m_sheet[] = [$mc['class_name'], $mc['assigned_advisor'],
            $num($ok && $mc['met_answered'] ? $mc['met_yes'] / $mc['met_answered'] * 100 : null, 'pct'),
            $num($ok ? $mc['met_yes'] : null, 'int'), $num($ok ? $mc['met_answered'] : null, 'int'),
            $num($ok && $mc['meet_n'] ? round($mc['meet_sum'] / $mc['meet_n'], 1) : null, 'dec'),
            $ok ? implode(', ', $names) : '', $ok ? '' : 'Hidden — fewer than ' . COMMENT_RELEASE_MIN . ' responses'];
    }
    $sheets = ['Services' => $c_sheet, 'Service questions' => $q_sheet, 'Advisor ratings' => $a_sheet, 'Advisor meetings' => $m_sheet];
    if ($services_open['released']) {
        $o_sheet = [['Question', 'Answer']];
        foreach ($services_open['questions'] as $oq) {
            if ($oq['type'] === 'text') {
                foreach ($oq['texts'] as $t) $o_sheet[] = [$oq['text'], ['v' => $t, 't' => 's']];
            } elseif ($oq['type'] === 'yes_no') {
                $o_sheet[] = [$oq['text'], $oq['yes'] . ' of ' . $oq['answered'] . ' said yes'];
            } else {
                $o_sheet[] = [$oq['text'], 'Average ' . round($oq['sum'] / max(1, $oq['answered']), 1) . ' from ' . $oq['answered'] . ' answers'];
            }
        }
        if (count($o_sheet) > 1) $sheets['Comments'] = $o_sheet;
    }
    $sheets['About this report'] = [
        ['Item', 'Value'],
        ['Report', 'Institutional Services Report'],
        ['Period', $period_label],
        ['Students who responded', $num($total_respondents, 'int')],
        ['Downloaded', date('j M Y, H:i')],
        ['Downloaded by', ($_SESSION['full_name'] ?? '') . ' (' . (ROLE_NAMES[$_SESSION['role_id']] ?? '') . ')'],
        ['Anonymity', 'Figures for a class appear only once at least ' . MIN_RESPONSE_COUNT . ' students in it have responded. Comments appear in random order.'],
    ];
    log_audit($conn, (int)$_SESSION['user_id'], 'REPORT_EXPORT', 'reports', 0, null, ['report' => 'institution_services', 'format' => $export]);
    // CSV holds one table, so it gets the per-question breakdown.
    if ($export === 'csv') {
        $sheets = ['Service questions' => $q_sheet];
    }
    ces_export_send($export, ['services', $period_label], $sheets);
}

require_once '../../includes/header.php';
?>

<style>
    .filters-section {
        background: white;
        padding: 20px;
        border-radius: 8px;
        margin-bottom: 20px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
    }

    .filters-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 15px;
        margin-bottom: 15px;
    }

    .filter-group label {
        font-size: 14px;
        font-weight: 500;
        margin-bottom: 5px;
        display: block;
    }

    .filter-group select {
        width: 100%;
        padding: 10px;
        border: 1px solid #ddd;
        border-radius: 5px;
        font-size: 14px;
    }

    .btn {
        padding: 10px 20px;
        border: none;
        border-radius: 5px;
        font-size: 14px;
        font-weight: 500;
        cursor: pointer;
        text-decoration: none;
        display: inline-block;
        transition: all 0.3s;
    }

    .btn-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); color: white; }
    .btn-secondary { background: #6c757d; color: white; }

    .report-meta {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 15px;
        margin-bottom: 25px;
    }

    .meta-card {
        background: white;
        padding: 20px;
        border-radius: 8px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
        text-align: center;
    }

    .meta-value { font-size: 32px; font-weight: bold; color: #667eea; }
    .meta-label { font-size: 14px; color: #666; margin-top: 5px; }

    .section-title {
        font-size: 20px;
        font-weight: 600;
        color: #333;
        margin: 30px 0 15px;
    }

    /* Side-by-side category summary cards */
    .category-cards {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
        gap: 18px;
        margin-bottom: 10px;
    }

    .category-card {
        background: white;
        padding: 22px;
        border-radius: 10px;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
        border-top: 4px solid #667eea;
    }

    .category-card .cat-name { font-size: 15px; font-weight: 600; color: #444; margin-bottom: 8px; }
    .category-card .cat-rating { font-size: 40px; font-weight: 700; color: #667eea; line-height: 1; }
    .category-card .cat-rating span { font-size: 16px; color: #999; font-weight: 500; }

    .rating-bar {
        height: 8px;
        background: #eef0f6;
        border-radius: 4px;
        overflow: hidden;
        margin: 12px 0 8px;
    }
    .rating-fill { height: 100%; background: linear-gradient(90deg, #667eea 0%, #764ba2 100%); }

    .category-card .cat-count { font-size: 13px; color: #888; }

    .breakdown-table, .advisor-table {
        width: 100%;
        border-collapse: collapse;
        background: white;
        border-radius: 8px;
        overflow: hidden;
        box-shadow: 0 2px 8px rgba(0, 0, 0, 0.08);
        margin-bottom: 25px;
    }

    .breakdown-table th, .advisor-table th {
        background: #f8f9fa;
        padding: 13px 15px;
        text-align: left;
        font-weight: 600;
        color: #333;
        font-size: 13px;
        border-bottom: 2px solid #e0e0e0;
    }

    .breakdown-table td, .advisor-table td {
        padding: 13px 15px;
        border-bottom: 1px solid #f0f0f0;
        font-size: 14px;
        vertical-align: middle;
    }

    .breakdown-table tr:hover, .advisor-table tr:hover { background: #f8f9fa; }

    .cat-group-head {
        background: #eef0f6;
        font-weight: 700;
        color: #4a4a6a;
    }

    .rating-pill {
        display: inline-block;
        min-width: 46px;
        text-align: center;
        padding: 4px 10px;
        border-radius: 14px;
        font-weight: 600;
        font-size: 13px;
        color: white;
    }

    .num { font-variant-numeric: tabular-nums; }

    .protected { color: #b26a00; font-style: italic; }
    .muted-sm { color: #888; font-size: 12px; }

    .notice {
        background: #fff8e6;
        border: 1px solid #f0d999;
        color: #8a6d1b;
        padding: 18px 20px;
        border-radius: 8px;
        margin-bottom: 20px;
    }

    .empty-state {
        text-align: center;
        padding: 50px 20px;
        background: white;
        border-radius: 8px;
        color: #666;
    }
</style>

<div class="page-header">
    <h1>Institutional Services Report</h1>
    <p>How students rate central services and class advisors (once-per-semester evaluation)</p>
</div>

<!-- Filters -->
<div class="filters-section">
    <form method="GET">
        <div class="filters-grid">
            <div class="filter-group">
                <label for="academic_year_id">Academic Year</label>
                <select name="academic_year_id" id="academic_year_id">
                    <option value="0">All Years</option>
                    <?php foreach ($academic_years as $year): ?>
                        <option value="<?php echo $year['academic_year_id']; ?>"
                            <?php echo $filter_academic_year == $year['academic_year_id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($year['year_label']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-group">
                <label for="semester_id">Semester</label>
                <select name="semester_id" id="semester_id">
                    <option value="0">All Semesters</option>
                    <?php foreach ($semesters as $sem): ?>
                        <option value="<?php echo $sem['semester_id']; ?>"
                            <?php echo $filter_semester == $sem['semester_id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($sem['semester_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Apply Filters</button>
        <a href="institution_services.php" class="btn btn-secondary">Reset</a>
        <?php if ($has_enough):
            $dl = ['academic_year_id' => $filter_academic_year, 'semester_id' => $filter_semester]; ?>
            <span style="margin-left:12px;font-size:13px;color:#666">Download:</span>
            <?php if (ces_export_xlsx_available()): ?>
                <a href="?<?php echo htmlspecialchars(http_build_query($dl + ['export' => 'xlsx'])); ?>" class="btn btn-secondary">Excel (.xlsx)</a>
            <?php endif; ?>
            <a href="?<?php echo htmlspecialchars(http_build_query($dl + ['export' => 'csv'])); ?>" class="btn btn-secondary">CSV</a>
        <?php endif; ?>
    </form>
</div>

<!-- Report summary -->
<div class="report-meta">
    <div class="meta-card">
        <div class="meta-value num"><?php echo $total_respondents; ?></div>
        <div class="meta-label">Students Responded</div>
    </div>
    <div class="meta-card">
        <div class="meta-value num"><?php echo count($categories); ?></div>
        <div class="meta-label">Service Categories</div>
    </div>
    <div class="meta-card">
        <div class="meta-value num"><?php echo count($advisor_rows); ?></div>
        <div class="meta-label">Classes with Advisor Ratings</div>
    </div>
</div>

<?php if (!$has_enough): ?>
    <div class="notice">
        <strong>Not enough responses to display results.</strong><br>
        To protect student anonymity, service and advisor ratings are shown only once at least
        <?php echo MIN_RESPONSE_COUNT; ?> students have submitted the administrative evaluation for
        the selected period. Currently <?php echo $total_respondents; ?> submitted.
    </div>
<?php else: ?>

    <!-- Service categories: side-by-side summary cards -->
    <div class="section-title">Service Performance by Category</div>
    <?php if (empty($categories)): ?>
        <div class="empty-state">No service responses recorded for this period.</div>
    <?php else: ?>
        <div class="category-cards">
            <?php foreach ($categories as $cat => $data): ?>
                <?php $pct = round(($data['avg'] / 5) * 100); ?>
                <div class="category-card">
                    <div class="cat-name"><?php echo htmlspecialchars($cat); ?></div>
                    <div class="cat-rating num"><?php echo number_format($data['avg'], 2); ?><span> / 5</span></div>
                    <div class="rating-bar"><div class="rating-fill" style="width: <?php echo $pct; ?>%;"></div></div>
                    <div class="cat-count num"><?php echo $data['responses']; ?> response<?php echo $data['responses'] == 1 ? '' : 's'; ?></div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Per-question breakdown -->
        <div class="section-title">Question Breakdown</div>
        <table class="breakdown-table">
            <thead>
                <tr>
                    <th scope="col">Question</th>
                    <th scope="col">Average</th>
                    <th scope="col">Responses</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($categories as $cat => $data): ?>
                    <tr class="cat-group-head">
                        <td colspan="3"><?php echo htmlspecialchars($cat); ?> &mdash; <?php echo number_format($data['avg'], 2); ?> / 5</td>
                    </tr>
                    <?php foreach ($data['questions'] as $q): ?>
                        <?php
                        $avg = floatval($q['avg_rating']);
                        // Colour the rating pill: red (low) -> amber -> green (high).
                        if ($avg >= 4.0) {
                            $color = '#28a745';
                        } elseif ($avg >= 3.0) {
                            $color = '#f0ad4e';
                        } else {
                            $color = '#dc3545';
                        }
                        ?>
                        <tr>
                            <td><?php echo htmlspecialchars($q['question_text']); ?></td>
                            <td><span class="rating-pill num" style="background: <?php echo $color; ?>;"><?php echo number_format($avg, 2); ?></span></td>
                            <td class="num"><?php echo intval($q['response_count']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <!-- Class advisor ratings -->
    <div class="section-title">Class Advisor Ratings</div>
    <?php if (empty($advisor_rows)): ?>
        <div class="empty-state">No advisor responses recorded for this period.</div>
    <?php else: ?>
        <table class="advisor-table">
            <thead>
                <tr>
                    <th scope="col">Class</th>
                    <th scope="col">Advisor</th>
                    <th scope="col">Average</th>
                    <th scope="col">Responses</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($advisor_rows as $ar): ?>
                    <?php $rc = intval($ar['response_count']); ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($ar['class_name']); ?></strong></td>
                        <td><?php echo $ar['advisor_name'] !== '' ? htmlspecialchars($ar['advisor_name']) : '<span class="protected">No advisor assigned</span>'; ?></td>
                        <?php if ($rc >= MIN_RESPONSE_COUNT): ?>
                            <?php
                            $aavg = floatval($ar['avg_rating']);
                            if ($aavg >= 4.0) {
                                $acolor = '#28a745';
                            } elseif ($aavg >= 3.0) {
                                $acolor = '#f0ad4e';
                            } else {
                                $acolor = '#dc3545';
                            }
                            ?>
                            <td><span class="rating-pill num" style="background: <?php echo $acolor; ?>;"><?php echo number_format($aavg, 2); ?></span></td>
                            <td class="num"><?php echo $rc; ?></td>
                        <?php else: ?>
                            <td colspan="2" class="protected">Hidden &mdash; fewer than <?php echo MIN_RESPONSE_COUNT; ?> responses</td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <!-- Class advisor meetings (3.3) -->
    <div class="section-title">Class Advisor Meetings</div>
    <?php if (empty($meeting_classes)): ?>
        <div class="empty-state">No advisor meeting answers recorded for this period.</div>
    <?php else: ?>
        <table class="advisor-table">
            <thead>
                <tr>
                    <th scope="col">Class</th>
                    <th scope="col">Met advisor</th>
                    <th scope="col">Avg. meetings</th>
                    <th scope="col">Advisor named by students</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($meeting_classes as $mc): ?>
                    <tr>
                        <td>
                            <strong><?php echo htmlspecialchars($mc['class_name']); ?></strong>
                            <?php if ($mc['assigned_advisor'] !== ''): ?>
                                <div class="muted-sm">Assigned: <?php echo htmlspecialchars($mc['assigned_advisor']); ?></div>
                            <?php endif; ?>
                        </td>
                        <?php if ((int)$mc['evals'] >= COMMENT_RELEASE_MIN): ?>
                            <td class="num">
                                <?php if ($mc['met_answered'] > 0): ?>
                                    <?php echo round($mc['met_yes'] / $mc['met_answered'] * 100); ?>%
                                    <span class="muted-sm">(<?php echo $mc['met_yes']; ?> of <?php echo $mc['met_answered']; ?>)</span>
                                <?php else: ?>&mdash;<?php endif; ?>
                            </td>
                            <td class="num"><?php echo $mc['meet_n'] > 0 ? round($mc['meet_sum'] / $mc['meet_n'], 1) : '&mdash;'; ?></td>
                            <td>
                                <?php if (empty($mc['names'])): ?>&mdash;<?php else: ?>
                                    <?php $parts = []; foreach ($mc['names'] as $nm) { $parts[] = htmlspecialchars($nm['label']) . ' <span class="muted-sm">(' . $nm['n'] . ')</span>'; } echo implode(', ', $parts); ?>
                                <?php endif; ?>
                            </td>
                        <?php else: ?>
                            <td colspan="3" class="protected">Hidden &mdash; fewer than <?php echo COMMENT_RELEASE_MIN; ?> responses</td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <p class="muted-sm" style="margin-top:8px">"Avg. meetings" counts only students who said they met their advisor. Names are as typed by students, grouped ignoring capitals.</p>
    <?php endif; ?>

    <?php ces_render_open_answers($services_open, 'Services comments and other answers'); ?>

<?php endif; ?>

<?php require_once '../../includes/footer.php'; ?>
