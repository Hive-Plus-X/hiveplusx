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
require __DIR__ . '/hpx_kb_web.php';   // kb_api.php も読む
if (empty($ME['admin'])) {
    http_response_code(403);
    exit('このページはサーバー管理者だけが開けます。');
}
@set_time_limit(600);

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
function kc_job_dir(): string { return data_dir() . '/kb_compare_jobs'; }
function kc_job_path(string $id): string
{
    if (!is_dir(kc_job_dir())) @mkdir(kc_job_dir(), 0755, true);
    return kc_job_dir() . '/' . $id . '.json';
}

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
    $act0 = (string)($_POST['act'] ?? '');
    if ($act0 === 'list') {   // 協会サイトの資料の一覧を作り直す (2分ほど)
        $l = kbw_list(true);
        redirect(KC_PAGE, '資料の一覧を作りました (PDF ' . count($l['pdfs']) . '・ページ ' . count($l['pages']) . ')。');
    }
    if ($act0 === 'issue') {   // 会報などの接続コードを発行 (このサーバーが会報などを持っているとき)
        $name = str_in('name', 60) ?: '名前なし';
        $_SESSION['kc_code'] = kba_issue($name);
        redirect(KC_PAGE . '#kaiho', '接続コードを発行しました。下に1回だけ表示します。');
    }
    if ($act0 === 'keyoff' || $act0 === 'keyon') {
        $h = (string)($_POST['h'] ?? '');
        if (preg_match('/^[0-9a-f]{64}$/', $h)) kba_set_off($h, $act0 === 'keyoff');
        redirect(KC_PAGE . '#kaiho');
    }
    if ($act0 === 'remote') {   // 会報などを聞きに行くサーバーの接続コードを入れる
        $code = str_in('code', 2000);
        if ($code !== '' && !kba_parse($code)) redirect(KC_PAGE . '#kaiho', '接続コードの形がちがいます。');
        @file_put_contents(kbw_remote_path(), json_encode(['code' => $code, 'at' => date('c')], JSON_UNESCAPED_SLASHES), LOCK_EX);
        redirect(KC_PAGE . '#kaiho', $code === '' ? '接続コードを消しました。' : '接続コードを保存しました。');
    }
    // 1つの方式を答えさせる (画面の JavaScript が「今の方式」「直接見る方式」の順に1つずつ送る)
    //   さくらは応答が長く途切れると nginx が打ち切る (502) ので、待つあいだ空白を送り続け、答えは JSON で返す。
    //   途中で切れても最後まで動かして結果を残す (ignore_user_abort)。2つそろったら kb_compare.jsonl に1行足す
    if ((string)($_POST['act'] ?? '') !== 'run') redirect(KC_PAGE);
    $q = str_in('q', KB_Q_MAX);
    $m = in_array((string)($_POST['m'] ?? ''), ['now', 'web', 'both'], true) ? (string)$_POST['m'] : 'now';
    $need = max(1, min(3, (int)($_POST['n'] ?? 2)));   // この質問で答えさせる方式の数 (そろったら1行にする)
    $id = preg_match('/^[0-9a-f]{12}$/', (string)($_POST['id'] ?? '')) ? (string)$_POST['id'] : '';
    header('Content-Type: application/json; charset=utf-8');
    header('X-Accel-Buffering: no');
    if ($q === '' || $id === '' || !ai_key_on()) exit(json_encode(['ok' => false, 'err' => '質問を入れてください (Claude の API キーも必要です)。'], JSON_UNESCAPED_UNICODE));
    $_SESSION['kc_q'] = $q;
    session_write_close();   // 答えを待つあいだ、ほかの画面が止まらないように
    ignore_user_abort(true);
    while (ob_get_level() > 0) ob_end_flush();
    $GLOBALS['KBW_TICK'] = function (): void { echo ' '; flush(); };
    ($GLOBALS['KBW_TICK'])();
    if ($m === 'now') {
        if (kb_load()) {
            $GLOBALS['HPX_AI_USAGE'] = [];
            $t0 = microtime(true);
            [$a, $err] = kb_ask($q);
            $res = ['a' => $a, 'err' => $err, 'st' => kc_usage_stats((array)$GLOBALS['HPX_AI_USAGE'], microtime(true) - $t0)];
        } else {
            $res = ['a' => null, 'err' => '資料のデータ (data/kb/kb.json) がありません', 'st' => null];
        }
    } else {
        if (!is_file(kbw_list_path())) exit(json_encode(['ok' => false, 'err' => '先に「協会サイトの資料の一覧を作る」を押してください。'], JSON_UNESCAPED_UNICODE));
        $GLOBALS['HPX_AI_USAGE'] = [];
        [$a, $err, $st] = kb_ask_web($q, false, $m === 'both');
        $res = ['a' => $a, 'err' => $err, 'st' => $st];
    }
    $jp = kc_job_path($id);
    $row = null;
    json_update($jp, function (array $d) use ($q, $m, $res, $need, &$row) {
        $d += ['at' => date('c'), 'q' => $q];
        $d[$m] = $res;
        if (count(array_intersect_key($d, ['now' => 1, 'web' => 1, 'both' => 1])) >= $need) $row = $d;
        return $d;
    });
    if ($row) {
        @file_put_contents(kc_log_path(), json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        @unlink($jp);
        @unlink($jp . '.lock');
    }
    exit(json_encode(['ok' => (bool)$res['a'], 'err' => (string)$res['err']], JSON_UNESCAPED_UNICODE));
}

