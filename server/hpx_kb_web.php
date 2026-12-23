<?php
// Q＆A の試作「協会サイトを直接見る」方式 (2026-12-23 TARO要望、スレッド「養蜂Q＆Aの2つの答え方を比べる」)。
//   今の Q＆A (hpx_kb.php) は、前もって作った資料のデータ (data/kb/kb.json) から関係するページを選んで AI に渡す。
//   この方式は資料のデータを持たず、質問のたびに AI (Claude) が日本養蜂協会のウェブサイトを検索し (web_search)、
//   ページや PDF を読んで (web_fetch) 答える。どちらのツールも、行ける先を beekeeping.or.jp だけに限る。
//   いまは比べるためだけに使う (kb_compare.php、サーバー管理者だけ)。Q＆A の画面はまだ今の方式のまま。
//
//   AI が読む資料を見つけやすいように、協会サイトのページの一覧 (page-sitemap.xml) と、各ページにある PDF へのリンク (リンクの文字) を
//   集めて、題名と URL だけを質問といっしょに渡す (data/kb_web_list.json に控える。本文は持たない)。会員専用・会員サービス (商品)・名簿などは外す。
//   一覧づくりは協会サイトのページを1枚ずつ読むので2分ほどかかる。控えは KBW_LIST_TTL ごとに作り直す (本番で使うなら hpx_cron.php で夜に作る)。
//   いちばん新しい PDF はまだどのページにもリンクされていないことがあるので、WordPress の PDF の一覧 (wp-json/wp/v2/media) から
//   手引書・マニュアルなど (KBW_MEDIA_OK) の題名のものも足す。
//   hpx_site.php・hpx_ai_note.php の後に読み込む。
declare(strict_types=1);
require_once __DIR__ . '/kb_api.php';   // 接続コードを読む kba_parse()

const KBW_DOMAIN = 'beekeeping.or.jp';
const KBW_SITE = 'https://beekeeping.or.jp';
const KBW_LIST_TTL = 7 * 86400;      // 資料の一覧を作り直す間隔 (秒)
const KBW_SEARCH_MAX = 3;            // 1問で検索してよい回数 (1回 1セント)
const KBW_FETCH_MAX = 3;             // 1問で読んでよいページ・PDF の数
const KBW_TIMEOUT = 170;             // 1回の API 呼び出しの待ち時間 (秒)
// 一覧から外すページ・PDF (協会が作った養蜂の情報でないもの。kb_web.py の決定「協会が作った情報だけ」に合わせる)
const KBW_SKIP_PAGE = '#/membersonly|/membersservices|/contact|/privacy|/sitemap|/entry|/application|_donation#u';
const KBW_SKIP = '/名簿|申込|申し込み|アンケート様式|次第|Zoom|カタログ|斡旋|請求|委任状|総会|議事録|貸借|財産|予算|事業報告|版下/u';
const KBW_MEDIA_OK = '/手引書|マニュアル|テキスト|講習会スライド|質疑応答|留意事項|使用方法|被害|算定基準|管理台帳|データブック/u';

function kbw_list_path(): string { return data_dir() . '/kb_web_list.json'; }

function kbw_get(string $url, int $timeout = 20): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'HPX-Server (beekeeping Q&A)']);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code === 200 ? (string)$res : '';
}

function kbw_txt(string $h): string
{
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($h), ENT_QUOTES, 'UTF-8')));
}

