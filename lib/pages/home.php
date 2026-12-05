<?php
// ホーム(タイムライン + 今日からの予定・未確認の回覧板・未読の掲示板・未読のチャット)
if (!defined('IPCDO')) { http_response_code(403); exit; }

const TL_PER_PAGE = 20;
const TL_IMG_MAX = 5 * 1024 * 1024;   // 画像は 5MB まで
define('TL_IMG_DIR', DATA_DIR . '/uploads/tl');

function page_home()
{
    $uid = my_id();
    $page = page_num();
    $total = (int)val('SELECT COUNT(*) FROM tl_posts WHERE deleted = 0');
    $posts = rows('SELECT * FROM tl_posts WHERE deleted = 0 ORDER BY created_at DESC, id DESC LIMIT ' . TL_PER_PAGE . ' OFFSET ' . (($page - 1) * TL_PER_PAGE));
    $seen = (string)val('SELECT tl_seen_at FROM users WHERE id = ?', [$uid]);
    q('UPDATE users SET tl_seen_at = ? WHERE id = ?', [now(), $uid]);   // ここで「見た」ことにする

    layout_start('ホーム', 'home');
    echo '<div class="hero"><span class="tl-avatar lg c' . ((int)me()['id'] % 6) . '" aria-hidden="true">' . h(mb_substr(me()['name'], 0, 1)) . '</span><div><p class="hero-date">' . h(date('Y年n月j日')) . '(' . wday(date('Y-m-d')) . ')</p><h1 class="hello">' . h(me()['name']) . ' さん、' . h(greeting()) . '</h1></div></div>';
    echo '<div class="tl-layout"><div class="tl-main">';

    // 投稿欄
    echo '<section class="card tl-compose"><form method="post" action="' . h(url('tl')) . '" enctype="multipart/form-data">' . csrf_field()
        . '<input type="hidden" name="action" value="post">'
        . '<textarea name="body" rows="3" maxlength="4000" placeholder="お知らせ・近況・ちょっとした共有をどうぞ"></textarea>'
        . '<div class="tl-compose-row"><label class="tl-file"><span>画像(任意)</span><input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp"></label>'
        . '<button type="submit" class="btn primary">投稿する</button></div></form></section>';

    if (!$posts) { echo '<section class="card"><p class="muted">まだ投稿はありません。最初の投稿をしてみましょう。</p></section>'; }
    foreach ($posts as $p) { echo tl_post_html($p, $uid, $seen); }
    echo pager($total, TL_PER_PAGE, $page, 'home');
    echo '</div><aside class="tl-side">';
    echo home_side_cards($uid);
    if (is_admin()) { echo '<p class="admin-link"><a href="' . h(url('users')) . '">⚙ 管理(ユーザー・設定・更新)</a></p>'; }
    echo '</aside></div>';
    layout_end();
}

function tl_post_html(array $p, $uid, $seen)
{
    $pid = (int)$p['id'];
    $likeIds = array_map('intval', array_column(rows('SELECT user_id FROM tl_likes WHERE post_id = ? ORDER BY created_at', [$pid]), 'user_id'));
    $liked = in_array($uid, $likeIds, true);
    $comments = rows('SELECT * FROM tl_comments WHERE post_id = ? AND deleted = 0 ORDER BY id', [$pid]);
    $isNew = $seen !== '' && $p['created_at'] > $seen && (int)$p['user_id'] !== $uid;
    $canDel = (int)$p['user_id'] === $uid || is_admin();
    $name = user_name($p['user_id']);

    $h = '<article class="card tl-post' . ($isNew ? ' new' : '') . '" id="tl' . $pid . '">';
    $h .= '<div class="tl-head"><span class="tl-avatar c' . ((int)$p['user_id'] % 6) . '" aria-hidden="true">' . h(mb_substr($name, 0, 1)) . '</span>'
        . '<div class="tl-who"><b>' . h($name) . '</b><span class="muted small">' . h(dt($p['created_at'])) . ($isNew ? ' <span class="tag red">新着</span>' : '') . '</span></div>';
    if ($canDel) {
        $h .= '<form method="post" action="' . h(url('tl')) . '" class="tl-del" data-confirm="この投稿を削除しますか?">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . $pid . '"><button type="submit" class="link small">削除</button></form>';
    }
    $h .= '</div>';
    if ($p['body'] !== '') { $h .= '<div class="tl-body body">' . text_html($p['body']) . '</div>'; }
    if ($p['image'] !== '') { $h .= '<a class="tl-img" href="' . h(url('tl_img', ['id' => $pid])) . '" target="_blank" rel="noopener"><img src="' . h(url('tl_img', ['id' => $pid])) . '" alt="添付画像" loading="lazy"></a>'; }

    $h .= '<div class="tl-actions"><form method="post" action="' . h(url('tl')) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="like"><input type="hidden" name="id" value="' . $pid . '">'
        . '<button type="submit" class="tl-like' . ($liked ? ' on' : '') . '" aria-pressed="' . ($liked ? 'true' : 'false') . '">' . ($liked ? '♥' : '♡') . ' いいね' . ($likeIds ? ' ' . count($likeIds) : '') . '</button></form>';
    if ($likeIds) {
        $names = array_map('user_name', array_slice($likeIds, 0, 5));
        $h .= '<span class="muted small tl-likers">' . h(implode('、', $names)) . (count($likeIds) > 5 ? ' ほか' . (count($likeIds) - 5) . '人' : '') . '</span>';
    }
    $h .= '<span class="muted small tl-ccount">コメント ' . count($comments) . '件</span></div>';

    $h .= '<div class="tl-comments">';
    foreach ($comments as $c) {
        $cn = user_name($c['user_id']);
        $h .= '<div class="tl-c" id="tlc' . (int)$c['id'] . '"><span class="tl-avatar s c' . ((int)$c['user_id'] % 6) . '" aria-hidden="true">' . h(mb_substr($cn, 0, 1)) . '</span><div class="tl-c-body"><b>' . h($cn) . '</b> <span class="muted small">' . h(dt($c['created_at'])) . '</span>';
        if ((int)$c['user_id'] === $uid || is_admin()) {
            $h .= '<form method="post" action="' . h(url('tl')) . '" class="inline" data-confirm="このコメントを削除しますか?">' . csrf_field()
                . '<input type="hidden" name="action" value="cdelete"><input type="hidden" name="id" value="' . (int)$c['id'] . '"><button type="submit" class="link small">削除</button></form>';
        }
        $h .= '<div class="body">' . text_html($c['body']) . '</div></div></div>';
    }
    $h .= '<form method="post" action="' . h(url('tl')) . '" class="tl-cform">' . csrf_field()
        . '<input type="hidden" name="action" value="comment"><input type="hidden" name="id" value="' . $pid . '">'
        . '<input type="text" name="body" maxlength="1000" placeholder="コメントを書く" required><button type="submit" class="btn small">送信</button></form>';
    $h .= '</div></article>';
    return $h;
}

