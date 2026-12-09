<?php
// エラーの記録 (2026-12-09 TARO要望)。利用者の画面でトラブルが起きたとき、サーバー管理者が原因の見当をつけるため。
//   いつ・どのページ・どんなエラー・どのユーザーかを データフォルダの errors/errors.jsonl に1行ずつ残す (data/.htaccess で外から開けない)。
//   ・PHP のエラー: 警告 (warning) 以上と、ページが途中で止まるエラー。@ を付けて黙らせたものと、notice・deprecated は残さない
//   ・ブラウザの JavaScript のエラー: errlog_js() をページの <head> に入れ、errlog.php へ送る
//   見るのは、歯車の「エラーの記録」(errors.php、サーバー管理者だけ)。
//   大きくなりすぎないように: 同じエラー (場所と内容が同じもの) は ERR_SAME_S 秒に1回だけ書く (回数は数える)。
//   ファイルが ERR_MAX_BYTES をこえたら、新しい方の半分くらいだけ残す。
//   秘密を書かない: 送った内容 ($_POST) やクッキーは書かない。URL の合言葉・トークンらしい値と、長い英数字の並びは *** にする。
//   PHP の呼び出し履歴は、関数に渡した値 (引数) を消して、ファイル名・行・関数名だけにする。
//   hpx_config.php の最初で読む (アプリのページも、hpx_config.php を読む情報サイトのページも、これで記録される)。
declare(strict_types=1);

const ERR_MAX_BYTES = 1048576;   // 1MB をこえたら古い分を消す
const ERR_SAME_S = 600;          // 同じエラーは10分に1回だけ書く
const ERR_MSG_MAX = 1000;        // メッセージはこの文字数まで

function err_dir(): string
{
    $d = trim((string)($GLOBALS['HPX_DATA_DIR'] ?? ''));
    return rtrim($d !== '' ? $d : __DIR__ . '/data', '/') . '/errors';
}
function err_file(): string { return err_dir() . '/errors.jsonl'; }

// 秘密らしいものを隠す
function err_mask(string $s): string
{
    $s = preg_replace('/\bsk-ant-[A-Za-z0-9_\-]+/', 'sk-ant-***', $s) ?? $s;
    $s = preg_replace('/\b(?=[A-Za-z0-9_\-]*\d)(?=[A-Za-z0-9_\-]*[A-Za-z])[A-Za-z0-9_\-]{32,}\b/', '***', $s) ?? $s;   // トークン・キーらしい長い並び
    $s = preg_replace('/((?:password|passwd|pw|pass|token|secret|key|api_?key)\s*[=:]\s*)[^\s&,;"\']+/i', '$1***', $s) ?? $s;
    return $s;
}

// 開いていたページ (ファイル名と ?の後ろ)。合言葉・トークンらしい値は隠す
function err_page(string $uri = ''): string
{
    if ($uri === '') $uri = (string)($_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? ''));
    $path = (string)parse_url($uri, PHP_URL_PATH);
    $q = (string)parse_url($uri, PHP_URL_QUERY);
    $out = basename($path);
    if ($q !== '') {
        $parts = [];
        foreach (explode('&', $q) as $kv) {
            [$k, $v] = array_pad(explode('=', $kv, 2), 2, null);
            if ($v !== null && preg_match('/^(k|key|token|t|pw|pass|password|code|secret|sig|signature|csrf)$/i', urldecode((string)$k))) $v = '***';
            $parts[] = $v === null ? $k : $k . '=' . $v;
        }
        $out .= '?' . implode('&', $parts);
    }
    return mb_substr(err_mask($out), 0, 300);
}

// ログインしている人 (サーバー管理者が「ユーザーとして見る」をしているときは、その管理者と見ている相手)
function err_who(): array
{
    $uid = (string)($GLOBALS['HPX_VIEWER']['id'] ?? '');
    $as = $uid !== '' ? (string)($GLOBALS['UID'] ?? '') : '';
    if ($uid === '') $uid = (string)($GLOBALS['UID'] ?? '');
    if ($uid === '' && session_status() === PHP_SESSION_ACTIVE) $uid = (string)($_SESSION['uid'] ?? '');
    return ['uid' => $uid, 'as' => $as];
}

