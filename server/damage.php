<?php
// 被害届の下書き: 日本養蜂協会の「蜜蜂被害報告書」(ウェブ版) に入れる内容を、HPX-note の記録からまとめる (2026-12-17 TARO要望)。
//   巣箱ページの「被害届を出す」から開く。蜂場・巣箱・被害に気付いた日を選ぶと、
//   ・都道府県 (蜂場の住所から)、被害場所 (住所と地図のリンク)、巣箱の数
//   ・被害概要の文 (その日の前後の巣箱の重さと、メモ)
//   を入れた下書きを作る。各欄の「コピー」で写して、協会のページに貼る。
//   「協会の報告ページを開く」は、下書きの値を URL に付けて開く。協会のフォームが URL の値を受け取る設定
//   (Contact Form 7 の default:get) になれば、そのまま欄に入った状態で開く。今は入らないので、コピーして貼る。
//   名前とメールアドレスは URL に載せない (ブラウザの自動入力で入れてもらう)。写真は URL では送れないので、自分で選んでもらう。
//   下書きは自分のフォルダの site/damage.json に保存し、「提出した」の印を付けられる。協会へ送るのは利用者本人 (HPX-note からは送らない)。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';
require_once __DIR__ . '/hpx_weather.php';

const DM_PAGE = 'damage.php';
const DM_FORM_URL = 'https://beekeeping.or.jp/higaihoukokusho/';   // 日本養蜂協会 蜜蜂被害報告書 (ウェブ版)
const DM_CATS = ['①ダニ被害', '②農薬被害', '③野生鳥獣被害', '④自然災害', '⑤その他被害'];   // 協会のフォームの値そのまま
const DM_REPORTED = ['未報告', '報告・共有済み（完了）'];
// 被害状況のテーブル (協会のフォームの項目名の頭)。⑤滅失利益などは品目を書く行 (custom1〜3)
const DM_ITEMS = ['hive' => ['① 巣箱', '例: 5箱'], 'bee' => ['② 蜜蜂', '例: 10枚'], 'comb' => ['③ 巣枠', '例: 15枚'], 'feeder' => ['④ 給餌器', '例: 4個']];
const DM_PREFS = ['北海道', '青森県', '岩手県', '宮城県', '秋田県', '山形県', '福島県', '茨城県', '栃木県', '群馬県', '埼玉県', '千葉県', '東京都', '神奈川県',
    '新潟県', '富山県', '石川県', '福井県', '山梨県', '長野県', '岐阜県', '静岡県', '愛知県', '三重県', '滋賀県', '京都府', '大阪府', '兵庫県', '奈良県', '和歌山県',
    '鳥取県', '島根県', '岡山県', '広島県', '山口県', '徳島県', '香川県', '愛媛県', '高知県', '福岡県', '佐賀県', '長崎県', '熊本県', '大分県', '宮崎県', '鹿児島県', '沖縄県'];
const DM_SUMMARY_MAX = 2000;   // 協会の「被害概要」の文字数の上限
const DM_KEEP = 50;            // 保存しておく下書きの数

// 下書きの欄 (保存する項目)。値は文字だけ
function dm_fields(): array
{
    $f = ['damage-category', 'damage-category-other-text', 'damage-date', 'reporter-prefecture', 'damage-address', 'damage-summary', 'reported-to-admin'];
    foreach (array_keys(DM_ITEMS) as $k) foreach (['qty', 'price', 'cost', 'remarks'] as $c) $f[] = $k . '-' . $c;
    for ($i = 1; $i <= 3; $i++) foreach (['label', 'cost', 'remarks'] as $c) $f[] = 'custom' . $i . '-' . $c;
    return $f;
}

function dm_list(): array
{
    $v = site_read_of($GLOBALS['UID'], 'damage')['list'] ?? [];
    return is_array($v) ? $v : [];
}

