<?php
/**
 * Shared report metrics (feature 3.4).
 *
 * Every number on the Results Explorer comes from here. Course figures are
 * fetched once, then added up to department, faculty and institution level in
 * PHP — so a parent's totals are always exactly the sum of its children.
 *
 * Definitions (also shown to users in plain English):
 *   responses     — evaluations submitted for the course in the period
 *   eligible      — students currently able to evaluate it (audience/roster aware)
 *   response rate — responses ÷ eligible
 *   average       — mean of every 1–5 rating given (rating questions only)
 *   score         — average as a % of the 5-point maximum; below LOW_SCORE_PCT = needs action
 * An average/score is hidden when fewer than MIN_RESPONSE_COUNT responses exist.
 */

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/eligibility.php';

/** Read the period/level/type filters from the query string (defaults to the active period). */
function ces_metrics_filters($conn)
{
    $active = mysqli_fetch_assoc(mysqli_query($conn, "SELECT academic_year_id, semester_id FROM view_active_period LIMIT 1")) ?: [];
    $f = [
        'year_id'     => isset($_GET['year_id']) ? (int)$_GET['year_id'] : (int)($active['academic_year_id'] ?? 0),
        'semester_id' => isset($_GET['semester_id']) ? (int)$_GET['semester_id'] : (int)($active['semester_id'] ?? 0),
        'level_id'    => (int)($_GET['level_id'] ?? 0),
        'course_type' => in_array($_GET['course_type'] ?? '', ['regular', 'short'], true) ? $_GET['course_type'] : '',
        // Focus filters: one lecturer's courses / scores on one question only.
        'lecturer_id' => (int)($_GET['lecturer_id'] ?? 0),
        'qid'         => (int)($_GET['qid'] ?? 0),
    ];
    // A semester belongs to one academic year; ignore a mismatched pair.
    if ($f['semester_id'] > 0) {
        $stmt = mysqli_prepare($conn, "SELECT academic_year_id FROM semesters WHERE semester_id = ?");
        mysqli_stmt_bind_param($stmt, "i", $f['semester_id']);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$row || ($f['year_id'] > 0 && (int)$row[0] !== $f['year_id'])) {
            $f['semester_id'] = 0;
        }
    }
    return $f;
}

/**
 * What the signed-in user may see.
 * Returns ['top' => 'institution'|'department'|'mine', 'where' => SQL on courses c / department d, 'types', 'params'].
 */
function ces_metrics_scope($conn)
{
    $role = (int)($_SESSION['role_id'] ?? 0);
    $uid  = (int)($_SESSION['user_id'] ?? 0);
    if (in_array($role, [ROLE_ADMIN, ROLE_QUALITY, ROLE_PROVOST, ROLE_VC], true)) {
        return ['top' => 'institution', 'where' => '1=1', 'types' => '', 'params' => []];
    }
    if ($role === ROLE_DEAN) {
        return ['top' => 'institution',
                'where' => 'd.faculty_id IN (SELECT f.t_id FROM faculties f WHERE f.dean_user_id = ?)',
                'types' => 'i', 'params' => [$uid]];
    }
    if ($role === ROLE_HOD) {
        return ['top' => 'department', 'where' => 'c.department_id = ?',
                'types' => 'i', 'params' => [(int)($_SESSION['department_id'] ?? 0)]];
    }
    if ($role === ROLE_ADVISOR) {
        return ['top' => 'mine',
                'where' => 'c.id IN (SELECT cl.course_id FROM course_lecturers cl WHERE cl.lecturer_user_id = ? AND cl.is_active = 1)',
                'types' => 'i', 'params' => [$uid]];
    }
    return null;
}

/** Period condition on an evaluations alias, plus its bind values. */
function ces_metrics_period_sql($f, $e = 'e')
{
    $sql = '';
    $types = '';
    $params = [];
    if ($f['year_id'] > 0) {
        $sql .= " AND {$e}.academic_year_id = ?";
        $types .= 'i';
        $params[] = $f['year_id'];
    }
    if ($f['semester_id'] > 0) {
        $sql .= " AND {$e}.semester_id = ?";
        $types .= 'i';
        $params[] = $f['semester_id'];
    }
    return [$sql, $types, $params];
}

