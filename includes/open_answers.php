<?php
/**
 * Non-rating answers in reports (feature 3.3).
 *
 * Summarises number, yes/no and written answers for a group of evaluations
 * (one course, or the services evaluation for a period). Nothing is released
 * until the group has COMMENT_RELEASE_MIN evaluations. Written answers come
 * back in random order with no dates or ids, so a comment can't be matched to
 * the same student's other answers.
 */

/**
 * @param mysqli $conn
 * @param string $where        condition on `evaluations e` (no leading AND)
 * @param string $types        bind types for $params
 * @param array  $params       bind values for $where
 * @param array  $exclude_keys question_key values to leave out (shown elsewhere)
 * @return array ['evaluations' => int, 'released' => bool, 'questions' => [...]]
 */
function ces_open_answers($conn, $where, $types, array $params, array $exclude_keys = [])
{
    $out = ['evaluations' => 0, 'released' => false, 'questions' => []];

    $rows = ces_open_answers_query($conn, "SELECT COUNT(*) AS n FROM evaluations e WHERE $where", $types, $params);
    $out['evaluations'] = $rows ? (int)$rows[0]['n'] : 0;
    $out['released'] = $out['evaluations'] >= COMMENT_RELEASE_MIN;
    if (!$out['released']) {
        return $out;
    }

    $rows = ces_open_answers_query($conn,
        "SELECT eq.question_id, eq.question_text, eq.answer_type, eq.question_key,
                ra.answer_number, ra.answer_text
         FROM response_answers ra
         JOIN evaluations e ON e.evaluation_id = ra.evaluation_id
         JOIN evaluation_questions eq ON eq.question_id = ra.question_id
         WHERE $where
         ORDER BY eq.display_order, eq.question_id",
        $types, $params);

    foreach ($rows as $r) {
        if ($r['question_key'] !== null && in_array($r['question_key'], $exclude_keys, true)) {
            continue;
        }
        $qid = (int)$r['question_id'];
        if (!isset($out['questions'][$qid])) {
            $out['questions'][$qid] = [
                'text' => $r['question_text'], 'type' => $r['answer_type'],
                'answered' => 0, 'yes' => 0, 'sum' => 0, 'texts' => [],
            ];
        }
        $q = &$out['questions'][$qid];
        $q['answered']++;
        if ($r['answer_type'] === 'text') {
            $q['texts'][] = $r['answer_text'];
        } elseif ($r['answer_type'] === 'yes_no') {
            $q['yes'] += (int)$r['answer_number'];
        } else {
            $q['sum'] += (int)$r['answer_number'];
        }
        unset($q);
    }
    foreach ($out['questions'] as &$q) {
        shuffle($q['texts']);
    }
    unset($q);
    return $out;
}

function ces_open_answers_query($conn, $sql, $types, array $params)
{
    $rows = [];
    $stmt = mysqli_prepare($conn, $sql);
    if ($stmt === false) {
        return $rows;
    }
    if ($params) {
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    if (mysqli_stmt_execute($stmt)) {
        $res = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($res)) {
            $rows[] = $row;
        }
    }
    mysqli_stmt_close($stmt);
    return $rows;
}

/**
 * Render a summary from ces_open_answers() as a self-contained block.
 */
function ces_render_open_answers(array $summary, $title = 'Comments and other answers')
{
    static $styled = false;
    if (!$styled) {
        $styled = true;
        echo '<style>
.oa-block{background:#fff;border-radius:8px;box-shadow:0 2px 8px rgba(0,0,0,.1);padding:22px;margin-top:20px}
.oa-block h3{margin:0 0 4px;font-size:17px;color:#333}
.oa-note{font-size:12px;color:#888;margin:0 0 14px}
.oa-q{padding:14px 0;border-top:1px solid #f0f0f0}
.oa-q-text{font-weight:600;font-size:14px;color:#333;margin-bottom:6px}
.oa-stat{font-size:14px;color:#444}
.oa-stat strong{color:#667eea;font-size:18px}
.oa-list{list-style:none;margin:8px 0 0;padding:0;max-height:360px;overflow-y:auto}
.oa-list li{background:#f8f9fa;border-left:3px solid #667eea;border-radius:4px;padding:9px 12px;margin-bottom:8px;font-size:14px;line-height:1.5;white-space:pre-wrap;word-break:break-word}
.oa-empty{font-size:13px;color:#999;font-style:italic}
</style>';
    }

    echo '<div class="oa-block"><h3>' . htmlspecialchars($title) . '</h3>';
    if (!$summary['released']) {
        echo '<p class="oa-empty">Hidden until at least ' . COMMENT_RELEASE_MIN . ' students have responded (currently '
            . (int)$summary['evaluations'] . '), so no one can be identified from their words.</p></div>';
        return;
    }
    echo '<p class="oa-note">Written comments are shown in random order without dates, so they can\'t be traced to a student.</p>';
    if (empty($summary['questions'])) {
        echo '<p class="oa-empty">No comments or other answers yet.</p></div>';
        return;
    }
    foreach ($summary['questions'] as $q) {
        $n = (int)$q['answered'];
        echo '<div class="oa-q"><div class="oa-q-text">' . htmlspecialchars($q['text']) . '</div>';
        if ($q['type'] === 'yes_no') {
            $pct = $n > 0 ? round($q['yes'] / $n * 100) : 0;
            echo '<div class="oa-stat"><strong>' . $pct . '%</strong> said yes (' . (int)$q['yes'] . ' of ' . $n . ')</div>';
        } elseif ($q['type'] === 'number') {
            $avg = $n > 0 ? round($q['sum'] / $n, 1) : 0;
            echo '<div class="oa-stat">Average <strong>' . $avg . '</strong> (from ' . $n . ' answer' . ($n === 1 ? '' : 's') . ')</div>';
        } else {
            echo '<div class="oa-stat">' . $n . ' comment' . ($n === 1 ? '' : 's') . '</div><ul class="oa-list">';
            foreach ($q['texts'] as $t) {
                echo '<li>' . htmlspecialchars($t) . '</li>';
            }
            echo '</ul>';
        }
        echo '</div>';
    }
    echo '</div>';
}
