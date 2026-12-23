<?php
// Q＆A の答え方くらべ (サーバー管理者だけ、試作。2026-12-23 TARO要望)
//   同じ質問を2つの方式で答えさせ、答え・出典・かかった時間・トークン・費用の見積もりを横に並べる。
//     今の方式: 前もって作った資料のデータ data/kb/kb.json から選んだページを渡す (hpx_kb.php)
//     直接見る方式: AI が日本養蜂協会のサイトをその場で検索し、ページや PDF を読む (hpx_kb_web.php)
//   結果は data/kb_compare.jsonl に1行ずつ残す (あとでまとめて比べる)。1回の比較で AI を2問分使う (回数の上限には数えない)。
//   開き方: https://<サーバー>/hpx/kb_compare.php (メニューには出さない)
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';
require __DIR__ . '/hpx_ai_note.php';
require __DIR__ . '/hpx_kb.php';
require __DIR__ . '/hpx_kb_web.php';
if (empty($ME['admin'])) {
    http_response_code(403);
    exit('このページはサーバー管理者だけが開けます。');
}
@set_time_limit(400);

const KC_PAGE = 'kb_compare.php';
const KC_SAMPLES = [
    'ミツバチヘギイタダニの寄生率はどうやって調べる?',
    '越冬前の給餌はいつ、どのくらいすればいい?',
    '電気柵でクマを防ぐには、電圧はどのくらい必要?',
    '腐蛆病が疑われるときはどうすればいい?',
    '蜂群配置の届出はいつまでに、どこへ出す?',
    'スズメバチから巣箱を守る方法は?',
    '分蜂を防ぐにはどうしたらいい?',
    '蜂蜜の水分は何%以下にすればいい?',
];
function kc_log_path(): string { return data_dir() . '/kb_compare.jsonl'; }

// 今の方式の使用量 (ai_json() が $GLOBALS['HPX_AI_USAGE'] に残したもの) を stats の形にまとめる
function kc_usage_stats(array $list, float $sec): array
{
    $st = ['sec' => $sec, 'calls' => count($list), 'in' => 0, 'out' => 0, 'cache_read' => 0, 'cache_write' => 0, 'search' => 0, 'fetch' => 0, 'model' => '', 'read' => []];
    foreach ($list as $x) {
        $u = (array)($x['usage'] ?? []);
        $st['model'] = (string)($x['model'] ?? '');
        $st['in'] += (int)($u['input_tokens'] ?? 0);
        $st['out'] += (int)($u['output_tokens'] ?? 0);
        $st['cache_read'] += (int)($u['cache_read_input_tokens'] ?? 0);
        $st['cache_write'] += (int)($u['cache_creation_input_tokens'] ?? 0);
    }
    return $st;
}

