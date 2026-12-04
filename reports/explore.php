<?php
/**
 * Results Explorer (feature 3.4) — one drilldown report for every role.
 *
 * Institution → faculty → department → course → question. Each role starts at
 * the widest level it may see (see ces_metrics_scope) and cannot leave it.
 * Filters, sorting and the drill position all live in the URL, so any view can
 * be bookmarked or shared with someone who has the same access.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/metrics.php';
require_once '../includes/open_answers.php';
start_secure_session();
check_login();

$scope = ces_metrics_scope($conn);
if ($scope === null) {
    $_SESSION['flash_message'] = 'Access denied.';
    $_SESSION['flash_type'] = 'error';
    header("Location: ../login.php");
    exit();
}

$f = ces_metrics_filters($conn);
$view = $_GET['view'] ?? $scope['top'];
$id = (int)($_GET['id'] ?? 0);
$allowed_views = [
    'institution' => ['institution', 'faculty', 'department', 'course'],
    'department'  => ['department', 'course'],
    'mine'        => ['mine', 'course'],
];
if (!in_array($view, $allowed_views[$scope['top']], true)) {
    $view = $scope['top'];
}
if ($scope['top'] === 'department' && $view === 'department') {
    $id = (int)$_SESSION['department_id'];
}

/** True if the node exists within the user's scope (ignores the filters). */
function ex_can_see($conn, $scope, $view, $id)
{
    $cond = ['faculty' => 'COALESCE(d.faculty_id, 0) = ?', 'department' => 'd.t_id = ?', 'course' => 'c.id = ?'][$view] ?? null;
    if ($cond === null) {
        return true;
    }
    $stmt = mysqli_prepare($conn, "SELECT 1 FROM department d LEFT JOIN courses c ON c.department_id = d.t_id
                                   WHERE {$scope['where']} AND $cond LIMIT 1");
    $params = array_merge($scope['params'], [$id]);
    mysqli_stmt_bind_param($stmt, $scope['types'] . 'i', ...$params);
    mysqli_stmt_execute($stmt);
    $ok = (bool)mysqli_fetch_row(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    // A dean's or HOD's own department may have no courses yet.
    if (!$ok && $view === 'department' && $scope['top'] === 'department') {
        $ok = $id === (int)$_SESSION['department_id'];
    }
    return $ok;
}
if (!ex_can_see($conn, $scope, $view, $id)) {
    $_SESSION['flash_message'] = 'You do not have access to that part of the results.';
    $_SESSION['flash_type'] = 'error';
    header("Location: explore.php");
    exit();
}

// ── Lookups ────────────────────────────────────────────────────────────────
$faculty_names = [0 => 'Departments not yet in a faculty'];
$res = mysqli_query($conn, "SELECT t_id, faculty_name FROM faculties");
while ($r = mysqli_fetch_assoc($res)) $faculty_names[(int)$r['t_id']] = $r['faculty_name'];
$dept_names = [];
$dept_faculty = [];
$res = mysqli_query($conn, "SELECT t_id, dep_name, COALESCE(faculty_id, 0) AS fid FROM department");
while ($r = mysqli_fetch_assoc($res)) {
    $dept_names[(int)$r['t_id']] = $r['dep_name'];
    $dept_faculty[(int)$r['t_id']] = (int)$r['fid'];
}
$levels = [];
$res = mysqli_query($conn, "SELECT t_id, level_name FROM level ORDER BY t_id");
while ($r = mysqli_fetch_assoc($res)) $levels[(int)$r['t_id']] = $r['level_name'];
$years = [];
$res = mysqli_query($conn, "SELECT academic_year_id, year_label FROM academic_year ORDER BY start_year DESC");
while ($r = mysqli_fetch_assoc($res)) $years[(int)$r['academic_year_id']] = $r['year_label'];
$semesters = [];
$res = mysqli_query($conn, "SELECT semester_id, academic_year_id, semester_name FROM semesters ORDER BY academic_year_id DESC, semester_value");
while ($r = mysqli_fetch_assoc($res)) $semesters[(int)$r['semester_id']] = $r;

// ── Figures ────────────────────────────────────────────────────────────────
$all_courses = ces_metrics_courses($conn, $f, $scope);

// Narrow to the current node.
$courses = array_filter($all_courses, function ($c) use ($view, $id) {
    if ($view === 'faculty') return $c['faculty_id'] === $id;
    if ($view === 'department') return $c['department_id'] === $id;
    if ($view === 'course') return $c['id'] === $id;
    return true;
});
$total = ces_metrics_rollup($courses)[0] ?? ces_metrics_finish(['id' => 0, 'courses' => 0, 'low_courses' => 0, 'eligible' => 0, 'responses' => 0, 'ratings' => 0, 'rating_sum' => 0]);

// Institution view: skip the faculty level when no faculties are set up.
$no_faculties = count($faculty_names) === 1;
$child_view = null;
$rows = [];
if ($view === 'institution') {
    $child_view = $no_faculties ? 'department' : 'faculty';
    foreach (ces_metrics_rollup($courses, $child_view === 'faculty' ? 'faculty_id' : 'department_id') as $g) {
        $g['name'] = $child_view === 'faculty' ? ($faculty_names[$g['id']] ?? 'Unknown faculty') : ($dept_names[$g['id']] ?? 'Unknown department');
        $rows[] = $g;
    }
} elseif ($view === 'faculty') {
    $child_view = 'department';
    foreach (ces_metrics_rollup($courses, 'department_id') as $g) {
        $g['name'] = $dept_names[$g['id']] ?? 'Unknown department';
        $rows[] = $g;
    }
} elseif ($view === 'department' || $view === 'mine') {
    $child_view = 'course';
    foreach ($courses as $c) {
        $c = ces_metrics_finish($c);
        $c['name'] = $c['course_code'] . ' — ' . $c['name'];
        $c['courses'] = 1;
        $rows[] = $c;
    }
}
$course = $view === 'course' ? (reset($courses) ?: null) : null;
$questions = ($course && $total['visible']) ? ces_metrics_questions($conn, $id, $f) : [];

// ── Search, flag filter and sort (all from the URL) ────────────────────────
$q = trim($_GET['q'] ?? '');
$only_low = ($_GET['flag'] ?? '') === 'low';
$sort = in_array($_GET['sort'] ?? '', ['name', 'responses', 'rate', 'score'], true) ? $_GET['sort'] : 'name';
$dir = ($_GET['dir'] ?? '') === 'desc' ? 'desc' : 'asc';

$filter_rows = function ($list) use ($q, $only_low) {
    return array_values(array_filter($list, function ($r) use ($q, $only_low) {
        if ($q !== '' && mb_stripos($r['name'], $q) === false) return false;
        if ($only_low && !($r['low'] || ($r['low_courses'] ?? 0) > 0)) return false;
        return true;
    }));
};
$sort_rows = function (&$list) use ($sort, $dir) {
    usort($list, function ($a, $b) use ($sort, $dir) {
        if ($sort === 'name') {
            $cmp = strnatcasecmp($a['name'], $b['name']);
        } else {
            $av = $a[$sort] ?? null;
            $bv = $b[$sort] ?? null;
            // Rows without a value (hidden / no data) always sink to the bottom.
            if ($av === null || $bv === null) return ($av === null) - ($bv === null);
            $cmp = $av <=> $bv;
        }
        return $dir === 'desc' ? -$cmp : $cmp;
    });
};
$rows = $filter_rows($rows);
$sort_rows($rows);
$questions = $filter_rows($questions);
$sort_rows($questions);

$open = $course && $total['responses'] > 0
    ? ces_open_answers($conn, "e.course_id = ? AND e.scope = 'course'" . ces_metrics_period_sql($f)[0],
        'i' . ces_metrics_period_sql($f)[1], array_merge([$id], ces_metrics_period_sql($f)[2]))
    : null;

$check_issues = ces_metrics_check($conn, $courses, $total, $f);

// ── Helpers for the template ───────────────────────────────────────────────
function ex_url(array $over = [])
{
    $p = array_merge($_GET, $over);
    foreach ($p as $k => $v) {
        if ($v === null || $v === '' || $v === 0 || $v === '0') unset($p[$k]);
    }
    // Keep an explicit "all years / all semesters" choice; it differs from the default.
    foreach (['year_id', 'semester_id'] as $k) {
        if (array_key_exists($k, $over) && ($over[$k] === 0 || $over[$k] === '0')) $p[$k] = 0;
        elseif (isset($_GET[$k]) && !array_key_exists($k, $over)) $p[$k] = (int)$_GET[$k];
    }
    return 'explore.php' . ($p ? '?' . http_build_query($p) : '');
}
function ex_sort_link($key, $label, $tip)
{
    global $sort, $dir;
    $next = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $arrow = $sort === $key ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
    return '<a href="' . htmlspecialchars(ex_url(['sort' => $key, 'dir' => $next])) . '" title="' . htmlspecialchars($tip) . '">'
        . htmlspecialchars($label) . $arrow . '</a>';
}
function ex_num($v, $d = 1)
{
    return $v === null ? '—' : number_format($v, $d);
}
function ex_status($r)
{
    if ($r['responses'] === 0) return '<span class="pill pill-none">No responses yet</span>';
    if (!$r['visible']) return '<span class="pill pill-hidden" title="Hidden to protect anonymity until ' . MIN_RESPONSE_COUNT . ' students respond.">Too few to show</span>';
    if ($r['low']) return '<span class="pill pill-low">Needs action</span>';
    return '<span class="pill pill-ok">On track</span>';
}

// Node title and breadcrumb.
$period_label = ($f['semester_id'] > 0 && isset($semesters[$f['semester_id']])
        ? $semesters[$f['semester_id']]['semester_name'] . ' semester, ' : 'All semesters, ')
    . ($f['year_id'] > 0 ? ($years[$f['year_id']] ?? '') : 'all years');
$crumbs = [];
if ($scope['top'] === 'institution') {
    $crumbs[] = [(int)$_SESSION['role_id'] === ROLE_DEAN ? 'My faculties' : 'Institution', ex_url(['view' => 'institution', 'id' => null, 'q' => null, 'flag' => null])];
}
if ($scope['top'] === 'mine') {
    $crumbs[] = ['My courses', ex_url(['view' => 'mine', 'id' => null, 'q' => null, 'flag' => null])];
}
$node_dept = $view === 'department' ? $id : ($course['department_id'] ?? 0);
$node_fac = $view === 'faculty' ? $id : ($dept_faculty[$node_dept] ?? 0);
if ($scope['top'] === 'institution' && !$no_faculties && in_array($view, ['faculty', 'department', 'course'], true)) {
    $crumbs[] = [$faculty_names[$node_fac] ?? 'Faculty', ex_url(['view' => 'faculty', 'id' => $node_fac, 'q' => null, 'flag' => null])];
}
if ($scope['top'] !== 'mine' && in_array($view, ['department', 'course'], true) && $node_dept) {
    $crumbs[] = [$dept_names[$node_dept] ?? 'Department', ex_url(['view' => 'department', 'id' => $node_dept, 'q' => null, 'flag' => null])];
}
if ($view === 'course') {
    $cname = $course ? $course['course_code'] : 'Course';
    if (!$course) {
        $stmt = mysqli_prepare($conn, "SELECT course_code FROM courses WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "i", $id);
        mysqli_stmt_execute($stmt);
        $cname = mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? 'Course';
        mysqli_stmt_close($stmt);
    }
    $crumbs[] = [$cname, null];
}
$node_name = end($crumbs)[0];

// Plain-English summary of the current node.
$where_text = $view === 'institution' ? ((int)$_SESSION['role_id'] === ROLE_DEAN ? 'across your faculties' : 'across the institution') : ($view === 'mine' ? 'across your courses' : 'in ' . $node_name);
if ($total['responses'] === 0) {
    $summary = "No students have evaluated courses $where_text for $period_label yet.";
} else {
    $summary = "For $period_label, " . number_format($total['responses']) . ' evaluation' . ($total['responses'] === 1 ? ' was' : 's were') . " submitted $where_text";
    if ($total['eligible'] > 0 && $view === 'course') {
        $summary .= ' — ' . ex_num($total['rate'], 0) . '% of the ' . number_format($total['eligible']) . ' students who could take part';
    }
    $summary .= '. ';
    if ($total['visible']) {
        $summary .= 'Students gave an average rating of ' . ex_num($total['avg'], 2) . ' out of ' . RATING_MAX
            . ' (' . ex_num($total['score'], 0) . '%), which is ' . ($total['low'] ? 'below' : 'at or above') . ' the ' . LOW_SCORE_PCT . '% target.';
    } else {
        $summary .= 'Averages stay hidden until at least ' . MIN_RESPONSE_COUNT . ' students have responded, so no one can be identified.';
    }
    if ($view !== 'course' && $total['low_courses'] > 0) {
        $summary .= ' ' . $total['low_courses'] . ' course' . ($total['low_courses'] === 1 ? '' : 's') . ' scored below ' . LOW_SCORE_PCT . '% and need' . ($total['low_courses'] === 1 ? 's' : '') . ' action.';
    }
}

$child_label = ['faculty' => 'Faculty', 'department' => 'Department', 'course' => 'Course'][$child_view] ?? '';

$page_title = 'Results Explorer';
$breadcrumb = ['Dashboard' => '../index.php', 'Results Explorer' => ''];
require_once '../includes/header.php';
?>
<style>
.ex-wrap{max-width:1150px;margin:0 auto}
.ex-crumbs{display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:14px;margin-bottom:6px;color:#666}
.ex-crumbs a{color:#667eea;text-decoration:none;font-weight:500}
.ex-crumbs a:hover{text-decoration:underline}
.ex-title{font-size:26px;font-weight:700;color:#333;margin:0 0 4px}
.ex-period{color:#666;font-size:14px;margin-bottom:16px}
.ex-card{background:#fff;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,.1);padding:20px;margin-bottom:18px}
.ex-filters{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;align-items:end}
.ex-filters label{display:block;font-size:12px;font-weight:600;color:#555;margin-bottom:4px;text-transform:uppercase;letter-spacing:.03em}
.ex-filters select,.ex-filters input[type=search]{width:100%;padding:8px 10px;border:1px solid #ddd;border-radius:5px;font-size:14px;background:#fff}
.ex-check{display:flex;gap:6px;align-items:center;font-size:14px;padding-bottom:8px}
.btn{padding:9px 18px;border:none;border-radius:5px;font-size:14px;font-weight:500;cursor:pointer;text-decoration:none;display:inline-block}
.btn-primary{background:linear-gradient(135deg,#667eea,#764ba2);color:#fff}
.btn-link{background:none;color:#667eea;padding:9px 6px}
.ex-summary{font-size:16px;line-height:1.6;color:#333;margin:0}
.ex-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px;margin-top:16px}
.ex-stat{background:#f8f9fb;border-radius:8px;padding:14px}
.ex-stat-v{font-size:26px;font-weight:700;color:#4c5bd4;font-variant-numeric:tabular-nums}
.ex-stat-v.low{color:#c0392b}
.ex-stat-l{font-size:12px;color:#666;margin-top:2px}
.ex-help summary{cursor:pointer;font-weight:600;color:#4c5bd4}
.ex-help dl{display:grid;grid-template-columns:max-content 1fr;gap:8px 16px;margin:14px 0 0;font-size:14px;line-height:1.5}
.ex-help dt{font-weight:600;color:#333}
.ex-help dd{margin:0;color:#555}
.ex-table-wrap{overflow-x:auto}
.ex-table{width:100%;border-collapse:collapse;font-size:14px;font-variant-numeric:tabular-nums}
.ex-table th{background:#f8f9fa;padding:11px 12px;text-align:left;font-weight:600;border-bottom:2px solid #e0e0e0;white-space:nowrap}
.ex-table th a{color:#333;text-decoration:none}
.ex-table th a:hover{color:#667eea}
.ex-table td{padding:11px 12px;border-bottom:1px solid #f0f0f0;vertical-align:middle}
.ex-table td.n{text-align:right}
.ex-table tr.is-low td:first-child{box-shadow:inset 3px 0 0 #c0392b}
.ex-table a.drill{color:#4c5bd4;font-weight:600;text-decoration:none}
.ex-table a.drill:hover{text-decoration:underline}
.ex-bar{display:inline-block;width:70px;height:7px;background:#e9ecef;border-radius:4px;overflow:hidden;vertical-align:middle;margin-left:8px}
.ex-bar i{display:block;height:100%;background:#667eea}
.pill{display:inline-block;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;white-space:nowrap}
.pill-ok{background:#d4edda;color:#155724}
.pill-low{background:#fdecea;color:#a12a1d}
.pill-hidden{background:#fff4dc;color:#8a5a00}
.pill-none{background:#eef0f4;color:#5b6170}
.spread{display:flex;height:14px;width:160px;border-radius:3px;overflow:hidden;background:#eef0f4}
.spread span{display:block;height:100%}
.spread .s1{background:#c0392b}.spread .s2{background:#e67e22}.spread .s3{background:#f1c40f}.spread .s4{background:#7fb77e}.spread .s5{background:#2e8b57}
.ex-empty{text-align:center;color:#777;padding:30px 10px}
.ex-foot{font-size:12px;color:#888;margin-top:-6px;margin-bottom:24px}
.ex-foot.bad{color:#a12a1d;font-weight:600}
@media (max-width:640px){.ex-help dl{grid-template-columns:1fr}.ex-help dd{margin-bottom:6px}}
</style>

<div class="ex-wrap">
    <nav class="ex-crumbs" aria-label="Where you are">
        <?php foreach ($crumbs as $i => $c): ?>
            <?php if ($i > 0): ?><span aria-hidden="true">›</span><?php endif; ?>
            <?php if ($c[1] !== null && $i < count($crumbs) - 1): ?>
                <a href="<?php echo htmlspecialchars($c[1]); ?>"><?php echo htmlspecialchars($c[0]); ?></a>
            <?php else: ?>
                <span><?php echo htmlspecialchars($c[0]); ?></span>
            <?php endif; ?>
        <?php endforeach; ?>
    </nav>
    <h1 class="ex-title"><?php echo htmlspecialchars($course ? $course['course_code'] . ' — ' . $course['name'] : $node_name); ?></h1>
    <div class="ex-period"><?php echo htmlspecialchars($period_label); ?></div>

    <form class="ex-card" method="GET" action="explore.php">
        <input type="hidden" name="view" value="<?php echo htmlspecialchars($view); ?>">
        <?php if ($id): ?><input type="hidden" name="id" value="<?php echo $id; ?>"><?php endif; ?>
        <input type="hidden" name="sort" value="<?php echo htmlspecialchars($sort); ?>">
        <input type="hidden" name="dir" value="<?php echo htmlspecialchars($dir); ?>">
        <div class="ex-filters">
            <div>
                <label for="f-year">Academic year</label>
                <select id="f-year" name="year_id">
                    <option value="0">All years</option>
                    <?php foreach ($years as $yid => $yl): ?>
                        <option value="<?php echo $yid; ?>" <?php echo $f['year_id'] === $yid ? 'selected' : ''; ?>><?php echo htmlspecialchars($yl); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="f-sem">Semester</label>
                <select id="f-sem" name="semester_id">
                    <option value="0">All semesters</option>
                    <?php foreach ($semesters as $sid => $s): ?>
                        <option value="<?php echo $sid; ?>" <?php echo $f['semester_id'] === $sid ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($s['semester_name'] . ' — ' . ($years[(int)$s['academic_year_id']] ?? '')); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if (!$course): ?>
                <div>
                    <label for="f-level">Level</label>
                    <select id="f-level" name="level_id">
                        <option value="0">All levels</option>
                        <?php foreach ($levels as $lid => $ln): ?>
                            <option value="<?php echo $lid; ?>" <?php echo $f['level_id'] === $lid ? 'selected' : ''; ?>><?php echo htmlspecialchars($ln); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="f-type">Course type</label>
                    <select id="f-type" name="course_type">
                        <option value="">All types</option>
                        <option value="regular" <?php echo $f['course_type'] === 'regular' ? 'selected' : ''; ?>>Regular courses</option>
                        <option value="short" <?php echo $f['course_type'] === 'short' ? 'selected' : ''; ?>>Short courses &amp; seminars</option>
                    </select>
                </div>
            <?php endif; ?>
            <div>
                <label for="f-q">Search</label>
                <input id="f-q" type="search" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="<?php echo $course ? 'Question text' : 'Name or code'; ?>">
            </div>
            <label class="ex-check"><input type="checkbox" name="flag" value="low" <?php echo $only_low ? 'checked' : ''; ?>> Only below <?php echo LOW_SCORE_PCT; ?>%</label>
            <div>
                <button type="submit" class="btn btn-primary">Apply</button>
                <a class="btn btn-link" href="explore.php?view=<?php echo urlencode($view); ?><?php echo $id ? '&id=' . $id : ''; ?>">Reset</a>
            </div>
        </div>
    </form>

    <div class="ex-card">
        <p class="ex-summary"><?php echo htmlspecialchars($summary); ?></p>
        <div class="ex-stats">
            <div class="ex-stat" title="Evaluations submitted in this period.">
                <div class="ex-stat-v"><?php echo number_format($total['responses']); ?></div>
                <div class="ex-stat-l">Evaluations submitted</div>
            </div>
            <?php if ($view === 'course'): ?>
                <div class="ex-stat" title="Evaluations ÷ students who can evaluate this course today.">
                    <div class="ex-stat-v"><?php echo $total['rate'] === null ? '—' : ex_num($total['rate'], 0) . '%'; ?></div>
                    <div class="ex-stat-l">Response rate (of <?php echo number_format($total['eligible']); ?> students)</div>
                </div>
            <?php else: ?>
                <div class="ex-stat" title="Courses included under the current filters.">
                    <div class="ex-stat-v"><?php echo number_format($total['courses']); ?></div>
                    <div class="ex-stat-l">Courses</div>
                </div>
            <?php endif; ?>
            <div class="ex-stat" title="Mean of every 1–5 rating given. Hidden below <?php echo MIN_RESPONSE_COUNT; ?> evaluations.">
                <div class="ex-stat-v <?php echo $total['low'] ? 'low' : ''; ?>"><?php echo $total['visible'] ? ex_num($total['avg'], 2) : '—'; ?></div>
                <div class="ex-stat-l">Average rating (out of <?php echo RATING_MAX; ?>)</div>
            </div>
            <div class="ex-stat" title="Average as a percentage of the top rating. Below <?php echo LOW_SCORE_PCT; ?>% needs action.">
                <div class="ex-stat-v <?php echo $total['low'] ? 'low' : ''; ?>"><?php echo $total['visible'] ? ex_num($total['score'], 0) . '%' : '—'; ?></div>
                <div class="ex-stat-l">Score (target <?php echo LOW_SCORE_PCT; ?>%)</div>
            </div>
            <?php if ($view !== 'course'): ?>
                <div class="ex-stat" title="Courses whose score is below <?php echo LOW_SCORE_PCT; ?>%.">
                    <div class="ex-stat-v <?php echo $total['low_courses'] ? 'low' : ''; ?>"><?php echo number_format($total['low_courses']); ?></div>
                    <div class="ex-stat-l">Courses needing action</div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <details class="ex-card ex-help">
        <summary>How to read this page</summary>
        <dl>
            <dt>Evaluations</dt><dd>How many students submitted an evaluation in the chosen period. Each student counts once per course.</dd>
            <dt>Response rate</dt><dd>Evaluations divided by the students who can evaluate the course today (its class, department, the whole university, or a named attendee list for seminars). For groups of courses it is the total of evaluations divided by the total of places.</dd>
            <dt>Average rating</dt><dd>The mean of every 1–5 rating students gave. Yes/no, number and written answers are not included. For a group, every rating counts equally, so larger courses weigh more.</dd>
            <dt>Score</dt><dd>The average shown as a percentage of the best possible rating (<?php echo RATING_MAX; ?>). University policy treats anything below <?php echo LOW_SCORE_PCT; ?>% as needing corrective action.</dd>
            <dt>Too few to show</dt><dd>To protect anonymity, averages appear only once at least <?php echo MIN_RESPONSE_COUNT; ?> students have responded. Written comments follow the same rule.</dd>
            <dt>Drilling down</dt><dd>Click a name to see what is inside it<?php echo $view === 'course' ? '' : ', down to individual questions on a course'; ?>. Click a column heading to sort; click again to reverse. The address bar keeps your place, so you can bookmark or share the view with anyone who has the same access.</dd>
        </dl>
    </details>

    <?php if ($view === 'course'): ?>
        <div class="ex-card">
            <h2 style="margin:0 0 12px;font-size:18px">Questions</h2>
            <?php if (!$total['visible']): ?>
                <div class="ex-empty">Question results stay hidden until at least <?php echo MIN_RESPONSE_COUNT; ?> students respond (currently <?php echo $total['responses']; ?>).</div>
            <?php elseif (empty($questions)): ?>
                <div class="ex-empty">No questions match.</div>
            <?php else: ?>
                <div class="ex-table-wrap">
                    <table class="ex-table">
                        <thead><tr>
                            <th scope="col"><?php echo ex_sort_link('name', 'Question', 'Sort by question text'); ?></th>
                            <th scope="col" title="How the ratings were spread from 1 (red) to 5 (green).">Spread of ratings</th>
                            <th scope="col" class="n"><?php echo ex_sort_link('score', 'Average', 'Mean rating out of ' . RATING_MAX); ?></th>
                            <th scope="col" class="n">Score</th>
                            <th scope="col" class="n" title="Number of ratings given">Ratings</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($questions as $qq): ?>
                            <tr class="<?php echo $qq['low'] ? 'is-low' : ''; ?>">
                                <td><?php echo htmlspecialchars($qq['name']); ?></td>
                                <td>
                                    <div class="spread" role="img" aria-label="<?php echo htmlspecialchars(implode(', ', array_map(function ($k, $v) { return "$v rated $k"; }, array_keys($qq['spread']), $qq['spread']))); ?>">
                                        <?php foreach ($qq['spread'] as $k => $v): if (!$v) continue; ?>
                                            <span class="s<?php echo $k; ?>" style="width:<?php echo round($v / $qq['ratings'] * 100, 2); ?>%" title="<?php echo $v; ?> rated <?php echo $k; ?> (<?php echo RATING_LABELS[$k]; ?>)"></span>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td class="n"><?php echo ex_num($qq['avg'], 2); ?></td>
                                <td class="n"><?php echo ex_num($qq['score'], 0); ?>%<?php if ($qq['low']): ?> <span class="pill pill-low">Below target</span><?php endif; ?></td>
                                <td class="n"><?php echo $qq['ratings']; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($open !== null) ces_render_open_answers($open, 'Student comments and other answers'); ?>
        <div style="height:18px"></div>
    <?php else: ?>
        <div class="ex-card">
            <?php if (empty($rows)): ?>
                <div class="ex-empty"><?php echo ($q !== '' || $only_low) ? 'Nothing matches your search or filters.' : 'There are no courses to show for this period.'; ?></div>
            <?php else: ?>
                <div class="ex-table-wrap">
                    <table class="ex-table">
                        <thead><tr>
                            <th scope="col"><?php echo ex_sort_link('name', $child_label, 'Sort by name'); ?></th>
                            <?php if ($child_view !== 'course'): ?><th scope="col" class="n" title="Courses included under the current filters">Courses</th><?php endif; ?>
                            <th scope="col" class="n"><?php echo ex_sort_link('responses', 'Evaluations', 'Evaluations submitted in this period'); ?></th>
                            <th scope="col" class="n"><?php echo ex_sort_link('rate', 'Response rate', 'Evaluations ÷ students who can evaluate'); ?></th>
                            <th scope="col" class="n"><?php echo ex_sort_link('score', 'Average', 'Mean rating out of ' . RATING_MAX . ' (sorts by score)'); ?></th>
                            <th scope="col" class="n" title="Average as a % of <?php echo RATING_MAX; ?>">Score</th>
                            <?php if ($child_view !== 'course'): ?><th scope="col" class="n" title="Courses scoring below <?php echo LOW_SCORE_PCT; ?>%">Below <?php echo LOW_SCORE_PCT; ?>%</th><?php endif; ?>
                            <th scope="col">Status</th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($rows as $r): ?>
                            <tr class="<?php echo $r['low'] ? 'is-low' : ''; ?>">
                                <td><a class="drill" href="<?php echo htmlspecialchars(ex_url(['view' => $child_view, 'id' => $r['id'], 'q' => null, 'flag' => null, 'sort' => null, 'dir' => null])); ?>"><?php echo htmlspecialchars($r['name']); ?></a></td>
                                <?php if ($child_view !== 'course'): ?><td class="n"><?php echo $r['courses']; ?></td><?php endif; ?>
                                <td class="n"><?php echo number_format($r['responses']); ?></td>
                                <td class="n" title="<?php echo $r['responses'] . ' of ' . $r['eligible']; ?> students">
                                    <?php echo $r['rate'] === null ? '—' : ex_num($r['rate'], 0) . '%'; ?>
                                    <span class="ex-bar" aria-hidden="true"><i style="width:<?php echo min(100, round($r['rate'] ?? 0)); ?>%"></i></span>
                                </td>
                                <td class="n"><?php echo $r['visible'] ? ex_num($r['avg'], 2) : '—'; ?></td>
                                <td class="n"><?php echo $r['visible'] ? ex_num($r['score'], 0) . '%' : '—'; ?></td>
                                <?php if ($child_view !== 'course'): ?><td class="n"><?php echo $r['low_courses']; ?></td><?php endif; ?>
                                <td><?php echo ex_status($r); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($view === 'institution' && $no_faculties): ?>
                    <p class="ex-foot" style="margin:12px 0 0">No faculties have been set up yet, so departments are listed directly.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (empty($check_issues)): ?>
        <p class="ex-foot">✓ Totals on this page were re-counted directly from the database and match.</p>
    <?php else: ?>
        <p class="ex-foot bad">⚠ Figures on this page did not match a direct recount: <?php echo htmlspecialchars(implode(' ', $check_issues)); ?> Please report this to the system administrator.</p>
    <?php endif; ?>
</div>
<?php require_once '../includes/footer.php'; ?>
