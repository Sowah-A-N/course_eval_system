<?php
/**
 * Results Explorer (feature 3.4) — one drilldown report for every role.
 *
 * Institution → faculty → department → course → question. Each role starts at
 * the widest level it may see (see ces_metrics_scope) and cannot leave it.
 * At any level the results can be broken down a different way (by course,
 * level, lecturer, question or semester) and downloaded as Excel or CSV.
 * Filters, sorting and the drill position all live in the URL, so any view can
 * be bookmarked or shared with someone who has the same access.
 */
require_once '../config/database.php';
require_once '../config/constants.php';
require_once '../includes/session.php';
require_once '../includes/audit.php';
require_once '../includes/metrics.php';
require_once '../includes/open_answers.php';
require_once '../includes/export.php';
start_secure_session();
check_login();

$scope = ces_metrics_scope($conn);
if ($scope === null) {
    $_SESSION['flash_message'] = 'Access denied.';
    $_SESSION['flash_type'] = 'error';
    header("Location: ../login.php");
    exit();
}
$role = (int)$_SESSION['role_id'];

$f = ces_metrics_filters($conn);
if ($scope['top'] === 'mine') {
    $f['lecturer_id'] = 0; // a lecturer only ever sees their own courses
}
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
    // An HOD's own department may have no courses yet.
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
$no_faculties = count($faculty_names) === 1;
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

// Focus labels (lecturer / question), only if they exist.
$lecturer_name = null;
if ($f['lecturer_id'] > 0) {
    $stmt = mysqli_prepare($conn, "SELECT TRIM(CONCAT(COALESCE(f_name,''),' ',COALESCE(l_name,''))) FROM user_details WHERE user_id = ?");
    mysqli_stmt_bind_param($stmt, "i", $f['lecturer_id']);
    mysqli_stmt_execute($stmt);
    $lecturer_name = mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? null;
    mysqli_stmt_close($stmt);
    if ($lecturer_name === null) $f['lecturer_id'] = 0;
}
$question_text = null;
if ($f['qid'] > 0) {
    $stmt = mysqli_prepare($conn, "SELECT question_text FROM evaluation_questions WHERE question_id = ? AND scope = 'course' AND answer_type = 'rating'");
    mysqli_stmt_bind_param($stmt, "i", $f['qid']);
    mysqli_stmt_execute($stmt);
    $question_text = mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0] ?? null;
    mysqli_stmt_close($stmt);
    if ($question_text === null) $f['qid'] = 0;
}

// ── Breakdown ("by") choices per level ─────────────────────────────────────
$by_labels = [
    'org'      => $view === 'faculty' || $no_faculties ? 'Departments' : 'Faculties',
    'course'   => 'Courses',
    'level'    => 'Levels',
    'lecturer' => 'Lecturers',
    'question' => 'Questions',
    'period'   => 'Semesters (trend)',
];
if ($view === 'course') {
    $by_options = ['question', 'period'];
} elseif ($view === 'department') {
    $by_options = ['course', 'level', 'lecturer', 'question', 'period'];
} elseif ($view === 'mine') {
    $by_options = ['course', 'question', 'period'];
} else {
    $by_options = ['org', 'course', 'level', 'lecturer', 'question', 'period'];
}
$by = in_array($_GET['by'] ?? '', $by_options, true) ? $_GET['by'] : $by_options[0];

// ── Figures ────────────────────────────────────────────────────────────────
$node_filter = function ($list) use ($view, $id) {
    return array_filter($list, function ($c) use ($view, $id) {
        if ($view === 'faculty') return $c['faculty_id'] === $id;
        if ($view === 'department') return $c['department_id'] === $id;
        if ($view === 'course') return $c['id'] === $id;
        return true;
    });
};
$courses = $node_filter(ces_metrics_courses($conn, $f, $scope));
$empty_total = ['id' => 0, 'courses' => 0, 'low_courses' => 0, 'eligible' => 0, 'responses' => 0, 'ratings' => 0, 'rating_sum' => 0];
$total = ces_metrics_rollup($courses)[0] ?? ces_metrics_finish($empty_total);
$course = $view === 'course' ? (reset($courses) ?: null) : null;