if (is_post()) {
    if ((string)($_POST['act'] ?? '') === 'list') {   // 協会サイトの資料の一覧を作り直す (2分ほど)
        $l = kbw_list(true);
        redirect(KC_PAGE, '資料の一覧を作りました (PDF ' . count($l['pdfs']) . '・ページ ' . count($l['pages']) . ')。');
    }
    if (!is_file(kbw_list_path())) redirect(KC_PAGE, '先に「協会サイトの資料の一覧を作る」を押してください。');
    $q = str_in('q', KB_Q_MAX);
    if ($q === '' || !ai_key_on()) redirect(KC_PAGE, '質問を入れてください (Claude の API キーも必要です)。');
    $_SESSION['kc_q'] = $q;
    $row = ['at' => date('c'), 'q' => $q];
    // 今の方式 (資料のデータがあるときだけ)
    if (kb_load()) {
        $GLOBALS['HPX_AI_USAGE'] = [];
        $t0 = microtime(true);
        [$a, $err] = kb_ask($q);
        $row['now'] = ['a' => $a, 'err' => $err, 'st' => kc_usage_stats((array)$GLOBALS['HPX_AI_USAGE'], microtime(true) - $t0)];
    } else {
        $row['now'] = ['a' => null, 'err' => '資料のデータ (data/kb/kb.json) がありません', 'st' => null];
    }
    // 直接見る方式
    [$a, $err, $st] = kb_ask_web($q);
    $row['web'] = ['a' => $a, 'err' => $err, 'st' => $st];
    @file_put_contents(kc_log_path(), json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
    redirect(KC_PAGE . '#r0');
}

// 残した結果 (新しい順)
$rows = [];
if (is_file(kc_log_path())) foreach (array_reverse(file(kc_log_path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) as $l) {
    $j = json_decode($l, true);
    if (is_array($j)) $rows[] = $j;
}

page_head('Q＆A の答え方くらべ - ' . S_TITLE, 'kb.php');
echo flash_html();
echo '<h1>Q＆A の答え方くらべ (試作)</h1>'
    . '<p class="muted">同じ質問を「今の方式 (取り込んだ資料から答える)」と「直接見る方式 (AI が日本養蜂協会のサイトをその場で検索・PDF を読む)」で答えさせ、並べます。'
    . '1回で AI を2問分使います (費用はこのサーバーの API キーにかかります)。直接見る方式は 1〜3 分かかることがあります。</p>';
if (!ai_key_on()) echo '<p class="card">Claude の API キーが設定されていないので比べられません。</p>';
echo '<form method="post" class="card form">' . csrf_field()
    . '<p><textarea name="q" rows="2" maxlength="' . KB_Q_MAX . '" id="kcq">' . h((string)($_SESSION['kc_q'] ?? '')) . '</textarea></p>'
    . '<p class="muted">見本の質問: ';
foreach (KC_SAMPLES as $s) echo '<button type="button" class="link" onclick="document.getElementById(\'kcq\').value=this.textContent">' . h($s) . '</button> / ';
echo '</p><button type="submit" onclick="this.disabled=true;this.textContent=\'2つの方式で答えています… (1〜3分)\';this.form.submit()">2つの方式で答える</button></form>';
// 直接見る方式で AI に渡す、協会サイトの資料の一覧 (題名と URL だけ)
$lp = kbw_list_path();
$lj = is_file($lp) ? json_decode((string)file_get_contents($lp), true) : null;
echo '<form method="post" class="card form">' . csrf_field() . '<input type="hidden" name="act" value="list">'
    . '<p>協会サイトの資料の一覧: ' . (is_array($lj) ? h(date('Y-m-d H:i', (int)$lj['at']) . ' に作成 (PDF ' . count((array)$lj['pdfs']) . '・ページ ' . count((array)$lj['pages']) . ')') : 'まだありません') . '</p>'
    . '<button type="submit" onclick="this.disabled=true;this.textContent=\'協会サイトのページを読んでいます… (2分ほど)\';this.form.submit()">協会サイトの資料の一覧を作る</button>';
if (is_array($lj)) {
    echo '<details><summary>一覧を見る</summary><ul>';
    foreach (array_merge((array)$lj['pdfs'], (array)$lj['pages']) as $x) echo '<li><a href="' . h((string)$x['u']) . '" target="_blank" rel="noopener">' . h((string)$x['t']) . '</a></li>';
    echo '</ul></details>';
}
echo '</form>';

// まとめ (残した結果の平均)
$sum = ['now' => [], 'web' => []];
foreach ($rows as $r) foreach (['now', 'web'] as $k) if (!empty($r[$k]['st']) && !empty($r[$k]['a'])) $sum[$k][] = $r[$k]['st'];
if ($sum['now'] || $sum['web']) {
    $avg = function (array $l, callable $f): string { return $l ? (string)round(array_sum(array_map($f, $l)) / count($l), 1) : '-'; };
    echo '<h2>これまでの平均</h2><table class="tbl"><tr><th></th><th>今の方式</th><th>直接見る方式</th></tr>';
    foreach ([
        ['答えた数', fn($l) => (string)count($l)],
        ['時間 (秒)', fn($l) => $avg($l, fn($s) => (float)$s['sec'])],
        ['入力トークン', fn($l) => $avg($l, fn($s) => (int)$s['in'] + (int)$s['cache_read'] + (int)$s['cache_write'])],
        ['出力トークン', fn($l) => $avg($l, fn($s) => (int)$s['out'])],
        ['検索の回数', fn($l) => $avg($l, fn($s) => (int)$s['search'])],
        ['読んだ数', fn($l) => $avg($l, fn($s) => (int)$s['fetch'])],
        ['費用 (円・1ドル150円)', fn($l) => $avg($l, fn($s) => kbw_cost($s) * 150)],
    ] as [$name, $f]) echo '<tr><th>' . h($name) . '</th><td>' . h($f($sum['now'])) . '</td><td>' . h($f($sum['web'])) . '</td></tr>';
    echo '</table>';
}

foreach ($rows as $i => $r) {
    echo '<div class="card"' . ($i === 0 ? ' id="r0"' : '') . '><p><b>Q.</b> ' . nl((string)$r['q']) . ' <span class="muted">' . h(date('n/j H:i', strtotime((string)$r['at']) ?: time())) . '</span></p>'
        . '<div style="display:flex;flex-wrap:wrap;gap:1em">';
    foreach (['now' => '今の方式', 'web' => '直接見る方式'] as $k => $name) {
        $x = (array)($r[$k] ?? []);
        $a = $x['a'] ?? null;
        $st = $x['st'] ?? null;
        echo '<div style="flex:1 1 320px;min-width:0"><h3 style="margin:.2em 0">' . h($name) . '</h3>';
        if (!$a) echo '<p class="err">答えられませんでした: ' . h((string)($x['err'] ?? '')) . '</p>';
        else {
            echo '<p style="line-height:1.9">' . nl((string)$a['answer']) . '</p>';
            if (!empty($a['cites'])) {
                echo '<p class="muted" style="margin:.4em 0 .1em">出典</p><ul style="margin:.1em 0 .4em">';
                foreach ((array)$a['cites'] as $c) echo '<li>' . ((string)($c[1] ?? '') !== '' ? '<a href="' . h((string)$c[1]) . '" target="_blank" rel="noopener">' . h((string)$c[0]) . '</a>' : h((string)$c[0])) . '</li>';
                echo '</ul>';
            }
        }
        if (is_array($st)) echo '<p class="muted">' . h(round((float)$st['sec'], 1) . ' 秒・入力 ' . number_format((int)$st['in'] + (int)$st['cache_read'] + (int)$st['cache_write'])
            . '・出力 ' . number_format((int)$st['out']) . ' トークン' . ((int)$st['search'] ? '・検索 ' . (int)$st['search'] . ' 回' : '') . ((int)$st['fetch'] ? '・読んだ ' . (int)$st['fetch'] : '')
            . '・約 ' . round(kbw_cost($st) * 150, 1) . ' 円 (' . (string)$st['model'] . ')') . '</p>';
        echo '</div>';
    }
    echo '</div></div>';
}
echo '</body></html>';