if (is_post()) {
    $act = (string)($_POST['act'] ?? '');
    $id = (string)($_POST['id'] ?? '');
    if ($id !== '' && !preg_match('/^[0-9a-f]{10}$/', $id)) redirect(DM_PAGE);
    if ($act === 'save') {
        $v = [];
        foreach (dm_fields() as $k) $v[$k] = str_in($k, $k === 'damage-summary' ? DM_SUMMARY_MAX : 400);
        if (!in_array($v['damage-category'], DM_CATS, true)) $v['damage-category'] = '';
        if (!in_array($v['reported-to-admin'], DM_REPORTED, true)) $v['reported-to-admin'] = DM_REPORTED[0];
        if (!in_array($v['reporter-prefecture'], DM_PREFS, true)) $v['reporter-prefecture'] = '';
        $site = site_load();
        $aid = (string)($_POST['a'] ?? '');
        if (!isset($site['apiaries'][$aid])) $aid = '';
        $hs = array_values(array_filter(array_map('strval', (array)($_POST['hs'] ?? [])), fn($h) => isset($site['hives'][$h])));
        $id = $id !== '' ? $id : new_id();
        site_use($GLOBALS['UID']);
        site_update('damage', function (array $s) use ($id, $v, $aid, $hs) {
            $l = is_array($s['list'] ?? null) ? $s['list'] : [];
            $old = $l[$id] ?? ['created' => time()];
            $l[$id] = array_merge($old, ['v' => $v, 'apiary' => $aid, 'hives' => $hs, 'updated' => time()]);
            uasort($l, fn($a, $b) => (int)($b['updated'] ?? 0) <=> (int)($a['updated'] ?? 0));
            $s['list'] = array_slice($l, 0, DM_KEEP, true);
            return $s;
        });
        redirect(DM_PAGE . '?id=' . $id, '下書きを保存しました。');
    }
    if ($act === 'sent' || $act === 'del') {
        site_use($GLOBALS['UID']);
        site_update('damage', function (array $s) use ($act, $id) {
            if (!isset($s['list'][$id])) return $s;
            if ($act === 'del') unset($s['list'][$id]);
            else $s['list'][$id]['sent'] = empty($s['list'][$id]['sent']) ? time() : 0;
            return $s;
        });
        redirect(DM_PAGE . ($act === 'sent' ? '?id=' . $id : ''), $act === 'del' ? '下書きを消しました。' : '');
    }
    redirect(DM_PAGE);
}

$site = site_load();
$sensors = hpx_sensors();
$sensorsAll = hpx_sensors(true);
$list = dm_list();