/**
 * Per-course figures for every course the user may see under the filters.
 * A course is listed when it was evaluated in the period, or when it is
 * scheduled for the selected semester (so un-evaluated courses show as gaps).
 */
function ces_metrics_courses($conn, $f, $scope)
{
    [$p_sql, $p_types, $p_params] = ces_metrics_period_sql($f);

    $where = $scope['where'];
    $types = $scope['types'];
    $params = $scope['params'];
    if ($f['level_id'] > 0) {
        $where .= ' AND c.level_id = ?';
        $types .= 'i';
        $params[] = $f['level_id'];
    }
    if ($f['course_type'] !== '') {
        $where .= ' AND c.course_type = ?';
        $types .= 's';
        $params[] = $f['course_type'];
    }
    if ($f['lecturer_id'] > 0) {
        [$l_sql, $l_types, $l_params] = ces_metrics_lecturer_sql($f);
        $where .= " AND c.id IN (SELECT cl.course_id FROM course_lecturers cl WHERE cl.lecturer_user_id = ? $l_sql)";
        $types .= 'i' . $l_types;
        $params = array_merge($params, [$f['lecturer_id']], $l_params);
    }
    // Question focus: count only ratings for that one question.
    $q_sql = $f['qid'] > 0 ? ' AND r.question_id = ?' : '';
    $q_types = $f['qid'] > 0 ? 'i' : '';
    $q_params = $f['qid'] > 0 ? [$f['qid']] : [];
    // Scheduled-for-this-semester test (courses.semester_id holds the semester number).
    $sched = '1=1';
    $sched_types = '';
    $sched_params = [];
    if ($f['semester_id'] > 0) {
        $sched = 'c.semester_id = (SELECT s.semester_value FROM semesters s WHERE s.semester_id = ?)';
        $sched_types = 'i';
        $sched_params = [$f['semester_id']];
    }

    $sql = "SELECT c.id, c.course_code, c.name, c.department_id, c.level_id, c.course_type,
                   COALESCE(d.faculty_id, 0) AS faculty_id,
                   " . ces_course_denominator_sql('c') . " AS eligible,
                   COALESCE(ev.n, 0) AS responses,
                   COALESCE(rt.n, 0) AS ratings,
                   COALESCE(rt.s, 0) AS rating_sum
            FROM courses c
            JOIN department d ON d.t_id = c.department_id
            LEFT JOIN (SELECT e.course_id, COUNT(*) AS n FROM evaluations e
                       WHERE e.scope = 'course' $p_sql GROUP BY e.course_id) ev ON ev.course_id = c.id
            LEFT JOIN (SELECT e.course_id, COUNT(r.id) AS n, SUM(r.response_value) AS s
                       FROM responses r
                       JOIN evaluations e ON e.evaluation_id = r.evaluation_id
                       JOIN evaluation_questions eq ON eq.question_id = r.question_id
                       WHERE e.scope = 'course' AND eq.scope = 'course' AND eq.answer_type = 'rating' $p_sql $q_sql
                       GROUP BY e.course_id) rt ON rt.course_id = c.id
            WHERE ($where) AND (ev.n > 0 OR $sched)
            ORDER BY c.course_code";
    $all_types = $p_types . $p_types . $q_types . $types . $sched_types;
    $all_params = array_merge($p_params, $p_params, $q_params, $params, $sched_params);

    $rows = [];
    $stmt = mysqli_prepare($conn, $sql);
    if ($stmt === false) {
        return $rows;
    }
    if ($all_params) {
        mysqli_stmt_bind_param($stmt, $all_types, ...$all_params);
    }
    if (mysqli_stmt_execute($stmt)) {
        $res = mysqli_stmt_get_result($stmt);
        while ($r = mysqli_fetch_assoc($res)) {
            foreach (['id', 'department_id', 'level_id', 'faculty_id', 'eligible', 'responses', 'ratings', 'rating_sum'] as $k) {
                $r[$k] = (int)$r[$k];
            }
            $rows[$r['id']] = $r;
        }
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

/** Turn raw totals into the displayed metrics. */
function ces_metrics_finish(array $n)
{
    $n['rate'] = $n['eligible'] > 0 ? $n['responses'] / $n['eligible'] * 100 : null;
    $n['visible'] = $n['responses'] >= MIN_RESPONSE_COUNT && $n['ratings'] > 0;
    $n['avg'] = $n['visible'] ? $n['rating_sum'] / $n['ratings'] : null;
    $n['score'] = $n['avg'] !== null ? $n['avg'] / RATING_MAX * 100 : null;
    $n['low'] = $n['score'] !== null && $n['score'] < LOW_SCORE_PCT;
    return $n;
}

/** Add course rows into groups keyed by $key (department_id / faculty_id), or one group when $key is null. */
function ces_metrics_rollup(array $courses, $key = null)
{
    $groups = [];
    foreach ($courses as $c) {
        $g = $key === null ? 0 : $c[$key];
        if (!isset($groups[$g])) {
            $groups[$g] = ['id' => $g, 'courses' => 0, 'low_courses' => 0, 'eligible' => 0, 'responses' => 0, 'ratings' => 0, 'rating_sum' => 0];
        }
        $groups[$g]['courses']++;
        $groups[$g]['eligible'] += $c['eligible'];
        $groups[$g]['responses'] += $c['responses'];
        $groups[$g]['ratings'] += $c['ratings'];
        $groups[$g]['rating_sum'] += $c['rating_sum'];
        if (ces_metrics_finish($c)['low']) {
            $groups[$g]['low_courses']++;
        }
    }
    return array_map('ces_metrics_finish', $groups);
}

/** Course-assignment period condition on course_lecturers cl (matches the selected period, if any). */
function ces_metrics_lecturer_sql($f)
{
    $sql = ' AND cl.is_active = 1';
    $types = '';
    $params = [];
    if ($f['year_id'] > 0) {
        $sql .= ' AND cl.academic_year_id = ?';
        $types .= 'i';
        $params[] = $f['year_id'];
    }
    if ($f['semester_id'] > 0) {
        $sql .= ' AND cl.semester_id = ?';
        $types .= 'i';
        $params[] = $f['semester_id'];
    }
    return [$sql, $types, $params];
}

/** "?, ?, ?" placeholders plus types for a list of ids. */
function ces_metrics_in(array $ids)
{
    return [implode(',', array_fill(0, count($ids), '?')), str_repeat('i', count($ids))];
}

/**
 * Group courses by lecturer. A course taught by two lecturers counts for each,
 * so lecturer rows can add up to more than the total. Courses with no lecturer
 * assigned fall under id 0.
 */
function ces_metrics_by_lecturer($conn, array $courses, $f)
{
    if (empty($courses)) {
        return [];
    }
    [$l_sql, $l_types, $l_params] = ces_metrics_lecturer_sql($f);
    [$in, $in_types] = ces_metrics_in(array_keys($courses));
    $stmt = mysqli_prepare($conn,
        "SELECT DISTINCT cl.course_id, cl.lecturer_user_id,
                TRIM(CONCAT(COALESCE(u.f_name, ''), ' ', COALESCE(u.l_name, ''))) AS name
         FROM course_lecturers cl JOIN user_details u ON u.user_id = cl.lecturer_user_id
         WHERE cl.course_id IN ($in) $l_sql");
    $params = array_merge(array_keys($courses), $l_params);
    mysqli_stmt_bind_param($stmt, $in_types . $l_types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $taught = [];
    $names = [0 => 'No lecturer assigned'];
    while ($r = mysqli_fetch_assoc($res)) {
        $taught[(int)$r['course_id']][] = (int)$r['lecturer_user_id'];
        $names[(int)$r['lecturer_user_id']] = $r['name'] !== '' ? $r['name'] : 'Lecturer #' . $r['lecturer_user_id'];
    }
    mysqli_stmt_close($stmt);

    $expanded = [];
    foreach ($courses as $c) {
        foreach ($taught[$c['id']] ?? [0] as $lid) {
            $c['lecturer_id'] = $lid;
            $expanded[] = $c;
        }
    }
    $groups = ces_metrics_rollup($expanded, 'lecturer_id');
    foreach ($groups as $lid => &$g) {
        $g['name'] = $names[$lid];
    }
    unset($g);
    return $groups;
}

/** Per-question figures across a set of courses in the period (rating questions only), with the 1–5 spread. */
function ces_metrics_questions($conn, array $course_ids, $f)
{
    if (empty($course_ids)) {
        return [];
    }
    [$p_sql, $p_types, $p_params] = ces_metrics_period_sql($f);
    [$in, $in_types] = ces_metrics_in($course_ids);
    $sql = "SELECT eq.question_id, eq.question_text, eq.category, r.response_value AS v, COUNT(*) AS n
            FROM responses r
            JOIN evaluations e ON e.evaluation_id = r.evaluation_id
            JOIN evaluation_questions eq ON eq.question_id = r.question_id
            WHERE e.course_id IN ($in) AND e.scope = 'course' AND eq.scope = 'course' AND eq.answer_type = 'rating' $p_sql
            GROUP BY eq.question_id, eq.question_text, eq.category, eq.display_order, r.response_value
            ORDER BY eq.display_order, eq.question_id";
    $stmt = mysqli_prepare($conn, $sql);
    $params = array_merge($course_ids, $p_params);
    mysqli_stmt_bind_param($stmt, $in_types . $p_types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $qs = [];
    while ($r = mysqli_fetch_assoc($res)) {
        $qid = (int)$r['question_id'];
        if (!isset($qs[$qid])) {
            $qs[$qid] = ['id' => $qid, 'name' => $r['question_text'], 'category' => $r['category'],
                         'spread' => array_fill(1, RATING_MAX, 0), 'ratings' => 0, 'rating_sum' => 0];
        }
        $v = (int)$r['v'];
        $n = (int)$r['n'];
        if ($v >= 1 && $v <= RATING_MAX) {
            $qs[$qid]['spread'][$v] += $n;
        }
        $qs[$qid]['ratings'] += $n;
        $qs[$qid]['rating_sum'] += $v * $n;
    }
    mysqli_stmt_close($stmt);
    foreach ($qs as &$q) {
        // Each evaluation rates a question at most once, so ratings = responses here.
        $q['responses'] = $q['ratings'];
        $q['visible'] = $q['ratings'] >= MIN_RESPONSE_COUNT;
        $q['avg'] = $q['visible'] ? $q['rating_sum'] / $q['ratings'] : null;
        $q['score'] = $q['avg'] !== null ? $q['avg'] / RATING_MAX * 100 : null;
        $q['low'] = $q['score'] !== null && $q['score'] < LOW_SCORE_PCT;
    }
    unset($q);
    return $qs;
}

/**
 * Semester-by-semester figures for a set of courses (ignores the period filter),
 * newest first, each with the change in score since the semester before it.
 */
function ces_metrics_periods($conn, array $course_ids, $f)
{
    if (empty($course_ids)) {
        return [];
    }
    [$in, $in_types] = ces_metrics_in($course_ids);
    $q_sql = $f['qid'] > 0 ? ' AND r.question_id = ?' : '';
    $sql = "SELECT s.semester_id, s.semester_name, ay.academic_year_id, ay.year_label, ay.start_year, s.semester_value,
                   COUNT(DISTINCT e.course_id) AS courses,
                   COUNT(DISTINCT e.evaluation_id) AS responses,
                   (SELECT COUNT(r.id) FROM responses r
                      JOIN evaluations e2 ON e2.evaluation_id = r.evaluation_id
                      JOIN evaluation_questions eq ON eq.question_id = r.question_id
                     WHERE e2.semester_id = s.semester_id AND e2.academic_year_id = ay.academic_year_id
                       AND e2.scope = 'course' AND eq.scope = 'course' AND eq.answer_type = 'rating'
                       AND e2.course_id IN ($in) $q_sql) AS ratings,
                   (SELECT COALESCE(SUM(r.response_value), 0) FROM responses r
                      JOIN evaluations e2 ON e2.evaluation_id = r.evaluation_id
                      JOIN evaluation_questions eq ON eq.question_id = r.question_id
                     WHERE e2.semester_id = s.semester_id AND e2.academic_year_id = ay.academic_year_id
                       AND e2.scope = 'course' AND eq.scope = 'course' AND eq.answer_type = 'rating'
                       AND e2.course_id IN ($in) $q_sql) AS rating_sum
            FROM evaluations e
            JOIN semesters s ON s.semester_id = e.semester_id
            JOIN academic_year ay ON ay.academic_year_id = e.academic_year_id
            WHERE e.scope = 'course' AND e.course_id IN ($in)
            GROUP BY s.semester_id, s.semester_name, ay.academic_year_id, ay.year_label, ay.start_year, s.semester_value
            ORDER BY ay.start_year, s.semester_value";
    $q_params = $f['qid'] > 0 ? [$f['qid']] : [];
    $q_types = $f['qid'] > 0 ? 'i' : '';
    $params = array_merge($course_ids, $q_params, $course_ids, $q_params, $course_ids);
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, $in_types . $q_types . $in_types . $q_types . $in_types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    $prev = null;
    while ($r = mysqli_fetch_assoc($res)) {
        $n = ces_metrics_finish([
            'id' => (int)$r['semester_id'], 'year_id' => (int)$r['academic_year_id'],
            'name' => $r['semester_name'] . ' semester, ' . $r['year_label'],
            'courses' => (int)$r['courses'], 'low_courses' => 0, 'eligible' => 0,
            'responses' => (int)$r['responses'], 'ratings' => (int)$r['ratings'], 'rating_sum' => (int)$r['rating_sum'],
        ]);
        $n['order'] = count($rows);
        $n['change'] = ($n['score'] !== null && $prev !== null && $prev['score'] !== null) ? $n['score'] - $prev['score'] : null;
        $rows[] = $n;
        $prev = $n;
    }
    mysqli_stmt_close($stmt);
    return array_reverse($rows);
}

/**
 * Consistency check: recount responses and ratings straight from the database
 * for the same courses and period, and compare with the rolled-up totals.
 * Returns a list of mismatch messages (empty = all figures agree).
 */
function ces_metrics_check($conn, array $courses, array $total, $f)
{
    if (empty($courses)) {
        return [];
    }
    [$p_sql, $p_types, $p_params] = ces_metrics_period_sql($f);
    $ids = array_keys($courses);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $issues = [];

    $stmt = mysqli_prepare($conn, "SELECT COUNT(*) FROM evaluations e WHERE e.scope = 'course' AND e.course_id IN ($in) $p_sql");
    $params = array_merge($ids, $p_params);
    mysqli_stmt_bind_param($stmt, str_repeat('i', count($ids)) . $p_types, ...$params);
    mysqli_stmt_execute($stmt);
    $direct = (int)mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];
    mysqli_stmt_close($stmt);
    if ($direct !== $total['responses']) {
        $issues[] = "Responses: page shows {$total['responses']}, database has $direct.";
    }

    $stmt = mysqli_prepare($conn,
        "SELECT COUNT(r.id), COALESCE(SUM(r.response_value), 0) FROM responses r
         JOIN evaluations e ON e.evaluation_id = r.evaluation_id
         JOIN evaluation_questions eq ON eq.question_id = r.question_id
         WHERE e.scope = 'course' AND eq.scope = 'course' AND eq.answer_type = 'rating' AND e.course_id IN ($in) $p_sql"
        . ($f['qid'] > 0 ? ' AND r.question_id = ?' : ''));
    if ($f['qid'] > 0) {
        $params[] = $f['qid'];
        $p_types .= 'i';
    }
    mysqli_stmt_bind_param($stmt, str_repeat('i', count($ids)) . $p_types, ...$params);
    mysqli_stmt_execute($stmt);
    [$n, $s] = mysqli_fetch_row(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ((int)$n !== $total['ratings'] || (int)$s !== $total['rating_sum']) {
        $issues[] = "Ratings: page shows {$total['ratings']}, database has $n.";
    }
    return $issues;
}
