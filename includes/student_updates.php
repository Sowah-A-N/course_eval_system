<?php
/**
 * Updates to students through the class advisor (feature 3.7, ISO policy item 11).
 *
 * The HOD writes a "you said, we did" update for a semester and picks the
 * classes it goes to. Each class's advisor (CLA) shares it with the class and
 * marks it as shared; only then do the students of that class see it.
 *
 * A class's advisor is classes.advisor_user_id when set; otherwise the
 * advisor(s) assigned to the class's department + level in advisor_levels.
 */

require_once __DIR__ . '/corrective.php';

/** SQL: is user ? the advisor of classes row `$cl`? (binds the user id twice) */
function ces_su_advisor_sql($cl = 'cl')
{
    return "({$cl}.advisor_user_id = ? OR ({$cl}.advisor_user_id IS NULL AND EXISTS (
                SELECT 1 FROM advisor_levels al WHERE al.advisor_id = ?
                  AND al.level_id = {$cl}.level_id AND al.department_id = {$cl}.department_id)))";
}

/** Which updates the user may see: SQL on student_updates su + department d. Returns [where, types, params]. */
function ces_su_scope()
{
    $role = (int)($_SESSION['role_id'] ?? 0);
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (in_array($role, [ROLE_ADMIN, ROLE_QUALITY, ROLE_PROVOST, ROLE_VC], true)) {
        return ['1=1', '', []];
    }
    if ($role === ROLE_DEAN) {
        return ['d.faculty_id IN (SELECT f.t_id FROM faculties f WHERE f.dean_user_id = ?)', 'i', [$uid]];
    }
    if ($role === ROLE_HOD) {
        return ['su.department_id = ?', 'i', [(int)($_SESSION['department_id'] ?? 0)]];
    }
    if ($role === ROLE_ADVISOR) {
        return ['EXISTS (SELECT 1 FROM student_update_classes x JOIN classes cl ON cl.t_id = x.class_id
                         WHERE x.update_id = su.update_id AND ' . ces_su_advisor_sql() . ')', 'ii', [$uid, $uid]];
    }
    return ['1=0', '', []];
}