// 開いている下書き (保存したもの) か、新しく作る下書き
$id = (string)($_GET['id'] ?? '');
$saved = isset($list[$id]) ? $list[$id] : null;
if ($saved === null) $id = '';
$aid = (string)($saved['apiary'] ?? $_GET['a'] ?? '');
if (!isset($site['apiaries'][$aid])) $aid = (string)(array_key_first($site['apiaries']) ?? '');
$hives = $aid !== '' ? hives_of($site, $aid) : [];
if ($saved !== null) $hs = array_values(array_filter((array)($saved['hives'] ?? []), fn($h) => isset($hives[(string)$h])));
else {
    $hs = array_values(array_filter(array_map('strval', (array)($_GET['hs'] ?? (isset($_GET['h']) ? [(string)$_GET['h']] : []))), fn($h) => isset($hives[$h])));
}
$day = (string)($saved['v']['damage-date'] ?? $_GET['d'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || strtotime($day) === false) $day = date('Y-m-d');

// その日の前後の、巣箱の重さの記録 [[epoch, kg], ...] (巣箱ページと同じ出し方: その時この巣箱に紐づいていた重量センサで)
function dm_hive_kg(array $hv, string $hid, array $sensors, array $sensorsAll, int $from, int $to): array
{
    $curKeys = array_values(array_filter(array_map('strval', (array)($hv['sensors'] ?? [])), fn($k) => isset($sensors[$k])));
    $items = [];
    foreach (link_periods((string)$hv['_o'], $hid, $curKeys) as $k => $lp) {
        $sn = $sensorsAll[(string)$k] ?? null;
        if (!$sn || $sn['kind'] !== 'w') continue;
        $c = cal_load($sn['hub'])[$sn['mac']] ?? null;
        $ok = $c && isset($c['per_kg']);
        $pts = [];
        if ($ok) foreach (in_periods(ble_data($sn['hub'], $from)['w'][$sn['mac']] ?? [], $lp) as $p) {
            if ($p[0] >= $to) break;
            $v = to_kg($p[1], $c);
            if ($v !== null) $pts[] = [$p[0], $v];
        }
        $items[] = ['pts' => $pts, 'cal' => $ok ? $c : null, 'per' => $lp];
    }
    return $items ? hive_kg_series_periods($items) : [];
}
// 記録のうち [a, b) の平均。無ければ null
function dm_avg(array $pts, int $a, int $b): ?float
{
    $v = array_column(array_filter($pts, fn($p) => $p[0] >= $a && $p[0] < $b), 1);
    return $v ? array_sum($v) / count($v) : null;
}

// 新しい下書きの初めの値を、HPX-note の記録から作る
function dm_auto(array $site, string $aid, array $hs, string $day, array $sensors, array $sensorsAll): array
{
    $v = array_fill_keys(dm_fields(), '');
    $v['damage-date'] = $day;
    $v['reported-to-admin'] = DM_REPORTED[0];
    if ($aid === '') return $v;
    $ap = $site['apiaries'][$aid];
    $addr = trim((string)($ap['address'] ?? ''));
    foreach (DM_PREFS as $p) if (str_starts_with($addr, $p)) { $v['reporter-prefecture'] = $p; break; }
    $ll = apiary_latlng($ap);
    $v['damage-address'] = trim($addr . ($ll ? ($addr !== '' ? ' ' : '') . 'https://www.google.com/maps?q=' . $ll[0] . ',' . $ll[1] : ''));
    $hives = hives_of($site, $aid);
    if ($hs) $v['hive-qty'] = count($hs) . '箱';

    $d0 = (int)strtotime($day . ' 00:00:00');
    $names = array_map(fn($h) => (string)$hives[$h]['name'], $hs);
    $txt = [];
    $txt[] = '(ここに、見た様子・気付いたきっかけ・考えられる原因などを書いてください)';
    $txt[] = '';
    $txt[] = '蜂場: ' . (string)$ap['name'] . ($hs ? '　被害を受けた巣箱: ' . implode('、', $names) . ' (' . count($hs) . '群)' : '');

    // 巣箱の重さ (前日の平均 → 当日の平均)
    $wl = [];
    foreach ($hs as $h) {
        $pts = dm_hive_kg($hives[$h], $h, $sensors, $sensorsAll, $d0 - 86400, $d0 + 86400);
        $a = dm_avg($pts, $d0 - 86400, $d0);
        $b = dm_avg($pts, $d0, $d0 + 86400);
        if ($a !== null) $a = round($a, 1);   // 差は、出した値どうしで計算する
        if ($b !== null) $b = round($b, 1);
        if ($a === null && $b === null) continue;
        $f = fn(?float $x) => $x === null ? '記録なし' : number_format($x, 1) . 'kg';
        $wl[] = '・' . $hives[$h]['name'] . ': 前日 ' . $f($a) . ' → 当日 ' . $f($b)
            . ($a !== null && $b !== null ? ' (' . ($b - $a >= 0 ? '+' : '') . number_format($b - $a, 1) . 'kg)' : '');
    }
    if ($wl) {
        $txt[] = '';
        $txt[] = '【巣箱の重さ (重量センサの1日平均)】';
        array_push($txt, ...$wl);
    }

    // メモ (被害に気付いた日の7日前から3日後まで。選んだ巣箱と、蜂場全体のメモ)
    $ml = [];
    $tagsAll = [];
    $memos = array_filter(memos_load(), function ($m) use ($aid, $hs, $d0) {
        if ((string)($m['apiary'] ?? '') !== $aid) return false;
        $h = (string)($m['hive'] ?? '');
        if ($h !== '' && !in_array($h, $hs, true)) return false;
        $t = strtotime((string)($m['date'] ?? ''));
        return $t !== false && $t >= $d0 - 7 * 86400 && $t < $d0 + 4 * 86400;
    });
    usort($memos, fn($x, $y) => [$x['date'] ?? '', $x['created'] ?? 0] <=> [$y['date'] ?? '', $y['created'] ?? 0]);
    foreach ($memos as $m) {
        $chips = memo_chips($m);
        foreach ((array)($m['tags'] ?? []) as $t) $tagsAll[(string)$t] = 1;
        $who = (string)($m['hive'] ?? '') !== '' ? (string)($hives[(string)$m['hive']]['name'] ?? '') : '蜂場全体';
        $body = trim(($chips ? '[' . implode('・', $chips) . '] ' : '') . preg_replace('/\s+/u', ' ', (string)($m['text'] ?? '')));
        $ml[] = '・' . date('n/j', (int)strtotime((string)$m['date'])) . ' ' . $who . ' ' . (string)($m['type'] ?? '') . ($body !== '' ? ': ' . mb_strimwidth($body, 0, 240, '…') : '');
    }
    if ($ml) {
        $txt[] = '';
        $txt[] = '【HPX-note のメモ】';
        array_push($txt, ...$ml);
    }
    $v['damage-summary'] = mb_substr(implode("\n", $txt), 0, DM_SUMMARY_MAX);
    // 発生区分は、メモに「クマ」のタグがあれば ③野生鳥獣被害 にしておく (ほかは決めつけない)
    if (isset($tagsAll['クマ'])) $v['damage-category'] = '③野生鳥獣被害';
    return $v;
}

$v = $saved !== null ? array_merge(array_fill_keys(dm_fields(), ''), (array)$saved['v']) : dm_auto($site, $aid, $hs, $day, $sensors, $sensorsAll);

page_head('被害届の下書き - ' . S_TITLE, 'hive.php');
echo '<style>.dmf .row{display:flex;gap:6px;align-items:flex-start;margin:.2em 0 .7em}.dmf .row>:first-child{flex:1;min-width:0}'
    . '.dmf .dlb{display:block;color:#1F2328;font-weight:bold;margin:.8em 0 .2em}.dmf .dlb .muted{font-weight:normal}'
    . 'button.cp{white-space:nowrap;padding:4px 10px;font-size:.85em;background:#fff;border:1px solid #9aa3ad;border-radius:4px;color:#234;cursor:pointer}button.cp.ok{background:#2e7d32;border-color:#2e7d32;color:#fff}'
    . '.dmf .radios{display:flex;flex-wrap:wrap;gap:4px 14px}.dmf .radios label{display:inline-flex;align-items:center;gap:3px;color:#1F2328;font-size:1em}'
    . '.dmt{font-size:.9em}.dmt td,.dmt th{padding:4px}.dmt input{width:100%;min-width:4.5em;padding:4px 6px}.dmt td:first-child{white-space:nowrap}'
    . '.dmgo{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:.6em 0}.dmgo a.go{display:inline-block;padding:9px 16px;background:#2e7d32;color:#fff;border-radius:6px;text-decoration:none;font-weight:bold}'
    . '.dmhs{display:flex;flex-wrap:wrap;gap:4px 14px}.dmhs label{display:inline-flex;align-items:center;gap:3px;color:#1F2328}'
    . '.dmph{display:flex;flex-wrap:wrap;gap:8px}.dmph a{display:flex;flex-direction:column;align-items:center;font-size:.8em;text-decoration:none}.dmph img{height:100px;border:1px solid #ddd;border-radius:4px}'
    . '.dml td{vertical-align:middle}</style>';
echo flash_html();
echo '<h1>被害届の下書き</h1>';
echo '<p class="muted">日本養蜂協会の<a href="' . h(DM_FORM_URL) . '" target="_blank" rel="noopener">蜜蜂被害報告書 (ウェブ版)</a> に入れる内容を、HPX-note の記録からまとめます。'
    . '下の内容を確かめて直し、各欄の「コピー」で写して協会のページに貼ってください。送信は協会のページで行います (HPX-note からは送りません)。</p>';

if (!$site['apiaries']) {
    echo '<p class="card">まだ蜂場が登録されていません。<a href="apiary.php#new">蜂場ページ</a>で蜂場を登録してください。</p></body></html>';
    exit;
}

// ---- 1. 蜂場・巣箱・日にちを選んで作り直す (GET) ----
if ($saved === null) {
    echo '<form method="get" class="card form" id="dmpick"><p class="dlb" style="margin-top:0"><b>どこで・いつの被害か</b></p>'
        . '<div class="grid2"><p><label>蜂場</label><select name="a" onchange="this.form.submit()">';
    foreach ($site['apiaries'] as $x => $a) echo '<option value="' . h($x) . '"' . ($x === $aid ? ' selected' : '') . '>' . h((string)$a['name']) . '</option>';
    echo '</select></p><p><label>被害発生日 (または気付いた日)</label><input type="date" name="d" value="' . h($day) . '" max="' . h(date('Y-m-d')) . '"></p></div>';
    if ($hives) {
        echo '<p><label>被害を受けた巣箱</label></p><div class="dmhs">';
        foreach ($hives as $x => $hv) echo '<label><input type="checkbox" name="hs[]" value="' . h($x) . '"' . (in_array((string)$x, $hs, true) ? ' checked' : '') . '> ' . h((string)$hv['name']) . '</label>';
        echo '</div>';
    }
    echo '<p><button type="submit">この内容で下書きを作り直す</button> <span class="muted">選んだ巣箱の、その日の前後の重さとメモから下の文を作ります。下で直した文は消えます。</span></p></form>';
} else {
    $ap = (string)($site['apiaries'][$aid]['name'] ?? '');
    echo '<p class="card">保存した下書きを開いています' . ($ap !== '' ? ' (' . h($ap) . ($hs ? ' / ' . h(implode('、', array_map(fn($x) => (string)$hives[$x]['name'], $hs))) : '') . ')' : '') . '。'
        . (!empty($saved['sent']) ? ' <b class="ok">' . h(date('Y/n/j', (int)$saved['sent'])) . ' に提出済み</b>' : '')
        . '　<a href="' . h(DM_PAGE . '?' . http_build_query(['a' => $aid, 'hs' => $hs])) . '">新しい下書きを作る</a></p>';
}

// ---- 2. 下書き ----
$cp = fn(string $target) => '<button type="button" class="cp" data-cp="' . h($target) . '">コピー</button>';
$in = fn(string $k, string $ph = '', string $type = 'text') => '<input type="' . $type . '" name="' . h($k) . '" id="f-' . h($k) . '" value="' . h((string)$v[$k]) . '"' . ($ph !== '' ? ' placeholder="' . h($ph) . '"' : '') . '>';
echo '<form method="post" class="card form dmf" id="dm">' . csrf_field() . '<input type="hidden" name="act" value="save"><input type="hidden" name="id" value="' . h($id) . '">'
    . '<input type="hidden" name="a" value="' . h($aid) . '">';
foreach ($hs as $x) echo '<input type="hidden" name="hs[]" value="' . h($x) . '">';
echo '<p class="dlb" style="margin-top:0"><b>協会のページに入れる内容</b></p>'
    . '<p class="muted" style="margin:.2em 0">番号は協会のページの項目の番号です。1. 氏名と 1-2. メールアドレスは、協会のページで入れてください。</p>';

echo '<span class="dlb">2. 所属団体 (都道府県)</span><div class="row"><select name="reporter-prefecture" id="f-reporter-prefecture"><option value="">—選んでください—</option>';
foreach (DM_PREFS as $p) echo '<option' . ($p === $v['reporter-prefecture'] ? ' selected' : '') . '>' . h($p) . '</option>';
echo '</select>' . $cp('reporter-prefecture') . '</div>';

echo '<span class="dlb">3. 発生区分</span><div class="radios">';
foreach (DM_CATS as $c) echo '<label><input type="radio" name="damage-category" value="' . h($c) . '"' . ($c === $v['damage-category'] ? ' checked' : '') . '> ' . h($c) . '</label>';
echo '</div><div class="row" style="margin-top:.4em">' . $in('damage-category-other-text', '⑤その他被害のときの具体的な内容') . $cp('damage-category-other-text') . '</div>';

echo '<span class="dlb">4. 被害発生日 (または被害に気付いた日)</span><div class="row">' . $in('damage-date', '', 'date') . $cp('damage-date') . '</div>';
echo '<span class="dlb">5. 被害場所 <span class="muted">(蜂場の住所と地図のリンク)</span></span><div class="row">' . $in('damage-address', '住所') . $cp('damage-address') . '</div>';
echo '<span class="dlb">6. 被害概要 <span class="muted">(' . DM_SUMMARY_MAX . '文字まで)</span></span><div class="row"><textarea name="damage-summary" id="f-damage-summary" rows="12" maxlength="' . DM_SUMMARY_MAX . '" data-voice>'
    . h((string)$v['damage-summary']) . '</textarea>' . $cp('damage-summary') . '</div>';

echo '<span class="dlb">7. 被害状況算出テーブル <span class="muted">(単価と数量を入れると被害額を計算します。数量の数字だけを見て計算します)</span></span>'
    . '<div class="wrap"><table class="dmt"><tr><th>区分</th><th>被害数量</th><th>単価 (円)</th><th>被害額 (円)</th><th>備考</th></tr>';
foreach (DM_ITEMS as $k => [$lb, $ph]) {
    echo '<tr data-calc><td>' . h($lb) . '</td><td>' . $in($k . '-qty', $ph) . '</td><td>' . $in($k . '-price') . '</td><td>' . $in($k . '-cost') . '</td><td>' . $in($k . '-remarks') . '</td></tr>';
}
for ($i = 1; $i <= 3; $i++) {
    echo '<tr><td>' . $in('custom' . $i . '-label', $i === 1 ? '⑤ 滅失利益など (品目)' : 'その他の品目') . '</td><td colspan="2" class="muted" style="font-size:.85em">はちみつ・ポリネーション・売蜂など</td><td>' . $in('custom' . $i . '-cost') . '</td><td>' . $in('custom' . $i . '-remarks') . '</td></tr>';
}
echo '<tr><th colspan="3">合計 (被害合計額)</th><th id="dmsum" colspan="2">0 円</th></tr></table></div>'
    . '<p class="muted" style="font-size:.85em">表の値は1つずつ「コピー」できないので、下の「まとめてコピー」を使うか、見ながら入れてください。単価は協会の<a href="https://beekeeping.or.jp/hygienemanagement/higaihokoku/" target="_blank" rel="noopener">蜜蜂被害額算定基準</a>を参考にしてください。</p>';

echo '<span class="dlb">8. 都道府県行政機関への報告・共有</span><div class="radios">';
foreach (DM_REPORTED as $c) echo '<label><input type="radio" name="reported-to-admin" value="' . h($c) . '"' . ($c === $v['reported-to-admin'] ? ' checked' : '') . '> ' . h($c) . '</label>';
echo '</div><p class="muted" style="font-size:.85em">協会は、都道府県の担当部局 (養蜂・農薬・環境など) への報告もお願いしています。</p>';

// 9. 写真: メモの写真 (その日の7日前から3日後まで) を出す。協会のページでは自分で選んで付ける (1枚3MBまで、6枚まで)
$d0 = (int)strtotime($day . ' 00:00:00');
$ph = [];
foreach (memos_load() as $m) {
    if ((string)($m['apiary'] ?? '') !== $aid || empty($m['photos'])) continue;
    $h = (string)($m['hive'] ?? '');
    if ($h !== '' && $hs && !in_array($h, $hs, true)) continue;
    $t = strtotime((string)($m['date'] ?? ''));
    if ($t === false || $t < $d0 - 7 * 86400 || $t >= $d0 + 4 * 86400) continue;
    foreach (array_keys((array)$m['photos']) as $n) $ph[] = [(string)$m['id'], (int)$n, date('n/j', $t) . ' ' . ($h !== '' ? (string)($hives[$h]['name'] ?? '') : '蜂場')];
}
echo '<span class="dlb">9. 被害状況写真</span>';
if ($ph) {
    echo '<p class="muted" style="margin:.2em 0">この日の前後のメモの写真です。押すと保存できます。協会のページの「写真①〜⑥」で、保存した写真を選んでください (1枚3MBまで)。</p><div class="dmph">';
    foreach (array_slice($ph, 0, 12) as [$mid, $n, $cap]) {
        $u = 'memo.php?' . http_build_query(['photo' => $mid, 'n' => $n]);
        echo '<a href="' . h($u) . '" download="higai_' . h(str_replace('/', '-', explode(' ', $cap)[0])) . '_' . h($mid) . '_' . $n . '.jpg"><img src="' . h($u . '&t=1') . '" alt="" loading="lazy">' . h($cap) . '</a>';
    }
    echo '</div>';
} else {
    echo '<p class="muted" style="margin:.2em 0">この日の前後のメモに写真はありません。被害の写真は、協会のページの「写真①〜⑥」で、スマホなどから直接選べます。</p>';
}

echo '<div class="dmgo"><a class="go" id="dmgo" href="' . h(DM_FORM_URL) . '" target="_blank" rel="noopener">協会の被害報告書ページを開く ↗</a>'
    . '<button type="button" class="cp" data-cp="*">全部まとめてコピー</button>'
    . (is_demo($ME) ? '' : '<button type="submit">下書きを保存</button>') . '</div>'
    . '<p class="muted" id="dmnote" style="font-size:.85em;margin:.2em 0">協会のページは別のタブで開きます。今は協会のページの欄に自動では入らないので、このページの「コピー」で写して貼ってください。</p>'
    . '</form>';

// ---- 保存した下書き ----
if ($list) {
    echo '<h2>保存した下書き</h2><div class="wrap"><table class="dml"><tr><th>被害日</th><th>蜂場</th><th>発生区分</th><th>状態</th><th></th></tr>';
    foreach ($list as $k => $x) {
        $xv = (array)($x['v'] ?? []);
        echo '<tr><td><a href="' . h(DM_PAGE . '?id=' . $k) . '">' . h((string)($xv['damage-date'] ?? '')) . '</a></td>'
            . '<td>' . h((string)($site['apiaries'][(string)($x['apiary'] ?? '')]['name'] ?? '-')) . '</td>'
            . '<td>' . h((string)($xv['damage-category'] ?? '') ?: '-') . '</td>'
            . '<td>' . (!empty($x['sent']) ? '<span class="ok">提出済み</span> <span class="muted">' . h(date('n/j', (int)$x['sent'])) . '</span>' : '<span class="muted">下書き</span>') . '</td>'
            . '<td style="white-space:nowrap"><form method="post" class="inl">' . csrf_field() . '<input type="hidden" name="act" value="sent"><input type="hidden" name="id" value="' . h((string)$k) . '">'
            . '<button type="submit" class="link">' . (!empty($x['sent']) ? '提出済みを外す' : '提出した') . '</button></form>　'
            . '<form method="post" class="inl" onsubmit="return confirm(\'この下書きを消しますか?\')">' . csrf_field() . '<input type="hidden" name="act" value="del"><input type="hidden" name="id" value="' . h((string)$k) . '">'
            . '<button type="submit" class="link">消す</button></form></td></tr>';
    }
    echo '</table></div><p class="muted">協会のページで送信したら「提出した」を押すと、出したことの控えになります。</p>';
}

echo voice_js();
?>
<script>
(function(){
  var F = document.getElementById('dm'), BASE = <?= json_encode(DM_FORM_URL) ?>;
  // 数量の数字だけを取り出す (「5箱」→ 5)
  function num(s){ var m = String(s).replace(/[０-９]/g, function(c){ return String.fromCharCode(c.charCodeAt(0) - 65248); }).replace(/[,，円]/g, '').match(/-?\d+(\.\d+)?/); return m ? parseFloat(m[0]) : null; }
  function calc(){
    var sum = 0;
    F.querySelectorAll('tr[data-calc]').forEach(function(tr){
      var i = tr.querySelectorAll('input'), q = num(i[0].value), p = num(i[1].value);
      if (q !== null && p !== null && (i[2].value === '' || i[2].dataset.auto)) { i[2].value = String(Math.round(q * p)); i[2].dataset.auto = '1'; }
    });
    F.querySelectorAll('input[name$="-cost"]').forEach(function(x){ var n = num(x.value); if (n !== null) sum += n; });
    document.getElementById('dmsum').textContent = sum.toLocaleString('ja-JP') + ' 円';
  }
  F.addEventListener('input', function(e){ if (/-cost$/.test(e.target.name)) delete e.target.dataset.auto; calc(); link(); });
  F.addEventListener('change', function(){ calc(); link(); });
  // 全部まとめて (協会のページの項目の順)
  function all(){
    var g = function(n){ var x = F.elements[n]; return x ? (x.value || '').trim() : ''; }, o = [];
    var add = function(l, v){ if (v) o.push(l + ': ' + v); };
    add('2. 所属団体 (都道府県)', g('reporter-prefecture'));
    add('3. 発生区分', g('damage-category') + (g('damage-category-other-text') ? ' (' + g('damage-category-other-text') + ')' : ''));
    add('4. 被害発生日', g('damage-date'));
    add('5. 被害場所', g('damage-address'));
    if (g('damage-summary')) o.push('6. 被害概要:\n' + g('damage-summary'));
    var t = [];
    F.querySelectorAll('.dmt tr').forEach(function(tr){
      var c = tr.querySelectorAll('td'); if (!c.length) return;
      var i = tr.querySelectorAll('input'), vals = Array.prototype.map.call(i, function(x){ return x.value.trim(); });
      if (!vals.some(function(x){ return x; })) return;
      // 4品目の行は 数量・単価・被害額・備考、その他の行は 品目・被害額・備考
      var name = i.length === 4 ? c[0].textContent : (vals[0] || 'その他'), rest = i.length === 4 ? vals : ['', '', vals[1], vals[2]];
      t.push('・' + name + (rest[0] ? ' 数量 ' + rest[0] : '') + (rest[1] ? ' 単価 ' + rest[1] + '円' : '') + (rest[2] ? ' 被害額 ' + rest[2] + '円' : '') + (rest[3] ? ' (' + rest[3] + ')' : ''));
    });
    if (t.length) o.push('7. 被害状況:\n' + t.join('\n') + '\n合計 ' + document.getElementById('dmsum').textContent);
    add('8. 都道府県行政機関への報告・共有', g('reported-to-admin'));
    return o.join('\n\n');
  }
  function copy(text, b){
    var done = function(){ var t = b.textContent; b.classList.add('ok'); b.textContent = 'コピーしました'; setTimeout(function(){ b.classList.remove('ok'); b.textContent = t; }, 1500); };
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function(){ old(text); done(); }); }
    else { old(text); done(); }
  }
  function old(text){ var ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0'; document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); } catch (e) {} ta.remove(); }
  document.addEventListener('click', function(e){
    var b = e.target.closest('button.cp'); if (!b) return;
    var k = b.dataset.cp, x = F.elements[k];
    copy(k === '*' ? all() : (x ? x.value : ''), b);
  });
  // 協会のページを開くリンク: 下書きの値を URL に付ける (名前・メールは付けない)。
  //   協会のフォームが URL の値を受け取る設定になれば、欄に入った状態で開く。長すぎると開けないことがあるので、被害概要は長ければ外す
  function link(){
    var q = [], skip = false;
    Array.prototype.forEach.call(F.elements, function(x){
      if (!x.name || x.type === 'hidden' || x.type === 'submit' || x.type === 'button' || x.name === 'csrf' || x.name === 'hs[]') return;
      if ((x.type === 'radio' || x.type === 'checkbox') && !x.checked) return;
      var val = (x.value || '').trim(); if (!val) return;
      q.push([x.name, val]);
    });
    var enc = function(list){ return list.map(function(p){ return encodeURIComponent(p[0]) + '=' + encodeURIComponent(p[1]); }).join('&'); };
    var s = enc(q);
    if (s.length > 6000) { q = q.filter(function(p){ return p[0] !== 'damage-summary'; }); s = enc(q); skip = true; }
    document.getElementById('dmgo').href = BASE + (s ? '?' + s : '');
    document.getElementById('dmnote').dataset.skip = skip ? '1' : '';
  }
  calc(); link();
})();
</script>
</body></html>
