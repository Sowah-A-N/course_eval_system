<?php
/**
 * "This report has moved" notice for report pages replaced by the Results
 * Explorer (3.4b). The link carries the page's current selection (course,
 * department, year, semester, level) so the explorer opens on the same view.
 *
 * @param array $extra extra explorer parameters for this page, e.g. ['by' => 'question']
 */
function ces_explorer_notice(array $extra = [])
{
    $p = [];
    $course = (int)($_GET['course_id'] ?? 0);
    $dept = (int)($_GET['department_id'] ?? 0);
    if ($course > 0) {
        $p['view'] = 'course';
        $p['id'] = $course;
    } elseif ($dept > 0) {
        $p['view'] = 'department';
        $p['id'] = $dept;
    }
    $year = (int)($_GET['year_id'] ?? $_GET['academic_year_id'] ?? 0);
    if ($year > 0) $p['year_id'] = $year;
    $sem = (int)($_GET['semester_id'] ?? 0);
    if ($sem > 0) $p['semester_id'] = $sem;
    $level = (int)($_GET['level_id'] ?? 0);
    if ($level > 0) $p['level_id'] = $level;
    $p = array_merge($p, $extra);
    $url = '../../reports/explore.php' . ($p ? '?' . http_build_query($p) : '');
    ?>
    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;background:#eef1ff;border:1px solid #c7cffb;color:#2f3a8f;padding:14px 18px;border-radius:8px;margin-bottom:18px;font-size:14px;line-height:1.5">
        <span><strong>These results are now in the Results Explorer.</strong> It shows the same figures with drilldowns, sorting and Excel/CSV downloads. This page will be retired soon.</span>
        <a href="<?php echo htmlspecialchars($url); ?>" style="background:#4c5bd4;color:#fff;padding:8px 16px;border-radius:5px;text-decoration:none;font-weight:600;white-space:nowrap">Open in Results Explorer →</a>
    </div>
    <?php
}
