<?php
// 回覧板(受け取った回覧・出した回覧・確認・確認状況・作成・削除)
if (!defined('IPCDO')) { http_response_code(403); exit; }

function page_circular()
{
    $uid = my_id();
    $tab = g('tab') === 'out' ? 'out' : 'in';
    $per = 30;
    $pg = page_num();

    layout_start('回覧板', 'circular');
    echo '<div class="head-row"><h1>回覧板</h1><a class="btn primary" href="' . h(url('circ_new')) . '">+ 回覧を出す</a></div>';
    echo '<div class="tabs"><a href="' . h(url('circular')) . '"' . ($tab === 'in' ? ' class="on"' : '') . '>受け取った回覧</a>'
        . '<a href="' . h(url('circular', ['tab' => 'out'])) . '"' . ($tab === 'out' ? ' class="on"' : '') . '>出した回覧</a></div>';
    echo '<div class="card list-card">';

    if ($tab === 'in') {
        $total = (int)val('SELECT COUNT(*) FROM circular_recipients WHERE user_id = ?', [$uid]);
        $list = rows('SELECT c.*, r.opened_at, r.confirmed_at FROM circular_recipients r JOIN circulars c ON c.id = r.circular_id
                      WHERE r.user_id = ? ORDER BY (r.confirmed_at IS NULL) DESC, c.created_at DESC LIMIT ' . $per . ' OFFSET ' . (($pg - 1) * $per), [$uid]);
        if (!$list) { echo '<p class="muted">受け取った回覧はありません。</p>'; }
        foreach ($list as $c) {
            $st = $c['confirmed_at'] ? '<span class="tag green">確認済み</span>' : ($c['opened_at'] ? '<span class="tag orange">未確認</span>' : '<span class="tag red">未読</span>');
            echo '<a class="row-link' . ($c['confirmed_at'] ? '' : ' unread') . '" href="' . h(url('circ', ['id' => $c['id']])) . '">'
                . '<span class="row-title">' . $st . ' ' . h($c['title']) . '</span>'
                . '<span class="row-meta">' . h(user_name($c['created_by'])) . '・' . h(dt($c['created_at'])) . '</span></a>';
        }
    } else {
        $total = (int)val('SELECT COUNT(*) FROM circulars WHERE created_by = ?', [$uid]);
        $list = rows('SELECT c.*, (SELECT COUNT(*) FROM circular_recipients r WHERE r.circular_id = c.id) AS cnt,
                             (SELECT COUNT(*) FROM circular_recipients r WHERE r.circular_id = c.id AND r.confirmed_at IS NOT NULL) AS done
                      FROM circulars c WHERE c.created_by = ? ORDER BY c.created_at DESC LIMIT ' . $per . ' OFFSET ' . (($pg - 1) * $per), [$uid]);
        if (!$list) { echo '<p class="muted">出した回覧はありません。</p>'; }
        foreach ($list as $c) {
            $all = (int)$c['done'] === (int)$c['cnt'];
            echo '<a class="row-link" href="' . h(url('circ', ['id' => $c['id']])) . '">'
                . '<span class="row-title"><span class="tag ' . ($all ? 'green' : 'orange') . '">確認 ' . (int)$c['done'] . '/' . (int)$c['cnt'] . '</span> ' . h($c['title']) . '</span>'
                . '<span class="row-meta">' . h(dt($c['created_at'])) . '</span></a>';
        }
    }
    echo '</div>' . pager($total, $per, $pg, 'circular', $tab === 'out' ? ['tab' => 'out'] : []);
    layout_end();
}

function page_circ()
{
    $id = gi('id');
    $c = row('SELECT * FROM circulars WHERE id = ?', [$id]);
    if (!$c) { error_page('回覧が見つかりません。削除された可能性があります。', 404); }
    $uid = my_id();
    $mine = row('SELECT * FROM circular_recipients WHERE circular_id = ? AND user_id = ?', [$id, $uid]);
    $isSender = (int)$c['created_by'] === $uid;
    if (!$mine && !$isSender && !is_admin()) { error_page('この回覧は、あなたあてではありません。', 403); }

    if (is_post()) {
        $action = post_raw('action');
        if ($action === 'confirm' && $mine) {
            $comment = inp('comment', 500);
            q('UPDATE circular_recipients SET confirmed_at = COALESCE(confirmed_at, ?), opened_at = COALESCE(opened_at, ?), comment = ? WHERE circular_id = ? AND user_id = ?',
                [now(), now(), $comment, $id, $uid]);
            flash($mine['confirmed_at'] ? 'コメントを保存しました。' : '「確認しました」を記録しました。');
            redirect('circ', ['id' => $id]);
        }
        if ($action === 'delete' && ($isSender || is_admin())) {
            q('DELETE FROM circulars WHERE id = ?', [$id]);
            flash('回覧「' . $c['title'] . '」を削除しました。');
            redirect('circular', $isSender ? ['tab' => 'out'] : []);
        }
        redirect('circ', ['id' => $id]);
    }

    if ($mine && !$mine['opened_at']) {
        q('UPDATE circular_recipients SET opened_at = ? WHERE circular_id = ? AND user_id = ?', [now(), $id, $uid]);
        $mine['opened_at'] = now();
    }
    $recips = rows('SELECT r.*, u.sort FROM circular_recipients r JOIN users u ON u.id = r.user_id WHERE r.circular_id = ? ORDER BY u.sort, u.id', [$id]);
    $done = count(array_filter($recips, function ($r) { return (bool)$r['confirmed_at']; }));

    layout_start($c['title'], 'circular');
    echo '<p class="crumb"><a href="' . h(url('circular', $isSender && !$mine ? ['tab' => 'out'] : [])) . '">回覧板</a> ›</p>';
    echo '<article class="card"><h1>' . h($c['title']) . '</h1>';
    echo '<p class="muted small">' . h(user_name($c['created_by'])) . '・' . h(dt($c['created_at'])) . '</p>';
    echo '<div class="body">' . text_html($c['body']) . '</div>';

    if ($mine) {
        echo '<form method="post" action="' . h(url('circ', ['id' => $id])) . '" class="confirm-box">' . csrf_field()
            . '<input type="hidden" name="action" value="confirm">';
        if ($mine['confirmed_at']) {
            echo '<p><span class="tag green">確認済み</span> ' . h(dt($mine['confirmed_at'])) . '</p>';
        }
        echo '<label class="field"><span>コメント(任意)</span><input type="text" name="comment" value="' . h($mine['comment']) . '" maxlength="500"></label>'
            . '<button type="submit" class="btn primary">' . ($mine['confirmed_at'] ? 'コメントを保存' : '確認しました') . '</button></form>';
    }
    if ($isSender || is_admin()) {
        echo '<div class="actions"><a class="btn" href="' . h(url('circ_new', ['copy' => $id])) . '">コピーして新しく出す</a>'
            . '<form method="post" action="' . h(url('circ', ['id' => $id])) . '" data-confirm="この回覧を削除しますか?(確認の記録も消えます)">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><button type="submit" class="btn danger">削除</button></form></div>';
    }
    echo '</article>';

    echo '<section class="card"><h2>確認状況 ' . $done . '/' . count($recips) . '人</h2><div class="table-wrap"><table class="list">'
        . '<thead><tr><th>名前</th><th>状態</th><th>確認日時</th><th>コメント</th></tr></thead><tbody>';
    foreach ($recips as $r) {
        $st = $r['confirmed_at'] ? '<span class="tag green">確認済み</span>' : ($r['opened_at'] ? '<span class="tag orange">未確認</span>' : '<span class="tag red">未読</span>');
        echo '<tr><td class="nowrap">' . h(user_name($r['user_id'])) . '</td><td class="nowrap">' . $st . '</td>'
            . '<td class="nowrap">' . h(dt($r['confirmed_at'])) . '</td><td>' . h($r['comment']) . '</td></tr>';
    }
    echo '</tbody></table></div></section>';
    layout_end();
}

function page_circ_new()
{
    $v = ['title' => '', 'body' => '', 'to' => []];
    if (gi('copy')) {
        $c = row('SELECT * FROM circulars WHERE id = ?', [gi('copy')]);
        if ($c && ((int)$c['created_by'] === my_id() || is_admin())) {
            $v = ['title' => $c['title'], 'body' => $c['body'],
                'to' => array_map('intval', array_column(rows('SELECT user_id FROM circular_recipients WHERE circular_id = ?', [$c['id']]), 'user_id'))];
        }
    }
    $errs = [];
    if (is_post()) {
        $v['title'] = inl('title', 100);
        $v['body'] = inp('body', 10000);
        $activeIds = array_map('intval', array_column(active_users(), 'id'));
        $v['to'] = array_values(array_intersect(post_ids('to'), $activeIds));
        if ($v['title'] === '') { $errs[] = '題名を入力してください。'; }
        if ($v['body'] === '') { $errs[] = '本文を入力してください。'; }
        if (!$v['to']) { $errs[] = '回覧する人を1人以上選んでください。'; }
        if (!$errs) {
            $pdo = db();
            $pdo->beginTransaction();
            q('INSERT INTO circulars(title, body, created_by, created_at) VALUES(?, ?, ?, ?)', [$v['title'], $v['body'], my_id(), now()]);
            $cid = (int)$pdo->lastInsertId();
            foreach ($v['to'] as $u) { q('INSERT INTO circular_recipients(circular_id, user_id) VALUES(?, ?)', [$cid, $u]); }
            $pdo->commit();
            flash('回覧を出しました(' . count($v['to']) . '人)。');
            redirect('circ', ['id' => $cid]);
        }
    }

    layout_start('回覧を出す', 'circular');
    echo '<p class="crumb"><a href="' . h(url('circular')) . '">回覧板</a> ›</p><h1>回覧を出す</h1>';
    echo '<div class="card">';
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('circ_new')) . '">' . csrf_field();
    echo '<label class="field"><span>題名</span><input type="text" name="title" value="' . h($v['title']) . '" required maxlength="100"></label>';
    echo '<label class="field"><span>本文</span><textarea name="body" rows="10" required maxlength="10000">' . h($v['body']) . '</textarea></label>';
    echo '<div class="field"><span>回覧する人</span>' . user_checkboxes('to', $v['to']) . '</div>';
    echo '<p class="muted small">回覧を受け取った人は、内容を読んで「確認しました」を押します。誰が確認したかは、回覧の画面で確認できます。</p>';
    echo '<div class="actions"><button type="submit" class="btn primary">回覧を出す</button><a class="btn" href="' . h(url('circular')) . '">やめる</a></div>';
    echo '</form></div>';
    layout_end();
}