// 協会サイトの資料の一覧。['at' => 作った時刻, 'pages' => [['t' => 題名, 'u' => URL], ...], 'pdfs' => [['t' => 題名, 'u' => URL, 'd' => 掲載日 (わかるとき)], ...]]
//   $rebuild: 控えが新しくても作り直す。作れなかったときは前の控え (無ければ空)
function kbw_list(bool $rebuild = false): array
{
    $p = kbw_list_path();
    $old = is_file($p) ? json_decode((string)file_get_contents($p), true) : null;
    if (!$rebuild && is_array($old) && (time() - (int)($old['at'] ?? 0)) < KBW_LIST_TTL && !empty($old['pdfs'])) return $old;
    @set_time_limit(400);
    $sm = kbw_get(KBW_SITE . '/page-sitemap.xml');
    preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#', $sm, $m);
    $pages = [];
    $pdfs = [];
    foreach (array_unique($m[1]) as $pu) {
        if (!str_starts_with($pu, KBW_SITE . '/') || preg_match(KBW_SKIP_PAGE, $pu)) continue;
        $h = kbw_get($pu);
        if ($h === '') continue;
        $pt = preg_match('#<title>(.*?)</title>#s', $h, $tt) ? preg_replace('/\s*[|｜–-]\s*一般社団法人\s*日本養蜂協会.*$/u', '', kbw_txt($tt[1])) : $pu;
        $pages[] = ['t' => $pt, 'u' => $pu];
        if (!preg_match_all('#<a\s[^>]*href="([^"]+\.pdf)"[^>]*>(.*?)</a>#is', $h, $as, PREG_SET_ORDER)) continue;
        foreach ($as as $x) {
            $u = html_entity_decode($x[1], ENT_QUOTES, 'UTF-8');
            if (!str_starts_with($u, KBW_SITE . '/') || isset($pdfs[$u])) continue;
            $t = preg_replace('/[（(]PDF[）)]|ダウンロード/u', '', kbw_txt($x[2]));
            $t = preg_replace('/^[\s　・]+|[\s　・]+$/u', '', $t);
            if (mb_strlen($t) < 6 || preg_match('/^(こちら|表紙|本文|参考)$/u', $t)) $t = $pt . ' ' . $t;   // 「表紙」「こちら」だけのリンクはページ名を前に付ける
            if (preg_match(KBW_SKIP, $t)) continue;
            $pdfs[$u] = ['t' => trim($t), 'u' => $u, 'd' => ''];
        }
    }
    // まだリンクされていない新しい PDF (WordPress の PDF の一覧から、手引書などの題名のものだけ)
    for ($n = 1; $n <= 3; $n++) {
        $j = json_decode(kbw_get(KBW_SITE . '/wp-json/wp/v2/media?mime_type=application/pdf&per_page=100&page=' . $n . '&_fields=title,source_url,date'), true);
        if (!is_array($j) || !$j) break;
        foreach ($j as $md) {
            $t = preg_replace('/^[①-⑳]/u', '', kbw_txt((string)($md['title']['rendered'] ?? '')));
            $u = (string)($md['source_url'] ?? '');
            if (isset($pdfs[$u]) || !str_starts_with($u, KBW_SITE . '/') || !preg_match(KBW_MEDIA_OK, $t) || preg_match(KBW_SKIP, $t)) continue;
            foreach ($pdfs as $x) if ($x['t'] === $t) continue 2;   // 同じ題名がもうある
            $pdfs[$u] = ['t' => $t, 'u' => $u, 'd' => substr((string)($md['date'] ?? ''), 0, 10)];
        }
        if (count($j) < 100) break;
    }
    if (!$pdfs) return is_array($old) ? $old : ['at' => 0, 'pages' => [], 'pdfs' => []];
    $out = ['at' => time(), 'pages' => $pages, 'pdfs' => array_values($pdfs)];
    @file_put_contents($p, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    return $out;
}

// Messages API を呼ぶ (サーバーのツールを使うので ai_json() とは別)。[応答 または null, エラーの説明, かかった秒]
function kbw_call(array $body): array
{
    global $HPX_AI_KEY, $HPX_AI_API;
    $head = ['Content-Type: application/json', 'x-api-key: ' . trim((string)($HPX_AI_KEY ?? '')), 'anthropic-version: 2026-10-21'];
    if (!str_starts_with((string)$body['model'], 'claude-haiku')) {
        $body['fallbacks'] = 'default';
        $head[] = 'anthropic-beta: server-side-fallback-2026-07-01';
    }
    $url = rtrim((string)($HPX_AI_API ?? '') ?: 'https://api.anthropic.com', '/') . '/v1/messages';
    $t0 = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => $head,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => KBW_TIMEOUT, CURLOPT_CONNECTTIMEOUT => 5]);
    // 答えを待つあいだ、$GLOBALS['KBW_TICK'] (呼び出し元が置く関数) を5秒ごとに呼ぶ。
    //   比べる画面はこれでブラウザへ空白を送り、さくらの nginx が「応答が無い」と打ち切る (502) のを防ぐ
    $mh = curl_multi_init();
    curl_multi_add_handle($mh, $ch);
    $last = microtime(true);
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
        if (microtime(true) - $last >= 5 && is_callable($GLOBALS['KBW_TICK'] ?? null)) {
            ($GLOBALS['KBW_TICK'])();
            $last = microtime(true);
        }
    } while ($running && $st === CURLM_OK);
    $res = curl_multi_getcontent($ch);
    $info = curl_multi_info_read($mh);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch) ?: (is_array($info) && $info['result'] !== CURLE_OK ? curl_strerror($info['result']) : '');
    curl_multi_remove_handle($mh, $ch);
    curl_multi_close($mh);
    curl_close($ch);
    if ($code === 0 && $err !== '') $res = false;
    $sec = microtime(true) - $t0;
    if ($res === false) return [null, '接続できませんでした (' . $err . ')', $sec];
    $r = json_decode((string)$res, true);
    if ($code !== 200 || !is_array($r)) return [null, 'HTTP ' . $code . ' ' . mb_substr((string)($r['error']['message'] ?? $res), 0, 300), $sec];
    return [$r, '', $sec];
}

