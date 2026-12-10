<?php
// IPC Do — 簡易SNS・グループウェア(タイムライン・スケジュール・掲示板・回覧板・チャット)の共通部分
// 配布元:https://github.com/IPC-Develop/ipc-do-release (無保証。利用規約.txt を参照)
// PHP 7.4 以上 + PDO SQLite で動く。データは data/ipcdo.sqlite に保存する。
if (!defined('IPCDO')) { http_response_code(403); exit; }

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Tokyo');

define('APP_NAME', 'IPC Do');
define('APP_VERSION', '1.2.3');
// 不具合報告・ご要望の受付ページ(アプリ名と版を入れた状態で開く)
function report_url() { return 'https://ipc-japan.com/report/?app=do&ver=' . rawurlencode(APP_VERSION); }
define('APP_REPO', 'IPC-Develop/ipc-do-release');   // 更新の確認先(GitHub Releases)
define('DATA_DIR', dirname(__DIR__) . '/data');
define('DB_FILE', DATA_DIR . '/ipcdo.sqlite');

// サーバー上の設定(lib/config.php があれば優先。無ければ既定値。配布物には含めない)
function config($key)
{
    static $c = null;
    if ($c === null) {
        $c = ['idle_timeout' => 8 * 3600];
        if (is_file(__DIR__ . '/config.php')) { $c = array_merge($c, (array)require __DIR__ . '/config.php'); }
    }
    if ($key === 'setup_key' && empty($c['setup_key'])) { return setup_key_file(); }
    return isset($c[$key]) ? $c[$key] : null;
}

// セットアップキー:lib/config.php に無ければ、初回に data/setup_key.txt を作る(サーバーに入れる人だけが読める)
function setup_key_file()
{
    $f = DATA_DIR . '/setup_key.txt';
    if (!is_file($f)) {
        if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0700, true); }
        @file_put_contents($f, bin2hex(random_bytes(8)) . "\n");
        @chmod($f, 0600);
    }
    return trim((string)@file_get_contents($f));
}

/* ====================================================================
   文字列
   ==================================================================== */

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// 入力された文字列を整える(NUL を除き、改行をそろえ、最大 $max 文字に切る)
function clean($s, $max)
{
    $s = is_string($s) ? $s : '';
    $s = str_replace(["\0", "\r\n", "\r"], ['', "\n", "\n"], $s);
    if (!preg_match('//u', $s)) { return ''; }          // UTF-8 として正しくない
    if (preg_match('/^.{0,' . (int)$max . '}/us', $s, $m)) { $s = $m[0]; }
    return trim($s);
}

function oneline($s, $max)
{
    return clean(preg_replace('/[\r\n\t]+/', ' ', is_string($s) ? $s : ''), $max);
}

// POST の値(複数行 / 1行)
function inp($key, $max) { return clean(isset($_POST[$key]) ? $_POST[$key] : '', $max); }
function inl($key, $max) { return oneline(isset($_POST[$key]) ? $_POST[$key] : '', $max); }
function post_raw($key) { return isset($_POST[$key]) && is_string($_POST[$key]) ? $_POST[$key] : ''; }

// GET の値
function g($key, $default = '') { return isset($_GET[$key]) && is_string($_GET[$key]) ? $_GET[$key] : $default; }
function gi($key) { return (int)g($key, '0'); }

// POST で送られた id の配列(チェックボックス)
function post_ids($key)
{
    $out = [];
    if (isset($_POST[$key]) && is_array($_POST[$key])) {
        foreach ($_POST[$key] as $v) { if (is_string($v) && ctype_digit($v)) { $out[(int)$v] = true; } }
    }
    return array_keys($out);
}

// 本文を HTML にする(改行を <br> に、URL をリンクに)
function text_html($s)
{
    $html = nl2br(h($s), false);
    return preg_replace_callback('~https?://[^\s<>"]+~u', function ($m) {
        return '<a href="' . $m[0] . '" target="_blank" rel="noopener noreferrer">' . $m[0] . '</a>';
    }, $html);
}

function is_post() { return $_SERVER['REQUEST_METHOD'] === 'POST'; }

/* ====================================================================
   日付
   ==================================================================== */

function now() { return date('Y-m-d H:i:s'); }

function valid_date($s)
{
    if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) { return false; }
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function valid_time($s) { return is_string($s) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s) === 1; }

function add_days($date, $n) { return date('Y-m-d', strtotime($date . ' ' . ($n >= 0 ? '+' : '') . (int)$n . ' day')); }

function wday($date) { $w = ['日', '月', '火', '水', '木', '金', '土']; return $w[(int)date('w', strtotime($date))]; }

// 2026-12-03 → 12/3(木)
function md($date) { $t = strtotime($date); return date('n/j', $t) . '(' . wday($date) . ')'; }

