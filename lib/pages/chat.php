<?php
// チャット(全員の部屋・1対1の部屋)。画面は数秒ごとに chat_api から新しいメッセージを読み込む
if (!defined('IPCDO')) { http_response_code(403); exit; }

// 1対1の部屋を開く(なければ作る)
function dm_room_id($a, $b)
{
    $key = dm_key($a, $b);
    $id = (int)val('SELECT id FROM chat_rooms WHERE dm_key = ?', [$key]);
    if (!$id) {
        q("INSERT OR IGNORE INTO chat_rooms(kind, dm_key) VALUES('dm', ?)", [$key]);
        $id = (int)val('SELECT id FROM chat_rooms WHERE dm_key = ?', [$key]);
    }
    return $id;
}

function chat_message_json(array $m, $uid)
{
    return [
        'id' => (int)$m['id'],
        'name' => user_name($m['user_id']),
        'mine' => (int)$m['user_id'] === $uid,
        'html' => (int)$m['deleted'] ? '' : text_html($m['body']),
        'deleted' => (bool)(int)$m['deleted'],
        'time' => dt($m['created_at']),
        'day' => substr($m['created_at'], 0, 10),
        'dayLabel' => md(substr($m['created_at'], 0, 10)),
    ];
}

function chat_mark_read($roomId, $uid, $lastId)
{
    // 古い SQLite でも動くように ON CONFLICT は使わない
    q('INSERT OR IGNORE INTO chat_reads(room_id, user_id, last_read_id) VALUES(?, ?, 0)', [$roomId, $uid]);
    q('UPDATE chat_reads SET last_read_id = MAX(last_read_id, ?) WHERE room_id = ? AND user_id = ?', [$lastId, $roomId, $uid]);
}

function page_chat()
{
    $uid = my_id();
    $roomId = gi('room');
    $with = gi('with');
    if ($with) {
        $ok = false;
        foreach (active_users() as $u) { if ((int)$u['id'] === $with && $with !== $uid) { $ok = true; } }
        if (!$ok) { redirect('chat'); }
        redirect('chat', ['room' => dm_room_id($uid, $with)]);
    }
    $room = $roomId ? chat_room($roomId) : [];
    if ($roomId && !chat_room_has_user($room, $uid)) { redirect('chat'); }

    $unread = chat_unread_map($uid);
    $dmRooms = [];   // 相手の id → 部屋 id
    foreach (array_keys($unread) as $rid) {
        $r = chat_room($rid);
        if ($r && $r['kind'] === 'dm') { $dmRooms[chat_partner($r, $uid)] = $rid; }
    }
    $allId = chat_all_room_id();

    layout_start($room ? chat_room_title($room, $uid) . ' - チャット' : 'チャット', 'chat');
    echo '<div class="chat' . ($room ? ' has-room' : '') . '">';

    // 部屋の一覧
    echo '<aside class="chat-list card"><h2>チャット</h2>';
    $item = function ($href, $label, $n, $on, $sub = '') {
        return '<a class="chat-item' . ($on ? ' on' : '') . '" href="' . h($href) . '"><span>' . h($label) . ($sub ? '<small>' . h($sub) . '</small>' : '') . '</span>'
            . '<span class="badge' . ($n ? '' : ' hide') . '" data-room-badge>' . ($n ? (int)$n : '') . '</span></a>';
    };
    echo $item(url('chat', ['room' => $allId]), '全員', isset($unread[$allId]) ? $unread[$allId] : 0, $roomId === $allId, '全員あてのチャット');
    echo '<div class="chat-sep">個別</div>';
    foreach (active_users() as $u) {
        $pid = (int)$u['id'];
        if ($pid === $uid) { continue; }
        $rid = isset($dmRooms[$pid]) ? $dmRooms[$pid] : 0;
        $href = $rid ? url('chat', ['room' => $rid]) : url('chat', ['with' => $pid]);
        echo $item($href, $u['name'], $rid && isset($unread[$rid]) ? $unread[$rid] : 0, $rid && $rid === $roomId);
    }
    echo '</aside>';

    // メッセージ
    if ($room) {
        echo '<section class="chat-room card" id="chat" data-room="' . (int)$roomId . '" data-api="' . h(url('chat_api')) . '">'
            . '<div class="chat-head"><a class="chat-back" href="' . h(url('chat')) . '" aria-label="一覧へ戻る">‹</a><h2>' . h(chat_room_title($room, $uid)) . '</h2>'
            . ($room['kind'] === 'all' ? '<span class="muted small">全員が読めます</span>' : '<span class="muted small">2人だけのチャット</span>') . '</div>'
            . '<div class="chat-log" id="chat-log" aria-live="polite"><button type="button" class="btn small chat-older hide" id="chat-older">以前のメッセージを読み込む</button></div>'
            . '<form class="chat-form" id="chat-form" autocomplete="off">'
            . '<textarea name="body" id="chat-input" rows="1" maxlength="2000" placeholder="メッセージを入力" required></textarea>'
            . '<button type="submit" class="btn primary">送信</button></form></section>';
    } else {
        echo '<section class="chat-room card chat-empty"><p class="muted">左の一覧から、話す相手か「全員」を選んでください。</p></section>';
    }
    echo '</div>';
    layout_end();
}