// 残した結果 (新しい順)
$rows = [];
if (is_file(kc_log_path())) foreach (array_reverse(file(kc_log_path(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) as $l) {
    $j = json_decode($l, true);
    if (is_array($j)) $rows[] = $j;
}
// 片方だけ終わったもの (途中で切れたときなど)。1日より古いものは消す
foreach (glob(kc_job_dir() . '/*.json') ?: [] as $f) {
    if (filemtime($f) < time() - 86400) { @unlink($f); @unlink($f . '.lock'); continue; }
    $j = json_decode((string)file_get_contents($f), true);
    if (is_array($j) && isset($j['q'])) array_unshift($rows, $j + ['pending' => true]);
}

page_head('Q＆A の答え方くらべ - ' . S_TITLE, 'kb.php');
echo flash_html();
echo '<h1>Q＆A の答え方くらべ (試作)</h1>'
    . '<p class="muted">同じ質問を「今の方式 (取り込んだ資料から答える)」と「直接見る方式 (AI が日本養蜂協会のサイトをその場で検索・PDF を読む)」で答えさせ、並べます。'
    . '1回で AI を2問分使います (費用はこのサーバーの API キーにかかります)。直接見る方式は 1〜3 分かかることがあります。</p>';
if (!ai_key_on()) echo '<p class="card">Claude の API キーが設定されていないので比べられません。</p>';
echo '<form method="post" class="card form" data-kaiho="' . (kbw_remote_code() !== '' ? '1' : '0') . '">' . csrf_field()
    . '<p><textarea name="q" rows="2" maxlength="' . KB_Q_MAX . '" id="kcq">' . h((string)($_SESSION['kc_q'] ?? '')) . '</textarea></p>'
    . '<p class="muted">見本の質問: ';
foreach (KC_SAMPLES as $s) echo '<button type="button" class="link" onclick="document.getElementById(\'kcq\').value=this.textContent">' . h($s) . '</button> / ';
echo '</p><button type="submit" id="kcgo">2つの方式で答える</button> <span id="kcmsg" class="muted"></span></form>';
// 1つずつ送る (1回の応答を短くして、さくらで打ち切られないように)
echo <<<'JS'
<script>
document.getElementById('kcgo').form.addEventListener('submit', async function (e) {
  e.preventDefault();
  var f = this, b = document.getElementById('kcgo'), msg = document.getElementById('kcmsg');
  if (!f.q.value.trim()) { msg.textContent = '質問を入れてください。'; return; }
  var id = Array.from(crypto.getRandomValues(new Uint8Array(6)), function (x) { return x.toString(16).padStart(2, '0'); }).join('');
  b.disabled = true;
  var err = [];
  var ms = [['now', '今の方式'], ['web', '直接見る方式']];
  if (f.dataset.kaiho === '1') ms.push(['both', '直接見る＋会報']);
  for (var m of ms) {
    msg.textContent = m[1] + 'で答えています…' + (m[0] === 'now' ? ' (30秒ほど)' : ' (1〜2分)');
    var fd = new FormData(f); fd.set('act', 'run'); fd.set('m', m[0]); fd.set('id', id); fd.set('n', String(ms.length));
    try {
      var r = await fetch('kb_compare.php', {method: 'POST', body: fd, credentials: 'same-origin'});
      var t = await r.text(), j = null;
      try { j = JSON.parse(t); } catch (x) {}
      if (!j) err.push(m[1] + ': 応答が途中で切れました (HTTP ' + r.status + ')。少し待ってからページを読み込み直すと、結果が出ていることがあります。');
      else if (!j.ok) err.push(m[1] + ': ' + j.err);
    } catch (x) { err.push(m[1] + ': つながりませんでした。'); }
  }
  if (err.length) { msg.textContent = err.join(' / '); b.disabled = false; setTimeout(function () { location.href = 'kb_compare.php#r0'; location.reload(); }, 6000); }
  else { location.href = 'kb_compare.php#r0'; location.reload(); }
});
</script>
JS;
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
const KC_KINDS = ['now' => '今の方式', 'web' => '直接見る方式', 'both' => '直接見る＋会報'];
$sum = array_fill_keys(array_keys(KC_KINDS), []);
foreach ($rows as $r) foreach (KC_KINDS as $k => $_) if (!empty($r[$k]['st']) && !empty($r[$k]['a'])) $sum[$k][] = $r[$k]['st'];
$kinds = array_filter(KC_KINDS, fn($k) => $sum[$k] || $k !== 'both', ARRAY_FILTER_USE_KEY);
if ($sum['now'] || $sum['web'] || $sum['both']) {
    $avg = function (array $l, callable $f): string { return $l ? (string)round(array_sum(array_map($f, $l)) / count($l), 1) : '-'; };
    echo '<h2>これまでの平均</h2><table class="tbl"><tr><th></th>';
    foreach ($kinds as $name) echo '<th>' . h($name) . '</th>';
    echo '</tr>';
    foreach ([
        ['答えた数', fn($l) => (string)count($l)],
        ['時間 (秒)', fn($l) => $avg($l, fn($s) => (float)$s['sec'])],
        ['入力トークン', fn($l) => $avg($l, fn($s) => (int)$s['in'] + (int)$s['cache_read'] + (int)$s['cache_write'])],
        ['出力トークン', fn($l) => $avg($l, fn($s) => (int)$s['out'])],
        ['検索の回数', fn($l) => $avg($l, fn($s) => (int)$s['search'])],
        ['読んだ数', fn($l) => $avg($l, fn($s) => (int)$s['fetch'])],
        ['会報のページ', fn($l) => $avg($l, fn($s) => (int)($s['kaiho'] ?? 0))],
        ['費用 (円・1ドル150円)', fn($l) => $avg($l, fn($s) => kbw_cost($s) * 150)],
    ] as [$name, $f]) {
        echo '<tr><th>' . h($name) . '</th>';
        foreach ($kinds as $k => $_) echo '<td>' . h($f($sum[$k])) . '</td>';
        echo '</tr>';
    }
    echo '</table>';
}

foreach ($rows as $i => $r) {
    echo '<div class="card"' . ($i === 0 ? ' id="r0"' : '') . '><p><b>Q.</b> ' . nl((string)$r['q']) . ' <span class="muted">' . h(date('n/j H:i', strtotime((string)$r['at']) ?: time())) . (!empty($r['pending']) ? ' (まだそろっていません。答え中か、止まりました)' : '') . '</span></p>'
        . '<div style="display:flex;flex-wrap:wrap;gap:1em">';
    foreach (KC_KINDS as $k => $name) {
        if ($k === 'both' && !isset($r['both'])) continue;
        $x = (array)($r[$k] ?? []);
        $a = $x['a'] ?? null;
        $st = $x['st'] ?? null;
        echo '<div style="flex:1 1 280px;min-width:0"><h3 style="margin:.2em 0">' . h($name) . '</h3>';
        if (!$x) { echo '<p class="muted">まだありません</p></div>'; continue; }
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
            . (isset($st['kaiho']) ? '・会報 ' . (int)$st['kaiho'] . 'ページ' . ((string)($st['kaiho_err'] ?? '') !== '' ? ' (' . (string)$st['kaiho_err'] . ')' : '') : '')
            . '・約 ' . round(kbw_cost($st) * 150, 1) . ' 円 (' . (string)$st['model'] . ')') . '</p>';
        echo '</div>';
    }
    echo '</div></div>';
}

// 会報など: 渡す側 (このサーバーが会報などを持っているとき) と、聞く側
echo '<h2 id="kaiho">会報などのサーバーとの接続 (試作)</h2>';
$kbx = kb_load();
$npriv = $kbx ? count(array_filter($kbx['docs'], fn($d) => (string)($d['url'] ?? '') === '')) : 0;
echo '<div class="card"><h3 style="margin:.2em 0">渡す側 (このサーバーの会報など ' . $npriv . ' 資料)</h3>'
    . '<p class="muted">接続コードを渡したサーバーから質問が来ると、会報などから関係するページを ' . KBA_PAGES . ' ページまで探して、その文章と出典を返します。AI は使いません。1つのコードで1日 ' . KBA_DAY_MAX . ' 回まで。</p>';
if (!empty($_SESSION['kc_code'])) {
    echo '<p><b>発行した接続コード (この画面を離れると二度と出ません):</b><br><textarea rows="3" readonly onclick="this.select()" style="width:100%">' . h((string)$_SESSION['kc_code']) . '</textarea></p>';
    unset($_SESSION['kc_code']);
}
echo '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="issue">'
    . '<input name="name" maxlength="60" placeholder="相手の名前 (例: ◯◯さんのサーバー)"> <button type="submit">接続コードを発行</button></form>';
$keys = kba_keys();
if ($keys) {
    echo '<table class="tbl"><tr><th>相手</th><th>発行</th><th>今日</th><th>合計</th><th>最後</th><th></th></tr>';
    foreach ($keys as $hh => $k) {
        $off = !empty($k['off']);
        echo '<tr><td>' . h((string)$k['name']) . ($off ? ' (停止中)' : '') . '</td><td>' . h(substr((string)$k['made'], 0, 10)) . '</td><td>' . (($k['day'] ?? '') === date('Y-m-d') ? (int)$k['n'] : 0) . '</td><td>' . (int)($k['total'] ?? 0)
            . '</td><td>' . h(substr((string)($k['last'] ?? ''), 0, 16)) . '</td><td><form method="post" class="inl">' . csrf_field()
            . '<input type="hidden" name="act" value="' . ($off ? 'keyon' : 'keyoff') . '"><input type="hidden" name="h" value="' . h((string)$hh) . '"><button type="submit" class="link">' . ($off ? '再開' : '停止') . '</button></form></td></tr>';
    }
    echo '</table>';
}
echo '</div>';
$rc = kbw_remote_code();
$rp = kba_parse($rc);
echo '<div class="card"><h3 style="margin:.2em 0">聞く側</h3>'
    . '<p class="muted">会報などを持っているサーバーで発行された接続コードを貼ると、「直接見る＋会報」の方式でも答えます。試すときは、このサーバーで発行したコードを貼れば、自分自身に聞きに行きます。</p>'
    . '<p>今の接続先: ' . ($rp ? h((string)parse_url($rp['u'], PHP_URL_HOST)) : 'なし') . '</p>'
    . '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="remote">'
    . '<textarea name="code" rows="2" style="width:100%" placeholder="hpxkb1.…"></textarea> <button type="submit">保存 (空で保存すると消します)</button></form></div>';
echo '</body></html>';