// ---- 会報など (公開していない資料) をほかのサーバーに聞く (2026-12-23 TARO決定) ----
//   接続コード (持っているサーバーの kb_api.php が発行) を data/kb_remote.json に入れておくと、質問のたびに
//   そのサーバーへ質問と探す言葉を送り、関係するページの文章と出典を受け取って、協会サイトの内容といっしょに AI に渡す。
function kbw_remote_path(): string { return data_dir() . '/kb_remote.json'; }
function kbw_remote_code(): string
{
    $j = is_file(kbw_remote_path()) ? json_decode((string)file_get_contents(kbw_remote_path()), true) : null;
    return is_array($j) ? (string)($j['code'] ?? '') : '';
}

// [ページの配列 [['cite','year','t'], ...], エラーの説明, かかった秒]
function kbw_remote_pages(string $q, array $words): array
{
    $c = kba_parse(kbw_remote_code());
    if (!$c) return [[], '会報の接続コードが入っていません', 0.0];
    $t0 = microtime(true);
    $ch = curl_init($c['u']);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['key' => $c['k'], 'q' => $q, 'words' => $words], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'HPX-Server (beekeeping Q&A)']);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    $sec = microtime(true) - $t0;
    $j = is_string($res) ? json_decode($res, true) : null;
    if (!is_array($j)) return [[], '会報のサーバーにつながりませんでした' . ($err !== '' ? ' (' . $err . ')' : ''), $sec];
    if (empty($j['ok'])) return [[], '会報のサーバー: ' . (string)($j['err'] ?? ''), $sec];
    $out = [];
    foreach ((array)($j['pages'] ?? []) as $p) {
        if (!is_array($p) || (string)($p['cite'] ?? '') === '') continue;
        $out[] = ['cite' => mb_substr((string)$p['cite'], 0, 200), 'year' => (int)($p['year'] ?? 0), 't' => mb_substr((string)($p['t'] ?? ''), 0, 4000)];
    }
    return [$out, '', $sec];
}