function page_chat_api()
{
    header('Content-Type: application/json; charset=UTF-8');
    $uid = my_id();
    $action = is_post() ? post_raw('action') : g('action', 'poll');
    $out = ['ok' => true];

    if ($action === 'badges') {
        $out['badges'] = badge_counts();
        echo json_encode($out, JSON_UNESCAPED_UNICODE);
        exit;
    }

    $roomId = is_post() ? (int)post_raw('room') : gi('room');
    $room = chat_room($roomId);
    if (!chat_room_has_user($room, $uid)) {
        http_response_code(403);
        echo '{"ok":false,"error":"room"}';
        exit;
    }

    if ($action === 'send' && is_post()) {
        $body = inp('body', 2000);
        if ($body === '') { echo '{"ok":false,"error":"empty"}'; exit; }
        q('INSERT INTO chat_messages(room_id, user_id, body, created_at) VALUES(?, ?, ?, ?)', [$roomId, $uid, $body, now()]);
        chat_mark_read($roomId, $uid, (int)db()->lastInsertId());
        $action = 'poll';
    } elseif ($action === 'delete' && is_post()) {
        q('UPDATE chat_messages SET deleted = 1, body = \'\' WHERE id = ? AND room_id = ? AND user_id = ?', [(int)post_raw('id'), $roomId, $uid]);
        $out['deletedId'] = (int)post_raw('id');
        $action = 'poll';
    }

    if ($action === 'poll') {
        $after = is_post() ? (int)post_raw('after') : gi('after');
        $before = is_post() ? 0 : gi('before');
        if ($before > 0) {
            $ms = array_reverse(rows('SELECT * FROM chat_messages WHERE room_id = ? AND id < ? ORDER BY id DESC LIMIT 50', [$roomId, $before]));
            $out['older'] = true;
        } elseif ($after > 0) {
            $ms = rows('SELECT * FROM chat_messages WHERE room_id = ? AND id > ? ORDER BY id LIMIT 200', [$roomId, $after]);
        } else {
            $ms = array_reverse(rows('SELECT * FROM chat_messages WHERE room_id = ? ORDER BY id DESC LIMIT 50', [$roomId]));
            $out['first'] = true;
        }
        $out['messages'] = array_map(function ($m) use ($uid) { return chat_message_json($m, $uid); }, $ms);
        $out['hasOlder'] = $ms ? (bool)val('SELECT 1 FROM chat_messages WHERE room_id = ? AND id < ?', [$roomId, (int)$ms[0]['id']]) : false;
        if ($ms && $before === 0) { chat_mark_read($roomId, $uid, (int)end($ms)['id']); }
        // 最近消されたメッセージ(画面から消すため)
        $out['deleted'] = array_map('intval', array_column(rows('SELECT id FROM chat_messages WHERE room_id = ? AND deleted = 1 ORDER BY id DESC LIMIT 50', [$roomId]), 'id'));
        $out['badges'] = badge_counts();
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}