// 2026-12-03 14:05:00 → 2026/12/3(木) 14:05(今年なら年を省く)
function dt($s)
{
    if (!$s) { return ''; }
    $t = strtotime($s);
    $y = date('Y', $t) === date('Y') ? '' : date('Y/', $t);
    return $y . date('n/j', $t) . '(' . wday(date('Y-m-d', $t)) . ') ' . date('H:i', $t);
}

/* ====================================================================
   データベース
   ==================================================================== */

function db()
{
    static $pdo = null;
    if ($pdo) { return $pdo; }
    if (!class_exists('PDO') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('このサーバーの PHP では SQLite(pdo_sqlite)が使えません。');
    }
    if (!is_dir(DATA_DIR)) { @mkdir(DATA_DIR, 0700, true); }
    $isNew = !file_exists(DB_FILE);
    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    migrate($pdo);
    if ($isNew) { @chmod(DB_FILE, 0600); }
    return $pdo;
}

function migrate(PDO $pdo)
{
    $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($v < 1) { migrate_v1($pdo); }
    if ($v < 2) {
        // 「IDとパスワードを保存する」用のログイン保持(パスワードそのものは保存しない)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS remember_tokens(
                id INTEGER PRIMARY KEY,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                selector TEXT NOT NULL UNIQUE,
                token_hash TEXT NOT NULL,
                expires_at INTEGER NOT NULL,
                created_at TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS remember_tokens_user ON remember_tokens(user_id);
            PRAGMA user_version = 2;
        ");
    }
    if ($v < 3) {
        // 設定(画面から変更)と、タイムライン
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL);
            CREATE TABLE IF NOT EXISTS tl_posts(
                id INTEGER PRIMARY KEY,
                user_id INTEGER NOT NULL REFERENCES users(id),
                body TEXT NOT NULL,
                image TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL,
                activity_at TEXT NOT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS tl_posts_activity ON tl_posts(deleted, created_at);
            CREATE TABLE IF NOT EXISTS tl_likes(
                post_id INTEGER NOT NULL REFERENCES tl_posts(id) ON DELETE CASCADE,
                user_id INTEGER NOT NULL REFERENCES users(id),
                created_at TEXT NOT NULL,
                PRIMARY KEY(post_id, user_id)
            );
            CREATE TABLE IF NOT EXISTS tl_comments(
                id INTEGER PRIMARY KEY,
                post_id INTEGER NOT NULL REFERENCES tl_posts(id) ON DELETE CASCADE,
                user_id INTEGER NOT NULL REFERENCES users(id),
                body TEXT NOT NULL,
                created_at TEXT NOT NULL,
                deleted INTEGER NOT NULL DEFAULT 0
            );
            CREATE INDEX IF NOT EXISTS tl_comments_post ON tl_comments(post_id, id);
            ALTER TABLE users ADD COLUMN tl_seen_at TEXT;
            PRAGMA user_version = 3;
        ");
        // 以前の版で lib/config.php に書いていた組織名を引き継ぐ
        $co = config('company');
        if ($co) {
            $pdo->prepare('INSERT OR IGNORE INTO settings(k, v) VALUES(?, ?)')->execute(['org_name', (string)$co]);
            // 以前の版はメニューに IPC Meet へのリンクがあったため、引き続き表示する
            $pdo->prepare('INSERT OR IGNORE INTO settings(k, v) VALUES(?, ?)')->execute(['meet_url', 'https://ipc-develop.github.io/p2p-meet/']);
        }
        // 以前の版の assets/logo.png があれば、設定のロゴとして引き継ぐ
        $old = dirname(__DIR__) . '/assets/logo.png';
        if (is_file($old) && ($info = @getimagesize($old)) && $info[2] === IMAGETYPE_PNG) {
            $name = 'logo_' . bin2hex(random_bytes(4)) . '.png';
            if (@copy($old, DATA_DIR . '/' . $name)) { $pdo->prepare('INSERT OR IGNORE INTO settings(k, v) VALUES(?, ?)')->execute(['logo', $name]); }
        }
    }
}

/* ---------- 設定(管理者が画面から変更) ---------- */

function setting_defaults()
{
    return [
        'site_name' => 'IPC Do',     // 画面の上部に出す名前
        'org_name' => '',            // 画面の下に出す組織名
        'meet_url' => '',            // メニューの「ビデオ通話」のリンク先(空なら出さない)
        'use_schedule' => '1', 'use_board' => '1', 'use_circular' => '1',
        'logo' => '',                // data/ に保存したロゴのファイル名
        'update_check' => '1',       // 1日1回、新しい版を確認する
        'update_checked_at' => '', 'update_latest' => '',
    ];
}