// 右側(スマホでは下)の小さなカード
function home_side_cards($uid)
{
    $h = '';
    if (feature_on('schedule')) {
        $today = date('Y-m-d');
        $end = add_days($today, 6);
        $events = events_between($today, $end, [$uid]);
        $h .= '<section class="card side s-cal"><div class="card-head"><h2>今日から1週間の予定</h2><a class="btn small primary" href="' . h(url('event_edit', ['date' => $today])) . '">+ 予定</a></div>';
        $any = false;
        for ($d = $today; $d <= $end; $d = add_days($d, 1)) {
            $list = array_values(array_filter($events, function ($e) use ($d) { return event_on_day($e, $d); }));
            if (!$list) { continue; }
            $any = true;
            $h .= '<div class="day-block"><div class="day-name' . ($d === $today ? ' today' : '') . '">' . ($d === $today ? '今日 ' : '') . h(md($d)) . '</div>';
            foreach ($list as $e) {
                $h .= '<a class="ev" href="' . h(url('event', ['id' => $e['id']])) . '"><span class="ev-time">' . h(event_time_label($e, $d)) . '</span>' . h($e['title']) . '</a>';
            }
            $h .= '</div>';
        }
        if (!$any) { $h .= '<p class="muted small">予定はありません。</p>'; }
        $h .= '<p class="more"><a href="' . h(url('schedule')) . '">スケジュールを開く ›</a></p></section>';
    }
    if (feature_on('circular')) {
        $circs = rows('SELECT c.*, r.opened_at FROM circular_recipients r JOIN circulars c ON c.id = r.circular_id WHERE r.user_id = ? AND r.confirmed_at IS NULL ORDER BY c.created_at DESC LIMIT 5', [$uid]);
        if ($circs) {
            $h .= '<section class="card side s-circ"><div class="card-head"><h2>確認していない回覧板</h2></div><ul class="simple">';
            foreach ($circs as $c) { $h .= '<li><a href="' . h(url('circ', ['id' => $c['id']])) . '">' . ($c['opened_at'] ? '' : '<span class="tag red">未読</span> ') . h($c['title']) . '</a></li>'; }
            $h .= '</ul></section>';
        }
    }
    if (feature_on('board')) {
        $posts = rows('SELECT p.* FROM posts p LEFT JOIN post_reads r ON r.post_id = p.id AND r.user_id = ? WHERE r.read_at IS NULL OR r.read_at < p.activity_at ORDER BY p.pinned DESC, p.activity_at DESC LIMIT 5', [$uid]);
        if ($posts) {
            $h .= '<section class="card side s-board"><div class="card-head"><h2>読んでいない掲示板</h2></div><ul class="simple">';
            foreach ($posts as $p) { $h .= '<li><a href="' . h(url('post', ['id' => $p['id']])) . '">' . ((int)$p['pinned'] ? '<span class="tag navy">重要</span> ' : '') . h($p['title']) . '</a></li>'; }
            $h .= '</ul></section>';
        }
    }
    $chat = array_filter(chat_unread_map($uid));
    if ($chat) {
        $h .= '<section class="card side s-chat"><div class="card-head"><h2>新しいチャット</h2></div><ul class="simple">';
        foreach ($chat as $roomId => $n) { $h .= '<li><a href="' . h(url('chat', ['room' => $roomId])) . '">' . h(chat_room_title(chat_room($roomId), $uid)) . '</a><span class="tag red">' . (int)$n . '件</span></li>'; }
        $h .= '</ul></section>';
    }
    return $h;
}