// 協会サイトを直接見て答える。[答え または null, エラーの説明]
//   答え: kb_ask() と同じ形 ('found','answer','cites' = [[出典の書き方, リンク], ...]) に、比べるための 'stats' を足したもの
//   stats: sec (秒), calls (API を呼んだ回数), in / out / cache_read / cache_write (トークン), search (検索の回数), fetch (読んだ数), model, read (読んだURL)
//   $kaiho: 会報などのサーバーにも聞く (接続コードがあるとき)。stats に kaiho (受け取ったページ数)・kaiho_err・kaiho_sec を足す
function kb_ask_web(string $q, bool $short = false, bool $kaiho = false): array
{
    global $HPX_AI_MODEL;
    $model = trim((string)($HPX_AI_MODEL ?? '')) ?: 'claude-opus-5-5';
    $list = kbw_list();
    $titles = [];
    $lines = "PDF:\n";
    foreach ($list['pdfs'] as $x) {
        $titles[$x['u']] = $x['t'];
        $lines .= '- ' . $x['t'] . ($x['d'] !== '' ? ' (' . $x['d'] . ' 掲載)' : '') . ' ' . $x['u'] . "\n";
    }
    $lines .= "ページ:\n";
    foreach ($list['pages'] as $x) {
        $titles[$x['u']] = $x['t'];
        $lines .= '- ' . $x['t'] . ' ' . $x['u'] . "\n";
    }
    $sys = 'あなたは養蜂家の質問に答える係です。答えの根拠にしてよいのは、日本養蜂協会のウェブサイト (beekeeping.or.jp) のページと PDF に書かれていることだけです。'
        . 'あなた自身の知識や、ほかのサイトの情報で補ってはいけません。推測で答えません。' . "\n"
        . '進め方:' . "\n"
        . '- まず、利用者のメッセージにある「協会サイトの資料の一覧」(PDF とページ) から質問に合いそうなものを選び、web_fetch で読む。一覧で足りないときは web_search で協会サイトの中を探す。' . "\n"
        . '- 読むのは本当に必要なものだけ (多くても ' . KBW_FETCH_MAX . ' つ)。長い PDF は、質問に関係するところだけを取り出して読む。' . "\n"
        . '- 同じことについて複数の資料があり、内容が違うときは、新しい資料の内容で答える。' . "\n"
        . '書き方:' . "\n"
        . ($short
            ? '- LINE で読むので、結論を先に、全体で 150 字くらいまで。前置き・あいさつは書かない。' . "\n"
            : '- 日本語で、養蜂の初心者にもわかるように、やさしく短めに (目安 400 字まで、必要なら箇条書き)。' . "\n"
            . '- 根拠にした文のすぐ後ろに、資料名と (わかれば) ページを括弧で書く。例: …を行います（養蜂技術指導手引書2026、12ページ）。' . "\n")
        . '- 薬剤の使い方・法律の手続きなどは、最新の情報はラベルや役所で確かめるよう一言添える。' . "\n"
        . '- 答えだけを書く。「検索します」「読みます」などの途中の説明は書かない。' . "\n"
        . '- 協会サイトに答えが見つからないときは、答えの最初に【見つかりませんでした】と書き、関係しそうなページがあればその名前だけを書く。';
    // 一覧は質問ごとに変わらないので、前に置いてキャッシュする (続けて質問すると入力の料金が 1/10 になる)。
    //   web_fetch は会話に出てきた URL しか読めず、system に書いた URL は数えないので、一覧は利用者のメッセージに入れる
    $user = [
        ['type' => 'text', 'text' => "<協会サイトの資料の一覧>\n" . $lines . "</協会サイトの資料の一覧>", 'cache_control' => ['type' => 'ephemeral']],
        ['type' => 'text', 'text' => '質問: ' . $q],
    ];
    $tools = [
        ['type' => 'web_search_20260318', 'name' => 'web_search', 'max_uses' => KBW_SEARCH_MAX, 'allowed_domains' => [KBW_DOMAIN]],
        ['type' => 'web_fetch_20260318', 'name' => 'web_fetch', 'max_uses' => KBW_FETCH_MAX, 'allowed_domains' => [KBW_DOMAIN], 'max_content_tokens' => 30000],
    ];
    $st = ['sec' => 0.0, 'calls' => 0, 'in' => 0, 'out' => 0, 'cache_read' => 0, 'cache_write' => 0, 'search' => 0, 'fetch' => 0, 'model' => $model, 'read' => []];
    // 会報など: 探す言葉を AI で出し (今の方式と同じ kb_words)、会報のサーバーに聞く
    $kcites = [];
    if ($kaiho) {
        $t0 = microtime(true);
        $n0 = count((array)($GLOBALS['HPX_AI_USAGE'] ?? []));
        $words = function_exists('kb_words') && function_exists('ai_json') ? kb_words($q) : [];
        foreach (array_slice((array)($GLOBALS['HPX_AI_USAGE'] ?? []), $n0) as $x) {   // 言葉を出したぶんのトークンも足す
            $u = (array)($x['usage'] ?? []);
            $st['calls']++;
            $st['in'] += (int)($u['input_tokens'] ?? 0);
            $st['out'] += (int)($u['output_tokens'] ?? 0);
        }
        [$kp, $kerr, ] = kbw_remote_pages($q, $words);
        $st['kaiho'] = count($kp);
        $st['kaiho_err'] = $kerr;
        $st['kaiho_sec'] = microtime(true) - $t0;
        $st['sec'] += $st['kaiho_sec'];
        if ($kp) {
            $kx = '';
            foreach ($kp as $i => $p) {
                $kcites[] = $p['cite'];
                $kx .= '<資料 出典="' . htmlspecialchars($p['cite'], ENT_QUOTES) . '" 年="' . $p['year'] . "\">\n" . $p['t'] . "\n</資料>\n";
            }
            $user[] = ['type' => 'text', 'text' => "<会報などの抜粋>\n" . $kx . "</会報などの抜粋>\n"
                . '(会報などの抜粋は、協会サイトの資料と同じように根拠にしてよい。使ったときは、その <資料> の「出典」をそのまま括弧で書く。関係のない抜粋は使わない)'];
            $user = [$user[0], $user[2], $user[1]];   // 一覧 (キャッシュする) → 抜粋 → 質問 の順に
        }
    }
    $messages = [['role' => 'user', 'content' => $user]];
    $text = '';
    $cites = [];
    $container = '';
    for ($i = 0; $i < 5; $i++) {   // pause_turn (サーバー側の繰り返しの上限) のときは続きを頼む。5回まで
        $body = ['model' => $model, 'max_tokens' => 16000, 'system' => $sys, 'messages' => $messages, 'tools' => $tools,
            'output_config' => ['effort' => 'medium']];
        if ($container !== '') $body['container'] = $container;
        [$r, $err, $sec] = kbw_call($body);
        $st['sec'] += $sec;
        $st['calls']++;
        if (!is_array($r)) return [null, $err, $st];
        $u = (array)($r['usage'] ?? []);
        $st['in'] += (int)($u['input_tokens'] ?? 0);
        $st['out'] += (int)($u['output_tokens'] ?? 0);
        $st['cache_read'] += (int)($u['cache_read_input_tokens'] ?? 0);
        $st['cache_write'] += (int)($u['cache_creation_input_tokens'] ?? 0);
        $st['search'] += (int)($u['server_tool_use']['web_search_requests'] ?? 0);
        $st['fetch'] += (int)($u['server_tool_use']['web_fetch_requests'] ?? 0);
        if (!empty($r['container']['id'])) $container = (string)$r['container']['id'];
        foreach ((array)($r['content'] ?? []) as $b) {
            $type = (string)($b['type'] ?? '');
            if ($type === 'text') {
                $text .= (string)($b['text'] ?? '');
                foreach ((array)($b['citations'] ?? []) as $c) {
                    $cu = (string)($c['url'] ?? '');
                    if ($cu !== '') $cites[$cu] = (string)($c['title'] ?? '') ?: ($titles[$cu] ?? $cu);
                }
            } elseif ($type === 'web_fetch_tool_result' && ($b['content']['type'] ?? '') === 'web_fetch_result') {
                $fu = (string)($b['content']['url'] ?? '');
                if ($fu !== '') {
                    $st['read'][] = $fu;
                    $cites[$fu] = $titles[$fu] ?? ((string)($b['content']['content']['title'] ?? '') ?: rawurldecode(basename(parse_url($fu, PHP_URL_PATH) ?: $fu)));
                }
            }
        }
        $stop = (string)($r['stop_reason'] ?? '');
        if ($stop === 'refusal') return [null, '答えるのを断られました', $st];
        if ($stop !== 'pause_turn') break;
        $messages[] = ['role' => 'assistant', 'content' => $r['content']];
        $text = '';   // 続きの答えだけを使う (途中の説明は捨てる)
    }
    $text = trim($text);
    if ($text === '') return [null, '答えが空でした', $st];
    $found = !str_contains($text, '【見つかりませんでした】');
    $out = [];
    foreach ($kcites as $kc) if (str_contains($text, $kc) || str_contains($text, preg_replace('/（.*$/u', '', $kc))) $out[] = [$kc, ''];   // 答えの中に書かれた会報などの出典 (リンクなし)
    foreach ($cites as $cu => $ct) if (str_contains($cu, KBW_DOMAIN)) $out[] = [$ct . '（日本養蜂協会ウェブサイト）', $cu];
    return [['found' => $found, 'answer' => $text, 'cites' => $out, 'words' => [], 'stats' => $st], '', $st];
}

// トークンの料金 (USD / 100万トークン) [入力, 出力]。2026-12 の Claude API の値。わからないモデルは Opus と同じとみなす
function kbw_price(string $model): array
{
    if (str_starts_with($model, 'claude-haiku-5')) return [0.10, 0.50];
    if (str_starts_with($model, 'claude-sonnet-5')) return [2.0, 10.0];
    if (str_starts_with($model, 'claude-fable-5-2')) return [8.0, 40.0];
    if (str_starts_with($model, 'claude-opus-5-5') || str_starts_with($model, 'claude-opus-5-6')) return [4.0, 20.0];
    return [5.0, 25.0];
}

// 費用の見積もり (USD)。キャッシュの読み出しは入力の 1/10・書き込みは 1.25 倍、検索は1回 0.01 ドル
function kbw_cost(array $st): float
{
    [$pi, $po] = kbw_price((string)($st['model'] ?? ''));
    return ((int)$st['in'] * $pi + (int)$st['cache_read'] * $pi * 0.1 + (int)$st['cache_write'] * $pi * 1.25 + (int)$st['out'] * $po) / 1e6
        + (int)($st['search'] ?? 0) * 0.01;
}