function setting($k)
{
    static $cache = null;
    if ($cache === null || $k === null) {
        $cache = setting_defaults();
        foreach (rows('SELECT k, v FROM settings') as $r) { $cache[$r['k']] = $r['v']; }
        if ($k === null) { return null; }
    }
    return isset($cache[$k]) ? (string)$cache[$k] : '';
}

function setting_set($k, $v)
{
    q('INSERT OR REPLACE INTO settings(k, v) VALUES(?, ?)', [$k, (string)$v]);
    setting(null);
}

function site_name() { $n = setting('site_name'); return $n !== '' ? $n : APP_NAME; }
function logo_url() { return setting('logo') !== '' ? url('logo') . '&v=' . substr(md5(setting('logo')), 0, 8) : 'assets/icon.png?v=2'; }
function feature_on($f) { return setting('use_' . $f) !== '0'; }

function migrate_v1(PDO $pdo)
{
    $pdo->beginTransaction();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users(
            id INTEGER PRIMARY KEY,
            login_id TEXT NOT NULL UNIQUE COLLATE NOCASE,
            name TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            is_admin INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            sort INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            last_login_at TEXT
        );
        CREATE TABLE IF NOT EXISTS events(
            id INTEGER PRIMARY KEY,
            title TEXT NOT NULL,
            start_at TEXT NOT NULL,
            end_at TEXT NOT NULL,
            all_day INTEGER NOT NULL DEFAULT 0,
            place TEXT NOT NULL DEFAULT '',
            memo TEXT NOT NULL DEFAULT '',
            created_by INTEGER NOT NULL REFERENCES users(id),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS events_range ON events(start_at, end_at);
        CREATE TABLE IF NOT EXISTS event_members(
            event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL REFERENCES users(id),
            PRIMARY KEY(event_id, user_id)
        );
        CREATE INDEX IF NOT EXISTS event_members_user ON event_members(user_id);
        CREATE TABLE IF NOT EXISTS posts(
            id INTEGER PRIMARY KEY,
            title TEXT NOT NULL,
            body TEXT NOT NULL,
            pinned INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NOT NULL REFERENCES users(id),
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            activity_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS post_comments(
            id INTEGER PRIMARY KEY,
            post_id INTEGER NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
            body TEXT NOT NULL,
            created_by INTEGER NOT NULL REFERENCES users(id),
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS post_reads(
            post_id INTEGER NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL REFERENCES users(id),
            read_at TEXT NOT NULL,
            PRIMARY KEY(post_id, user_id)
        );
        CREATE TABLE IF NOT EXISTS circulars(
            id INTEGER PRIMARY KEY,
            title TEXT NOT NULL,
            body TEXT NOT NULL,
            created_by INTEGER NOT NULL REFERENCES users(id),
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS circular_recipients(
            circular_id INTEGER NOT NULL REFERENCES circulars(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL REFERENCES users(id),
            opened_at TEXT,
            confirmed_at TEXT,
            comment TEXT NOT NULL DEFAULT '',
            PRIMARY KEY(circular_id, user_id)
        );
        CREATE INDEX IF NOT EXISTS circular_recipients_user ON circular_recipients(user_id);
        CREATE TABLE IF NOT EXISTS chat_rooms(
            id INTEGER PRIMARY KEY,
            kind TEXT NOT NULL,              -- all: 全員 / dm: 1対1
            dm_key TEXT UNIQUE               -- dm のとき '小さいid-大きいid'
        );
        CREATE TABLE IF NOT EXISTS chat_messages(
            id INTEGER PRIMARY KEY,
            room_id INTEGER NOT NULL REFERENCES chat_rooms(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL REFERENCES users(id),
            body TEXT NOT NULL,
            created_at TEXT NOT NULL,
            deleted INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS chat_messages_room ON chat_messages(room_id, id);
        CREATE TABLE IF NOT EXISTS chat_reads(
            room_id INTEGER NOT NULL REFERENCES chat_rooms(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL REFERENCES users(id),
            last_read_id INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY(room_id, user_id)
        );
        CREATE TABLE IF NOT EXISTS login_failures(
            id INTEGER PRIMARY KEY,
            ip TEXT NOT NULL,
            login_id TEXT NOT NULL,
            at INTEGER NOT NULL
        );
        INSERT INTO chat_rooms(kind, dm_key) VALUES('all', NULL);
        PRAGMA user_version = 1;
    ");
    $pdo->commit();
}

function q($sql, array $params = [])
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}
function rows($sql, array $params = []) { return q($sql, $params)->fetchAll(); }
function row($sql, array $params = []) { $r = q($sql, $params)->fetch(); return $r ? $r : null; }
function val($sql, array $params = []) { return q($sql, $params)->fetchColumn(); }
function ids_sql(array $ids) { return implode(',', array_map('intval', $ids ? $ids : [0])); }

/* ====================================================================
   セッション・ログイン
   ==================================================================== */

function base_path()
{
    $d = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
    return rtrim($d, '/') . '/';
}

function is_https()
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
}

function start_session()
{
    $dir = DATA_DIR . '/sessions';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    if (is_dir($dir) && is_writable($dir)) { session_save_path($dir); }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)config('idle_timeout'));
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    session_name('IPCDO');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => base_path(),
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ログイン中のユーザー(ログインしていなければ null)
function me()
{
    static $u = false;
    if ($u !== false) { return $u; }
    $u = null;
    if (!empty($_SESSION['uid']) && time() - (int)(isset($_SESSION['t']) ? $_SESSION['t'] : 0) > (int)config('idle_timeout')) {
        $_SESSION = [];
    }
    // ログインしていなくても「IDとパスワードを保存する」の印があれば、そのままログインする
    if (empty($_SESSION['uid']) && !remember_login()) { return null; }
    $r = row('SELECT * FROM users WHERE id = ? AND is_active = 1', [(int)$_SESSION['uid']]);
    if (!$r) { $_SESSION = []; remember_clear(); return null; }
    $_SESSION['t'] = time();
    return $u = $r;
}

/* ---------- ログインの保存(30日) ----------
   Cookie には、ランダムな「選択子:合言葉」だけを入れる。データベースには合言葉のハッシュだけを保存し、
   パスワードはどこにも保存しない。ログアウト・パスワード変更・無効化で消える。 */
define('REMEMBER_COOKIE', 'IPCDO_R');
define('LOGINID_COOKIE', 'IPCDO_ID');
define('REMEMBER_DAYS', 30);

function set_cookie($name, $value, $expires)
{
    setcookie($name, $value, [
        'expires' => $expires,
        'path' => base_path(),
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function remember_issue($uid)
{
    $selector = bin2hex(random_bytes(9));
    $secret = bin2hex(random_bytes(32));
    $expires = time() + REMEMBER_DAYS * 86400;
    q('DELETE FROM remember_tokens WHERE expires_at < ?', [time()]);
    q('INSERT INTO remember_tokens(user_id, selector, token_hash, expires_at, created_at) VALUES(?, ?, ?, ?, ?)',
        [(int)$uid, $selector, hash('sha256', $secret), $expires, now()]);
    set_cookie(REMEMBER_COOKIE, $selector . ':' . $secret, $expires);
}

function remember_cookie_parts()
{
    $c = isset($_COOKIE[REMEMBER_COOKIE]) && is_string($_COOKIE[REMEMBER_COOKIE]) ? $_COOKIE[REMEMBER_COOKIE] : '';
    if (!preg_match('/^([a-f0-9]{18}):([a-f0-9]{64})$/', $c, $m)) { return null; }
    return [$m[1], $m[2]];
}

function remember_login()
{
    $parts = remember_cookie_parts();
    if (!$parts) { return false; }
    $t = row('SELECT * FROM remember_tokens WHERE selector = ? AND expires_at > ?', [$parts[0], time()]);
    if (!$t || !hash_equals($t['token_hash'], hash('sha256', $parts[1]))) { remember_clear(); return false; }
    if (!val('SELECT 1 FROM users WHERE id = ? AND is_active = 1', [(int)$t['user_id']])) { remember_clear(); return false; }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$t['user_id'];
    $_SESSION['t'] = time();
    q('UPDATE users SET last_login_at = ? WHERE id = ?', [now(), (int)$t['user_id']]);
    return true;
}

function remember_clear()
{
    $parts = remember_cookie_parts();
    if ($parts) { q('DELETE FROM remember_tokens WHERE selector = ?', [$parts[0]]); }
    if (isset($_COOKIE[REMEMBER_COOKIE])) { set_cookie(REMEMBER_COOKIE, '', time() - 3600); unset($_COOKIE[REMEMBER_COOKIE]); }
}

// その人の保存されたログインをすべて消す(パスワード変更・無効化のとき)
function remember_revoke_user($uid) { q('DELETE FROM remember_tokens WHERE user_id = ?', [(int)$uid]); }

function remembered_login_id()
{
    $v = isset($_COOKIE[LOGINID_COOKIE]) && is_string($_COOKIE[LOGINID_COOKIE]) ? $_COOKIE[LOGINID_COOKIE] : '';
    return login_id_ok($v) ? $v : '';
}

function my_id() { $m = me(); return $m ? (int)$m['id'] : 0; }
function is_admin() { $m = me(); return $m && (int)$m['is_admin'] === 1; }

function require_admin()
{
    if (!is_admin()) { error_page('このページは管理者だけが使えます。', 403); }
}

function csrf()
{
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
    return $_SESSION['csrf'];
}
function csrf_field() { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }
function check_csrf()
{
    $t = post_raw('csrf');
    if ($t === '' && isset($_SERVER['HTTP_X_CSRF_TOKEN'])) { $t = (string)$_SERVER['HTTP_X_CSRF_TOKEN']; }
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        error_page('画面の有効期限が切れました。ページを再読み込みしてから、もう一度操作してください。', 400);
    }
}

function password_ok($pw) { return is_string($pw) && strlen($pw) >= 8 && strlen($pw) <= 200; }
function login_id_ok($id) { return preg_match('/^[A-Za-z0-9._@-]{3,50}$/', $id) === 1; }

/* ====================================================================
   画面
   ==================================================================== */

function url($p, array $args = [])
{
    if ($p === 'home' && !$args) { return './'; }
    return './?' . http_build_query(array_merge(['p' => $p], $args));
}
function redirect($p, array $args = []) { header('Location: ' . url($p, $args)); exit; }

function flash($msg, $type = 'ok') { $_SESSION['flash'][] = [$type, $msg]; }

function send_headers()
{
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
}

// メニューに出す未読の数
function badge_counts()
{
    $uid = my_id();
    return [
        'board' => (int)val('SELECT COUNT(*) FROM posts p LEFT JOIN post_reads r ON r.post_id = p.id AND r.user_id = ?
                             WHERE r.read_at IS NULL OR r.read_at < p.activity_at', [$uid]),
        'circular' => (int)val('SELECT COUNT(*) FROM circular_recipients WHERE user_id = ? AND confirmed_at IS NULL', [$uid]),
        'chat' => chat_unread_total($uid),
        'home' => tl_unseen_count($uid),
    ];
}

function layout_start($title, $active = '')
{
    $m = me();
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . h($title) . ' | ' . h(site_name()) . '</title>'
        . '<link rel="icon" href="' . h(logo_url()) . '"><link rel="apple-touch-icon" href="' . h(logo_url()) . '">'
        . '<link rel="stylesheet" href="assets/do.css?v=' . APP_VERSION . '">'
        . '<script src="assets/do.js?v=' . APP_VERSION . '" defer></script>'
        . '</head><body' . ($m ? ' data-csrf="' . h(csrf()) . '"' : '') . '>';
    echo '<header class="top"><div class="top-in">';
    echo '<a class="brand" href="./"><img class="brand-logo" src="' . h(logo_url()) . '" alt="" height="40">' . h(site_name()) . '</a>';
    if ($m) {
        $b = badge_counts();
        // [名前, 未読数, アイコン]。スマホでは画面の下にアイコン付きで並べる(管理は PC の上部とホームから)
        $items = ['home' => ['ホーム', $b['home'], '⌂']];
        if (feature_on('schedule')) { $items['schedule'] = ['スケジュール', 0, '▦']; }
        if (feature_on('board')) { $items['board'] = ['掲示板', $b['board'], '☰']; }
        if (feature_on('circular')) { $items['circular'] = ['回覧板', $b['circular'], '✓']; }
        $items['chat'] = ['チャット', $b['chat'], '✉'];
        // 外部リンク(ビデオ通話など)。4 番目の値があれば別タブで開く
        if (setting('meet_url') !== '') { $items['meet'] = ['ビデオ通話', 0, '☎', setting('meet_url')]; }
        if (is_admin()) { $items['users'] = ['管理', 0, '⚙']; }
        echo '<nav class="menu" aria-label="メニュー">';
        foreach ($items as $p => $it) {
            $ext = isset($it[3]);
            echo '<a href="' . h($ext ? $it[3] : url($p)) . '"' . ($ext ? ' target="_blank" rel="noopener"' : '') . ' class="m-' . h($p) . ($active === $p ? ' on" aria-current="page"' : '"') . '>'
                . '<span class="ico" aria-hidden="true">' . $it[2] . '</span><span class="lbl">' . h($it[0]) . '</span>' . ($it[1] > 0 ? '<span class="badge" data-badge="' . h($p) . '">' . ($it[1] > 99 ? '99+' : $it[1]) . '</span>' : '<span class="badge hide" data-badge="' . h($p) . '"></span>')
                . '</a>';
        }
        echo '</nav>';
        echo '<div class="me"><a href="' . h(url('account')) . '" title="パスワードの変更">' . h($m['name']) . '</a>'
            . '<form method="post" action="' . h(url('logout')) . '">' . csrf_field() . '<button type="submit" class="link">ログアウト</button></form></div>';
    }
    echo '</div></header><main class="wrap">';
    if ($m && is_admin()) { echo update_banner(); }
    if (!empty($_SESSION['flash'])) {
        foreach ($_SESSION['flash'] as $f) { echo '<div class="flash ' . h($f[0]) . '">' . h($f[1]) . '</div>'; }
        unset($_SESSION['flash']);
    }
}

function layout_end()
{
    echo '</main><footer class="foot">' . (site_name() !== APP_NAME ? h(site_name()) . ' · ' : '') . (setting('org_name') !== '' ? h(setting('org_name')) . ' · ' : '')
        . '<a href="' . h(url('about')) . '">' . APP_NAME . ' ' . APP_VERSION . ' · 利用規約</a> · <a href="' . h(report_url()) . '" target="_blank" rel="noopener">不具合報告・ご要望</a></footer></body></html>';
}

function error_page($msg, $code = 400)
{
    http_response_code($code);
    layout_start('エラー');
    echo '<div class="card"><h1>うまくいきませんでした</h1><p>' . h($msg) . '</p><p><a href="./">ホームへ戻る</a></p></div>';
    layout_end();
    exit;
}

function fatal_page($msg)
{
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8"><meta name="robots" content="noindex">'
        . '<title>' . APP_NAME . '</title></head><body><h1>' . APP_NAME . '</h1><p>' . h($msg) . '</p></body></html>';
    exit;
}

// ページ送り
function pager($total, $per, $cur, $p, array $args = [])
{
    $pages = (int)ceil($total / $per);
    if ($pages <= 1) { return ''; }
    $html = '<nav class="pager">';
    if ($cur > 1) { $html .= '<a href="' . h(url($p, $args + ['pg' => $cur - 1])) . '">‹ 前へ</a>'; }
    $html .= '<span>' . $cur . ' / ' . $pages . '</span>';
    if ($cur < $pages) { $html .= '<a href="' . h(url($p, $args + ['pg' => $cur + 1])) . '">次へ ›</a>'; }
    return $html . '</nav>';
}

function page_num() { $n = gi('pg'); return $n > 0 ? $n : 1; }

/* ====================================================================
   ユーザー
   ==================================================================== */

// 有効なユーザー(並び順)
function active_users()
{
    static $list = null;
    if ($list === null) { $list = rows('SELECT id, name FROM users WHERE is_active = 1 ORDER BY sort, id'); }
    return $list;
}

// id → 名前(無効にしたユーザーも含む)
function user_name($id)
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (rows('SELECT id, name, is_active FROM users') as $r) {
            $map[(int)$r['id']] = $r['name'] . ((int)$r['is_active'] ? '' : '(無効)');
        }
    }
    return isset($map[(int)$id]) ? $map[(int)$id] : '(削除されたユーザー)';
}

// ユーザーを選ぶチェックボックス
function user_checkboxes($name, array $checked, $excludeId = 0)
{
    $html = '<div class="checks" data-group="' . h($name) . '">'
        . '<div class="checks-tools"><button type="button" class="btn small" data-check-all="' . h($name) . '">全員を選ぶ</button>'
        . '<button type="button" class="btn small" data-check-none="' . h($name) . '">選択を外す</button></div>';
    foreach (active_users() as $u) {
        if ((int)$u['id'] === (int)$excludeId) { continue; }
        $html .= '<label class="check"><input type="checkbox" name="' . h($name) . '[]" value="' . (int)$u['id'] . '"'
            . (in_array((int)$u['id'], $checked, true) ? ' checked' : '') . '> ' . h($u['name']) . '</label>';
    }
    return $html . '</div>';
}

/* ====================================================================
   スケジュール(ホームとスケジュールで使う)
   ==================================================================== */

// $from〜$to(Y-m-d、両端を含む)に重なる予定。$uids を渡すとその人が参加する予定だけ
function events_between($from, $to, $uids = null)
{
    $sql = 'SELECT DISTINCT e.* FROM events e';
    $where = ' WHERE e.start_at <= ? AND e.end_at >= ?';
    if ($uids !== null) {
        if (!$uids) { return []; }
        $sql .= ' JOIN event_members m ON m.event_id = e.id';
        $where .= ' AND m.user_id IN (' . ids_sql($uids) . ')';
    }
    $events = rows($sql . $where . ' ORDER BY e.all_day DESC, e.start_at, e.id', [$to . ' 23:59:59', $from . ' 00:00:00']);
    if (!$events) { return []; }
    $members = [];
    foreach (rows('SELECT event_id, user_id FROM event_members WHERE event_id IN (' . ids_sql(array_column($events, 'id')) . ')') as $r) {
        $members[(int)$r['event_id']][] = (int)$r['user_id'];
    }
    foreach ($events as &$e) { $e['members'] = isset($members[(int)$e['id']]) ? $members[(int)$e['id']] : []; }
    unset($e);
    return $events;
}

function event_on_day(array $e, $day)
{
    return substr($e['start_at'], 0, 10) <= $day && substr($e['end_at'], 0, 10) >= $day;
}

// その日の欄に出す時刻
function event_time_label(array $e, $day)
{
    if ((int)$e['all_day']) { return '終日'; }
    $sd = substr($e['start_at'], 0, 10);
    $ed = substr($e['end_at'], 0, 10);
    $st = substr($e['start_at'], 11, 5);
    $et = substr($e['end_at'], 11, 5);
    if ($sd === $day && $ed === $day) { return $st . '-' . $et; }
    if ($sd === $day) { return $st . '〜'; }
    if ($ed === $day) { return '〜' . $et; }
    return '終日';
}

function event_can_edit(array $e)
{
    if (is_admin() || (int)$e['created_by'] === my_id()) { return true; }
    return (bool)val('SELECT 1 FROM event_members WHERE event_id = ? AND user_id = ?', [(int)$e['id'], my_id()]);
}

/* ====================================================================
   チャット(メニューの未読数で使う)
   ==================================================================== */

function chat_all_room_id() { return (int)val("SELECT id FROM chat_rooms WHERE kind = 'all' ORDER BY id LIMIT 1"); }

function dm_key($a, $b) { $a = (int)$a; $b = (int)$b; return min($a, $b) . '-' . max($a, $b); }

// 自分が入れる部屋ごとの未読数 [room_id => 数]
function chat_unread_map($uid)
{
    $rs = rows("SELECT r.id, COALESCE(cr.last_read_id, 0) AS last_read
                FROM chat_rooms r
                LEFT JOIN chat_reads cr ON cr.room_id = r.id AND cr.user_id = ?
                WHERE r.kind = 'all' OR r.dm_key LIKE ? OR r.dm_key LIKE ?",
        [$uid, $uid . '-%', '%-' . $uid]);
    // dm_key は '小さいid-大きいid' なので、上の LIKE で自分が入っている部屋だけになる
    $map = [];
    foreach ($rs as $r) {
        $n = (int)val('SELECT COUNT(*) FROM chat_messages WHERE room_id = ? AND id > ? AND user_id <> ? AND deleted = 0',
            [(int)$r['id'], (int)$r['last_read'], $uid]);
        $map[(int)$r['id']] = $n;
    }
    return $map;
}

function chat_unread_total($uid) { return array_sum(chat_unread_map($uid)); }

function chat_room($id)
{
    static $cache = [];
    if (!isset($cache[$id])) { $cache[$id] = row('SELECT * FROM chat_rooms WHERE id = ?', [(int)$id]); }
    return $cache[$id] ? $cache[$id] : [];
}

// 1対1の部屋の相手の id
function chat_partner(array $room, $uid)
{
    $p = explode('-', (string)$room['dm_key']);
    return (int)$p[0] === (int)$uid ? (int)$p[1] : (int)$p[0];
}

function chat_room_title(array $room, $uid)
{
    if (!$room) { return ''; }
    return $room['kind'] === 'all' ? '全員' : user_name(chat_partner($room, $uid));
}

function chat_room_has_user(array $room, $uid)
{
    if (!$room) { return false; }
    if ($room['kind'] === 'all') { return true; }
    $p = explode('-', (string)$room['dm_key']);
    return count($p) === 2 && ((int)$p[0] === (int)$uid || (int)$p[1] === (int)$uid);
}

/* ====================================================================
   起動
   ==================================================================== */

function app_run()
{
    send_headers();
    try {
        db();
    } catch (Throwable $e) {
        error_log('IPC Do: ' . $e->getMessage());
        fatal_page('データベースを開けませんでした。サーバーの PHP で SQLite が使えるか、Do/data フォルダーに書き込みできるかを確認してください。');
    }
    start_session();

    $pages = [
        'home' => 'home',
        'login' => 'login', 'logout' => 'login', 'setup' => 'setup',
        'schedule' => 'schedule', 'event' => 'schedule', 'event_edit' => 'schedule',
        'board' => 'board', 'post' => 'board', 'post_edit' => 'board',
        'circular' => 'circular', 'circ' => 'circular', 'circ_new' => 'circular',
        'chat' => 'chat', 'chat_api' => 'chat',
        'users' => 'admin', 'user' => 'admin', 'settings' => 'admin', 'update' => 'update',
        'account' => 'account',
        'tl' => 'home', 'tl_img' => 'home', 'logo' => 'about', 'about' => 'about',
    ];
    $p = g('p', 'home');
    if (!isset($pages[$p])) { $p = 'home'; }

    $hasUsers = (int)val('SELECT COUNT(*) FROM users') > 0;
    if (!$hasUsers && $p !== 'setup') { redirect('setup'); }
    if ($hasUsers && $p === 'setup') { redirect('home'); }
    foreach (['schedule' => ['schedule', 'event', 'event_edit'], 'board' => ['board', 'post', 'post_edit'], 'circular' => ['circular', 'circ', 'circ_new']] as $f => $ps) {
        if (!feature_on($f) && in_array($p, $ps, true)) { $p = 'home'; }
    }
    if (!in_array($p, ['login', 'setup', 'logo', 'about'], true) && !me()) {
        if ($p === 'chat_api') { http_response_code(401); header('Content-Type: application/json'); echo '{"error":"login"}'; exit; }
        redirect('login');
    }
    if (is_post()) { check_csrf(); }

    require_once __DIR__ . '/pages/' . $pages[$p] . '.php';
    call_user_func('page_' . $p);
}

/* ====================================================================
   タイムライン(共通部分)
   ==================================================================== */

// 前回ホームを見てから増えた、他の人の投稿と、自分の投稿へのコメント
function tl_unseen_count($uid)
{
    $seen = (string)val('SELECT tl_seen_at FROM users WHERE id = ?', [(int)$uid]);
    if ($seen === '') { $seen = '0000'; }
    return (int)val('SELECT COUNT(*) FROM tl_posts WHERE deleted = 0 AND user_id <> ? AND created_at > ?', [(int)$uid, $seen])
        + (int)val('SELECT COUNT(*) FROM tl_comments c JOIN tl_posts p ON p.id = c.post_id WHERE c.deleted = 0 AND p.deleted = 0 AND p.user_id = ? AND c.user_id <> ? AND c.created_at > ?', [(int)$uid, (int)$uid, $seen]);
}

/* ====================================================================
   更新の確認(GitHub Releases。送るのは版の問い合わせのみで、利用者のデータは送らない)
   ==================================================================== */

function http_get($url, $timeout = 10)
{
    $ua = 'IPC-Do-Updater/' . APP_VERSION;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        // Windows の PHP は CA 証明書の一覧を持たないことが多いため、Windows の証明書ストアで https の相手を確認する
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA') && (string)ini_get('curl.cainfo') === '' && (string)ini_get('openssl.cafile') === '') { curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA); }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json, */*']]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $body !== false && $code >= 200 && $code < 300 ? $body : null;
    }
    if (!ini_get('allow_url_fopen')) { return null; }
    $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => $ua, 'header' => "Accept: application/vnd.github+json, */*\r\n", 'follow_location' => 1, 'ignore_errors' => false]]);
    $body = @file_get_contents($url, false, $ctx);
    return $body === false ? null : $body;
}

