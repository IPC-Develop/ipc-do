<?php
// 掲示板(一覧・表示・コメント・投稿・編集・削除・重要の印)
if (!defined('IPCDO')) { http_response_code(403); exit; }

function mark_post_read($postId)
{
    q('INSERT OR REPLACE INTO post_reads(post_id, user_id, read_at) VALUES(?, ?, ?)', [(int)$postId, my_id(), now()]);
}

function post_can_edit(array $p) { return is_admin() || (int)$p['created_by'] === my_id(); }

function page_board()
{
    $uid = my_id();
    $per = 30;
    $pg = page_num();
    $kw = oneline(g('q'), 50);
    $where = '';
    $params = [$uid];
    if ($kw !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $kw) . '%';
        $where = " WHERE (p.title LIKE ? ESCAPE '\\' OR p.body LIKE ? ESCAPE '\\')";
        $params[] = $like;
        $params[] = $like;
    }
    $total = (int)val('SELECT COUNT(*) FROM posts p' . $where, array_slice($params, 1));
    $list = rows('SELECT p.*, r.read_at, (SELECT COUNT(*) FROM post_comments c WHERE c.post_id = p.id) AS comments
                  FROM posts p LEFT JOIN post_reads r ON r.post_id = p.id AND r.user_id = ?' . $where . '
                  ORDER BY p.pinned DESC, p.activity_at DESC LIMIT ' . $per . ' OFFSET ' . (($pg - 1) * $per), $params);

    layout_start('掲示板', 'board');
    echo '<div class="head-row"><h1>掲示板</h1><a class="btn primary" href="' . h(url('post_edit')) . '">+ 書き込む</a></div>';
    echo '<form class="toolbar" method="get" action="./"><input type="hidden" name="p" value="board">'
        . '<input type="search" name="q" value="' . h($kw) . '" placeholder="題名・本文で探す"><button type="submit" class="btn">検索</button>'
        . ($kw !== '' ? '<a class="btn" href="' . h(url('board')) . '">すべて表示</a>' : '') . '</form>';
    echo '<div class="card list-card">';
    if (!$list) { echo '<p class="muted">' . ($kw !== '' ? '見つかりませんでした。' : 'まだ書き込みはありません。') . '</p>'; }
    foreach ($list as $p) {
        $unread = !$p['read_at'] || $p['read_at'] < $p['activity_at'];
        echo '<a class="row-link' . ($unread ? ' unread' : '') . '" href="' . h(url('post', ['id' => $p['id']])) . '">'
            . '<span class="row-title">' . ((int)$p['pinned'] ? '<span class="tag navy">重要</span> ' : '') . ($unread ? '<span class="tag red">未読</span> ' : '')
            . h($p['title']) . ((int)$p['comments'] ? ' <span class="muted small">💬' . (int)$p['comments'] . '</span>' : '') . '</span>'
            . '<span class="row-meta">' . h(user_name($p['created_by'])) . '・' . h(dt($p['activity_at'])) . '</span></a>';
    }
    echo '</div>' . pager($total, $per, $pg, 'board', $kw !== '' ? ['q' => $kw] : []);
    layout_end();
}

function load_post($id)
{
    $p = row('SELECT * FROM posts WHERE id = ?', [(int)$id]);
    if (!$p) { error_page('書き込みが見つかりません。削除された可能性があります。', 404); }
    return $p;
}