// 1件書く。$e: kind (php / js)、level、msg、file、line、trace、page、ua
function err_write(array $e): void
{
    static $busy = false, $n = 0;
    if ($busy || $n >= 30) return;   // 書いている途中のエラー・1回の読み込みで多すぎるものは書かない
    $busy = true;
    try {
        $dir = err_dir();
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        if (!is_dir($dir)) return;
        $e['msg'] = mb_substr(err_mask((string)($e['msg'] ?? '')), 0, ERR_MSG_MAX);
        $e['trace'] = mb_substr(err_mask((string)($e['trace'] ?? '')), 0, 2000);
        $sig = substr(md5(($e['kind'] ?? '') . '|' . ($e['file'] ?? '') . '|' . ($e['line'] ?? '') . '|' . preg_replace('/\d+/', '#', (string)$e['msg'])), 0, 12);
        // 同じエラーは ERR_SAME_S 秒に1回だけ (間の回数は次に書くときの n に入れる)
        $lock = @fopen($dir . '/errors.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        $seenPath = $dir . '/seen.json';
        $seen = json_decode((string)@file_get_contents($seenPath), true);
        if (!is_array($seen)) $seen = [];
        $now = time();
        $s = $seen[$sig] ?? ['t' => 0, 'skip' => 0];
        if ($now - (int)$s['t'] < ERR_SAME_S) {
            $seen[$sig]['skip'] = (int)$s['skip'] + 1;
        } else {
            $row = ['t' => $now, 'sig' => $sig] + $e + err_who() + ['n' => 1 + (int)$s['skip']];
            $row = array_filter($row, fn($v) => $v !== '' && $v !== null);
            @file_put_contents(err_file(), json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
            $seen[$sig] = ['t' => $now, 'skip' => 0];
            $n++;
            if (@filesize(err_file()) > ERR_MAX_BYTES) err_trim();
        }
        if (count($seen) > 500) {   // 古い印は忘れる
            uasort($seen, fn($a, $b) => (int)$a['t'] <=> (int)$b['t']);
            $seen = array_slice($seen, -300, null, true);
        }
        @file_put_contents($seenPath, json_encode($seen));
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    } catch (Throwable $t) {
        // 記録できなくても、ページはそのまま
    } finally {
        $busy = false;
    }
}

// 新しい方の半分くらいだけ残す
function err_trim(): void
{
    $lines = @file(err_file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return;
    $keep = [];
    $size = 0;
    for ($i = count($lines) - 1; $i >= 0 && $size < ERR_MAX_BYTES / 2; $i--) { $keep[] = $lines[$i]; $size += strlen($lines[$i]) + 1; }
    @file_put_contents(err_file() . '.tmp', implode("\n", array_reverse($keep)) . "\n");
    @rename(err_file() . '.tmp', err_file());
}

// 新しい順に読む (最大 $max 件)
function err_read(int $max = 300): array
{
    $lines = @file(err_file(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return [];
    $out = [];
    for ($i = count($lines) - 1; $i >= 0 && count($out) < $max; $i--) {
        $r = json_decode($lines[$i], true);
        if (is_array($r)) $out[] = $r;
    }
    return $out;
}

function err_clear(): void
{
    @unlink(err_file());
    @unlink(err_dir() . '/seen.json');
}

// PHP の呼び出し履歴から、関数に渡した値を消す ("#0 /x/a.php(12): f('secret')" → "#0 a.php(12): f()")
function err_trace_clean(string $t): string
{
    $t = preg_replace('/^(#\d+ )(\S*\/)?([^\/\s(]+\(\d+\)|\[internal function\]): ([^\s(]+)\(.*\)$/m', '$1$3: $4()', $t) ?? $t;
    return $t;
}

function err_php_level(int $no): string
{
    $m = [E_ERROR => 'Fatal', E_PARSE => 'Parse', E_CORE_ERROR => 'Fatal', E_COMPILE_ERROR => 'Fatal', E_RECOVERABLE_ERROR => 'Error',
        E_WARNING => 'Warning', E_USER_ERROR => 'Error', E_USER_WARNING => 'Warning', E_CORE_WARNING => 'Warning', E_COMPILE_WARNING => 'Warning'];
    return $m[$no] ?? ('E' . $no);
}

// PHP のエラーをつかまえる (表示やサーバーのエラーログは今までどおり。return false で PHP にも渡す)
function err_install(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    set_error_handler(function (int $no, string $msg, string $file = '', int $line = 0): bool {
        if (!(error_reporting() & $no)) return false;   // @ を付けて黙らせたもの
        if (!in_array($no, [E_WARNING, E_USER_WARNING, E_USER_ERROR, E_RECOVERABLE_ERROR, E_CORE_WARNING, E_COMPILE_WARNING], true)) return false;
        err_write(['kind' => 'php', 'level' => err_php_level($no), 'msg' => $msg, 'file' => basename($file), 'line' => $line,
            'page' => err_page(), 'method' => (string)($_SERVER['REQUEST_METHOD'] ?? 'CLI')]);
        return false;
    });
    register_shutdown_function(function (): void {
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR, E_USER_ERROR], true)) return;
        $msg = (string)$e['message'];
        $trace = '';
        $p = strpos($msg, 'Stack trace:');
        if ($p !== false) { $trace = err_trace_clean(trim(substr($msg, $p + 12))); $msg = trim(substr($msg, 0, $p)); }
        $msg = preg_replace('#(?:/[^\s/:]+)+/([^\s/:]+\.php)#', '$1', $msg) ?? $msg;   // サーバーのフォルダ名は書かない
        err_write(['kind' => 'php', 'level' => err_php_level((int)$e['type']), 'msg' => $msg, 'file' => basename((string)$e['file']), 'line' => (int)$e['line'],
            'trace' => $trace, 'page' => err_page(), 'method' => (string)($_SERVER['REQUEST_METHOD'] ?? 'CLI')]);
    });
}

// ブラウザの JavaScript のエラーを errlog.php へ送る小さなスクリプト (ページの <head> に入れる)。
//   1ページで5件まで。ほかのサイトのスクリプト (拡張機能など) のエラーと、中身の分からない "Script error." は送らない
function errlog_js(): string
{
    return '<script>(function(){var n=0;function s(m,f,l,c,st){try{if(n>=5||!navigator.sendBeacon)return;m=String(m||"");if(!m||m==="Script error.")return;'
        . 'if(f&&f.indexOf(location.origin)!==0)return;n++;var d=new FormData();d.append("m",m.slice(0,800));d.append("f",String(f||"").split("/").pop().split("?")[0]);'
        . 'd.append("l",String(l||0));d.append("c",String(c||0));d.append("st",String(st||"").slice(0,1500));d.append("p",location.pathname.split("/").pop()+location.search);'
        . 'navigator.sendBeacon("errlog.php",d);}catch(x){}}'
        . 'window.addEventListener("error",function(e){if(e&&e.message!==undefined)s(e.message,e.filename,e.lineno,e.colno,e.error&&e.error.stack);});'
        . 'window.addEventListener("unhandledrejection",function(e){var r=e&&e.reason;s("Promise: "+(r&&r.message?r.message:String(r)),"",0,0,r&&r.stack);});})();</script>';
}

err_install();
