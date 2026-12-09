<?php
// ブラウザの JavaScript のエラーを受け取って、エラーの記録 (hpx_errlog.php) に残す。
//   ページの <head> の errlog_js() が navigator.sendBeacon で送ってくる。返事は空 (204)。
//   ログインしていなくても受け取る (ログイン画面のエラーも残すため)。数が多すぎないように、1時間に ERRLOG_JS_HOUR 件まで。
//   同じエラーは10分に1回だけ書く (hpx_errlog.php)。ログインの情報は読むだけで、新しく作らない。
declare(strict_types=1);
require_once __DIR__ . '/hpx_auth.php';

const ERRLOG_JS_HOUR = 200;

http_response_code(204);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !function_exists('err_write')) exit;
// 1時間あたりの件数
$cntPath = err_dir() . '/js_count.json';
$ok = false;
json_update($cntPath, function (array $c) use (&$ok) {
    $h = date('YmdH');
    if (($c['h'] ?? '') !== $h) $c = ['h' => $h, 'n' => 0];
    $ok = (int)$c['n'] < ERRLOG_JS_HOUR;
    if ($ok) $c['n'] = (int)$c['n'] + 1;
    return $c;
});
if (!$ok) exit;
// ログインしている人 (クッキーがあるときだけセッションを開く)
if (isset($_COOKIE['hpxfence'])) {
    auth_session_start();
    $uid = (string)($_SESSION['uid'] ?? '');
    if (is_uid($uid)) $GLOBALS['UID'] = $uid;
    $as = (string)($_SESSION['view_as'] ?? '');
    if ($as !== '' && is_uid($uid)) { $GLOBALS['HPX_VIEWER'] = ['id' => $uid]; $GLOBALS['UID'] = $as; }
    session_write_close();
}
$in = fn(string $k, int $max) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max);
$msg = $in('m', 800);
if ($msg === '') exit;
$file = preg_replace('/[^A-Za-z0-9_.\-]/', '', $in('f', 80)) ?? '';
$st = $in('st', 1500);
// 呼び出し履歴の URL はファイル名だけに
$st = preg_replace('#https?://[^\s)]+/([^/\s)?]+)(\?[^\s):]*)?#', '$1', $st) ?? $st;
err_write(['kind' => 'js', 'level' => 'JS', 'msg' => $msg, 'file' => $file, 'line' => (int)$in('l', 10),
    'trace' => $st, 'page' => err_page('/' . ltrim($in('p', 300), '/')), 'method' => 'GET',
    'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)]);