$rows = [];
if ($by === 'org') {
    $key = ($view === 'faculty' || $no_faculties) ? 'department_id' : 'faculty_id';
    foreach (ces_metrics_rollup($courses, $key) as $g) {
        $g['name'] = $key === 'faculty_id' ? ($faculty_names[$g['id']] ?? 'Unknown faculty') : ($dept_names[$g['id']] ?? 'Unknown department');
        $g['link'] = ['view' => $key === 'faculty_id' ? 'faculty' : 'department', 'id' => $g['id'], 'by' => null];
        $rows[] = $g;
    }
} elseif ($by === 'course') {
    foreach ($courses as $c) {
        $c = ces_metrics_finish($c);
        $c['name'] = $c['course_code'] . ' — ' . $c['name'];
        $c['courses'] = 1;
        $c['low_courses'] = $c['low'] ? 1 : 0;
        $c['department'] = $dept_names[$c['department_id']] ?? '';
        $c['level'] = $levels[$c['level_id']] ?? '';
        $c['link'] = ['view' => 'course', 'id' => $c['id'], 'by' => null];
        $rows[] = $c;
    }
} elseif ($by === 'level') {
    foreach (ces_metrics_rollup($courses, 'level_id') as $g) {
        $g['name'] = $levels[$g['id']] ?? 'Unknown level';
        $g['link'] = ['level_id' => $g['id'], 'by' => null];
        $rows[] = $g;
    }
} elseif ($by === 'lecturer') {
    foreach (ces_metrics_by_lecturer($conn, $courses, $f) as $g) {
        $g['link'] = $g['id'] > 0 ? ['lecturer_id' => $g['id'], 'by' => 'course'] : null;
        $rows[] = $g;
    }
} elseif ($by === 'question') {
    // Only courses with enough responses contribute, so no single small course can be singled out.
    $shown_ids = array_keys(array_filter($courses, function ($c) { return $c['responses'] >= MIN_RESPONSE_COUNT; }));
    foreach (ces_metrics_questions($conn, $shown_ids, $f) as $q) {
        $q['link'] = ['qid' => $q['id'], 'by' => $view === 'course' ? 'period' : 'course'];
        $rows[] = $q;
    }
} elseif ($by === 'period') {
    $f_all = array_merge($f, ['year_id' => 0, 'semester_id' => 0]);
    $all_period_ids = array_keys($node_filter(ces_metrics_courses($conn, $f_all, $scope)));
    foreach (ces_metrics_periods($conn, $all_period_ids, $f) as $p) {
        $p['link'] = ['year_id' => $p['year_id'], 'semester_id' => $p['id'], 'by' => null];
        $rows[] = $p;
    }
}

// ── Search, flag filter and sort (all from the URL) ────────────────────────
$q = trim($_GET['q'] ?? '');
$only_low = ($_GET['flag'] ?? '') === 'low';
$sort_keys = ['name', 'responses', 'rate', 'score'];
if ($by === 'period') $sort_keys = ['order', 'name', 'responses', 'score', 'change'];
$sort = in_array($_GET['sort'] ?? '', $sort_keys, true) ? $_GET['sort'] : $sort_keys[0];
$dir = ($_GET['dir'] ?? ($sort === 'order' ? 'desc' : 'asc')) === 'desc' ? 'desc' : 'asc';