// 最新の版の情報 ['version', 'zip', 'sha256', 'notes', 'url', 'published'] または null
function update_latest_release()
{
    $api = config('update_api') ?: 'https://api.github.com/repos/' . APP_REPO . '/releases/latest';   // update_api は動作確認用
    $j = http_get($api, 8);
    $r = $j ? json_decode($j, true) : null;
    if (!is_array($r) || empty($r['tag_name'])) { return null; }
    $ver = ltrim((string)$r['tag_name'], 'vV');
    $zip = $sha = '';
    foreach (isset($r['assets']) && is_array($r['assets']) ? $r['assets'] : [] as $a) {
        $n = isset($a['name']) ? (string)$a['name'] : '';
        if (preg_match('/^ipc-do-[\d.]+\.zip$/', $n)) { $zip = (string)$a['browser_download_url']; }
        if (preg_match('/^ipc-do-[\d.]+\.zip\.sha256$/', $n)) { $sha = (string)$a['browser_download_url']; }
    }
    return ['version' => $ver, 'zip' => $zip, 'sha256' => $sha, 'notes' => isset($r['body']) ? (string)$r['body'] : '',
        'url' => isset($r['html_url']) ? (string)$r['html_url'] : '', 'published' => isset($r['published_at']) ? substr((string)$r['published_at'], 0, 10) : ''];
}

// 管理者が画面を開いたとき、1日1回だけ確認する(設定でオフにできる)
function update_check_daily()
{
    if (setting('update_check') === '0') { return; }
    $at = setting('update_checked_at');
    if ($at !== '' && time() - strtotime($at) < 86400) { return; }
    setting_set('update_checked_at', now());   // 失敗しても1日は再試行しない
    $r = update_latest_release();
    if ($r) { setting_set('update_latest', $r['version']); }
}

function update_banner()
{
    try { update_check_daily(); } catch (Throwable $e) { return ''; }
    $latest = setting('update_latest');
    if ($latest === '' || version_compare($latest, APP_VERSION, '<=') || g('p') === 'update') { return ''; }
    return '<div class="flash info">新しい版(' . h($latest) . ')が公開されています。<a href="' . h(url('update')) . '">更新の画面へ</a></div>';
}