// 投稿・いいね・コメント・削除
function page_tl()
{
    if (!is_post()) { redirect('home'); }
    $uid = my_id();
    $action = post_raw('action');
    $id = (int)post_raw('id');
    $back = function ($anchor = '') { header('Location: ' . url('home') . ($anchor !== '' ? '#' . $anchor : '')); exit; };

    if ($action === 'post') {
        $body = inp('body', 4000);
        $img = '';
        if (!empty($_FILES['image']) && is_array($_FILES['image']) && (int)$_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
            list($img, $err) = tl_save_image($_FILES['image']);
            if ($err !== '') { flash($err, 'ng'); $back(); }
        }
        if ($body === '' && $img === '') { flash('投稿する内容を入力してください。', 'ng'); $back(); }
        q('INSERT INTO tl_posts(user_id, body, image, created_at, activity_at) VALUES(?, ?, ?, ?, ?)', [$uid, $body, $img, now(), now()]);
        $back('tl' . (int)db()->lastInsertId());
    }
    $p = $id ? row('SELECT * FROM tl_posts WHERE id = ? AND deleted = 0', [$id]) : null;
    if ($action === 'like' && $p) {
        if (val('SELECT 1 FROM tl_likes WHERE post_id = ? AND user_id = ?', [$id, $uid])) { q('DELETE FROM tl_likes WHERE post_id = ? AND user_id = ?', [$id, $uid]); }
        else { q('INSERT INTO tl_likes(post_id, user_id, created_at) VALUES(?, ?, ?)', [$id, $uid, now()]); }
        $back('tl' . $id);
    }
    if ($action === 'comment' && $p) {
        $body = inp('body', 1000);
        if ($body !== '') {
            q('INSERT INTO tl_comments(post_id, user_id, body, created_at) VALUES(?, ?, ?, ?)', [$id, $uid, $body, now()]);
            q('UPDATE tl_posts SET activity_at = ? WHERE id = ?', [now(), $id]);
        }
        $back('tl' . $id);
    }
    if ($action === 'delete' && $p && ((int)$p['user_id'] === $uid || is_admin())) {
        if ($p['image'] !== '') { @unlink(TL_IMG_DIR . '/' . basename($p['image'])); }
        q('UPDATE tl_posts SET deleted = 1, body = \'\', image = \'\' WHERE id = ?', [$id]);
        flash('投稿を削除しました。');
        $back();
    }
    if ($action === 'cdelete') {
        $c = row('SELECT * FROM tl_comments WHERE id = ? AND deleted = 0', [$id]);
        if ($c && ((int)$c['user_id'] === $uid || is_admin())) { q('UPDATE tl_comments SET deleted = 1, body = \'\' WHERE id = ?', [$id]); $back('tl' . (int)$c['post_id']); }
    }
    $back();
}

// 画像を検査して保存する。[ファイル名, エラー]
function tl_save_image(array $f)
{
    if ((int)$f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) { return ['', '画像を受け取れませんでした。ファイルの大きさ(5MB まで)をご確認ください。']; }
    if ((int)$f['size'] > TL_IMG_MAX) { return ['', '画像は 5MB までにしてください。']; }
    $info = @getimagesize($f['tmp_name']);
    $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif'];
    if (defined('IMAGETYPE_WEBP')) { $types[IMAGETYPE_WEBP] = 'webp'; }
    if (!$info || !isset($types[$info[2]])) { return ['', '画像は JPEG・PNG・GIF・WebP のいずれかにしてください。']; }
    if (!is_dir(TL_IMG_DIR)) { @mkdir(TL_IMG_DIR, 0700, true); }
    $name = date('Ym') . '_' . bin2hex(random_bytes(12)) . '.' . $types[$info[2]];
    if (!@move_uploaded_file($f['tmp_name'], TL_IMG_DIR . '/' . $name)) { return ['', '画像を保存できませんでした。data フォルダーに書き込みできるかをご確認ください。']; }
    @chmod(TL_IMG_DIR . '/' . $name, 0600);
    return [$name, ''];
}

// 添付画像を返す(ログインした人だけ)
function page_tl_img()
{
    $p = row('SELECT image FROM tl_posts WHERE id = ? AND deleted = 0', [gi('id')]);
    $file = $p && $p['image'] !== '' ? TL_IMG_DIR . '/' . basename($p['image']) : '';
    if ($file === '' || !is_file($file)) { http_response_code(404); exit; }
    $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    header('Content-Type: ' . (isset($mime[$ext]) ? $mime[$ext] : 'application/octet-stream'));
    header('Cache-Control: private, max-age=86400');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

// 時間帯のあいさつ
function greeting()
{
    $h = (int)date('G');
    if ($h >= 4 && $h < 11) { return 'おはようございます'; }
    if ($h >= 11 && $h < 18) { return 'お疲れさまです'; }
    return 'こんばんは';
}