$rows = array_values(array_filter($rows, function ($r) use ($q, $only_low) {
    if ($q !== '' && mb_stripos($r['name'], $q) === false) return false;
    if ($only_low && !($r['low'] || ($r['low_courses'] ?? 0) > 0)) return false;
    return true;
}));
usort($rows, function ($a, $b) use ($sort, $dir) {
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

[$p_sql, $p_types, $p_params] = ces_metrics_period_sql($f);
$open = $course && $total['responses'] > 0 && $f['qid'] === 0
    ? ces_open_answers($conn, "e.course_id = ? AND e.scope = 'course'" . $p_sql, 'i' . $p_types, array_merge([$id], $p_params))
    : null;

$check_issues = ces_metrics_check($conn, $courses, $total, $f);

// ── Labels: period, breadcrumb, summary ────────────────────────────────────
$period_label = ($f['semester_id'] > 0 && isset($semesters[$f['semester_id']])
        ? $semesters[$f['semester_id']]['semester_name'] . ' semester, ' : 'All semesters, ')
    . ($f['year_id'] > 0 ? ($years[$f['year_id']] ?? '') : 'all years');

function ex_url(array $over = [])
{
    $p = array_merge($_GET, $over);
    unset($p['export']);
    foreach ($p as $k => $v) {
        if ($v === null || $v === '' || $v === 0 || $v === '0') unset($p[$k]);
    }
    // Keep an explicit "all years / all semesters" choice; it differs from the default.
    foreach (['year_id', 'semester_id'] as $k) {
        if (array_key_exists($k, $over)) {
            if ($over[$k] === 0 || $over[$k] === '0') $p[$k] = 0;
        } elseif (isset($_GET[$k])) {
            $p[$k] = (int)$_GET[$k];
        }
    }
    return 'explore.php' . ($p ? '?' . http_build_query($p) : '');
}
$reset_nav = ['q' => null, 'flag' => null, 'sort' => null, 'dir' => null, 'by' => null];

$crumbs = [];
if ($scope['top'] === 'institution') {
    $crumbs[] = [$role === ROLE_DEAN ? 'My faculties' : 'Institution', ex_url(['view' => 'institution', 'id' => null] + $reset_nav)];
}
if ($scope['top'] === 'mine') {
    $crumbs[] = ['My courses', ex_url(['view' => 'mine', 'id' => null] + $reset_nav)];
}
$course_row = null;
if ($view === 'course') {
    $stmt = mysqli_prepare($conn, "SELECT course_code, name, department_id FROM courses WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $course_row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
}
$node_dept = $view === 'department' ? $id : (int)($course_row['department_id'] ?? 0);
$node_fac = $view === 'faculty' ? $id : ($dept_faculty[$node_dept] ?? 0);
if ($scope['top'] === 'institution' && !$no_faculties && in_array($view, ['faculty', 'department', 'course'], true)) {
    $crumbs[] = [$faculty_names[$node_fac] ?? 'Faculty', ex_url(['view' => 'faculty', 'id' => $node_fac] + $reset_nav)];
}
if ($scope['top'] !== 'mine' && in_array($view, ['department', 'course'], true) && $node_dept) {
    $crumbs[] = [$dept_names[$node_dept] ?? 'Department', ex_url(['view' => 'department', 'id' => $node_dept] + $reset_nav)];
}
if ($view === 'course') {
    $crumbs[] = [$course_row['course_code'] ?? 'Course', null];
}
$node_name = end($crumbs)[0];
$page_heading = $course_row ? $course_row['course_code'] . ' — ' . $course_row['name'] : $node_name;

$where_text = $view === 'institution' ? ($role === ROLE_DEAN ? 'across your faculties' : 'across the institution')
    : ($view === 'mine' ? 'across your courses' : 'in ' . $node_name);
if ($lecturer_name) $where_text .= ' for courses taught by ' . $lecturer_name;
if ($f['level_id'] > 0) $where_text .= ' at ' . ($levels[$f['level_id']] ?? 'the selected level');
if ($total['responses'] === 0) {
    $summary = "No students have evaluated courses $where_text for $period_label yet.";
} else {
    $summary = "For $period_label, " . number_format($total['responses']) . ' evaluation' . ($total['responses'] === 1 ? ' was' : 's were') . " submitted $where_text";
    if ($total['eligible'] > 0 && $view === 'course') {
        $summary .= ' — ' . number_format($total['rate'], 0) . '% of the ' . number_format($total['eligible']) . ' students who could take part';
    }
    $summary .= '. ';
    $on = $question_text ? 'on the question “' . $question_text . '” ' : '';
    if ($total['visible']) {
        $summary .= 'Students gave an average rating ' . $on . 'of ' . number_format($total['avg'], 2) . ' out of ' . RATING_MAX
            . ' (' . number_format($total['score'], 0) . '%), which is ' . ($total['low'] ? 'below' : 'at or above') . ' the ' . LOW_SCORE_PCT . '% target.';
    } else {
        $summary .= 'Averages stay hidden until at least ' . MIN_RESPONSE_COUNT . ' students have responded, so no one can be identified.';
    }
    if ($view !== 'course' && $total['low_courses'] > 0) {
        $summary .= ' ' . $total['low_courses'] . ' course' . ($total['low_courses'] === 1 ? '' : 's') . ' scored below ' . LOW_SCORE_PCT . '% and need' . ($total['low_courses'] === 1 ? 's' : '') . ' action.';
    }
}

function ex_status_text($r)
{
    if ($r['responses'] === 0) return 'No responses yet';
    if (!$r['visible']) return 'Too few to show';
    return $r['low'] ? 'Needs action' : 'On track';
}

// ── Columns (shared by the page and the downloads) ─────────────────────────
// Each: [heading, tooltip, value fn, export type, sort key]
$group_by = in_array($by, ['org', 'level', 'lecturer'], true);
$cols = [];
$cols[] = [['org' => $by_labels['org'] === 'Faculties' ? 'Faculty' : 'Department', 'course' => 'Course', 'level' => 'Level',
            'lecturer' => 'Lecturer', 'question' => 'Question', 'period' => 'Semester'][$by],
           'Click a name to look inside it', function ($r) { return $r['name']; }, 's', 'name'];
if ($by === 'course' && in_array($view, ['institution', 'faculty', 'mine'], true)) {
    $cols[] = ['Department', '', function ($r) { return $r['department']; }, 's', null];
}
if ($by === 'course') {
    $cols[] = ['Level', '', function ($r) { return $r['level']; }, 's', null];
}
if ($by === 'question') {
    $cols[] = ['Category', '', function ($r) { return $r['category']; }, 's', null];
}
if ($group_by || $by === 'period') {
    $cols[] = ['Courses', 'Courses included under the current filters', function ($r) { return $r['courses']; }, 'int', null];
}
$cols[] = [$by === 'question' ? 'Ratings' : 'Evaluations', $by === 'question' ? 'Students who rated this question' : 'Evaluations submitted in this period',
           function ($r) { return $r['responses']; }, 'int', 'responses'];
if ($by !== 'question' && $by !== 'period') {
    $cols[] = ['Eligible students', 'Students who can evaluate these courses today', function ($r) { return $r['eligible']; }, 'int', null];
    $cols[] = ['Response rate (%)', 'Evaluations ÷ eligible students', function ($r) { return $r['rate']; }, 'pct', 'rate'];
}
$cols[] = ['Average (1–' . RATING_MAX . ')', 'Mean of every rating given', function ($r) { return $r['visible'] ? $r['avg'] : null; }, 'dec', 'score'];
$cols[] = ['Score (%)', 'Average as a % of ' . RATING_MAX . '; below ' . LOW_SCORE_PCT . '% needs action', function ($r) { return $r['visible'] ? $r['score'] : null; }, 'pct', 'score'];
if ($by === 'period') {
    $cols[] = ['Change (points)', 'Score change since the semester before', function ($r) { return $r['change']; }, 'dec', 'change'];
}
if ($group_by) {
    $cols[] = ['Courses below ' . LOW_SCORE_PCT . '%', 'Courses needing action', function ($r) { return $r['low_courses']; }, 'int', null];
}
$cols[] = ['Status', '', 'ex_status_text', 's', null];

// ── Downloads ──────────────────────────────────────────────────────────────
$export = $_GET['export'] ?? '';
if ($export === 'csv' || $export === 'xlsx') {
    $main = [array_map(function ($c) { return $c[0]; }, $cols)];
    if ($by === 'question') {
        for ($k = 1; $k <= RATING_MAX; $k++) $main[0][] = "Rated $k (" . RATING_LABELS[$k] . ')';
    }
    foreach ($rows as $r) {
        $line = [];
        foreach ($cols as $c) {
            $line[] = ['v' => $c[2]($r), 't' => $c[3]];
        }
        if ($by === 'question') {
            foreach ($r['spread'] as $n) $line[] = ['v' => $r['visible'] ? $n : null, 't' => 'int'];
        }
        $main[] = $line;
    }
    $about = [
        ['Item', 'Value'],
        ['Report', 'Results Explorer — ' . $by_labels[$by]],
        ['Area', $page_heading],
        ['Period', $period_label],
        ['Level', $f['level_id'] > 0 ? ($levels[$f['level_id']] ?? '') : 'All levels'],
        ['Course type', ['' => 'All types', 'regular' => 'Regular courses', 'short' => 'Short courses & seminars'][$f['course_type']]],
        ['Lecturer', $lecturer_name ?? 'All lecturers'],
        ['Question', $question_text ?? 'All rating questions'],
        ['Search / flag', trim(($q !== '' ? "Search: $q " : '') . ($only_low ? 'Only below ' . LOW_SCORE_PCT . '%' : '')) ?: 'None'],
        ['Summary', $summary],
        ['Evaluations', ['v' => $total['responses'], 't' => 'int']],
        ['Average rating', ['v' => $total['visible'] ? $total['avg'] : null, 't' => 'dec']],
        ['Score (%)', ['v' => $total['visible'] ? $total['score'] : null, 't' => 'pct']],
        ['Courses below ' . LOW_SCORE_PCT . '%', ['v' => $total['low_courses'], 't' => 'int']],
        ['Downloaded', date('j M Y, H:i')],
        ['Downloaded by', ($_SESSION['full_name'] ?? '') . ' (' . (ROLE_NAMES[$role] ?? '') . ')'],
        ['Response rate', 'Evaluations divided by the students who can evaluate the course today.'],
        ['Average / score', 'Mean of every 1–' . RATING_MAX . ' rating; score is that average as a % of ' . RATING_MAX . '. Yes/no, number and written answers are not included.'],
        ['Blank averages', 'Hidden to protect anonymity until at least ' . MIN_RESPONSE_COUNT . ' students have responded.'],
    ];
    $sheets = [$by_labels[$by] => $main, 'About this report' => $about];
    if ($open !== null && $open['released']) {
        $comments = [['Question', 'Answer']];
        foreach ($open['questions'] as $oq) {
            if ($oq['type'] === 'text') {
                foreach ($oq['texts'] as $t) $comments[] = [$oq['text'], ['v' => $t, 't' => 's']];
            } elseif ($oq['type'] === 'yes_no') {
                $comments[] = [$oq['text'], $oq['yes'] . ' of ' . $oq['answered'] . ' said yes'];
            } else {
                $comments[] = [$oq['text'], 'Average ' . round($oq['sum'] / max(1, $oq['answered']), 1) . ' from ' . $oq['answered'] . ' answers'];
            }
        }
        if (count($comments) > 1) $sheets['Comments'] = $comments;
    }
    log_audit($conn, (int)$_SESSION['user_id'], 'REPORT_EXPORT', 'reports', 0, null,
        ['report' => 'explorer', 'view' => $view, 'id' => $id, 'by' => $by, 'format' => $export]);
    ces_export_send($export, ['results', $page_heading, $by_labels[$by], $period_label], $sheets);
}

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
.btn-out{background:#fff;color:#4c5bd4;border:1px solid #c7cffb;padding:7px 14px}
.btn-out:hover{background:#eef1ff}
.ex-chips{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
.ex-chip{display:inline-flex;gap:8px;align-items:center;background:#eef1ff;color:#2f3a8f;border-radius:16px;padding:5px 12px;font-size:13px}
.ex-chip a{color:#2f3a8f;text-decoration:none;font-weight:700}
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
.ex-tabs{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:14px}
.ex-tabs span.lbl{font-size:13px;color:#666;margin-right:4px}
.ex-tab{padding:6px 14px;border-radius:16px;font-size:13px;font-weight:600;text-decoration:none;color:#4c5bd4;background:#f1f3fd}
.ex-tab.on{background:#4c5bd4;color:#fff}
.ex-tablehead{display:flex;flex-wrap:wrap;justify-content:space-between;gap:10px;align-items:center}
.ex-dl{display:flex;gap:8px;align-items:center;font-size:13px;color:#666;margin-bottom:14px}
.ex-table-wrap{overflow-x:auto}
.ex-table{width:100%;border-collapse:collapse;font-size:14px;font-variant-numeric:tabular-nums}
.ex-table th{background:#f8f9fa;padding:11px 12px;text-align:left;font-weight:600;border-bottom:2px solid #e0e0e0;white-space:nowrap}
.ex-table th a{color:#333;text-decoration:none}
.ex-table th a:hover{color:#667eea}
.ex-table td{padding:11px 12px;border-bottom:1px solid #f0f0f0;vertical-align:middle}
.ex-table .n{text-align:right}
.ex-table tr.is-low td:first-child{box-shadow:inset 3px 0 0 #c0392b}
.ex-table a.drill{color:#4c5bd4;font-weight:600;text-decoration:none}
.ex-table a.drill:hover{text-decoration:underline}
.ex-bar{display:inline-block;width:60px;height:7px;background:#e9ecef;border-radius:4px;overflow:hidden;vertical-align:middle;margin-left:8px}
.ex-bar i{display:block;height:100%;background:#667eea}
.up{color:#1e7e34;font-weight:600}.down{color:#a12a1d;font-weight:600}
.pill{display:inline-block;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;white-space:nowrap}
.pill-ok{background:#d4edda;color:#155724}
.pill-low{background:#fdecea;color:#a12a1d}
.pill-hidden{background:#fff4dc;color:#8a5a00}
.pill-none{background:#eef0f4;color:#5b6170}
.spread{display:flex;height:14px;width:150px;border-radius:3px;overflow:hidden;background:#eef0f4}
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
    <h1 class="ex-title"><?php echo htmlspecialchars($page_heading); ?></h1>
    <div class="ex-period"><?php echo htmlspecialchars($period_label); ?></div>

    <form class="ex-card" method="GET" action="explore.php">
        <input type="hidden" name="view" value="<?php echo htmlspecialchars($view); ?>">
        <?php if ($id): ?><input type="hidden" name="id" value="<?php echo $id; ?>"><?php endif; ?>
        <input type="hidden" name="by" value="<?php echo htmlspecialchars($by); ?>">
        <?php if ($f['lecturer_id']): ?><input type="hidden" name="lecturer_id" value="<?php echo $f['lecturer_id']; ?>"><?php endif; ?>
        <?php if ($f['qid']): ?><input type="hidden" name="qid" value="<?php echo $f['qid']; ?>"><?php endif; ?>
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
            <?php if ($view !== 'course'): ?>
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
                <input id="f-q" type="search" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Search names">
            </div>
            <label class="ex-check"><input type="checkbox" name="flag" value="low" <?php echo $only_low ? 'checked' : ''; ?>> Only below <?php echo LOW_SCORE_PCT; ?>%</label>
            <div>
                <button type="submit" class="btn btn-primary">Apply</button>
                <a class="btn btn-link" href="explore.php?view=<?php echo urlencode($view); ?><?php echo $id ? '&id=' . $id : ''; ?>">Reset</a>
            </div>
        </div>
        <?php if ($lecturer_name || $question_text): ?>
            <div class="ex-chips">
                <?php if ($lecturer_name): ?>
                    <span class="ex-chip">Lecturer: <?php echo htmlspecialchars($lecturer_name); ?>
                        <a href="<?php echo htmlspecialchars(ex_url(['lecturer_id' => null])); ?>" title="Show all lecturers" aria-label="Remove lecturer filter">×</a></span>
                <?php endif; ?>
                <?php if ($question_text): ?>
                    <span class="ex-chip">Scores for one question: “<?php echo htmlspecialchars(mb_strimwidth($question_text, 0, 70, '…')); ?>”
                        <a href="<?php echo htmlspecialchars(ex_url(['qid' => null])); ?>" title="Show all questions" aria-label="Remove question filter">×</a></span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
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
                    <div class="ex-stat-v"><?php echo $total['rate'] === null ? '—' : number_format($total['rate'], 0) . '%'; ?></div>
                    <div class="ex-stat-l">Response rate (of <?php echo number_format($total['eligible']); ?> students)</div>
                </div>
            <?php else: ?>
                <div class="ex-stat" title="Courses included under the current filters.">
                    <div class="ex-stat-v"><?php echo number_format($total['courses']); ?></div>
                    <div class="ex-stat-l">Courses</div>
                </div>
            <?php endif; ?>
            <div class="ex-stat" title="Mean of every 1–5 rating given. Hidden below <?php echo MIN_RESPONSE_COUNT; ?> evaluations.">
                <div class="ex-stat-v <?php echo $total['low'] ? 'low' : ''; ?>"><?php echo $total['visible'] ? number_format($total['avg'], 2) : '—'; ?></div>
                <div class="ex-stat-l">Average rating (out of <?php echo RATING_MAX; ?>)</div>
            </div>
            <div class="ex-stat" title="Average as a percentage of the top rating. Below <?php echo LOW_SCORE_PCT; ?>% needs action.">
                <div class="ex-stat-v <?php echo $total['low'] ? 'low' : ''; ?>"><?php echo $total['visible'] ? number_format($total['score'], 0) . '%' : '—'; ?></div>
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
            <dt>Break down by</dt><dd>Choose how to split the results for the area you are looking at: by faculty or department, course, level, lecturer, question, or semester to see the trend over time.</dd>
            <dt>Evaluations</dt><dd>How many students submitted an evaluation in the chosen period. Each student counts once per course.</dd>
            <dt>Response rate</dt><dd>Evaluations divided by the students who can evaluate the course today (its class, department, the whole university, or a named attendee list for seminars).</dd>
            <dt>Average rating</dt><dd>The mean of every 1–<?php echo RATING_MAX; ?> rating students gave. Yes/no, number and written answers are not included. For a group, every rating counts equally, so larger courses weigh more.</dd>
            <dt>Score</dt><dd>The average shown as a percentage of the best possible rating. University policy treats anything below <?php echo LOW_SCORE_PCT; ?>% as needing corrective action.</dd>
            <dt>Lecturers</dt><dd>A course taught by two lecturers counts for both, so lecturer rows can add up to more than the total.</dd>
            <dt>Questions</dt><dd>Only courses with at least <?php echo MIN_RESPONSE_COUNT; ?> evaluations are included, so a small course cannot be singled out. Click a question to compare every course on it.</dd>
            <dt>Semesters (trend)</dt><dd>Shows each semester side by side and how much the score went up or down since the one before. It ignores the year and semester filters.</dd>
            <dt>Too few to show</dt><dd>To protect anonymity, averages appear only once at least <?php echo MIN_RESPONSE_COUNT; ?> students have responded. Written comments follow the same rule.</dd>
            <dt>Downloads</dt><dd>Excel and CSV downloads contain exactly what the table shows, with the same filters. The Excel file also explains the filters and terms on a second sheet.</dd>
        </dl>
    </details>

    <div class="ex-card">
        <div class="ex-tabs" role="navigation" aria-label="Break down by">
            <span class="lbl">Break down by:</span>
            <?php foreach ($by_options as $opt): ?>
                <a class="ex-tab <?php echo $opt === $by ? 'on' : ''; ?>" href="<?php echo htmlspecialchars(ex_url(['by' => $opt, 'sort' => null, 'dir' => null])); ?>"
                   <?php echo $opt === $by ? 'aria-current="page"' : ''; ?>><?php echo htmlspecialchars($by_labels[$opt]); ?></a>
            <?php endforeach; ?>
        </div>
        <div class="ex-dl">
            Download this table:
            <?php if (ces_export_xlsx_available()): ?>
                <a class="btn btn-out" href="<?php echo htmlspecialchars(ex_url(['export' => 'xlsx'])); ?>">Excel (.xlsx)</a>
            <?php endif; ?>
            <a class="btn btn-out" href="<?php echo htmlspecialchars(ex_url(['export' => 'csv'])); ?>">CSV</a>
        </div>

        <?php if ($by === 'question' && $view === 'course' && !$total['visible']): ?>
            <div class="ex-empty">Question results stay hidden until at least <?php echo MIN_RESPONSE_COUNT; ?> students respond (currently <?php echo $total['responses']; ?>).</div>
        <?php elseif (empty($rows)): ?>
            <div class="ex-empty"><?php echo ($q !== '' || $only_low) ? 'Nothing matches your search or filters.' : 'There is nothing to show for this period.'; ?></div>
        <?php else: ?>
            <div class="ex-table-wrap">
                <table class="ex-table">
                    <thead><tr>
                        <?php foreach ($cols as $c):
                            $num = $c[3] !== 's'; ?>
                            <th scope="col" class="<?php echo $num ? 'n' : ''; ?>" title="<?php echo htmlspecialchars($c[1]); ?>">
                                <?php if ($c[4] !== null):
                                    $next = ($sort === $c[4] && $dir === 'asc') ? 'desc' : 'asc';
                                    $arrow = $sort === $c[4] ? ($dir === 'asc' ? ' ▲' : ' ▼') : ''; ?>
                                    <a href="<?php echo htmlspecialchars(ex_url(['sort' => $c[4], 'dir' => $next])); ?>"><?php echo htmlspecialchars($c[0]) . $arrow; ?></a>
                                <?php else: ?>
                                    <?php echo htmlspecialchars($c[0]); ?>
                                <?php endif; ?>
                            </th>
                            <?php if ($by === 'question' && $c[4] === 'name'): ?>
                                <th scope="col" title="How the ratings were spread from 1 (red) to <?php echo RATING_MAX; ?> (green)">Spread</th>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr class="<?php echo $r['low'] ? 'is-low' : ''; ?>">
                            <?php foreach ($cols as $i => $c):
                                $v = $c[2]($r); ?>
                                <?php if ($i === 0): ?>
                                    <td><?php if (!empty($r['link'])): ?>
                                        <a class="drill" href="<?php echo htmlspecialchars(ex_url($r['link'] + ['q' => null, 'flag' => null, 'sort' => null, 'dir' => null])); ?>"><?php echo htmlspecialchars($v); ?></a>
                                    <?php else: echo htmlspecialchars($v); endif; ?></td>
                                    <?php if ($by === 'question'): ?>
                                        <td><?php if ($r['visible']): ?>
                                            <div class="spread" role="img" aria-label="<?php echo htmlspecialchars(implode(', ', array_map(function ($k, $n) { return "$n rated $k"; }, array_keys($r['spread']), $r['spread']))); ?>">
                                                <?php foreach ($r['spread'] as $k => $n): if (!$n) continue; ?>
                                                    <span class="s<?php echo $k; ?>" style="width:<?php echo round($n / $r['ratings'] * 100, 2); ?>%" title="<?php echo $n; ?> rated <?php echo $k; ?> (<?php echo RATING_LABELS[$k]; ?>)"></span>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>—<?php endif; ?></td>
                                    <?php endif; ?>
                                <?php elseif ($c[0] === 'Status'): ?>
                                    <td><?php
                                        $st = ex_status_text($r);
                                        $cls = ['No responses yet' => 'pill-none', 'Too few to show' => 'pill-hidden', 'Needs action' => 'pill-low', 'On track' => 'pill-ok'][$st];
                                        echo '<span class="pill ' . $cls . '">' . $st . '</span>'; ?></td>
                                <?php elseif ($c[3] === 's'): ?>
                                    <td><?php echo htmlspecialchars((string)$v); ?></td>
                                <?php elseif ($v === null): ?>
                                    <td class="n">—</td>
                                <?php elseif ($c[3] === 'pct'): ?>
                                    <td class="n"><?php echo number_format($v, 0); ?>%<?php if ($c[4] === 'rate'): ?><span class="ex-bar" aria-hidden="true"><i style="width:<?php echo min(100, round($v)); ?>%"></i></span><?php endif; ?></td>
                                <?php elseif ($c[4] === 'change'): ?>
                                    <td class="n <?php echo $v > 0 ? 'up' : ($v < 0 ? 'down' : ''); ?>"><?php echo ($v > 0 ? '▲ +' : ($v < 0 ? '▼ ' : '')) . number_format($v, 1); ?></td>
                                <?php elseif ($c[3] === 'dec'): ?>
                                    <td class="n"><?php echo number_format($v, 2); ?></td>
                                <?php else: ?>
                                    <td class="n"><?php echo number_format($v); ?></td>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($by === 'org' && $no_faculties && $view === 'institution'): ?>
                <p class="ex-foot" style="margin:12px 0 0">No faculties have been set up yet, so departments are listed directly.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php if ($open !== null) { ces_render_open_answers($open, 'Student comments and other answers'); echo '<div style="height:18px"></div>'; } ?>

    <?php if (empty($check_issues)): ?>
        <p class="ex-foot">✓ Totals on this page were re-counted directly from the database and match.</p>
    <?php else: ?>
        <p class="ex-foot bad">⚠ Figures on this page did not match a direct recount: <?php echo htmlspecialchars(implode(' ', $check_issues)); ?> Please report this to the system administrator.</p>
    <?php endif; ?>
</div>
<?php require_once '../includes/footer.php'; ?>
