<?php
// ユーザー管理(管理者だけ)
if (!defined('IPCDO')) { http_response_code(403); exit; }

function page_users()
{
    require_admin();
    $list = rows('SELECT * FROM users ORDER BY is_active DESC, sort, id');
    layout_start('ユーザー管理', 'users');
    echo '<div class="head-row"><h1>管理</h1>' . admin_tabs('users') . '</div>';
    echo '<div class="toolbar"><a class="btn primary" href="' . h(url('user')) . '">+ ユーザーを登録</a></div>';
    echo '<div class="card table-wrap"><table class="list">';
    echo '<thead><tr><th>名前</th><th>ログインID</th><th>権限</th><th>状態</th><th>最終ログイン</th><th></th></tr></thead><tbody>';
    foreach ($list as $u) {
        echo '<tr' . ((int)$u['is_active'] ? '' : ' class="dim"') . '>'
            . '<td>' . h($u['name']) . '</td>'
            . '<td>' . h($u['login_id']) . '</td>'
            . '<td>' . ((int)$u['is_admin'] ? '<span class="tag navy">管理者</span>' : '一般') . '</td>'
            . '<td>' . ((int)$u['is_active'] ? '有効' : '<span class="tag gray">無効</span>') . '</td>'
            . '<td class="nowrap">' . ($u['last_login_at'] ? h(dt($u['last_login_at'])) : '<span class="muted">なし</span>') . '</td>'
            . '<td><a class="btn small" href="' . h(url('user', ['id' => $u['id']])) . '">編集</a></td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="muted small">退職などで使わなくなったユーザーは「無効」にしてください。ログインできなくなり、選択肢にも出なくなります(書き込んだ内容は残ります)。</p>';
    layout_end();
}

function page_user()
{
    require_admin();
    $id = gi('id');
    $u = $id ? row('SELECT * FROM users WHERE id = ?', [$id]) : null;
    if ($id && !$u) { error_page('ユーザーが見つかりません。', 404); }
    $v = $u ? $u : ['login_id' => '', 'name' => '', 'is_admin' => 0, 'is_active' => 1, 'sort' => 0];
    $errs = [];

    if (is_post()) {
        $v['login_id'] = inl('login_id', 50);
        $v['name'] = inl('name', 50);
        $v['is_admin'] = isset($_POST['is_admin']) ? 1 : 0;
        $v['is_active'] = isset($_POST['is_active']) ? 1 : 0;
        $v['sort'] = (int)inl('sort', 6);
        $pw = post_raw('password');

        if (!login_id_ok($v['login_id'])) { $errs[] = 'ログインIDは、半角英数字と「. _ @ -」で3〜50文字にしてください。'; }
        elseif (val('SELECT 1 FROM users WHERE login_id = ? AND id <> ?', [$v['login_id'], $id])) { $errs[] = 'そのログインIDは、ほかのユーザーが使っています。'; }
        if ($v['name'] === '') { $errs[] = '名前を入力してください。'; }
        if (!$u || $pw !== '') {
            if (!password_ok($pw)) { $errs[] = 'パスワードは8文字以上にしてください。'; }
        }
        if ($u && $id === my_id() && !$v['is_active']) { $errs[] = '自分自身を無効にすることはできません。'; }
        if ($u && (int)$u['is_admin'] && (int)$u['is_active'] && (!$v['is_admin'] || !$v['is_active'])) {
            $others = (int)val('SELECT COUNT(*) FROM users WHERE is_admin = 1 AND is_active = 1 AND id <> ?', [$id]);
            if ($others === 0) { $errs[] = '管理者が1人もいなくなるため、このユーザーの管理者権限は外せません。'; }
        }

        if (!$errs) {
            if ($u) {
                q('UPDATE users SET login_id = ?, name = ?, is_admin = ?, is_active = ?, sort = ? WHERE id = ?',
                    [$v['login_id'], $v['name'], $v['is_admin'], $v['is_active'], $v['sort'], $id]);
                if ($pw !== '') { q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]); }
                // パスワードを変えた・無効にしたときは、その人の保存されたログインを消す
                if ($pw !== '' || !$v['is_active']) { remember_revoke_user($id); }
                flash($v['name'] . ' さんの情報を保存しました。' . ($pw !== '' ? '新しいパスワードを本人に伝えてください。' : ''));
            } else {
                q('INSERT INTO users(login_id, name, password_hash, is_admin, is_active, sort, created_at) VALUES(?, ?, ?, ?, ?, ?, ?)',
                    [$v['login_id'], $v['name'], password_hash($pw, PASSWORD_DEFAULT), $v['is_admin'], $v['is_active'], $v['sort'], now()]);
                flash($v['name'] . ' さんを登録しました。ログインIDとパスワードを本人に伝えてください。');
            }
            redirect('users');
        }
    }

    $title = $u ? 'ユーザーの編集' : 'ユーザーの登録';
    layout_start($title, 'users');
    echo '<p class="crumb"><a href="' . h(url('users')) . '">ユーザー管理</a> ›</p><h1>' . h($title) . '</h1>';
    echo '<div class="card narrow">';
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('user', $id ? ['id' => $id] : [])) . '">' . csrf_field();
    echo '<label class="field"><span>名前</span><input type="text" name="name" value="' . h($v['name']) . '" required maxlength="50"></label>';
    echo '<label class="field"><span>ログインID(半角英数字と . _ @ -)</span><input type="text" name="login_id" value="' . h($v['login_id']) . '" required maxlength="50" autocapitalize="off" autocomplete="off"></label>';
    echo '<label class="field"><span>' . ($u ? '新しいパスワード(変える場合だけ入力。8文字以上)' : 'パスワード(8文字以上)') . '</span>'
        . '<input type="text" name="password" ' . ($u ? '' : 'required ') . 'minlength="8" autocomplete="off" autocapitalize="off" spellcheck="false"></label>';
    echo '<label class="field"><span>並び順(小さい数ほど上。同じなら登録順)</span><input type="number" name="sort" value="' . (int)$v['sort'] . '" class="short"></label>';
    echo '<label class="check"><input type="checkbox" name="is_admin" value="1"' . ((int)$v['is_admin'] ? ' checked' : '') . '> 管理者(ユーザーの登録・編集ができる)</label>';
    echo '<label class="check"><input type="checkbox" name="is_active" value="1"' . ((int)$v['is_active'] ? ' checked' : '') . '> 有効(外すとログインできなくなる)</label>';
    echo '<div class="actions"><button type="submit" class="btn primary">' . ($u ? '保存する' : '登録する') . '</button>'
        . '<a class="btn" href="' . h(url('users')) . '">戻る</a></div>';
    echo '</form></div>';
    layout_end();
}

