<?php
// スケジュール(週:全員 / 月:1人)・予定の表示・登録・編集・削除
if (!defined('IPCDO')) { http_response_code(403); exit; }

function page_schedule()
{
    $view = g('view') === 'month' ? 'month' : 'week';
    layout_start('スケジュール', 'schedule');
    echo '<div class="head-row"><h1>スケジュール</h1>'
        . '<div class="tabs"><a href="' . h(url('schedule', ['view' => 'week'])) . '"' . ($view === 'week' ? ' class="on"' : '') . '>週(全員)</a>'
        . '<a href="' . h(url('schedule', ['view' => 'month'])) . '"' . ($view === 'month' ? ' class="on"' : '') . '>月</a></div></div>';
    if ($view === 'month') { schedule_month(); } else { schedule_week(); }
    layout_end();
}

function schedule_week()
{
    $today = date('Y-m-d');
    $start = valid_date(g('d')) ? g('d') : $today;
    $end = add_days($start, 6);
    $users = active_users();
    // 自分を一番上に
    usort($users, function ($a, $b) { return ((int)$b['id'] === my_id()) - ((int)$a['id'] === my_id()); });
    $events = events_between($start, $end, array_map('intval', array_column($users, 'id')));

    echo '<form class="toolbar" method="get" action="./"><input type="hidden" name="p" value="schedule"><input type="hidden" name="view" value="week">'
        . '<a class="btn" href="' . h(url('schedule', ['view' => 'week', 'd' => add_days($start, -7)])) . '">‹ 前週</a>'
        . '<a class="btn" href="' . h(url('schedule', ['view' => 'week', 'd' => add_days($start, -1)])) . '">‹ 前日</a>'
        . '<a class="btn" href="' . h(url('schedule', ['view' => 'week'])) . '">今日</a>'
        . '<a class="btn" href="' . h(url('schedule', ['view' => 'week', 'd' => add_days($start, 1)])) . '">翌日 ›</a>'
        . '<a class="btn" href="' . h(url('schedule', ['view' => 'week', 'd' => add_days($start, 7)])) . '">翌週 ›</a>'
        . '<input type="date" name="d" value="' . h($start) . '" data-autosubmit>'
        . '<a class="btn primary" href="' . h(url('event_edit', ['date' => $start])) . '">+ 予定を登録</a></form>';

    echo '<div class="card table-wrap"><table class="week"><thead><tr><th class="who">名前</th>';
    for ($d = $start; $d <= $end; $d = add_days($d, 1)) {
        $w = (int)date('w', strtotime($d));
        echo '<th class="' . ($w === 0 ? 'sun' : ($w === 6 ? 'sat' : '')) . ($d === $today ? ' today' : '') . '">' . h(md($d)) . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($users as $u) {
        $uidRow = (int)$u['id'];
        echo '<tr' . ($uidRow === my_id() ? ' class="mine"' : '') . '><th class="who"><a href="' . h(url('schedule', ['view' => 'month', 'uid' => $uidRow, 'ym' => substr($start, 0, 7)])) . '">' . h($u['name']) . '</a></th>';
        for ($d = $start; $d <= $end; $d = add_days($d, 1)) {
            $w = (int)date('w', strtotime($d));
            echo '<td class="' . ($w === 0 ? 'sun' : ($w === 6 ? 'sat' : '')) . ($d === $today ? ' today' : '') . '">';
            foreach ($events as $e) {
                if (!in_array($uidRow, $e['members'], true) || !event_on_day($e, $d)) { continue; }
                echo '<a class="ev" href="' . h(url('event', ['id' => $e['id']])) . '"><span class="ev-time">' . h(event_time_label($e, $d)) . '</span>' . h($e['title']) . '</a>';
            }
            echo '<a class="add" href="' . h(url('event_edit', ['date' => $d, 'uid' => $uidRow])) . '" title="予定を登録" aria-label="' . h(md($d)) . 'に予定を登録">+</a></td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

function schedule_month()
{
    $today = date('Y-m-d');
    $ym = preg_match('/^\d{4}-\d{2}$/', g('ym')) && valid_date(g('ym') . '-01') ? g('ym') : date('Y-m');
    $uid = gi('uid');
    $ok = false;
    foreach (active_users() as $u) { if ((int)$u['id'] === $uid) { $ok = true; } }
    if (!$ok) { $uid = my_id(); }

    $first = $ym . '-01';
    $last = date('Y-m-t', strtotime($first));
    $gridStart = add_days($first, -(int)date('w', strtotime($first)));
    $gridEnd = add_days($last, 6 - (int)date('w', strtotime($last)));
    $events = events_between($gridStart, $gridEnd, [$uid]);
    $prev = date('Y-m', strtotime($first . ' -1 month'));
    $next = date('Y-m', strtotime($first . ' +1 month'));

    echo '<form class="toolbar" method="get" action="./"><input type="hidden" name="p" value="schedule"><input type="hidden" name="view" value="month">'
        . '<a class="btn" href="' . h(url('schedule', ['view' => 'month', 'ym' => $prev, 'uid' => $uid])) . '">‹ 前月</a>'
        . '<strong class="month-title">' . h(date('Y年n月', strtotime($first))) . '</strong>'
        . '<a class="btn" href="' . h(url('schedule', ['view' => 'month', 'ym' => $next, 'uid' => $uid])) . '">翌月 ›</a>'
        . '<a class="btn" href="' . h(url('schedule', ['view' => 'month', 'uid' => $uid])) . '">今月</a>'
        . '<input type="hidden" name="ym" value="' . h($ym) . '">'
        . '<select name="uid" data-autosubmit aria-label="表示する人">';
    foreach (active_users() as $u) {
        echo '<option value="' . (int)$u['id'] . '"' . ((int)$u['id'] === $uid ? ' selected' : '') . '>' . h($u['name']) . '</option>';
    }
    echo '</select><a class="btn primary" href="' . h(url('event_edit', ['date' => $today, 'uid' => $uid])) . '">+ 予定を登録</a></form>';

    echo '<div class="card"><table class="month"><thead><tr>';
    foreach (['日', '月', '火', '水', '木', '金', '土'] as $i => $w) {
        echo '<th class="' . ($i === 0 ? 'sun' : ($i === 6 ? 'sat' : '')) . '">' . $w . '</th>';
    }
    echo '</tr></thead><tbody>';
    for ($d = $gridStart; $d <= $gridEnd; $d = add_days($d, 1)) {
        $w = (int)date('w', strtotime($d));
        if ($w === 0) { echo '<tr>'; }
        $cls = ($w === 0 ? 'sun' : ($w === 6 ? 'sat' : '')) . (substr($d, 0, 7) !== $ym ? ' other' : '') . ($d === $today ? ' today' : '');
        echo '<td class="' . trim($cls) . '"><div class="mday"><a class="add" href="' . h(url('event_edit', ['date' => $d, 'uid' => $uid])) . '" aria-label="' . h(md($d)) . 'に予定を登録">+</a>'
            . '<span>' . (int)date('j', strtotime($d)) . '</span></div>';
        foreach ($events as $e) {
            if (!event_on_day($e, $d)) { continue; }
            echo '<a class="ev" href="' . h(url('event', ['id' => $e['id']])) . '"><span class="ev-time">' . h(event_time_label($e, $d)) . '</span>' . h($e['title']) . '</a>';
        }
        echo '</td>';
        if ($w === 6) { echo '</tr>'; }
    }
    echo '</tbody></table></div>';
}

function load_event($id)
{
    $e = row('SELECT * FROM events WHERE id = ?', [(int)$id]);
    if (!$e) { error_page('予定が見つかりません。削除された可能性があります。', 404); }
    $e['members'] = array_map('intval', array_column(rows('SELECT user_id FROM event_members WHERE event_id = ?', [(int)$id]), 'user_id'));
    return $e;
}

function event_when(array $e)
{
    $sd = substr($e['start_at'], 0, 10);
    $ed = substr($e['end_at'], 0, 10);
    if ((int)$e['all_day']) {
        return md($sd) . ($sd !== $ed ? ' 〜 ' . md($ed) : '') . ' 終日';
    }
    return md($sd) . ' ' . substr($e['start_at'], 11, 5) . ' 〜 ' . ($sd !== $ed ? md($ed) . ' ' : '') . substr($e['end_at'], 11, 5);
}

function page_event()
{
    $e = load_event(gi('id'));
    layout_start($e['title'], 'schedule');
    echo '<p class="crumb"><a href="' . h(url('schedule', ['d' => substr($e['start_at'], 0, 10)])) . '">スケジュール</a> ›</p>';
    echo '<div class="card narrow"><h1>' . h($e['title']) . '</h1>';
    echo '<dl class="props"><dt>日時</dt><dd>' . h(event_when($e)) . '</dd>';
    if ($e['place'] !== '') { echo '<dt>場所</dt><dd>' . h($e['place']) . '</dd>'; }
    echo '<dt>参加者</dt><dd>' . h(implode('、', array_map('user_name', $e['members']))) . '</dd>';
    if ($e['memo'] !== '') { echo '<dt>メモ</dt><dd class="body">' . text_html($e['memo']) . '</dd>'; }
    echo '<dt>登録</dt><dd class="muted">' . h(user_name($e['created_by'])) . '・' . h(dt($e['created_at']))
        . ($e['updated_at'] !== $e['created_at'] ? '(更新 ' . h(dt($e['updated_at'])) . ')' : '') . '</dd></dl>';
    if (event_can_edit($e)) {
        echo '<div class="actions"><a class="btn primary" href="' . h(url('event_edit', ['id' => $e['id']])) . '">編集</a>'
            . '<a class="btn" href="' . h(url('event_edit', ['copy' => $e['id']])) . '">コピーして登録</a>'
            . '<form method="post" action="' . h(url('event_edit', ['id' => $e['id']])) . '" data-confirm="この予定を削除しますか?">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><button type="submit" class="btn danger">削除</button></form></div>';
    }
    echo '</div>';
    layout_end();
}

function page_event_edit()
{
    $id = gi('id');
    $e = $id ? load_event($id) : null;
    if ($e && !event_can_edit($e)) { error_page('この予定を変更できるのは、登録した人・参加者・管理者だけです。', 403); }

    if ($e) {
        $v = [
            'title' => $e['title'], 'place' => $e['place'], 'memo' => $e['memo'], 'all_day' => (int)$e['all_day'],
            'sd' => substr($e['start_at'], 0, 10), 'st' => substr($e['start_at'], 11, 5),
            'ed' => substr($e['end_at'], 0, 10), 'et' => substr($e['end_at'], 11, 5), 'members' => $e['members'],
        ];
    } else {
        $date = valid_date(g('date')) ? g('date') : date('Y-m-d');
        $members = [my_id()];
        $uid = gi('uid');
        foreach (active_users() as $u) { if ((int)$u['id'] === $uid && $uid !== my_id()) { $members[] = $uid; } }
        $v = ['title' => '', 'place' => '', 'memo' => '', 'all_day' => 0, 'sd' => $date, 'st' => '09:00', 'ed' => $date, 'et' => '10:00', 'members' => $members];
        if (gi('copy')) {
            $c = load_event(gi('copy'));
            $v = ['title' => $c['title'], 'place' => $c['place'], 'memo' => $c['memo'], 'all_day' => (int)$c['all_day'],
                'sd' => substr($c['start_at'], 0, 10), 'st' => substr($c['start_at'], 11, 5),
                'ed' => substr($c['end_at'], 0, 10), 'et' => substr($c['end_at'], 11, 5), 'members' => $c['members']];
        }
    }
    $errs = [];

    if (is_post()) {
        if ($e && post_raw('action') === 'delete') {
            q('DELETE FROM events WHERE id = ?', [$id]);
            flash('予定「' . $e['title'] . '」を削除しました。');
            redirect('schedule', ['d' => substr($e['start_at'], 0, 10)]);
        }
        $v['title'] = inl('title', 100);
        $v['place'] = inl('place', 100);
        $v['memo'] = inp('memo', 2000);
        $v['all_day'] = isset($_POST['all_day']) ? 1 : 0;
        $v['sd'] = post_raw('sd');
        $v['ed'] = post_raw('ed');
        $v['st'] = post_raw('st');
        $v['et'] = post_raw('et');
        $activeIds = array_map('intval', array_column(active_users(), 'id'));
        $v['members'] = array_values(array_intersect(post_ids('members'), $activeIds));

        if ($v['title'] === '') { $errs[] = '予定の名前を入力してください。'; }
        if (!valid_date($v['sd'])) { $errs[] = '開始日を正しく入力してください。'; }
        if (!valid_date($v['ed'])) { $v['ed'] = $v['sd']; }
        if ($v['all_day']) {
            $startAt = $v['sd'] . ' 00:00:00';
            $endAt = $v['ed'] . ' 23:59:00';
        } else {
            if (!valid_time($v['st']) || !valid_time($v['et'])) { $errs[] = '時刻を正しく入力してください(例 09:00)。'; }
            $startAt = $v['sd'] . ' ' . $v['st'] . ':00';
            $endAt = $v['ed'] . ' ' . $v['et'] . ':00';
        }
        if (!$errs && $endAt < $startAt) { $errs[] = '終わりの日時が、始まりより前になっています。'; }
        if (!$v['members']) { $errs[] = '参加者を1人以上選んでください。'; }

        if (!$errs) {
            $pdo = db();
            $pdo->beginTransaction();
            if ($e) {
                q('UPDATE events SET title = ?, start_at = ?, end_at = ?, all_day = ?, place = ?, memo = ?, updated_at = ? WHERE id = ?',
                    [$v['title'], $startAt, $endAt, $v['all_day'], $v['place'], $v['memo'], now(), $id]);
                q('DELETE FROM event_members WHERE event_id = ?', [$id]);
                $eid = $id;
            } else {
                $n = now();
                q('INSERT INTO events(title, start_at, end_at, all_day, place, memo, created_by, created_at, updated_at) VALUES(?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$v['title'], $startAt, $endAt, $v['all_day'], $v['place'], $v['memo'], my_id(), $n, $n]);
                $eid = (int)$pdo->lastInsertId();
            }
            foreach ($v['members'] as $m) { q('INSERT INTO event_members(event_id, user_id) VALUES(?, ?)', [$eid, $m]); }
            $pdo->commit();
            flash('予定「' . $v['title'] . '」を' . ($e ? '保存' : '登録') . 'しました。');
            redirect('schedule', ['d' => $v['sd']]);
        }
    }

    $title = $e ? '予定の編集' : '予定の登録';
    layout_start($title, 'schedule');
    echo '<p class="crumb"><a href="' . h(url('schedule', ['d' => $v['sd']])) . '">スケジュール</a> ›</p><h1>' . h($title) . '</h1>';
    echo '<div class="card narrow">';
    foreach ($errs as $er) { echo '<div class="flash ng">' . h($er) . '</div>'; }
    echo '<form method="post" action="' . h(url('event_edit', $id ? ['id' => $id] : [])) . '">' . csrf_field();
    echo '<label class="field"><span>予定</span><input type="text" name="title" value="' . h($v['title']) . '" required maxlength="100" placeholder="例:定例会議"></label>';
    echo '<label class="check"><input type="checkbox" name="all_day" value="1" id="all_day"' . ($v['all_day'] ? ' checked' : '') . '> 終日</label>';
    echo '<div class="when"><div class="when-row"><span class="when-lbl">開始</span><input type="date" name="sd" value="' . h($v['sd']) . '" required>'
        . '<input type="time" name="st" value="' . h($v['st']) . '" step="300" class="time-field"></div>'
        . '<div class="when-row"><span class="when-lbl">終了</span><input type="date" name="ed" value="' . h($v['ed']) . '" required>'
        . '<input type="time" name="et" value="' . h($v['et']) . '" step="300" class="time-field"></div></div>';
    echo '<label class="field"><span>場所</span><input type="text" name="place" value="' . h($v['place']) . '" maxlength="100"></label>';
    echo '<div class="field"><span>参加者</span>' . user_checkboxes('members', $v['members']) . '</div>';
    echo '<label class="field"><span>メモ</span><textarea name="memo" rows="4" maxlength="2000">' . h($v['memo']) . '</textarea></label>';
    echo '<div class="actions"><button type="submit" class="btn primary">' . ($e ? '保存する' : '登録する') . '</button>'
        . '<a class="btn" href="' . h($e ? url('event', ['id' => $id]) : url('schedule', ['d' => $v['sd']])) . '">やめる</a></div>';
    echo '</form></div>';
    layout_end();
}