/** Updates visible to the user (newest first), each with 'classes' and 'car_ids'. */
function ces_su_list($conn, $extra = '', $extra_types = '', array $extra_params = [])
{
    [$where, $types, $params] = ces_su_scope();
    $stmt = mysqli_prepare($conn,
        "SELECT su.*, d.dep_name, ay.year_label, s.semester_name,
                TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) AS author
         FROM student_updates su
         JOIN department d ON d.t_id = su.department_id
         JOIN academic_year ay ON ay.academic_year_id = su.academic_year_id
         JOIN semesters s ON s.semester_id = su.semester_id
         LEFT JOIN user_details u ON u.user_id = su.created_by
         WHERE ($where) $extra
         ORDER BY ay.start_year DESC, s.semester_value DESC, su.update_id DESC");
    $all = array_merge($params, $extra_params);
    if ($all) {
        mysqli_stmt_bind_param($stmt, $types . $extra_types, ...$all);
    }
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $rows = [];
    while ($r = mysqli_fetch_assoc($res)) {
        $r['classes'] = [];
        $r['car_ids'] = [];
        $rows[(int)$r['update_id']] = $r;
    }
    mysqli_stmt_close($stmt);
    if (!$rows) {
        return $rows;
    }
    [$in, $in_types] = ces_metrics_in(array_keys($rows));
    $ids = array_keys($rows);
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $stmt = mysqli_prepare($conn,
        "SELECT x.*, cl.class_name, " . ces_su_advisor_sql() . " AS is_mine,
                TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) AS shared_by_name
         FROM student_update_classes x JOIN classes cl ON cl.t_id = x.class_id
         LEFT JOIN user_details u ON u.user_id = x.shared_by
         WHERE x.update_id IN ($in) ORDER BY cl.class_name");
    $p = array_merge([$uid, $uid], $ids);
    mysqli_stmt_bind_param($stmt, 'ii' . $in_types, ...$p);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($r = mysqli_fetch_assoc($res)) {
        $r['is_mine'] = (bool)$r['is_mine'];
        $rows[(int)$r['update_id']]['classes'][(int)$r['class_id']] = $r;
    }
    mysqli_stmt_close($stmt);
    $stmt = mysqli_prepare($conn, "SELECT update_id, car_id FROM student_update_actions WHERE update_id IN ($in)");
    mysqli_stmt_bind_param($stmt, $in_types, ...$ids);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($r = mysqli_fetch_row($res)) {
        $rows[(int)$r[0]]['car_ids'][] = (int)$r[1];
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

/** One update the user may see, or null. */
function ces_su_load($conn, $update_id)
{
    $rows = ces_su_list($conn, 'AND su.update_id = ?', 'i', [(int)$update_id]);
    return $rows ? reset($rows) : null;
}

/** True once any class has shared the update (its text is then frozen). */
function ces_su_any_shared(array $u)
{
    foreach ($u['classes'] as $c) {
        if ($c['status'] === 'shared') {
            return true;
        }
    }
    return false;
}

/** Classes of a department with their advisor names, for the HOD's picker. */
function ces_su_department_classes($conn, $department_id)
{
    $stmt = mysqli_prepare($conn,
        "SELECT cl.t_id, cl.class_name, cl.level_id, l.level_name,
                COALESCE(
                  (SELECT TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) FROM user_details u WHERE u.user_id = cl.advisor_user_id),
                  (SELECT GROUP_CONCAT(TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) SEPARATOR ', ')
                     FROM advisor_levels al JOIN user_details u ON u.user_id = al.advisor_id
                    WHERE al.level_id = cl.level_id AND al.department_id = cl.department_id)
                ) AS advisor_names
         FROM classes cl LEFT JOIN level l ON l.t_id = cl.level_id
         WHERE cl.department_id = ? ORDER BY l.level_number, cl.class_name");
    mysqli_stmt_bind_param($stmt, 'i', $department_id);
    mysqli_stmt_execute($stmt);
    $rows = [];
    foreach (mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC) as $r) {
        $rows[(int)$r['t_id']] = $r;
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

/** Advisors (user_id, name, email) of the given classes, for notifications. */
function ces_su_class_advisors($conn, array $class_ids)
{
    if (!$class_ids) {
        return [];
    }
    [$in, $in_types] = ces_metrics_in($class_ids);
    $stmt = mysqli_prepare($conn,
        "SELECT DISTINCT u.user_id, u.email, TRIM(CONCAT(COALESCE(u.f_name,''),' ',COALESCE(u.l_name,''))) AS name
         FROM classes cl
         JOIN user_details u ON (u.user_id = cl.advisor_user_id
              OR (cl.advisor_user_id IS NULL AND u.user_id IN (SELECT al.advisor_id FROM advisor_levels al
                                                              WHERE al.level_id = cl.level_id AND al.department_id = cl.department_id)))
         WHERE cl.t_id IN ($in) AND u.is_active = 1");
    mysqli_stmt_bind_param($stmt, $in_types, ...$class_ids);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

/** Shared updates for a student's class, newest first. */
function ces_su_for_student($conn, $user_id, $limit = 0)
{
    $sql = "SELECT su.update_id, su.title, su.body, x.shared_at, ay.year_label, s.semester_name
            FROM user_details me
            JOIN student_update_classes x ON x.class_id = me.class_id AND x.status = 'shared'
            JOIN student_updates su ON su.update_id = x.update_id
            JOIN academic_year ay ON ay.academic_year_id = su.academic_year_id
            JOIN semesters s ON s.semester_id = su.semester_id
            WHERE me.user_id = ?
            ORDER BY x.shared_at DESC" . ($limit > 0 ? ' LIMIT ' . (int)$limit : '');
    $stmt = mysqli_prepare($conn, $sql);
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $rows = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    mysqli_stmt_close($stmt);
    return $rows;
}

/** Number of classes waiting for this advisor to share an update. */
function ces_su_pending_for_advisor($conn, $uid)
{
    $stmt = mysqli_prepare($conn, "SELECT COUNT(*) FROM student_update_classes x JOIN classes cl ON cl.t_id = x.class_id
                                   WHERE x.status = 'pending' AND " . ces_su_advisor_sql());
    mysqli_stmt_bind_param($stmt, 'ii', $uid, $uid);
    mysqli_stmt_execute($stmt);
    $n = (int)mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];
    mysqli_stmt_close($stmt);
    return $n;
}

/** Corrective actions in the HOD's department not yet reported to students in any update. */
function ces_su_unreported_cars($conn)
{
    return ces_car_list($conn, 'AND NOT EXISTS (SELECT 1 FROM student_update_actions a WHERE a.car_id = ca.car_id)');
}

/** "3 of 4 classes" style share summary pill. */
function ces_su_share_pill(array $u)
{
    $n = count($u['classes']);
    $shared = count(array_filter($u['classes'], function ($c) {
        return $c['status'] === 'shared';
    }));
    $cls = $shared === $n && $n > 0 ? 'car-closed' : ($shared > 0 ? 'car-awaiting_verification' : 'car-in_progress');
    return '<span class="car-pill ' . $cls . '">Shared with ' . $shared . ' of ' . $n . ' class' . ($n === 1 ? '' : 'es') . '</span>';
}