// 管理の画面の切り替え(ユーザー・設定・更新)
function admin_tabs($on)
{
    $t = ['users' => 'ユーザー', 'settings' => '設定', 'update' => '更新'];
    $h = '<nav class="tabs">';
    foreach ($t as $p => $l) { $h .= '<a href="' . h(url($p)) . '"' . ($on === $p ? ' class="on"' : '') . '>' . h($l) . '</a>'; }
    return $h . '</nav>';
}

// 設定(名称・組織名・ロゴ・使う機能・ビデオ通話のリンク・更新の確認)
function page_settings()
{
    require_admin();
    $errs = [];
    if (is_post()) {
        $site = inl('site_name', 40);
        $org = inl('org_name', 80);
        $meet = inl('meet_url', 300);
        if ($site === '') { $errs[] = '名称を入力してください。'; }
        if ($meet !== '' && !preg_match('~^https?://~', $meet)) { $errs[] = 'ビデオ通話のリンク先は、http:// または https:// から始まる URL を入力してください。'; }
        $logo = null;
        if (!empty($_FILES['logo']) && (int)$_FILES['logo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $f = $_FILES['logo'];
            $info = (int)$f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && (int)$f['size'] <= 1024 * 1024 ? @getimagesize($f['tmp_name']) : false;
            $ext = $info ? [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif'][$info[2]] ?? '' : '';
            if ($ext === '') { $errs[] = 'ロゴは 1MB 以下の PNG・JPEG・GIF 画像を指定してください。'; }
            else {
                $name = 'logo_' . bin2hex(random_bytes(4)) . '.' . $ext;
                if (@move_uploaded_file($f['tmp_name'], DATA_DIR . '/' . $name)) { $logo = $name; } else { $errs[] = 'ロゴを保存できませんでした。data フォルダーの書き込み権限をご確認ください。'; }
            }
        }
        if (!$errs) {
            setting_set('site_name', $site);
            setting_set('org_name', $org);
            setting_set('meet_url', $meet);
            foreach (['schedule', 'board', 'circular'] as $k) { setting_set('use_' . $k, isset($_POST['use_' . $k]) ? '1' : '0'); }
            setting_set('update_check', isset($_POST['update_check']) ? '1' : '0');
            if ($logo !== null || isset($_POST['logo_reset'])) {
                if (setting('logo') !== '') { @unlink(DATA_DIR . '/' . basename(setting('logo'))); }
                setting_set('logo', $logo !== null ? $logo : '');
            }
            flash('設定を保存しました。');
            redirect('settings');
        }
    }
    layout_start('設定', 'users');
    echo '<div class="head-row"><h1>管理</h1>' . admin_tabs('settings') . '</div>';
    echo '<div class="card narrow">';
    foreach ($errs as $e) { echo '<div class="flash ng">' . h($e) . '</div>'; }
    echo '<form method="post" action="' . h(url('settings')) . '" enctype="multipart/form-data">' . csrf_field();
    echo '<label class="field"><span>名称(画面の左上に表示)</span><input type="text" name="site_name" value="' . h(setting('site_name')) . '" maxlength="40" required></label>';
    echo '<label class="field"><span>組織名(画面の下に表示。任意)</span><input type="text" name="org_name" value="' . h(setting('org_name')) . '" maxlength="80"></label>';
    echo '<div class="field"><span>ロゴ(PNG・JPEG・GIF、1MB まで。高さ 40px 程度で表示)</span><div class="logo-row"><img src="' . h(logo_url()) . '" alt="" height="40">'
        . '<input type="file" name="logo" accept="image/png,image/jpeg,image/gif">'
        . (setting('logo') !== '' ? '<label class="check"><input type="checkbox" name="logo_reset" value="1"> 既定のロゴに戻す</label>' : '') . '</div></div>';
    echo '<div class="field"><span>使用する機能(タイムラインとチャットは常に使用します)</span>';
    foreach (['schedule' => 'スケジュール', 'board' => '掲示板', 'circular' => '回覧板'] as $k => $l) {
        echo '<label class="check"><input type="checkbox" name="use_' . $k . '" value="1"' . (feature_on($k) ? ' checked' : '') . '> ' . h($l) . '</label>';
    }
    echo '</div>';
    echo '<label class="field"><span>ビデオ通話のリンク先(任意。入力するとメニューに「ビデオ通話」を表示)</span><input type="text" name="meet_url" value="' . h(setting('meet_url')) . '" maxlength="300" placeholder="https://"></label>';
    echo '<div class="field"><span>更新の確認</span><label class="check"><input type="checkbox" name="update_check" value="1"' . (setting('update_check') !== '0' ? ' checked' : '') . '> 1日1回、新しい版が公開されているかを確認する</label>'
        . '<p class="muted small">確認のため GitHub に接続します。送信するのは版の問い合わせのみで、登録された内容は送信しません。</p></div>';
    echo '<div class="actions"><button type="submit" class="btn primary">保存</button></div></form></div>';
    layout_end();
}
