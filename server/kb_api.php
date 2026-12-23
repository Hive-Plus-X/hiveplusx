<?php
// Q＆A の「会報など」の受け口 (試作、2026-12-23 TARO決定)。
//   会報など、公開していない資料 (data/kb/kb.json のうち url が空の資料) を持っているサーバーが、
//   接続コードを渡したほかの HPX-Server からの質問に、関係するページの文章と出典を返す。AI は使わない (文字の検索だけ) ので、このサーバーの AI 費用はかからない。
//   受け取ったサーバーは、その文章と、日本養蜂協会のサイトをその場で読んだ内容の両方から AI で答える (hpx_kb_web.php)。
//   利用者に見えるのは AI の答えと出典だけで、資料の PDF や本文は見えない。
//
//   送るもの (POST、JSON): {"key": 接続キー, "q": 質問, "words": [探す言葉, ...]}
//   返すもの (JSON): {"ok": true, "pages": [{"cite": 出典, "year": 年, "t": 文章}, ...]} / {"ok": false, "err": 説明}
//   接続キーはサーバー管理者が比べる画面 (kb_compare.php) で発行・停止する。data/kb_api_keys.json に、キーのハッシュ・名前・1日の回数を持つ
declare(strict_types=1);
require_once __DIR__ . '/hpx_auth.php';
require_once __DIR__ . '/hpx_kb.php';

const KBA_PAGES = 4;          // 1問で返すページの数
const KBA_PAGE_MAX = 2500;    // 1ページの文章の長さの上限
const KBA_DAY_MAX = 100;      // 1つのキーで1日に聞ける回数

function kba_keys_path(): string { return data_dir() . '/kb_api_keys.json'; }

function kba_out(array $j, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// 呼ばれたときだけ動く (kb_compare.php から関数を使うときは動かない)
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') kba_out(['ok' => false, 'err' => 'POST で送ってください'], 405);
    $in = json_decode((string)file_get_contents('php://input'), true);
    $key = is_array($in) ? (string)($in['key'] ?? '') : '';
    $q = is_array($in) ? mb_substr(trim((string)($in['q'] ?? '')), 0, KB_Q_MAX) : '';
    $words = is_array($in['words'] ?? null) ? array_slice(array_map(fn($w) => mb_substr((string)$w, 0, 20), $in['words']), 0, 15) : [];
    if ($key === '' || $q === '') kba_out(['ok' => false, 'err' => 'キーと質問が要ります'], 400);
    $h = hash('sha256', $key);
    $ok = false;
    $why = 'キーがちがいます';
    json_update(kba_keys_path(), function (array $d) use ($h, &$ok, &$why) {
        if (!isset($d['keys'][$h]) || !empty($d['keys'][$h]['off'])) return $d;
        $k = &$d['keys'][$h];
        $today = date('Y-m-d');
        if (($k['day'] ?? '') !== $today) { $k['day'] = $today; $k['n'] = 0; }
        if ((int)$k['n'] >= KBA_DAY_MAX) { $why = '今日の回数の上限に達しました'; return $d; }
        $k['n'] = (int)$k['n'] + 1;
        $k['total'] = (int)($k['total'] ?? 0) + 1;
        $k['last'] = date('c');
        $ok = true;
        return $d;
    });
    if (!$ok) kba_out(['ok' => false, 'err' => $why], 403);
    $kb = kb_load();
    if (!$kb) kba_out(['ok' => false, 'err' => '資料がありません'], 503);
    // url が空の資料 (会報など) だけを探す
    $docs = kb_docs($kb);
    $priv = array_filter($docs, fn($d) => (string)($d['url'] ?? '') === '');
    $kb2 = ['docs' => array_values($priv), 'pages' => array_values(array_filter($kb['pages'], fn($p) => isset($priv[(string)$p['d']])))];
    $out = [];
    foreach (array_slice(kb_search($kb2, $q, $words), 0, KBA_PAGES) as [$pg, ]) {
        $doc = $priv[(string)$pg['d']];
        $out[] = ['cite' => kb_cite($doc, $pg), 'year' => (int)$doc['year'], 't' => mb_substr((string)$pg['t'], 0, KBA_PAGE_MAX)];
    }
    @file_put_contents(data_dir() . '/kb_api.log', date('c') . ' ' . substr($h, 0, 8) . ' pages=' . count($out) . "\n", FILE_APPEND);
    kba_out(['ok' => true, 'pages' => $out]);
}

// ---- 発行・停止 (kb_compare.php から) ----

// 接続コード = このサーバーの受け口の URL とキーを1つにまとめた文字 (相手はこれを貼るだけ)
function kba_issue(string $name): string
{
    $key = bin2hex(random_bytes(16));
    json_update(kba_keys_path(), function (array $d) use ($key, $name) {
        $d['keys'][hash('sha256', $key)] = ['name' => $name, 'made' => date('c'), 'day' => '', 'n' => 0, 'total' => 0];
        return $d;
    });
    return 'hpxkb1.' . rtrim(strtr(base64_encode(json_encode(['u' => site_url('kb_api.php'), 'k' => $key], JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
}

function kba_set_off(string $h, bool $off): void
{
    json_update(kba_keys_path(), function (array $d) use ($h, $off) {
        if (isset($d['keys'][$h])) $d['keys'][$h]['off'] = $off;
        return $d;
    });
}

function kba_keys(): array
{
    $d = json_load(kba_keys_path());
    return (array)($d['keys'] ?? []);
}

// 接続コードを URL とキーに戻す。だめなら null
function kba_parse(string $code): ?array
{
    if (!preg_match('/^hpxkb1\.([A-Za-z0-9_-]+)$/', trim($code), $m)) return null;
    $j = json_decode((string)base64_decode(strtr($m[1], '-_', '+/')), true);
    if (!is_array($j) || !preg_match('#^https?://#', (string)($j['u'] ?? '')) || (string)($j['k'] ?? '') === '') return null;
    return ['u' => (string)$j['u'], 'k' => (string)$j['k']];
}