function page_post()
{
    $p = load_post(gi('id'));
    $id = (int)$p['id'];

    if (is_post()) {
        $action = post_raw('action');
        if ($action === 'comment') {
            $body = inp('body', 2000);
            if ($body !== '') {
                $n = now();
                q('INSERT INTO post_comments(post_id, body, created_by, created_at) VALUES(?, ?, ?, ?)', [$id, $body, my_id(), $n]);
                q('UPDATE posts SET activity_at = ? WHERE id = ?', [$n, $id]);
                mark_post_read($id);
                flash('コメントしました。');
            }
            redirect('post', ['id' => $id]);
        }
        if ($action === 'del_comment') {
            $c = row('SELECT * FROM post_comments WHERE id = ? AND post_id = ?', [(int)post_raw('cid'), $id]);
            if ($c && (is_admin() || (int)$c['created_by'] === my_id())) {
                q('DELETE FROM post_comments WHERE id = ?', [$c['id']]);
                flash('コメントを削除しました。');
            }
            redirect('post', ['id' => $id]);
        }
        if ($action === 'delete' && post_can_edit($p)) {
            q('DELETE FROM posts WHERE id = ?', [$id]);
            flash('書き込み「' . $p['title'] . '」を削除しました。');
            redirect('board');
        }
        if ($action === 'pin' && is_admin()) {
            q('UPDATE posts SET pinned = ? WHERE id = ?', [(int)$p['pinned'] ? 0 : 1, $id]);
            flash((int)$p['pinned'] ? '「重要」を外しました。' : '「重要」にしました。一覧の一番上に表示されます。');
            redirect('post', ['id' => $id]);
        }
        redirect('post', ['id' => $id]);
    }

    mark_post_read($id);
    $comments = rows('SELECT * FROM post_comments WHERE post_id = ? ORDER BY id', [$id]);
    $readers = (int)val('SELECT COUNT(*) FROM post_reads r JOIN users u ON u.id = r.user_id WHERE r.post_id = ? AND u.is_active = 1', [$id]);

    layout_start($p['title'], 'board');
    echo '<p class="crumb"><a href="' . h(url('board')) . '">掲示板</a> ›</p>';
    echo '<article class="card"><h1>' . ((int)$p['pinned'] ? '<span class="tag navy">重要</span> ' : '') . h($p['title']) . '</h1>';
    echo '<p class="muted small">' . h(user_name($p['created_by'])) . '・' . h(dt($p['created_at']))
        . ($p['updated_at'] !== $p['created_at'] ? '(編集 ' . h(dt($p['updated_at'])) . ')' : '')
        . '・既読 ' . $readers . '/' . count(active_users()) . '人</p>';
    echo '<div class="body">' . text_html($p['body']) . '</div>';
    if (post_can_edit($p) || is_admin()) {
        echo '<div class="actions">';
        if (post_can_edit($p)) {
            echo '<a class="btn" href="' . h(url('post_edit', ['id' => $id])) . '">編集</a>';
        }
        if (is_admin()) {
            echo '<form method="post" action="' . h(url('post', ['id' => $id])) . '">' . csrf_field() . '<input type="hidden" name="action" value="pin">'
                . '<button type="submit" class="btn">' . ((int)$p['pinned'] ? '「重要」を外す' : '「重要」にする') . '</button></form>';
        }
        if (post_can_edit($p)) {
            echo '<form method="post" action="' . h(url('post', ['id' => $id])) . '" data-confirm="この書き込みを、コメントも含めて削除しますか?">' . csrf_field()
                . '<input type="hidden" name="action" value="delete"><button type="submit" class="btn danger">削除</button></form>';
        }
        echo '</div>';
    }
    echo '</article>';

    echo '<section class="card"><h2>コメント(' . count($comments) . ')</h2>';
    foreach ($comments as $c) {
        echo '<div class="comment"><div class="comment-head"><strong>' . h(user_name($c['created_by'])) . '</strong> <span class="muted small">' . h(dt($c['created_at'])) . '</span>';
        if (is_admin() || (int)$c['created_by'] === my_id()) {
            echo '<form method="post" action="' . h(url('post', ['id' => $id])) . '" class="inline" data-confirm="このコメントを削除しますか?">' . csrf_field()
                . '<input type="hidden" name="action" value="del_comment"><input type="hidden" name="cid" value="' . (int)$c['id'] . '">'
                . '<button type="submit" class="link small">削除</button></form>';
        }
        echo '</div><div class="body">' . text_html($c['body']) . '</div></div>';
    }
    echo '<form method="post" action="' . h(url('post', ['id' => $id])) . '" class="comment-form">' . csrf_field()
        . '<input type="hidden" name="action" value="comment">'
        . '<textarea name="body" rows="3" maxlength="2000" required placeholder="コメントを書く"></textarea>'
        . '<button type="submit" class="btn primary">コメントする</button></form>';
    echo '</section>';
    layout_end();
}

function page_post_edit()
{
    $id = gi('id');
    $p = $id ? load_post($id) : null;
    if ($p && !post_can_edit($p)) { error_page('この書き込みを編集できるのは、書いた人と管理者だけです。', 403); }
    $v = $p ? $p : ['title' => '', 'body' => '', 'pinned' => 0];
    $errs = [];

    if (is_post()) {
        $v['title'] = inl('title', 100);
        $v['body'] = inp('body', 10000);
        $v['pinned'] = is_admin() ? (isset($_POST['pinned']) ? 1 : 0) : (int)$v['pinned'];
        if ($v['title'] === '') { $errs[] = '題名を入力してください。'; }
        if ($v['body'] === '') { $errs[] = '本文を入力してください。'; }
        if (!$errs) {
            $n = now();
            if ($p) {
                q('UPDATE posts SET title = ?, body = ?, pinned = ?, updated_at = ?, activity_at = ? WHERE id = ?',
                    [$v['title'], $v['body'], $v['pinned'], $n, $n, $id]);
                $pid = $id;
            } else {
                q('INSERT INTO posts(title, body, pinned, created_by, created_at, updated_at, activity_at) VALUES(?, ?, ?, ?, ?, ?, ?)',
                    [$v['title'], $v['body'], $v['pinned'], my_id(), $n, $n, $n]);
                $pid = (int)db()->lastInsertId();
            }
            mark_post_read($pid);
            flash($p ? '書き込みを保存しました。' : '掲示板に書き込みました。');
            redirect('post', ['id' => $pid]);
        }
    }

    $title = $p ? '書き込みの編集' : '掲示板に書き込む';
    layout_start($title, 'board');
    echo '<p class="crumb"><a href="' . h(url('board')) . '">掲示板</a> ›</p><h1>' . h($title) . '</h1>';
    echo '<div class="card">';
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('post_edit', $id ? ['id' => $id] : [])) . '">' . csrf_field();
    echo '<label class="field"><span>題名</span><input type="text" name="title" value="' . h($v['title']) . '" required maxlength="100"></label>';
    echo '<label class="field"><span>本文</span><textarea name="body" rows="12" required maxlength="10000">' . h($v['body']) . '</textarea></label>';
    if (is_admin()) {
        echo '<label class="check"><input type="checkbox" name="pinned" value="1"' . ((int)$v['pinned'] ? ' checked' : '') . '> 重要(一覧の一番上に表示する)</label>';
    }
    echo '<p class="muted small">保存すると、全員の「未読」に表示されます。</p>';
    echo '<div class="actions"><button type="submit" class="btn primary">' . ($p ? '保存する' : '書き込む') . '</button>'
        . '<a class="btn" href="' . h($p ? url('post', ['id' => $id]) : url('board')) . '">やめる</a></div>';
    echo '</form></div>';
    layout_end();
}
