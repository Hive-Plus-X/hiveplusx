<?php
// HPXセンサページ (前の名前は dashboard.php): 機器(ハブ)ごとに、温湿度・巣箱の重量・電柵アラートを1ページで表示する。
//   receive.php と同じフォルダ(例 www/hpx/)に置き、ブラウザで https://<ドメイン>/hpx/sensor.php を開く。
//   ログインはアカウントごと(hpx_auth.php。蜂場管理ページと同じセッション)。見えるのは、ログインしたアカウントの HPX-Core だけ。
//   ・機器が複数あるときは、上の機器名のボタンで切り替える
//   ・グラフ(重量・温度・湿度)はそれぞれ期間を選べる(1日/3日/7日/30日/全期間。初めは3日)
//   ・データダウンロード: 選んでいる機器の全期間の記録を CSV で保存する(日時ごとに1行、センサーごとに列を並べる。重量は kg)
//   ・データクリア: 選んでいる機器の記録を消す。ファイルはデータフォルダの cleared/<日時>/ に移すだけなので、戻すこともできる
//   重量センサの較正(生の値 → kg)は HPX-Core の管理画面で行い、ここではゼロリセットと差し引く重さだけ入れる。較正の値はハブごとのデータフォルダに weight_cal.json として保存する。
declare(strict_types=1);
require __DIR__ . '/hpx_auth.php';
require_once __DIR__ . '/hpx_sensor_csv.php';   // read_ble() と CSV の形 (定時記録データ・全データ)
require_once __DIR__ . '/hpx_cam.php';          // メニューの「カメラ」(cams_in_menu())
require_once __DIR__ . '/hpx_move.php';         // HPX-Core の引っ越し (2026-11-28)
require_once __DIR__ . '/hpx_sensor_move.php';  // センサの引っ越し (2026-12-18)

const D_TITLE = 'センサ - ' . BRAND_NAME;
const D_PERIODS = [1 => '1日', 3 => '3日', 7 => '7日', 30 => '30日', 0 => '全期間'];   // 0 = 全期間
const D_PERIOD_DEFAULT = 3;
const CORE_MEMO_MAX = 1000;   // HPX-Core のメモの文字数の上限
const D_MAX_POINTS = 1200;           // グラフ1本あたりの点の数の上限(多いときは時間で区切って平均する)
const D_TH_MISSING_S = 3600;         // 温湿度計の記録がこの秒数来なければ「受信できていません」
const D_TH_LOW_V = 2.7;              // HPX-TH の電池電圧(V)がこれ未満なら「交換」(CR123A は終わり近くで急に下がる)
const D_W_MISSING_S = 5400;          // 重量の記録がこの秒数来なければ「受信できていません」(ノードは30分ごとに測る)
const D_W_LOW_BV = 2.8;              // 重量センサの電池電圧(V)がこれ未満なら「そろそろ交換」(2.7V未満で測定を止める)
const D_CORE_AA_LOW_V = 3.9;          // 電池版 HPX-Core (単三リチウム3本) の本体電池がこれ未満なら「交換」(2026-12-09 TARO: 自動更新が止まる電圧と同じ。グラフに赤の破線)
const D_CORE_STOP_V = 3.3;            // これ未満で HPX-Core は通信せず眠り続ける (ファームの BATT_CRIT_V)。電池版のグラフに赤の実線
const D_CAM_STOP_V = 3.6;             // HPX-CAM はこれ未満だと撮らずに1時間眠る (ファームの VBAT_LOW)。カメラの電池グラフに赤の実線 (2026-12-14 TARO)
const D_CORE_SOLAR_LOW_V = 3.5;       // HPX-Solar (18650 リチウムイオン) の電池がこれ未満なら「低い」(残り1〜2割。3.3V 未満で HPX-Core が眠り続ける)
const D_FENCE_DAYS = 7;              // 電柵の検出の履歴を出す日数
const D_FENCE_MAX = 100;             // 電柵の検出の履歴の最大行数
const D_MAIL_MAX = 20;               // アラート送信ログに出す最大行数 (2026-12-05 TARO: 50→20)
const D_COLORS = ['#1565c0', '#c62828', '#2e7d32', '#6a1b9a', '#ef6c00', '#00838f', '#5d4037', '#ad1457', '#827717', '#455a64',
    '#42a5f5', '#ef5350', '#66bb6a', '#ab47bc', '#ffa726', '#26c6da', '#8d6e63', '#ec407a', '#c0ca33', '#78909c'];   // 20台まで別の色 (HPX-Core v1.50 は最大32台。21台目からは同じ色をくり返す)

function page_head(string $title, bool $refresh = false): void
{
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . h($title) . '</title>' . brand_head() . offline_head() . '<style>'
        . 'body{font-family:system-ui,sans-serif;margin:0 auto;padding:12px 16px;background:#f6f7f8;color:#222;max-width:900px}'
        . 'h1{font-size:1.3em}h2{font-size:1.15em;margin-top:1.8em;border-bottom:2px solid #ccd;padding-bottom:4px}'
        . 'table{border-collapse:collapse;width:100%;background:#fff;font-size:.92em}'
        . 'th,td{border:1px solid #ddd;padding:6px 8px;text-align:left;vertical-align:top}th{background:#eef0f2}'
        . 'td.n{text-align:right;white-space:nowrap}td.nm{white-space:nowrap}'
        // センサの表はスマホ (幅600px以下) では3列にまとめる (2026-12-10 TARO 案A): 「名前/巣箱」「値/値」「電池/記録」。
        //   .pc = パソコンだけの列、.mo = スマホだけで出す中身 (まとめた列に入れる)、.pv = スマホで大きくする主な値
        . '.mo{display:none}@media(max-width:600px){table.mt .pc{display:none}table.mt .mo{display:inline}table.mt td.nm{white-space:normal}table.mt td.n{width:1%}table.mt th{white-space:nowrap}'
        . 'table.mt .pv{font-size:1.12em;font-weight:bold}table.mt td,table.mt th{padding:6px 7px}table.mt .mo .muted{font-size:.85em}}'
        . '.ok{color:#11734b;font-weight:bold}.ng{color:#c62828;font-weight:bold}.warn{color:#b26a00;font-weight:bold}'
        . '.muted{color:#777;font-size:.9em}.card{background:#fff;border:1px solid #ddd;border-radius:6px;padding:10px 12px;margin:8px 0}'
        . '.wrap{overflow-x:auto}input,button,select{font-size:1em;padding:6px 10px}'
        . 'input[type=number]{width:9em}details{margin:8px 0}summary{cursor:pointer}svg{background:#fff;border:1px solid #ddd;width:100%;height:auto}'
        . '.tabs a,.per a{display:inline-block;padding:6px 12px;margin:0 6px 6px 0;border:1px solid #bbc;border-radius:16px;background:#fff;color:#234;text-decoration:none}'
        . '.tabs a.on,.per a.on{background:#234;color:#fff;border-color:#234}.per a{padding:3px 10px;font-size:.9em}'
        . 'dl.info{display:grid;grid-template-columns:auto 1fr;gap:4px 12px;margin:0}dl.info dt{color:#555}dl.info dd{margin:0}.cmemo{white-space:normal;overflow-wrap:anywhere}details.cmemoed{margin-top:2px}details.cmemoed summary{cursor:pointer;color:#1E6FD9;font-size:.9em}'
        // 情報ボックスの「詳細」: 押したときだけ説明を開く (2026-12-12 TARO)
        . 'button.more{font:inherit;font-size:.85em;color:#1E6FD9;background:none;border:0;padding:0 2px;margin-left:6px;cursor:pointer;text-decoration:underline}.morebox{margin-top:4px;padding:6px 8px;background:#f6f8fa;border-radius:6px;font-size:.9em}'
        // スマホ (幅600px以下) では項目名の列をせまく固定し、長い名前は折り返す (2026-12-10 TARO 案B)。説明の幅を広くする
        . '@media(max-width:600px){dl.info{grid-template-columns:5.2em 1fr;gap:8px 10px}dl.info dt{font-size:.85em;line-height:1.35;overflow-wrap:anywhere;padding-top:2px}}'
        . '.danger{border-color:#e0b4b4;background:#fff7f7}'
        . 'a.admbtn{display:inline-block;padding:6px 14px;margin:0 6px 4px 0;border-radius:6px;background:#234;color:#fff;text-decoration:none}'
        . 'a.admbtn.sub{background:#fff;color:#234;border:1px solid #234}'
        . 'button.bbtn{font:inherit;color:inherit;background:none;border:0;padding:0;cursor:pointer;text-align:right;border-bottom:1px dashed #1565c0}button.bbtn:hover{background:#eef4fb}'
        . 'dialog.bdlg{width:min(640px,94vw);max-height:90vh;border:1px solid #b9c0c8;border-radius:8px;padding:10px 14px;box-shadow:0 6px 30px rgba(0,0,0,.25)}dialog.bdlg::backdrop{background:rgba(20,24,28,.45)}'
        . '.bdlgh{display:flex;justify-content:space-between;align-items:center;margin-bottom:4px}.bdlgx{border:0;background:none;font-size:1.6em;line-height:1;padding:0 4px;cursor:pointer;color:#555}'
        . 'body{padding-top:0}nav{position:sticky;top:0;background:#234;margin:0 -16px;padding:8px 16px;z-index:5;display:flex;flex-wrap:wrap;gap:4px 14px;align-items:center}'
        . 'nav a{color:#fff;text-decoration:none;padding:4px 2px}nav a.on{border-bottom:2px solid #ffd54f;font-weight:bold}nav .r{margin-left:auto;font-size:.85em}'
        . '.badge{display:inline-block;background:#c62828;color:#fff;border-radius:10px;padding:0 7px;font-size:.8em;margin-left:3px}.badge.soon{background:#b26a00}'
        . brand_css() . '</style>';
    if ($refresh) {
        // 5分ごとに読み直す(入力中は読み直さない)
        echo '<script>setInterval(function(){var a=document.activeElement;'
            . 'if((!a||(a.tagName!=="INPUT"&&a.tagName!=="SELECT"))&&!document.querySelector("dialog[open]"))location.reload();},300000);</script>';   // 電池のグラフを開いているあいだも読み直さない
    }
    echo '</head><body>';
}

// ---- ログイン(hpx_auth.php) ----
auth_require('sensor.php');   // $ME・$UID・$csrf が決まる
$notifyTo = account_notify($UID);   // 電柵などの通知メールの送り先
notify_apply($UID);   // 判定の値は自分の「お知らせの設定」

// ====================================================================
// 共通
// ====================================================================

function ago_text(int $epoch, int $now): string
{
    if ($epoch <= 0) return '-';
    $m = intdiv(max(0, $now - $epoch), 60);
    if ($m < 60) return $m . '分前';
    if ($m < 1440) return intdiv($m, 60) . '時間' . ($m % 60) . '分前';
    return intdiv($m, 1440) . '日前';
}

function rssi_text(?int $rssi): string
{
    if ($rssi === null || $rssi === 0) return '-';
    $lv = $rssi >= -60 ? ['ok', '強い'] : ($rssi >= -75 ? ['ok', 'ふつう'] : ($rssi >= -85 ? ['warn', '弱い'] : ['ng', 'とても弱い']));
    return h($rssi . ' dBm') . ' <span class="' . $lv[0] . '">' . $lv[1] . '</span>';
}

// LTE-M の電波の強さ (HPX-Core v1.24〜、AT+CSQ から出した dBm)。Wi-Fi より弱い値でもつながる
function lte_rssi_text(?int $rssi): string
{
    if ($rssi === null || $rssi === 0) return '';
    $lv = $rssi >= -75 ? ['ok', '強い'] : ($rssi >= -90 ? ['ok', 'ふつう'] : ($rssi >= -100 ? ['warn', '弱い'] : ['ng', 'とても弱い']));
    return '、電波 ' . h($rssi . ' dBm') . ' <span class="' . $lv[0] . '">' . $lv[1] . '</span>';
}

// 点が多すぎるときは、時間で区切って平均する
function thin(array $pts, int $from, int $to): array
{
    if (count($pts) <= D_MAX_POINTS) return $pts;
    $bin = max(1, intdiv($to - $from, D_MAX_POINTS));
    $out = []; $k = null; $sx = 0; $sy = 0.0; $n = 0;
    foreach ($pts as [$e, $v]) {
        $b = intdiv($e - $from, $bin);
        if ($k !== null && $b !== $k) { $out[] = [intdiv($sx, $n), $sy / $n]; $sx = 0; $sy = 0.0; $n = 0; }
        $k = $b; $sx += $e; $sy += $v; $n++;
    }
    if ($n) $out[] = [intdiv($sx, $n), $sy / $n];
    return $out;
}

// 折れ線グラフ(SVG)と凡例。$series: [[名前, 色, [[epoch, 値], ...]], ...]  $unit: 縦軸の単位
function chart_svg(array $series, int $from, int $to, string $unit, float $minSpan, int $dec = 1): string
{
    $W = 600; $H = 280; $L = 50; $R = 10; $T = 14; $B = 30;
    $min = INF; $max = -INF;
    foreach ($series as $s) foreach ($s[2] as $p) { $min = min($min, $p[1]); $max = max($max, $p[1]); }
    if (!is_finite($min)) return '<p class="muted">この期間の記録はありません。</p>';
    if ($max - $min < $minSpan) { $mid = ($max + $min) / 2; $min = $mid - $minSpan / 2; $max = $mid + $minSpan / 2; }
    $pad = ($max - $min) * 0.08; $min -= $pad; $max += $pad;
    $x = fn(int $e) => $L + ($e - $from) / max(1, $to - $from) * ($W - $L - $R);
    $y = fn(float $v) => $T + ($max - $v) / ($max - $min) * ($H - $T - $B);
    $o = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" xmlns="http://www.w3.org/2000/svg" font-size="15" font-family="\'Hiragino Kaku Gothic ProN\',Meiryo,\'Yu Gothic\',system-ui,sans-serif">';
    // 横線と目盛り
    $step = 50;
    foreach ([0.1, 0.2, 0.5, 1, 2, 5, 10, 20, 50] as $st) { $step = $st; if (($max - $min) / $st <= 6) break; }
    for ($v = ceil($min / $step) * $step; $v <= $max; $v += $step) {
        $yy = round($y($v), 1);
        $o .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="#e5e7ea"/>'
            . '<text x="' . ($L - 6) . '" y="' . ($yy + 5) . '" text-anchor="end" fill="#666">' . h(rtrim(rtrim(number_format($v, 1), '0'), '.')) . '</text>';
    }
    // 縦線: 2日までは6時間ごと、8日までは毎日、40日までは7日ごと、それより長いと月ごと
    $days = ($to - $from) / 86400;
    $marks = [];
    if ($days <= 2) {
        for ($e = strtotime(date('Y-m-d', $from) . ' 00:00:00'); $e <= $to; $e += 21600) if ($e >= $from) $marks[] = [$e, date('H:i', $e)];
    } elseif ($days <= 40) {
        $dstep = $days <= 8 ? 1 : 7; $i = 0;
        for ($e = strtotime(date('Y-m-d', $from) . ' 00:00:00') + 86400; $e <= $to; $e += 86400, $i++) $marks[] = [$e, $i % $dstep === 0 ? date('n/j', $e) : ''];
    } else {
        $mstep = $days <= 400 ? 1 : 3;
        for ($e = strtotime(date('Y-m-01', $from) . ' 00:00:00'); $e <= $to; $e = strtotime('+' . $mstep . ' month', $e)) {
            if ($e >= $from) $marks[] = [$e, date('n', $e) === '1' ? date('Y/n', $e) : date('n', $e) . '月'];
        }
    }
    foreach ($marks as [$e, $lb]) {
        $xx = round($x($e), 1);
        $o .= '<line x1="' . $xx . '" x2="' . $xx . '" y1="' . $T . '" y2="' . ($H - $B) . '" stroke="#f0f1f3"/>';
        if ($lb !== '') $o .= '<text x="' . $xx . '" y="' . ($H - 10) . '" text-anchor="middle" fill="#666">' . h($lb) . '</text>';
    }
    $o .= '<text x="4" y="' . ($T + 4) . '" fill="#666">' . h($unit) . '</text>';
    $tipS = [];   // マウスを乗せたときに値を出すための記録(chart_tip_js)
    foreach ($series as $s) {
        $pts = []; $tp = [];
        foreach (thin($s[2], $from, $to) as $p) {
            $pts[] = round($x((int)$p[0]), 1) . ',' . round($y((float)$p[1]), 1);
            $tp[] = [(int)$p[0], round((float)$p[1], $dec), round($y((float)$p[1]), 1)];
        }
        if ($tp) $tipS[] = ['n' => (string)$s[0], 'u' => $unit, 'd' => $dec, 'c' => $s[1], 'p' => $tp];
        if (count($pts) === 1) {
            [$px, $py] = explode(',', $pts[0]);
            $o .= '<circle cx="' . $px . '" cy="' . $py . '" r="3" fill="' . $s[1] . '"/>';
        } elseif ($pts) {
            $o .= '<polyline fill="none" stroke="' . $s[1] . '" stroke-width="2" stroke-linejoin="round"'
                . (($s[3] ?? '') !== '' ? ' stroke-dasharray="' . h((string)$s[3]) . '"' : '') . ' points="' . implode(' ', $pts) . '"/>';
        }
    }
    $o .= '</svg>';
    $data = ['W' => $W, 'x0' => $L, 'x1' => $W - $R, 'y0' => $T, 'y1' => $H - $B, 'f' => $from, 't' => $to, 's' => $tipS];
    $o = '<div class="tipw" data-tip="' . h(json_encode($data, JSON_UNESCAPED_UNICODE)) . '">' . $o . '</div><p class="muted">';
    foreach ($series as $s) $o .= '<span style="color:' . $s[1] . '">' . (($s[3] ?? '') !== '' ? '┅' : '■') . '</span> ' . h($s[0]) . '　';
    return $o . '</p>';
}

// ====================================================================
// 重量の較正
// ====================================================================
// weight_cal.json: { "<mac>": { zero: ゼロ点の生の値, per_kg: 1kgあたりの生の値, offset_kg: 差し引く重さ,
//                              cal_raw, cal_g: 較正に使った値と重さ, updated: 更新時刻 } }
function cal_load(string $dir): array
{
    return wcal_with_inherit($dir);   // ほかのハブで較正済みのセンサは引き継ぐ (hpx_auth.php)
}

function cal_save(string $dir, array $cal): bool
{
    $tmp = $dir . '/weight_cal.json.tmp';
    if (@file_put_contents($tmp, json_encode($cal, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) return false;
    return @rename($tmp, $dir . '/weight_cal.json');
}

// 生の値 → kg。較正が済んでいなければ null
function to_kg(int $raw, ?array $c): ?float
{
    if (!$c || !isset($c['zero'], $c['per_kg']) || (float)$c['per_kg'] == 0.0) return null;
    return ($raw - (float)$c['zero']) / (float)$c['per_kg'] - (float)($c['offset_kg'] ?? 0);
}

function kg_text(?float $kg): string
{
    return $kg === null ? '-' : number_format($kg, 2) . ' kg';
}

// ====================================================================
// 電柵
// ====================================================================

function state_html(int $st): string
{
    $cls = $st === 0 ? 'ok' : ($st === 1 ? 'ng' : 'warn');
    return '<span class="' . $cls . '">' . h(hpx_alert_state_text($st)) . '</span>';
}

// 記録の並びから「状態が変わった」「記録の間に低下した」ところだけを取り出す(新しい順)
function fence_events(array $rows): array
{
    $out = [];
    $prev = [];
    foreach ($rows as $r) {
        [, , $mac, $st, $ev] = $r;
        $p = $prev[$mac] ?? null;
        if ($p === null) {
            if ($st !== 0) $out[] = [$r, $st === 1 ? '電圧低下' : '常時点灯', $st];
        } elseif ($st !== $p[3]) {
            if ($st === 0) $out[] = [$r, '正常に戻った', 0];
            else $out[] = [$r, $st === 1 ? '電圧低下になった' : '常時点灯になった', $st];
        } elseif ($st === 0 && $ev > $p[4]) {
            $out[] = [$r, '記録の間に一時的に低下 (' . ($ev - $p[4]) . '回)', 1];
        }
        $prev[$mac] = $r;
    }
    return array_slice(array_reverse($out), 0, D_FENCE_MAX);
}

function read_mail_log(string $path): array
{
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) return [];
    return array_slice(array_reverse($lines), 0, D_MAIL_MAX);
}

// ====================================================================
// 機器(ハブ)の一覧と、選んでいる機器
// ====================================================================

$now = time();
$hubs = [];   // id => [dir, st, name]
foreach (glob(account_hubs_dir($UID) . '/*/state.json') ?: [] as $statePath) {
    $st = json_decode((string)@file_get_contents($statePath), true);
    if (!is_array($st)) continue;
    $id = basename(dirname($statePath));
    $hubs[$id] = ['dir' => dirname($statePath), 'st' => $st, 'name' => (string)($st['name'] ?? '') !== '' ? (string)$st['name'] : $id];
}
uasort($hubs, fn($a, $b) => strcmp($a['name'], $b['name']));
$hubId = (string)($_GET['hub'] ?? $_POST['hub'] ?? '');
// 初めに出すのは、外していない HPX-Core (外したものしか無ければ、その最初)
if (!isset($hubs[$hubId])) $hubId = (string)(array_key_first(array_filter($hubs, fn($hb) => !is_file($hb['dir'] . '/.retired'))) ?? array_key_first($hubs) ?? '');
$hub = $hubs[$hubId] ?? null;

// グラフごとの期間(pt=温度 ph=湿度 pw=重量)
$per = [];
foreach (['pt', 'ph', 'pw'] as $k) {
    $v = (int)($_GET[$k] ?? $_POST[$k] ?? D_PERIOD_DEFAULT);
    $per[$k] = array_key_exists($v, D_PERIODS) ? $v : D_PERIOD_DEFAULT;
}
// 12V バッテリー・パネル電圧・HPX-Core 本体の電池の記録 read_volts() は hpx_sensor_csv.php (データ一括ダウンロードでも使う)

// HPX-Core からの受信が途切れたところ (2026-12-08 TARO: 電池版がときどき「届いていません」になる件の切り分け用)
//   状態の履歴 reports-*.jsonl の受信時刻の間があいたところを探し、前後の起動回数 (boot) と起きたきっかけ (wake) を並べる。
//   ディープスリープでは起きるたびに boot が1増えるので、差が2以上なら「起きたのに届かなかった」回数がわかる。
//   HPX-Core v1.48 からは、送れなかった理由 (lf、そのときの起動回数 lfb) も届くので、途切れの間のものなら出す。
//   返り値: [ふだんの間隔(秒), [[前の受信, 次の受信, 起きたのに届かなかった回数|null, 次の wake, 次の awake_ms, 次の rssi, 次の vbat, pm, 送れなかった理由], ...] (新しい順),
//            最後の受信での時計のずれ(秒、Core の時計 − サーバーの時計。分からなければ null)]
function read_gaps(string $dir, int $since): array
{
    $rows = [];
    $files = glob($dir . '/reports-*.jsonl') ?: [];
    sort($files);
    foreach ($files as $f) {
        if (!preg_match('/reports-(\d{4})-(\d{2})\.jsonl$/', $f, $m)) continue;
        if (strtotime("$m[1]-$m[2]-01 00:00:00 +1 month") < $since) continue;
        $fh = @fopen($f, 'r');
        if (!$fh) continue;
        while (($line = fgets($fh)) !== false) {
            $r = json_decode($line, true);
            if (!is_array($r)) continue;
            $e = strtotime((string)($r['rx'] ?? '')) ?: 0;
            if ($e < $since) continue;
            $rows[] = [$e, is_numeric($r['boot'] ?? null) ? (int)$r['boot'] : null, (string)($r['wake'] ?? ''),
                is_numeric($r['awake_ms'] ?? null) ? (int)$r['awake_ms'] : null, is_numeric($r['rssi'] ?? null) ? (int)$r['rssi'] : null,
                is_numeric($r['vbat'] ?? null) && (float)$r['vbat'] > 0 ? (float)$r['vbat'] : null, (string)($r['pm'] ?? ''),
                (string)($r['lf'] ?? ''), is_numeric($r['lfb'] ?? null) ? (int)$r['lfb'] : null, is_numeric($r['ts'] ?? null) ? (int)$r['ts'] : 0];
        }
        fclose($fh);
    }
    usort($rows, fn($a, $b) => $a[0] <=> $b[0]);
    // ふだんの間隔: 間の中央値 (センサの登録などで続けて送ったぶん、1分未満は除く)
    $d = [];
    for ($i = 1; $i < count($rows); $i++) if ($rows[$i][0] - $rows[$i - 1][0] >= 60) $d[] = $rows[$i][0] - $rows[$i - 1][0];
    $last = $rows ? $rows[count($rows) - 1] : null;
    $skew = ($last && $last[9] > 1700000000) ? $last[9] - $last[0] : null;
    if (count($d) < 3) return [0, [], $skew];
    sort($d);
    $step = $d[intdiv(count($d), 2)];
    $gaps = [];
    for ($i = 1; $i < count($rows); $i++) {
        [$e0, $b0] = $rows[$i - 1];
        [$e1, $b1, $wake, $aw, $rssi, $vb, $pm, $lf, $lfb] = $rows[$i];
        if ($e1 - $e0 < $step * 1.5 || $e1 - $e0 < 20 * 60) continue;
        $missed = ($pm === 'sleep' && $b0 !== null && $b1 !== null && $b1 > $b0) ? $b1 - $b0 - 1 : null;
        $gaps[] = [$e0, $e1, $missed, $wake, $aw, $rssi, $vb, $pm, ($lf !== '' && $lfb !== null && $b0 !== null && $lfb > $b0) ? $lf : ''];
    }
    return [$step, array_reverse($gaps), $skew];
}

// 受信の途切れの見立て (read_gaps の1行から)
function gap_reason(array $g): string
{
    [, , $missed, $wake] = $g;
    $lf = (string)($g[8] ?? '');
    $crash = ['brownout' => '電圧が下がって止まった (ブラウンアウト)', 'panic' => 'プログラムが止まった (panic)', 'task_wdt' => '動きが止まって見張りが再起動した',
        'int_wdt' => '動きが止まって見張りが再起動した', 'wdt' => '動きが止まって見張りが再起動した', 'poweron' => '電源が入り直した', 'ext' => 'リセットボタン', 'sw' => '再起動 (ソフト)'];
    if ($wake !== '' && $wake !== 'timer' && isset($crash[$wake])) return '再起動していました: ' . $crash[$wake];
    if ($missed === null) return '';
    if ($missed >= 1) {
        // HPX-Core v1.48 から: 最後に送れなかった理由
        if ($lf === 'wifi') $why = 'Wi-Fi につながらなかった';
        elseif ($lf === 'lan' || $lf === 'lte') $why = ($lf === 'lan' ? '有線LAN' : 'LTE-M') . ' につながらなかった';
        elseif (preg_match('/^http:(-?\d+)$/', $lf, $m)) $why = (int)$m[1] < 0 ? 'Wi-Fi にはつながったが、サーバーまで届かなかった (名前が引けない・https がつながらない・返事が遅い。コード ' . $m[1] . ')' : 'サーバーがエラーを返した (HTTP ' . $m[1] . ')';
        else $why = 'Wi-Fi への接続か、サーバーへの送信の失敗';
        return '起きたのに送れなかった回数 ' . $missed . ' 回 (' . $why . ')';
    }
    return '起きていませんでした (眠りの時間がずれた・止まっていた)';
}

// 鉛バッテリーの残りの目安 (%)。休んでいるとき (夜明け前) の電圧で見る。11.5V = 0%、12.7V = 100% として直線で
function lead_pct(float $v): int
{
    return (int)max(0, min(100, round(($v - 11.5) / 1.2 * 100)));
}

function self_url(array $change = [], string $anchor = ''): string
{
    global $hubId, $per;
    return 'sensor.php?' . http_build_query(array_merge(['hub' => $hubId], $per, $change)) . ($anchor !== '' ? '#' . $anchor : '');
}

// ====================================================================
// データダウンロード(CSV、全期間)
// ====================================================================

// 電圧の記録の CSV (2026-12-10 TARO): volt=core … この HPX-Core の本体の電池・12V バッテリー・パネル、volt=cam:<ID> … HPX-CAM の電池など
if (isset($_GET['volt']) && $hub) {
    $vk = (string)$_GET['volt'];
    $vc = null; $fnm = '';
    if ($vk === 'core') {
        $vc = core_volt_csv($hub['dir']);
        $fnm = 'hpx_volt_' . (preg_replace('/[^A-Za-z0-9_-]/', '', $hub['name']) ?: $hubId);
    } elseif (strncmp($vk, 'cam:', 4) === 0 && cam_id_ok(substr($vk, 4)) && is_file(cam_dir($UID, substr($vk, 4)) . '/cam.json')) {
        $vc = cam_status_csv(cam_dir($UID, substr($vk, 4)));
        $fnm = 'hpx_cam_' . substr($vk, 4);
    }
    if (!$vc) {
        page_head(D_TITLE);
        echo '<p>電圧の記録はまだありません。 <a href="' . h(self_url()) . '">戻る</a></p></body></html>';
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fnm . '_' . date('Ymd_Hi', $now) . '.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");   // Excel で文字化けしないように(UTF-8 の印)
    fputcsv($out, $vc[0]);
    foreach ($vc[1] as $line) fputcsv($out, $line);
    fclose($out);
    exit;
}

if (isset($_GET['download']) && $hub) {
    // 日時ごとに1行。列は 温湿度計(温度・湿度)を台ごとに → 重量センサ(kg)を台ごとに → 電柵アラート(正常/異常) (hpx_sensor_csv.php)
    //   kind=all … 全データ (記録のあるすべての時刻)。それ以外は 定時記録データ (step の区切りごとに必ず1行、無い区切りは日時だけ)
    $data = read_ble($hub['dir'] . '/ble.csv', 0);
    if (!$data['th'] && !$data['w'] && !$data['fa']) {
        page_head(D_TITLE);
        echo '<p>この機器の記録はまだありません。 <a href="' . h(self_url()) . '">戻る</a></p></body></html>';
        exit;
    }
    $all = ($_GET['kind'] ?? '') === 'all';
    $step = isset(BLE_STEPS[(int)($_GET['step'] ?? 0)]) ? (int)$_GET['step'] : ble_guess_step($data);
    // 定時記録データの最後の行: 今の区切りの5分前まで (送信中の記録を空の行にしない)。外した HPX-Core は最後の記録まで
    $endT = is_file($hub['dir'] . '/.retired') ? 0 : $now - 300;
    [$head, $lines] = ble_wide_csv($data, is_array($hub['st']['sensors'] ?? null) ? $hub['st']['sensors'] : [], cal_load($hub['dir']), $all ? 0 : $step, $endT,
        ble_link_names($UID, $hubId, ble_macs($data)));

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hpx_' . (preg_replace('/[^A-Za-z0-9_-]/', '', $hub['name']) ?: $hubId) . ($all ? '_all_' : '_' . intdiv($step, 60) . 'min_') . date('Ymd_Hi', $now) . '.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");   // Excel で文字化けしないように(UTF-8 の印)
    fputcsv($out, $head);
    foreach ($lines as $line) fputcsv($out, $line);
    fclose($out);
    exit;
}

// HPX-Core 本体の電池の注意の目安 (2026-12-09 TARO: Core の電池グラフに赤線が無い)。
//   パネル電圧 (vpv) もいっしょに届けば HPX-Solar の 18650、vbat だけなら電池版の単三リチウム3本。電池電圧を送らない版は null
function core_batt_limit(array $st): ?float
{
    if (!isset($st['vbat']) || !is_numeric($st['vbat']) || (float)$st['vbat'] <= 0) return null;
    return isset($st['vpv']) && is_numeric($st['vpv']) ? D_CORE_SOLAR_LOW_V : D_CORE_AA_LOW_V;
}

// ====================================================================
// 電池のグラフ (2026-12-01 TARO 要望): 表の「電池」の値を押すと、これまでの電圧・残量の移り変わりをポップアップで出す
//   sensor.php?hub=<機器>&batt=<センサの mac か core>&bp=<日数、0 = 全期間> を開くと、ポップアップの中身の HTML だけを返す (下の JS が読み込む)
//   センサの電池は ble.csv (batt_v = 電圧、battery_pct = 残量%)、HPX-Core 本体の電池は状態の履歴 reports-*.jsonl の vbat から
// ====================================================================
const D_BATT_PERIODS = [7 => '7日', 30 => '30日', 90 => '90日', 0 => '全期間'];
// グラフに描く電圧の範囲 [下限, 上限] (V)。外れた値は設定まちがいや配線の不良なのでグラフから外す (2026-12-09 TARO)
const D_PLAUSIBLE_VB = [0.0, 16.0];        // 12V バッテリー (充電中でも 14.4〜15V ほどまで。ADC 張りつきは 24V ほどになる。2026-12-09 TARO: 20V より低く)
const D_PLAUSIBLE_VPV = [0.0, 25.0];       // ソーラーパネル (12V 用パネルの開放電圧は 21〜22V ほど、寒い日でも 24V ほど)
const D_PLAUSIBLE_SMALL_V = [0.01, 6.0];   // センサ・HPX-Core 本体・カメラの電池 (単三リチウム3本の新品でも 5.4V ほど、0V は「測れていない」)
if (isset($_GET['batt']) && $hub) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $key = (string)$_GET['batt'];
    $bp = (int)($_GET['bp'] ?? 0);
    if (!isset(D_BATT_PERIODS[$bp])) $bp = 0;
    $since = $bp > 0 ? $now - $bp * 86400 : 0;
    $sens = is_array($hub['st']['sensors'] ?? null) ? $hub['st']['sensors'] : [];
    $pts = []; $unit = 'V'; $limit = null; $title = ''; $stopLine = false; $stopV = null; $inkPct = false;
    $what = '';   // 見出しの「〇〇の電池の電圧」の代わり (12V バッテリー・パネル電圧のとき)
    if ($key === 'core') {
        $title = $hub['name'] . ' (HPX-Core 本体)';
        $pts = read_volts($hub['dir'], $since)['vbat'];
        $limit = core_batt_limit(is_array($hub['st'] ?? null) ? $hub['st'] : []);
        $stopLine = $limit === D_CORE_AA_LOW_V;   // 電池版は「止まる電圧」の実線も引く (2026-12-09 TARO)
        if ($stopLine) $stopV = D_CORE_STOP_V;
    } elseif ($key === 'vb' || $key === 'vpv') {
        // 12V バッテリー・パネル電圧 (有線LAN＋電圧チェック版・LTE-M＆ソーラー版。2026-12-05 TARO: ページ下のグラフをやめて、値を押すとポップアップ)
        $title = $hub['name'];
        $what = $key === 'vb' ? 'バッテリー電圧' : 'パネル電圧';
        $pts = read_volts($hub['dir'], $since)[$key];
        if ($key === 'vb') $limit = (float)($HPX_BATT12_WARN_V ?? 12.0);
    } elseif (strncmp($key, 'cam:', 4) === 0 && cam_id_ok(substr($key, 4)) && is_file(cam_dir($UID, substr($key, 4)) . '/cam.json')) {
        // HPX-CAM の電池 (cam_upload.php が status.csv に残す。2026-12-01 より前の記録は無い)
        $cid = substr($key, 4);
        $title = cam_name(cam_load($UID, $cid), $cid);
        $pts = cam_batt_series(cam_dir($UID, $cid), $since);
        $limit = (float)($GLOBALS['HPX_CAM_BATT_V'] ?? 4.2);   // お知らせの設定「HPX-CAM の電池電圧低下アラート」と同じ値 (表の「交換」・メールと同じ)
        $stopV = D_CAM_STOP_V;
    } elseif (isset($sens[$key]) && is_array($sens[$key])) {
        $s = $sens[$key];
        $kind = (string)($s['kind'] ?? 'th');
        $title = (string)(($s['name'] ?? '') !== '' ? $s['name'] : $key);
        $d = read_ble($hub['dir'] . '/ble.csv', $since);
        $v = []; $pc = [];   // 電圧 (V) と残量 (%)。機種によってどちらかが届く (HPX-TH・HPX-W・HPX-F は電圧、Inkbird・SwitchBot・BroodMinder は%)
        if ($kind === 'w') {
            foreach ($d['w'][$key] ?? [] as $r) {
                if ($r[4] !== null && $r[4] > 0) $v[] = [$r[0], $r[4]];
                elseif (($r[5] ?? null) !== null) $pc[] = [$r[0], $r[5]];
            }
        } elseif ($kind === 'fa') {
            foreach ($d['fa'] as $r) if ($r[2] === $key && ($r[5] ?? null) !== null && $r[5] > 0) $v[] = [$r[0], $r[5]];
        } else {
            foreach ($d['th'][$key] ?? [] as $r) {
                if (($r[4] ?? null) !== null && $r[4] > 0) $v[] = [$r[0], $r[4]];
                elseif ($r[3] !== null) $pc[] = [$r[0], $r[3]];
            }
        }
        if ($v && count($v) >= count($pc)) {
            $pts = $v;
            $limit = $kind === 'w' ? (float)$GLOBALS['HPX_W_BATT_V'] : ($kind === 'th' ? (float)$GLOBALS['HPX_TH_BATT_V'] : ($kind === 'fa' ? (float)$GLOBALS['HPX_ALERT_BATT_V'] : null));
        } elseif ($pc) {
            $pts = $pc; $unit = '%';
            $limit = $kind === 'th' || $kind === 'w' ? 20.0 : null;   // 温湿度計・BroodMinder 重量計は 20% 以下で「交換」(表と同じ。重量計は 2026-12-14 TARO)
            $inkPct = $kind === 'th' && th_model_or_shape($hub['dir'], $key, true) === 'inkbird';
        }
    } else {
        echo '<p class="ng">センサが見つかりません。ページを開き直してください。</p>';
        exit;
    }
    // ありえない値はグラフから外す (2026-12-09 TARO: 最初の設定まちがいの大きな値に縦軸が引っぱられる)。
    //   記録 (ble.csv・reports-*.jsonl) は消さず、ここで描かないだけ。残り (%) はそのまま
    $okRange = $unit !== 'V' ? null : ($key === 'vb' ? D_PLAUSIBLE_VB : ($key === 'vpv' ? D_PLAUSIBLE_VPV : D_PLAUSIBLE_SMALL_V));
    $dropped = 0;
    if ($okRange !== null) {
        $n0 = count($pts);
        $pts = array_values(array_filter($pts, fn($p) => (float)$p[1] >= $okRange[0] && (float)$p[1] <= $okRange[1]));
        $dropped = $n0 - count($pts);
    }
    $droppedNote = $dropped > 0 ? '<p class="muted" style="margin:4px 0">ありえない値 (' . $okRange[0] . '〜' . $okRange[1] . ' V の外) が ' . $dropped
        . ' 件あったので、グラフからは外しています。サーバーの記録そのものは消していません。</p>' : '';
    echo '<p style="margin:0 0 6px"><b>' . h($title) . '</b> の' . ($what !== '' ? h($what) : '電池' . ($pts ? ($unit === 'V' ? 'の電圧' : 'の残り (%)') : '')) . '</p><div class="per">';
    foreach (D_BATT_PERIODS as $v => $lb) echo '<a href="#" data-bp="' . $v . '"' . ($bp === $v ? ' class="on"' : '') . '>' . h($lb) . '</a>';
    echo '</div>';
    if (!$pts) {
        echo $droppedNote . '<p class="muted">' . ($bp > 0 ? 'この期間の' : '') . ($what !== '' ? $what : '電池') . 'の記録はありません。' . ($bp > 0 ? '「全期間」も見てください。' : '電池の値を送らない機器もあります。')
            . (strncmp($key, 'cam:', 4) === 0 ? '<br>カメラの電池の記録は、2026年12月1日のサーバーの更新のあとに届いた分から残しています。' : '') . '</p>';
        exit;
    }
    $from = $bp > 0 ? $since : max(0, min((int)$pts[0][0], $now - 86400));
    $dec = $unit === 'V' ? 2 : 0;
    $series = [[$what !== '' ? $what : '電池' . ($unit === 'V' ? 'の電圧' : 'の残り'), $key === 'vpv' ? '#1565c0' : '#2e7d32', $pts]];
    if ($limit !== null) $series[] = [$key === 'vb' ? '電圧低下アラートの目安' : ($key === 'core' && $limit === D_CORE_SOLAR_LOW_V ? '充電の目安' : '交換の目安'),   // ソーラー版は充電するので「充電の目安」(2026-12-26 TARO)
         '#c62828', [[$from, $limit], [$now, $limit]], '6 4'];
    if ($stopV !== null) $series[] = [strncmp($key, 'cam:', 4) === 0 ? '撮影を止める電圧' : '止まる電圧', '#c62828', [[$from, $stopV], [$now, $stopV]]];
    echo chart_svg($series, $from, $now, $unit, $key === 'vpv' ? 2 : ($unit === 'V' ? 0.3 : 20), $dec);
    $vals = array_column($pts, 1);
    $last = $pts[count($pts) - 1];
    $fmt = fn(float $x) => number_format($x, $dec) . ' ' . $unit;
    echo '<p style="margin:4px 0">いちばん新しい値 <b>' . h($fmt((float)$last[1])) . '</b> <span class="muted">(' . h(date('Y-m-d H:i', (int)$last[0])) . ')</span><br>'
        . 'この期間の最高 ' . h($fmt((float)max($vals))) . '、最低 ' . h($fmt((float)min($vals))) . '</p>';
    echo $droppedNote;
    if ($what !== '') {
        echo '<p class="muted" style="margin:4px 0">' . ($key === 'vb' ? '昼は充電中なので電圧が高く出ます。' . ($limit !== null ? '赤い点線は電圧低下アラートを出す目安 (' . h($fmt($limit)) . ') です。' : '') : '夜や日かげでは 0V 近くになります。チャージャーコントローラーの仕様が、ソーラーパネル（+）とバッテリー（+）が共通の場合は正しい値が表示されません。')
            . '線にさわる (マウスを乗せる) と、その時の値が出ます。</p>';
        exit;
    }
    echo '<p class="muted" style="margin:4px 0">' . ($unit === 'V'
            ? '電池は使うにつれて少しずつ電圧が下がり、終わり近くで急に下がります。寒い日や夜は一時的に下がることもあります。'
            : '残り (%) は機器が電圧から計算した目安です。寒い日や夜は一時的に下がることもあります。'
                . (!empty($inkPct) ? 'Inkbirdは０％表示になってから数日動きます。' : ''))
        . ($limit !== null ? ($key === 'core' && $limit === D_CORE_SOLAR_LOW_V
            ? '赤い点線は「低い」を出す目安 (' . h($fmt($limit)) . ') です。HPX-Solar の電池は日が当たれば充電されて上がります。下がり続けるときはパネルの向きや汚れを見てください。'
            : '赤い点線は「交換」を出す目安 (' . h($fmt($limit)) . ') です。'
                . ($stopLine ? 'この電圧より下では自動更新をしません。赤い実線 (' . h($fmt(D_CORE_STOP_V)) . ') より下になると、HPX-Core は送信をやめて眠り続けます。' : '')
                . (strncmp($key, 'cam:', 4) === 0 ? 'この値は「お知らせの設定」の「HPX-CAM の電池電圧低下アラート」で変えられ、下回るとお知らせします。赤い実線 (' . h($fmt(D_CAM_STOP_V)) . ') より下になると、HPX-CAM は写真を撮らずに眠ります。' : '')) : '')
        . '線にさわる (マウスを乗せる) と、その時の値が出ます。</p>';
    exit;
}

// ====================================================================
// 操作(較正の保存、テストメール、データクリア)
// ====================================================================

$msg = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action'])) {
    $act = (string)$_POST['action'];
    $err = '';
    $done = '';
    $anchor = '';
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $err = 'ページを開き直してから、もう一度操作してください。';
    } elseif ($act === 'ncfg') {
        // お知らせの設定 (アカウントごと、2026-12-06 TARO)。サーバーの設定と同じ値・「初期値に戻す」は保存しない
        if ($UID === demo_uid()) $err = 'デモ用アカウントでは変えられません。';
        else {
            $defs = hpx_settings_def();
            $new = [];
            foreach (NOTIFY_KEYS as $k) {
                if ($k === 'HPX_TODO_MAIL_HOUR' || !isset($defs[$k])) continue;
                if (!empty($_POST['nreset'][$k]) || !isset($_POST['nv'][$k])) continue;
                [$v, $e] = hpx_st_parse($defs[$k], (string)$_POST['nv'][$k]);
                if ($e !== '') { $err .= $defs[$k]['l'] . ': ' . $e . ' '; continue; }
                if (!hpx_st_same($defs[$k], $v, notify_base($k))) $new[$k] = $v;
            }
            if ($err === '') account_update($UID, function (array $a) use ($new) {
                $keep = array_intersect_key((array)($a['ncfg'] ?? []), ['HPX_TODO_MAIL_HOUR' => 1]);   // タスクメールの時刻はマイアカウントの分
                $a['ncfg'] = $new + $keep;
                if (!$a['ncfg']) unset($a['ncfg']);
                return $a;
            });
        }
        $done = 'nsaved'; $anchor = 'notify';
    } elseif (!$hub) {
        $err = '機器が見つかりません。';
    } elseif ($act === 'testmail') {
        hpx_alert_queue('【HPX】テストメール', "ダッシュボードから送ったテストメールです。\n送信時刻: " . date('Y-m-d H:i:s', $now) . "\n");
        hpx_alert_flush($hub['dir'], $notifyTo);
        $done = 'tested'; $anchor = 'fence';
    } elseif ($act === 'clear') {
        // 記録・状態の履歴・メール送信履歴を cleared/<日時>/ へ移す。
        // state.json と較正は残す(ハブが同じ記録を送り直しても二重に保存しないため)
        if (!password_verify((string)($_POST['pw2'] ?? ''), (string)($ME['pw'] ?? ''))) {
            sleep(2);
            $err = 'パスワードが違います。データは消していません。';
        } elseif (trim((string)($_POST['confirm_name'] ?? '')) !== $hub['name']) {
            $err = '機器名が違います。データは消していません。';
        } else {
            $dest = $hub['dir'] . '/cleared/' . date('Ymd-His', $now);
            $files = array_values(array_filter(array_merge([$hub['dir'] . '/ble.csv', $hub['dir'] . '/mail.log'],
                glob($hub['dir'] . '/reports-*.jsonl') ?: []), 'is_file'));
            $lock = @fopen($hub['dir'] . '/.lock', 'c');   // receive.php の書き込みと重ならないように
            if ($lock) flock($lock, LOCK_EX);
            if ($files && !@mkdir($dest, 0700, true) && !is_dir($dest)) $err = '移す先のフォルダを作れませんでした。データは消していません。';
            foreach ($err === '' ? $files : [] as $f) {
                if (!@rename($f, $dest . '/' . basename($f))) { $err = basename($f) . ' を移せませんでした。'; break; }
            }
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
            $done = 'cleared';
        }
    } elseif ($act === 'remove') {
        // この HPX-Core をアカウントから外す。記録と蜂場・巣箱の紐づけは残し (巣箱のグラフに出し続ける)、
        // 見張りのメールを止め、蜂場・巣箱の選択肢から外す (.retired)。またこのアカウントのトークンで届けば元に戻る
        if (!password_verify((string)($_POST['pw2'] ?? ''), (string)($ME['pw'] ?? ''))) {
            sleep(2);
            $err = 'パスワードが違います。外していません。';
        } elseif (trim((string)($_POST['confirm_name'] ?? '')) !== $hub['name']) {
            $err = '機器名が違います。外していません。';
        } elseif (!@file_put_contents($hub['dir'] . '/.retired', date('Y-m-d H:i:s', $now))) {
            $err = '保存できませんでした(データフォルダに書き込めません)。';
        } else {
            @unlink($hub['dir'] . '/.hub_missing');
            $done = 'removed';
        }
    } elseif ($act === 'unretire') {
        @unlink($hub['dir'] . '/.retired');
        $done = 'unretired';
    } elseif ($act === 'coremove') {
        // HPX-Core の引っ越し (hpx_move.php): 今選んでいる (古い) Core の記録・紐づけを、新しい Core へ引き継ぐ
        $to = strtoupper((string)($_POST['to'] ?? ''));
        if ($UID === demo_uid()) {
            $err = 'デモ用アカウントでは引っ越しできません。';
        } elseif (!password_verify((string)($_POST['pw2'] ?? ''), (string)($ME['pw'] ?? ''))) {
            sleep(2);
            $err = 'パスワードが違います。引っ越していません。';
        } elseif (!isset($hubs[$to]) || $to === $hubId) {
            $err = '新しい HPX-Core を選んでください。';
        } else {
            $err = core_move($UID, $hubId, $to);
            if ($err === '') { $hubId = $to; $done = 'moved'; }
        }
    } elseif ($act === 'smove') {
        // センサの引っ越し (hpx_sensor_move.php): チェックしたセンサを、選んだ HPX-Core へ移す
        $to = strtoupper((string)($_POST['to'] ?? ''));
        $macs = is_array($_POST['macs'] ?? null) ? array_map('strval', $_POST['macs']) : [];
        if ($UID === demo_uid()) $err = 'デモ用アカウントでは移せません。';
        elseif (!isset($hubs[$to]) || $to === $hubId) $err = '移す先の HPX-Core を選んでください。';
        else $err = smove_create(account_hubs_dir($UID), $hubId, $macs, $to, $now);
        $done = 'smoved'; $anchor = 'smove';
    } elseif ($act === 'smove_cancel') {
        $err = smove_cancel(account_hubs_dir($UID), (string)($_POST['id'] ?? ''), $now);
        $done = 'smcanceled'; $anchor = 'smove';
    } elseif ($act === 'corerelease') {
        // 引っ越した古い Core をまた使う (印を消すだけ。次に届いたら新しい機器として出る)
        $old = strtoupper((string)($_POST['old'] ?? ''));
        if (!isset(core_moves(account_hubs_dir($UID))[$old])) $err = '引っ越した HPX-Core が見つかりません。';
        elseif (!core_move_release($UID, $old)) $err = '保存できませんでした(データフォルダに書き込めません)。';
        else $done = 'released';
    } elseif ($act === 'core_memo') {
        // HPX-Core ごとの自由なメモ (2026-12-08 TARO要望)。ハブのフォルダの core_memo.json に保存。空にすると消す
        $txt = trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['memo'] ?? '')));
        if (mb_strlen($txt) > CORE_MEMO_MAX) $err = 'メモは ' . CORE_MEMO_MAX . ' 文字までにしてください。';
        elseif ($txt === '') { if (is_file($hub['dir'] . '/core_memo.json') && !@unlink($hub['dir'] . '/core_memo.json')) $err = '消せませんでした(データフォルダに書き込めません)。'; }
        else {
            $tmp = $hub['dir'] . '/core_memo.json.tmp';
            $j = json_encode(['text' => $txt, 'updated' => date('Y-m-d H:i:s', $now), 'by' => (string)($ME['name'] ?? '')], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            if (@file_put_contents($tmp, $j) === false || !@rename($tmp, $hub['dir'] . '/core_memo.json'))
                $err = '保存できませんでした(データフォルダに書き込めません)。';
        }
        $done = 'memo_saved';
    } elseif ($act === 'th_offset') {
        // 温湿度計ごとの温度(℃)・湿度(%)の補正。th_cal.json に保存し、表示・グラフ・警報で読むときに足す
        $mac = (string)($_POST['mac'] ?? '');
        $off = trim((string)($_POST['offset_c'] ?? ''));
        $offH = trim((string)($_POST['offset_h'] ?? ''));
        if (!isset($hub['st']['sensors'][$mac])) $err = '温湿度計が見つかりません。';
        elseif ($off !== '' && (!is_numeric($off) || abs((float)$off) > 10)) $err = '温度の補正は -10〜10 ℃ の数字で入れてください。';
        elseif ($offH !== '' && (!is_numeric($offH) || abs((float)$offH) > 30)) $err = '湿度の補正は -30〜30 % の数字で入れてください。';
        else {
            $all = th_cal_load($hub['dir']);
            $e = array_filter(['offset_c' => $off === '' ? 0.0 : round((float)$off, 2), 'offset_h' => $offH === '' ? 0.0 : round((float)$offH, 1)], fn($v) => $v != 0.0);
            if (!$e) unset($all[$mac]);
            else $all[$mac] = $e + ['updated' => date('Y-m-d H:i:s', $now)];
            $tmp = $hub['dir'] . '/th_cal.json.tmp';
            if (@file_put_contents($tmp, json_encode($all ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false || !@rename($tmp, $hub['dir'] . '/th_cal.json'))
                $err = '保存できませんでした(データフォルダに書き込めません)。';
        }
        $done = 'th_saved'; $anchor = 'th';
    } else {
        $mac = strtoupper((string)($_POST['mac'] ?? ''));
        if (!preg_match('/^[0-9A-F]{2}(:[0-9A-F]{2}){5}$/', $mac)) $err = '重量センサが見つかりません。';
        if ($err === '') {
            $all = cal_load($hub['dir']);
            $c = $all[$mac] ?? [];
            $num = fn(string $k) => is_numeric(trim((string)($_POST[$k] ?? ''))) ? (float)trim((string)$_POST[$k]) : null;
            if ($act === 'zero') {
                // 風袋引き (ゼロリセット): 最新の記録の生の値をゼロ点にする(較正は HPX-Core の管理画面で行う)
                $wr = read_ble($hub['dir'] . '/ble.csv', $now - 7 * 86400)['w'][$mac] ?? [];
                if (!isset($c['per_kg'])) $err = '先に HPX-Core の管理画面で較正してください。';
                elseif (!$wr) $err = 'この1週間の記録がないので、風袋引きできません。';
                else {
                    if (!isset($c['zero_before'])) $c['zero_before'] = $c['zero'];   // 解除で戻すゼロ点(何度リセットしても最初の値)
                    $c['zero'] = (int)$wr[count($wr) - 1][1];
                    $c['zero_reset'] = $now;   // receive.php: これより前に較正した HPX-Core の値でゼロ点を戻さない
                }
            } elseif ($act === 'zero_undo') {
                // 風袋引きの解除: リセットする前のゼロ点に戻す
                if (!isset($c['zero_before'])) $err = '風袋引きしていません。';
                else {
                    $c['zero'] = (int)$c['zero_before'];
                    unset($c['zero_before'], $c['zero_reset']);
                }
            } elseif ($act === 'offset') {
                $off = $num('offset_kg');
                $c['offset_kg'] = $off === null ? 0 : $off;
            } else {
                $err = '不明な操作です。';
            }
            if ($err === '') {
                $c['updated'] = date('Y-m-d H:i:s', $now);
                $all[$mac] = $c;
                if (!cal_save($hub['dir'], $all)) $err = '保存できませんでした(データフォルダに書き込めません)。';
            }
        }
        $done = 'saved'; $anchor = 'weight';
    }
    if ($err === '') {
        header('Location: ' . self_url([$done => 1], $anchor));
        exit;
    }
    $msg = $err;
}

// ====================================================================
// 表示
// ====================================================================

page_head(D_TITLE, true);
// 蜂場管理ページ(hpx_site.php)と同じメニュー (main_nav_html())。作業記録には期限切れ・今日の タスクの数を出す
$todo = json_decode((string)@file_get_contents(account_site_dir($UID) . '/works.json'), true);
$over = 0; $due = 0;
foreach ((is_array($todo['todos'] ?? null) ? $todo['todos'] : []) as $t) {
    if (!empty($t['done']) || (string)($t['due'] ?? '') === '') continue;
    if ($t['due'] < date('Y-m-d', $now)) $over++;
    elseif ($t['due'] === date('Y-m-d', $now)) $due++;
}
echo main_nav_html('sensor.php', $over, $due, cams_in_menu());   // hpx_auth.php (AI・カメラも、ほかのページと同じ決まりで出す)
echo '<p class="muted" style="text-align:right;margin:0">' . h(date('Y-m-d H:i', $now)) . ' 現在 (5分ごとに自動で更新)</p>';
if ($msg !== '') echo '<p class="ng">' . h($msg) . '</p>';
if (isset($_GET['saved'])) echo '<p class="ok">重量センサの設定を保存しました。</p>';
if (isset($_GET['memo_saved'])) echo '<p class="ok">メモを保存しました。</p>';
if (isset($_GET['th_saved'])) echo '<p class="ok">温度・湿度の補正を保存しました。</p>';
if (isset($_GET['tested'])) echo '<p class="ok">テストメールを送りました。結果は「アラート送信ログ」に出ます(届くまで数分かかることがあります)。</p>';
if (isset($_GET['nsaved'])) echo '<p class="ok">お知らせの設定を保存しました。</p>';
if (isset($_GET['cleared'])) echo '<p class="ok">データをクリアしました。</p>';
if (isset($_GET['removed'])) echo '<p class="ok">' . h($hub['name'] ?? '') . ' をこのアカウントから外しました。これまでの記録は、紐づけた巣箱・蜂場のグラフにそのまま出ます。</p>';
if (isset($_GET['unretired'])) echo '<p class="ok">' . h($hub['name'] ?? '') . ' を元に戻しました。</p>';
if (isset($_GET['moved'])) echo '<p class="ok">' . h($hub['name'] ?? '') . ' へ引っ越しました。古い HPX-Core の記録・紐づけ・風袋引きなどを引き継ぎました。古い HPX-Core から届いたものは、このあと保存しません。</p>';
if (isset($_GET['smoved'])) echo '<p class="ok">センサを移し始めました。それぞれの HPX-Core が次にサーバーへ送信したときに移ります (下の「センサを別の HPX-Core へ移す」に、いまの様子が出ます)。</p>';
if (isset($_GET['smcanceled'])) echo '<p class="ok">センサの引っ越しを取り消しました。移す先の HPX-Core に登録していたときは、次の送信で削除します。</p>';
if (isset($_GET['released'])) echo '<p class="ok">引っ越した HPX-Core の印を消しました。次に届いたら、新しい HPX-Core として出ます。</p>';
if (!$hub) {
    echo '<p>まだ機器からのデータがありません。</p></body></html>';
    exit;
}

// ---- 機器名(選択) ----
echo '<p class="muted" style="margin:.4em 0 .2em;font-size:.85em">HPX-Core名</p><div class="tabs">';
$retiredHubs = [];   // アカウントから外した HPX-Core は、選んでいるとき以外はボタンに出さず、下に小さく並べる
foreach ($hubs as $id => $hb) {
    $ret = is_file($hb['dir'] . '/.retired');
    if ($ret && $id !== $hubId) { $retiredHubs[$id] = $hb; continue; }
    echo '<a href="' . h('sensor.php?' . http_build_query(['hub' => $id] + $per)) . '"' . ($id === $hubId ? ' class="on"' : '') . '>' . h($hb['name'])
        . ($ret ? ' <span style="font-size:.8em;opacity:.7">(外した)</span>' : '') . '</a>';
}
echo '</div>';
if ($retiredHubs) {
    echo '<p class="muted" style="margin:.2em 0;font-size:.85em">外した HPX-Core: ';
    $i = 0;
    foreach ($retiredHubs as $id => $hb) echo ($i++ ? '、' : '') . '<a href="' . h('sensor.php?' . http_build_query(['hub' => $id] + $per)) . '">' . h($hb['name']) . '</a>';
    echo '</p>';
}

$st = $hub['st'];
$dir = $hub['dir'];
$byKind = ['th' => [], 'w' => [], 'fa' => []];
$removedSens = [];   // HPX-Core の管理画面で削除したセンサ (receive.php が removed を付ける)。表・グラフに出さない。記録は ble.csv に残す
foreach ((is_array($st['sensors'] ?? null) ? $st['sensors'] : []) as $mac => $s) {
    if (!is_array($s)) continue;
    if (!empty($s['removed'])) { $removedSens[(string)$mac] = $s; continue; }
    $k = (string)($s['kind'] ?? 'th');
    $byKind[isset($byKind[$k]) ? $k : 'th'][(string)$mac] = $s;
}
// 読む範囲: 3つのグラフの期間のうち長いもの(全期間ならすべて)と、電柵の履歴の日数
$since = in_array(0, $per, true) ? 0 : $now - max(D_FENCE_DAYS, ...array_values($per)) * 86400;
$data = read_ble($dir . '/ble.csv', $since);
if ($removedSens) $data['fa'] = array_values(array_filter($data['fa'], fn($r) => !isset($removedSens[(string)$r[2]])));   // 削除した HPX-F の検出の履歴も出さない
$range = fn(int $p): int => $p === 0 ? ($data['first'] > 0 ? min($data['first'], $now - 3600) : $now - 86400) : $now - $p * 86400;
$perLinks = function (string $key, string $anchor) use ($per): string {
    $o = '<div class="per">';
    foreach (D_PERIODS as $v => $lb) $o .= '<a href="' . h(self_url([$key => $v], $anchor)) . '"' . ($per[$key] === $v ? ' class="on"' : '') . '>' . h($lb) . '</a>';
    return $o . '</div>';
};

// 表の「電池」の値を押せるボタンにする (押すと電池のグラフのポップアップ。下の JS)。値が無い (-) ときはそのまま
$battBtn = fn(string $key, string $html): string => $html === '-' ? $html
    : '<button type="button" class="bbtn" data-batt="' . h($key) . '" title="' . ($key === 'vb' ? '押すとバッテリー電圧の変化のグラフが出ます' : ($key === 'vpv' ? '押すとソーラーパネル電圧の変化のグラフが出ます' : '押すと電池電圧の変化のグラフが出ます')) . '">' . $html . '</button>';

// 「詳細」ボタンと、押したときだけ出る説明 (2026-12-12 TARO: 情報ボックスが縦に長くなったので)
$moreBtn = fn(string $body): string => $body === '' ? ''
    : '<button type="button" class="more" onclick="var b=this.nextElementSibling;b.hidden=!b.hidden;this.textContent=b.hidden?\'詳細\':\'閉じる\'">詳細</button>'
    . '<div class="morebox" hidden>' . $body . '</div>';
// ---- 機器の情報 ----
// 設置場所: 蜂場管理ページ(apiary.php)でこのハブを紐づけた蜂場
$place = ''; $placeId = '';
$siteJson = json_decode((string)@file_get_contents(account_site_dir($UID) . '/site.json'), true);
foreach ((is_array($siteJson['apiaries'] ?? null) ? $siteJson['apiaries'] : []) as $aid => $ap) {
    if (in_array($hubId, (array)($ap['hubs'] ?? []), true)) { $place = (string)($ap['name'] ?? ''); $placeId = (string)$aid; break; }
}
// センサの紐づけ先(蜂場・巣箱ページで選んだもの)。キーは "ハブid/mac"。温湿度・重量は巣箱、電柵アラートと蜂場の温湿度センサは蜂場
$where = [];
$siteAp = is_array($siteJson['apiaries'] ?? null) ? $siteJson['apiaries'] : [];
foreach ($siteAp as $aid => $ap) foreach (array_merge((array)($ap['fences'] ?? []), (array)($ap['ths'] ?? [])) as $k) $where[(string)$k] = [(string)($ap['name'] ?? ''), 'apiary.php?' . http_build_query(['a' => (string)$aid]) . '#a-' . $aid];   // sensor.php は hpx_site.php を読まないので apiary_url() は使えない
foreach ((is_array($siteJson['hives'] ?? null) ? $siteJson['hives'] : []) as $hid => $hv) {
    $aid = (string)($hv['apiary'] ?? '');
    foreach ((array)($hv['sensors'] ?? []) as $k) $where[(string)$k] = [(string)($siteAp[$aid]['name'] ?? '') . ' / ' . (string)($hv['name'] ?? ''), 'hive.php?' . http_build_query(['a' => $aid, 'h' => $hid])];
}
$whereTd = function (string $mac) use ($where, $hubId): string {
    $w = $where[$hubId . '/' . $mac] ?? null;
    return '<td class="pc">' . ($w ? '<a href="' . h($w[1]) . '">' . h($w[0]) . '</a>' : '<span class="muted">-</span>') . '</td>';
};
// スマホで名前の下に出す紐づけ先 (巣箱・蜂場)
$whereMo = function (string $mac) use ($where, $hubId): string {
    $w = $where[$hubId . '/' . $mac] ?? null;
    return $w ? '<span class="mo"><br><a href="' . h($w[1]) . '">' . h($w[0]) . '</a></span>' : '';
};
// スマホで電池の下に出す「何分前」と受信できていない印
$agoMo = fn(int $le, int $now, string $bad = ''): string => '<span class="mo"><br><span class="muted">' . h($le ? ago_text($le, $now) : '-') . '</span>'
    . ($bad !== '' ? '<br>' . $bad : '') . '</span>';
$mh = fn(string $pc, string $mo): string => '<th>' . $pc . '<span class="mo"> / ' . $mo . '</span></th>';   // スマホでは「名前 / 巣箱」のように見出しをまとめる
$lastRx = (int)($st['last_rx'] ?? 0);
$rxOk = $lastRx > 0 && $now - $lastRx < (int)notify_v($UID, 'HPX_HUB_MISSING_S');   // お知らせの設定と同じ値で判定
$vbat = isset($st['vbat']) && is_numeric($st['vbat']) && (float)$st['vbat'] > 0 ? number_format((float)$st['vbat'], 2) . ' V' : '';
$coreLim = core_batt_limit($st);
$vbatWarn = $coreLim !== null && (float)$st['vbat'] < $coreLim
    ? ' <span class="warn">' . ($coreLim === D_CORE_SOLAR_LOW_V ? '低い' : '交換') . '</span>' : '';
// 12V バッテリー・パネル電圧 (有線LAN＋電圧チェック版)。届いたときだけ出す
$vbRow = '';
if (isset($st['vb']) && is_numeric($st['vb'])) {
    $vbNow = (float)$st['vb'];
    $vpvNow = isset($st['vpv']) && is_numeric($st['vpv']) ? (float)$st['vpv'] : null;
    $warnV = (float)($HPX_BATT12_WARN_V ?? 12.0);
    // 夜明け前 (3〜5時) のいちばん低い値。今が6時前なら前の日の朝
    $dawnFrom = strtotime(date('Y-m-d', $now - ((int)date('G', $now) < 6 ? 86400 : 0)) . ' 03:00:00');
    $dawn = null;
    foreach (read_volts($dir, $dawnFrom)['vb'] as [$e, $v]) if ($e < $dawnFrom + 3 * 3600 && $v >= 5) $dawn = $dawn === null ? $v : min($dawn, $v);
    $vbRow = '<dt>バッテリー電圧</dt><dd>' . ($vbNow < 5 ? $battBtn('vb', '<span class="ng">' . h(number_format($vbNow, 2)) . ' V</span>') . ' <span class="ng">(測れていません。線を確かめてください)</span>'
            : $battBtn('vb', h(number_format($vbNow, 2)) . ' V') . ($vbNow < $warnV ? ' <span class="ng">低い</span>' : ''))
        . $moreBtn(($dawn !== null ? '今朝 (' . h(date('n/j', $dawnFrom)) . ' 3〜6時) の電圧 ' . h(number_format($dawn, 2)) . ' V → 残量の目安 約 ' . lead_pct($dawn) . '%<br>' : '')
            . '<span class="muted">昼は充電中なので電圧が高く出ます。残量の目安は、充電していない夜明け前の電圧から算出しています (鉛バッテリーの場合)。</span>') . '</dd>'
        . ($vpvNow !== null ? '<dt>パネル電圧</dt><dd>' . $battBtn('vpv', h(number_format($vpvNow, 2)) . ' V')
            . ($vpvNow < 1 ? ' <span class="muted">（発電していないか、チャージャーコントローラーが非対応機種です）</span>' : ' <span class="muted">(日が当たっています)</span>') . '</dd>' : '');
} elseif (isset($st['vpv']) && is_numeric($st['vpv'])) {
    // ＋LTE-M＆ソーラー版 (HPX-Core v1.24〜): 電池は 18650 (上の「電池電圧」)、パネルは 5V パネル
    $vpvNow = (float)$st['vpv'];
    $vbRow = '<dt>パネル電圧</dt><dd>' . $battBtn('vpv', h(number_format($vpvNow, 2)) . ' V')
        . ($vpvNow < 1 ? ' <span class="muted">（発電していないか、チャージャーコントローラーが非対応機種です）</span>' : ' <span class="muted">(日が当たっています)</span>') . '</dd>';
}
$isLte = ($st['net'] ?? '') === 'lte';
// 通信が途切れたときに HPX-Core にためておける時間 (HPX-Core v1.50 から届く。登録台数と保存間隔で決まる)
$keepRow = '';
if (isset($st['keep_h']) && is_numeric($st['keep_h'])) {
    $kh = (int)$st['keep_h'];
    $keepRow = '<dt>未送信データの保持期間</dt><dd>約 ' . ($kh >= 48 ? h(rtrim(rtrim(number_format($kh / 24, 1), '0'), '.')) . ' 日' : $kh . ' 時間')
        . $moreBtn('通信が途切れたときに、HPX-Core 本体にためておける記録の長さです。センサの台数と保存間隔で変わります'
            . (isset($st['ble_max']) && (int)$st['ble_max'] > 0 ? '。センサは ' . (int)$st['ble_max'] . ' 台まで登録できます' : '') . '。')
        . ($kh < 24 ? '<br><span class="ng">1日分もためておけません。保存間隔を長くするか、センサを2台の HPX-Core に分けてください。</span>' : '')
        . '</dd>';
}
$fw = trim((string)($st['fw'] ?? ''));   // 版の名前だけ出す (build 番号などは「詳細」の中。2026-12-12 TARO)
// ファームの自動更新 (2026-12-09 TARO「自動更新がうまくいっていない感じ」)。サーバーに置いた最新の版と、HPX-Core v1.55 から届く確認の結果
$fwExtra = ''; $fwWarn = '';
if (!empty($st['fw_prev']) && !empty($st['fw_at'])) {
    $fwExtra .= '<div>' . h(date('Y-m-d H:i', (int)$st['fw_at'])) . ' に ' . h((string)$st['fw_prev']) . ' から変わりました</div>';
}
$srvBuild = 0;
$mf = @file(__DIR__ . '/firmware/manifest.txt', FILE_IGNORE_NEW_LINES);
if (is_array($mf) && isset($mf[0])) $srvBuild = (int)trim(preg_replace('/^\xEF\xBB\xBF/', '', $mf[0]));
$curBuild = (int)($st['build'] ?? 0);
if ($srvBuild > 0 && $curBuild > 0) {
    $fwExtra .= '<div>サーバーに置いてある最新: build ' . $srvBuild . '</div>';
    if ($curBuild < $srvBuild) $fwWarn = ' <span class="ng">まだ更新されていません</span>';   // 大事なので「詳細」の外に出す
}
$otaRow = '';
$ota = $st['ota'] ?? null;
if (is_array($ota)) {
    if (isset($ota['off'])) {
        $otaTxt = (int)$ota['off'] === 1 ? 'しない (HPX-Core の動作設定で「自動更新する」がオフ)' : 'しない (データ送信先URLが https:// でない)';
    } else {
        $ot = (int)($ota['t'] ?? 0) > 0 ? date('Y-m-d H:i', (int)$ota['t']) . ' ' : '';
        $sb = (int)($ota['sb'] ?? 0);
        $er = (int)($ota['e'] ?? 0);
        switch ((int)($ota['r'] ?? 0)) {
            case 1: $otaTxt = h($ot) . '最新です (サーバー build ' . $sb . ')'; break;
            case 2: $otaTxt = h($ot) . 'build ' . $sb . ($sb <= $curBuild ? ' に更新しました' : ' に更新しようとしました <span class="ng">(終わる前に止まった可能性があります)</span>'); break;
            case -1: $otaTxt = h($ot) . '<span class="ng">マニフェスト (firmware/manifest.txt) を読めませんでした (番号 ' . $er . ')</span>'; break;
            case -2: $otaTxt = h($ot) . '<span class="ng">build ' . $sb . ' のダウンロード・書き込みに失敗しました (番号 ' . $er
                . (isset($ota['kb']) && $ota['kb'] !== null ? '、受け取れたのは約 ' . (int)$ota['kb'] . ' KB' : '') . ')</span>'; break;
            default:
                $otaTxt = 'まだ確認していません <small class="muted">(電源を入れて10分たってから、またはディープスリープで眠ったあと最初に起きたときに確認します)</small>';
        }
        $nx = (int)($ota['next'] ?? 0);
        if ($nx > 0) $otaTxt .= '<br><small class="muted">次の確認: ' . h(date('Y-m-d H:i', $nx)) . ' ごろより後の、記録・送信のとき</small>';
    }
    $otaRow = '<div>自動更新の確認: ' . $otaTxt . '</div>';
} elseif ($curBuild > 0 && $curBuild < 155) {
    $otaRow = '<div class="muted">自動更新の確認: HPX-Core を v1.55 以降にすると、ここに確認の結果が出ます。</div>';
}
// HPX-Core の管理画面 (HPX-Core v1.21 から ip・host が届く)。家の中のネットワークのアドレスなので、同じネットワークにつながっている端末からしか開けない
$admIp = (string)($st['ip'] ?? '');
$admHost = (string)($st['host'] ?? '');
$admLanAp = (string)($st['lanap'] ?? '');
if ($admIp !== '' || $admHost !== '') {
    $adm = ($admIp !== '' ? '<a class="admbtn" href="' . h('http://' . $admIp . '/') . '" target="_blank" rel="noopener">管理画面を開く</a>' : '')
        . $moreBtn(''
        . '管理画面URL: ' . implode('　', array_filter([$admIp !== '' ? 'http://' . h($admIp) . '/' : '', $admHost !== '' ? 'http://' . h($admHost) . '.local/' : ''])) . '<br>'
        . 'スマートフォンやPCを、HPX-Core と同じネットワーク につないでアクセスしてください。<br>'
        . (($st['net'] ?? '') === 'lan' && $admLanAp !== ''
            ? 'このHPX-Coreは有線LANなので、HPX-Core が出している Wi-Fi「' . h($admLanAp) . '」につないで http://192.168.4.1/ を開く方法もあります。<br>'
            : '')
        . 'ディープスリープ モード設定の場合は、HPX-Core の電源を入れなおして、10分以内にアクセスしてください。');
} elseif ($isLte) {
    // LTE-M の IP アドレスは携帯の回線の中のものなので、管理画面には使えない
    $adm = '<span class="muted">外からは開けません</span>' . $moreBtn('LTE-M でつないでいるので、外からは開けません。'
        . ($admLanAp !== '' ? '蜂場で、HPX-Core が出している Wi-Fi「' . h($admLanAp) . '」につないで http://192.168.4.1/ を開いてください。' : '')
        . 'ディープスリープ (電池) で動かしているときは、HPX-Core の RESET ボタンを押してから約10分間だけ開けます。');
} else {
    $adm = '<span class="muted">HPX-Core のファームウェアを v1.21 以降にすると、ここに管理画面を開くボタンが出ます。</span>';
}
// メモ (2026-12-08 TARO要望): この HPX-Core について自由に書ける欄。設置場所の上に出す
$cmemo = json_decode((string)@file_get_contents($dir . '/core_memo.json'), true);
$cmemoTxt = is_array($cmemo) ? (string)($cmemo['text'] ?? '') : '';
$memoErr = $msg !== '' && ($_POST['action'] ?? '') === 'core_memo';   // 保存できなかったときは、書いた文を残して開いておく
$memoDd = ($cmemoTxt !== '' ? '<div class="cmemo">' . nl2br(h($cmemoTxt)) . '</div>'
        . (($cmemo['updated'] ?? '') !== '' ? '<small class="muted">' . h(substr((string)$cmemo['updated'], 0, 16)) . (($cmemo['by'] ?? '') !== '' ? ' ' . h((string)$cmemo['by']) : '') . '</small>' : '')
        : '<span class="muted">まだありません</span>')
    . '<details class="cmemoed"' . ($memoErr ? ' open' : '') . '><summary>' . ($cmemoTxt !== '' ? 'メモを直す' : 'メモを書く') . '</summary>'
    . '<form method="post"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '"><input type="hidden" name="action" value="core_memo">'
    . '<textarea name="memo" rows="4" maxlength="' . CORE_MEMO_MAX . '" style="width:100%;box-sizing:border-box;font:inherit" placeholder="例: 2026年12月 電池交換。巣箱の裏の杭に取り付け。">' . h($memoErr ? (string)($_POST['memo'] ?? '') : $cmemoTxt) . '</textarea>'
    . '<br><button type="submit">保存</button> <small class="muted">' . CORE_MEMO_MAX . ' 文字まで。全部消して保存するとメモがなくなります。</small></form></details>';
// 並び順 (2026-12-12 TARO): 設置場所・メモ・ファームウェア・最終受信日時・電圧・通信・未送信データの保持期間・管理画面
$rssiN = isset($st['rssi']) && is_numeric($st['rssi']) ? (int)$st['rssi'] : null;
echo '<div class="card"><dl class="info">'
    . '<dt>設置場所</dt><dd>' . ($place !== '' ? '<a href="hive.php?' . h(http_build_query(['a' => $placeId])) . '">' . h($place) . '</a>'
        : '<span class="muted">未設定</span>') . '</dd>'
    . '<dt>メモ</dt><dd>' . $memoDd . '</dd>'
    . '<dt>ファームウェア</dt><dd>' . h($fw !== '' ? $fw : '-') . $fwWarn . $moreBtn($fwExtra . $otaRow) . '</dd>'
    . '<dt>最終受信日時</dt><dd>' . h($lastRx ? date('Y-m-d H:i', $lastRx) . ' (' . ago_text($lastRx, $now) . ')' : '-') . ' '
        . ($rxOk ? '<span class="ok">受信中</span>' : '<span class="ng">届いていません</span>') . '</dd>'
    . ($vbat !== '' ? '<dt>電池電圧</dt><dd>' . $battBtn('core', h($vbat)) . $vbatWarn . '</dd>' : '')   // HPX-Core が電池電圧を送るときだけ出す
    . $vbRow
    . '<dt>通信</dt><dd>' . ((($st['net'] ?? '') === 'lan') ? '有線LAN'
        : ($isLte ? 'LTE-M' . lte_rssi_text($rssiN) : 'Wi-Fi' . ($rssiN !== null && $rssiN !== 0 ? '　' . rssi_text($rssiN) : ''))) . '</dd>'
    . $keepRow
    . '<dt>管理画面</dt><dd>' . $adm . '</dd>'
    . '</dl></div>';

// ---- 受信の途切れ (2026-12-08 TARO: 電池版がときどき「届いていません」になる件の切り分け) ----
[$gapStep, $gaps, $gapSkew] = read_gaps($dir, $now - 14 * 86400);
// Core の時計のずれ (2026-12-08: TARO の電池版で約10分早くなっていた。v1.48 はサーバーの時刻で合わせ直す)
if ($gapSkew !== null && abs($gapSkew) >= 120)
    echo '<p class="ng">HPX-Core の時計が ' . (int)round(abs($gapSkew) / 60) . ' 分' . ($gapSkew > 0 ? '進んで' : '遅れて') . 'います。'
        . '記録の時刻もこの分ずれます。インターネットの時計で合わせられていない可能性があります (ファーム v1.48 からはサーバーの時刻で合わせ直します。'
        . 'LTE-M 版でちょうど 540 分 (9時間) 遅れるのは v1.52 までの不具合で、v1.53 で直りました)。</p>';
if ($gaps) {
    echo '<details class="card"><summary><b>受信の途切れ</b> (この14日、' . count($gaps) . ' 回。ふだんの間隔 約 ' . (int)round($gapStep / 60) . ' 分)</summary>'
        . '<p class="muted">ふだんの間隔より長くあいたところです。「見立て」は HPX-Core が送ってきた起動回数と起きたきっかけから出しています。'
        . '「起きたのに送れなかった」が多いときは Wi-Fi への接続かサーバーへの送信、「再起動していました」が多いときは電池・電源の電圧を疑います。</p>'
        . '<div class="wrap"><table><tr><th>途切れた間</th><th>長さ</th><th>見立て</th><th>戻ったときの Wi-Fi・電池・起きていた時間</th></tr>';
    foreach (array_slice($gaps, 0, 30) as $g) {
        [$e0, $e1, , , $aw, $rssi, $vb] = $g;
        $why = gap_reason($g);
        echo '<tr><td>' . h(date('m-d H:i', $e0) . ' 〜 ' . date('m-d H:i', $e1)) . '</td>'
            . '<td class="n">' . (int)round(($e1 - $e0) / 60) . ' 分</td>'
            . '<td>' . ($why !== '' ? h($why) : '<span class="muted">-</span>') . '</td>'
            . '<td>' . h(implode(' / ', array_filter([$rssi !== null ? $rssi . ' dBm' : '', $vb !== null ? number_format($vb, 2) . ' V' : '', $aw !== null ? number_format($aw / 1000, 1) . ' 秒' : '']))) . '</td></tr>';
    }
    echo '</table></div></details>';
}

// ---- 温湿度計の表 ----
echo '<h2 id="th">温湿度計</h2>';
$tS = []; $hS = [];
if (!$byKind['th']) {
    echo '<p class="muted">温湿度計の記録はまだありません。</p>';
} else {
    echo '<div class="wrap"><table class="mt"><tr>' . $mh('名前', '巣箱') . '<th class="pc">巣箱</th>' . $mh('温度', '湿度') . '<th class="pc">湿度</th>' . $mh('電池', '記録') . '<th class="pc">最後の記録</th></tr>';
    $i = 0;
    $thForms = '';
    $ft = $range($per['pt']);
    $fhm = $range($per['ph']);
    foreach ($byKind['th'] as $mac => $s) {
        $nm = (string)(($s['name'] ?? '') !== '' ? $s['name'] : $mac);
        $rows = $data['th'][$mac] ?? [];
        $last = $rows ? $rows[count($rows) - 1] : null;
        $color = D_COLORS[$i++ % count(D_COLORS)];
        $le = (int)($s['last_epoch'] ?? 0);
        $humT = h($last && $last[2] !== null ? number_format($last[2], 1) . ' %' : '-');
        $thBad = $le > 0 && $now - $le >= D_TH_MISSING_S ? '<span class="ng">受信できていません</span>' : '';
        echo '<tr><td class="nm"><span style="color:' . $color . '">■</span> ' . h($nm) . $whereMo((string)$mac) . '</td>'
            . $whereTd((string)$mac)
            . '<td class="n"><span class="pv">' . h($last ? number_format($last[1], 1) . ' ℃' : '-') . '</span>'
            . '<span class="mo"><br>' . $humT . '</span>'
            . ($last && ($last[5] ?? null) !== null ? '<br><small class="muted">本体<span class="pc">温度</span> ' . h(number_format($last[5], 1)) . ' ℃</small>' : '') . '</td>'
            . '<td class="n pc">' . $humT . '</td>'
            . '<td class="n">' . $battBtn((string)$mac, $last && $last[3] !== null ? h((int)$last[3] . ' %') . ($last[3] <= 20 ? ' <span class="warn">交換</span>' : '')
                : ($last && ($last[4] ?? null) !== null ? h(number_format($last[4], 2) . ' V') . ($last[4] < (float)$GLOBALS['HPX_TH_BATT_V'] ? ' <span class="warn">交換</span>' : '') : '-'))
            . $agoMo($le, $now, $thBad) . '</td>'
            . '<td class="pc">' . h($le ? date('m-d H:i', $le) . ' (' . ago_text($le, $now) . ')' : '-')
            . ($thBad !== '' ? '<br>' . $thBad : '') . '</td></tr>';
        $tp = []; $hp = [];
        foreach ($rows as $r) {
            if ($r[0] >= $ft) $tp[] = [$r[0], $r[1]];
            if ($r[0] >= $fhm && $r[2] !== null) $hp[] = [$r[0], $r[2]];
        }
        $tS[] = [$nm, $color, $tp];
        $hS[] = [$nm, $color, $hp];

        // 温度・湿度の補正の入力(表の下にまとめて出す)
        $model = (string)($s['model'] ?? '');
        if ($model === '' && $last && (($last[4] ?? null) !== null || ($last[5] ?? null) !== null)) $model = 'hpx_th';
        $offC = (float)(th_cal_load($dir)[$mac]['offset_c'] ?? 0);
        $offH = (float)(th_cal_load($dir)[$mac]['offset_h'] ?? 0);
        $fmt = fn(float $v) => $v != 0.0 ? rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') : '';
        $thForms .= '<form method="post" class="thoff" style="margin:0 0 10px"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '">'
            . '<input type="hidden" name="mac" value="' . h((string)$mac) . '"><input type="hidden" name="action" value="th_offset">';
        foreach ($per as $k => $v) $thForms .= '<input type="hidden" name="' . $k . '" value="' . $v . '">';
        $thForms .= '<span style="color:' . $color . '">■</span> <b>' . h($nm) . '</b>' . (isset(TH_MODEL_NAMES[$model]) ? ' <span class="muted">' . h(TH_MODEL_NAMES[$model]) . '</span>' : '')
            . '<br>温度 <input type="number" step="0.1" min="-10" max="10" name="offset_c" value="' . h($fmt($offC)) . '" placeholder="0" style="width:5em"> ℃　'
            . '湿度 <input type="number" step="0.1" min="-30" max="30" name="offset_h" value="' . h($fmt($offH)) . '" placeholder="0" style="width:5em"> % '
            . '<button type="submit">保存</button></form>';
    }
    echo '</table></div>';
    echo '<details' . (isset($_GET['th_saved']) ? ' open' : '') . '><summary>温度・湿度の補正</summary><div class="card"><p class="muted">温湿度計ごとに、温度と湿度の補正ができます。機種ごとの初期補正はしてあります（温度：Inkbird ' . h(number_format(TH_INKBIRD_OFFSET_C, 1)) . '℃、湿度：SwitchBot 温湿度計 ' . h(sprintf('%+.1f', TH_MODEL_OFFSET_H['switchbot'])) . '%、SwitchBot 防水温湿度計 ' . h(sprintf('%+.1f', TH_MODEL_OFFSET_H['switchbot_outdoor'])) . '%、HPX-TH 温度 ' . h(sprintf('%+.1f', TH_HPXTH_OFFSET_C)) . '℃・湿度 ' . h(sprintf('%+.1f', TH_MODEL_OFFSET_H['hpx_th'])) . '%）。さらに補正が必要な場合に使ってください。<br>上方補正は数値のみ、下方補正はマイナスをつけて入力してください。</p>' . $thForms . '</div></details>';
}

// ---- 重量の表 ----
echo '<h2 id="weight">重量</h2>';
$wS = [];
$cal = cal_load($dir);
if (!$byKind['w']) {
    echo '<p class="muted">重量センサの記録はまだありません。</p>';
} else {
    echo '<div class="wrap"><table class="mt"><tr>' . $mh('名前', '巣箱') . '<th class="pc">巣箱</th>' . $mh('重さ', '24時間') . '<th class="pc">24時間</th>' . $mh('電池', '記録') . '<th class="pc">最後の記録</th></tr>';
    $i = 0;
    $calForms = '';
    $fw = $range($per['pw']);
    foreach ($byKind['w'] as $mac => $s) {
        $nm = (string)(($s['name'] ?? '') !== '' ? $s['name'] : $mac);
        $c = $cal[$mac] ?? null;
        $calOk = $c && isset($c['per_kg']);
        $isBm = ($c['src'] ?? '') === 'BroodMinder';   // BroodMinder の重量計 (HPX-Core v1.29 以降、機器の中で較正済み)
        $r = $data['w'][$mac] ?? [];
        $last = $r ? $r[count($r) - 1] : null;
        $color = D_COLORS[$i++ % count(D_COLORS)];
        $kg = $last ? to_kg($last[1], $c) : null;
        // 24時間前との差(22時間以上前の記録があるときだけ)
        $diff = null;
        if ($last && $kg !== null) {
            foreach ($r as $p) {
                if ($p[0] < $last[0] - 86400) continue;
                if ($p[0] <= $last[0] - 79200) $diff = $kg - (float)to_kg($p[1], $c);
                break;
            }
        }
        $le = (int)($s['last_epoch'] ?? 0);
        $failEp = (int)($s['w_fail_epoch'] ?? 0);
        $note = '';
        if ($failEp > 0 && $failEp >= $le) {
            $note = '<br><span class="ng">' . ((int)($s['w_fail'] ?? 0) === 1 ? '電池交換' : 'HX711 読めず') . '</span>';
        } elseif ($last && $last[4] !== null && $last[4] < (float)$GLOBALS['HPX_W_BATT_V']) {
            $note = '<br><span class="warn">そろそろ交換</span>';
        }
        $seen = max($le, $failEp);
        $diffT = $diff === null ? '-' : '<span class="' . ($diff >= 0 ? 'ok' : 'warn') . '">' . h(($diff >= 0 ? '+' : '') . number_format($diff, 2)) . ' kg</span>';
        $wBad = $seen > 0 && $now - $seen >= D_W_MISSING_S ? '<span class="ng">受信できていません</span>' : '';
        echo '<tr><td class="nm"><span style="color:' . $color . '">■</span> ' . h($nm) . $note . $whereMo((string)$mac) . '</td>'
            . $whereTd((string)$mac)
            . '<td class="n">' . ($last ? ($calOk ? '<b class="pv">' . h(kg_text($kg)) . '</b>' : '<span class="warn">較正前</span>') : '-')
                . '<span class="mo"><br>' . $diffT . '</span>'
                . ($last && $isBm ? '<br><span class="muted">BroodMinder</span>' : '') . '</td>'
            . '<td class="n pc">' . $diffT . '</td>'
            . '<td class="n">' . $battBtn((string)$mac, h($last && $last[4] !== null ? number_format($last[4], 2) . ' V'
                : ($last && ($last[5] ?? null) !== null ? (int)$last[5] . ' %' : '-'))
                . ($last && $last[4] === null && ($last[5] ?? null) !== null && $last[5] <= 20 ? ' <span class="warn">交換</span>' : ''))   // BroodMinder は電池% (電圧は届かない)。20% 以下で「交換」(温湿度計と同じ)
            . $agoMo($le, $now, $wBad) . '</td>'
            . '<td class="pc">' . h($le ? date('m-d H:i', $le) . ' (' . ago_text($le, $now) . ')' : '-')
            . ($wBad !== '' ? '<br>' . $wBad : '') . '</td></tr>';

        // 較正の入力(表の下にまとめて出す)
        $hid = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '">'
            . '<input type="hidden" name="mac" value="' . h($mac) . '">';
        foreach ($per as $k => $v) $hid .= '<input type="hidden" name="' . $k . '" value="' . $v . '">';
        $f = '<details' . ($calOk ? '' : ' open') . '><summary>' . h($nm) . ' の調整' . ($calOk ? '' : ' <span class="warn">(較正がまだです)</span>') . '</summary><div class="card">';
        if ($calOk && $isBm) {
            $f .= '<p class="muted">BroodMinder の重量計は較正済みなので、HPX-Core での初期較正は不要です。風袋のみ行って下さい。'
                . (!empty($c['offset_kg']) ? ' 差し引く重さ ' . h(number_format((float)$c['offset_kg'], 2)) . ' kg。' : '') . '</p>';
        } elseif ($calOk) {
            $f .= '<p class="muted">今の較正値: ゼロ点 ' . h((string)$c['zero']) . ' ・ 1kg あたり ' . h(number_format((float)$c['per_kg'], 1))
                . (isset($c['cal_g']) ? ' (' . h(number_format((float)$c['cal_g'])) . 'g で較正)' : (!empty($c['common']) ? ' (全台共通の値)' : ''))
                . (($c['src'] ?? '') === 'HPX-core' ? ' ・ HPX-Core の管理画面で較正' : '')
                . (!empty($c['offset_kg']) ? ' ・ 差し引く重さ ' . h(number_format((float)$c['offset_kg'], 2)) . ' kg' : '')
                . ' ・ ' . h((string)($c['updated'] ?? '')) . '</p>';
        }
        if (!$calOk) $f .= '<p>較正は HPX-Core の管理画面で行います。較正すると、次の送信でここに届いて kg で表示します。</p>';
        if ($calOk) {
            $f .= '<form method="post" onsubmit="return confirm(' . h(json_encode($nm . ' の今の重さを 0 kg にしますか?', JSON_UNESCAPED_UNICODE)) . ')"><input type="hidden" name="action" value="zero">' . $hid
                . '<p><b>1. 風袋引き</b> <span class="muted">現在の状態を0kgとします。</span><br>'
                . '<button type="submit">風袋引き</button></p></form>'
                . (isset($c['zero_before']) ? '<form method="post" onsubmit="return confirm(' . h(json_encode($nm . ' の風袋引きを解除して、前の状態に戻しますか?', JSON_UNESCAPED_UNICODE)) . ')"><input type="hidden" name="action" value="zero_undo">' . $hid
                    . '<p style="margin-top:-.4em"><button type="submit" style="background:#fff;color:#2F5D45;border:1px solid #2F5D45">風袋引きを解除</button> <span class="muted">' . h(date('m-d H:i', (int)($c['zero_reset'] ?? 0))) . ' に風袋引きしました</span></p></form>' : '')
                . '<form method="post"><input type="hidden" name="action" value="offset">' . $hid
                . '<p><b>2. 差し引く重さ</b> <span class="muted">巣箱に乗せる重しなどの重さを入れると、巣箱だけの重さを表示できます。</span><br>'
                . '<input type="number" step="0.01" name="offset_kg" value="' . h(isset($c['offset_kg']) ? (string)$c['offset_kg'] : '0') . '"> kg '
                . '<button type="submit">保存</button></p></form>';
        }
        $calForms .= $f . '</div></details>';

        if ($calOk) {
            $pts = [];
            foreach ($r as $p) if ($p[0] >= $fw) $pts[] = [$p[0], (float)to_kg($p[1], $c)];
            $wS[] = [$nm, $color, $pts];
        }
    }
    echo '</table></div>' . $calForms;
}

// ---- アラート状況の表 ----
echo '<h2 id="fence">電柵アラート</h2>';
if (!$byKind['fa']) {
    echo '<p class="muted">電柵アラート (HPX-F) の記録はまだありません。</p>';
} else {
    $nodeLimit = (int)($HPX_ALERT_MISSING_S ?? 3600);
    echo '<div class="wrap"><table class="mt"><tr>' . $mh('名前', '蜂場') . '<th class="pc">蜂場</th>' . $mh('状態', '低下の回数') . '<th class="pc">電圧低下の回数(通算)</th>' . $mh('電池', '記録') . '<th class="pc">最後の記録</th></tr>';
    foreach ($byKind['fa'] as $mac => $s) {
        $le = (int)($s['last_epoch'] ?? 0);
        $evT = h((string)($s['fence_events'] ?? '-'));
        echo '<tr><td class="nm">' . h((string)(($s['name'] ?? '') !== '' ? $s['name'] : $mac)) . $whereMo((string)$mac) . '</td>'
            . $whereTd((string)$mac)
            . '<td>' . (isset($s['fence_state']) ? state_html((int)$s['fence_state']) : '-')
            . '<span class="mo"><br><span class="muted">低下 ' . $evT . ' 回</span></span>'
            . ($le > 0 && $now - $le >= $nodeLimit ? '<br><span class="ng">受信できていません</span>' : '') . '</td>'
            . '<td class="n pc">' . $evT . '</td>'
            . '<td class="n">' . $battBtn((string)$mac, isset($s['fence_bv']) ? h(number_format((float)$s['fence_bv'], 2) . ' V')
                . (!empty($s['batt_notified']) ? ' <span class="warn">交換</span>' : '') : '-') . $agoMo($le, $now) . '</td>'
            . '<td class="pc">' . h($le ? date('m-d H:i', $le) . ' (' . ago_text($le, $now) . ')' : '-') . '</td></tr>';
    }
    echo '</table></div>';
    $ev = fence_events(array_values(array_filter($data['fa'], fn($r) => $r[0] >= $now - D_FENCE_DAYS * 86400)));
    echo '<details><summary><b>検出の履歴</b> (直近' . D_FENCE_DAYS . '日、' . count($ev) . '件)</summary>';
    if (!$ev) {
        echo '<p class="muted">この期間に電圧低下はありません。</p>';
    } else {
        echo '<div class="wrap"><table><tr><th>時刻</th><th>名前</th><th>内容</th></tr>';
        foreach ($ev as [$r, $text, $lvl]) {
            $cls = $lvl === 0 ? 'ok' : ($lvl === 1 ? 'ng' : 'warn');
            echo '<tr><td>' . h(date('m-d H:i', $r[0])) . '</td><td>' . h($r[1]) . '</td><td><span class="' . $cls . '">' . h($text) . '</span></td></tr>';
        }
        echo '</table></div>';
    }
    echo '</details>';
}
// ---- カメラ (HPX-CAM) の表 (2026-12-01 TARO 要望。写真は出さない。写真はメニューの「カメラ」で見る) ----
//   カメラは HPX-Core を通らずにルーターから直接送ることもあるので、どの HPX-Core を選んでいても、このアカウントのカメラをすべて出す
$myCams = [];
foreach (glob(cams_dir($UID) . '/*/cam.json') ?: [] as $p) {
    $cid = basename(dirname($p));
    if (cam_id_ok($cid)) $myCams[$cid] = json_load($p);
}
if ($myCams) {
    uasort($myCams, fn($a, $b) => strcmp(cam_name($a, ''), cam_name($b, '')));
    echo '<h2 id="camera">カメラ (HPX-CAM)</h2>'
        . '<p class="muted">カメラはどの HPX-Core を選んでいても、すべて出します。写真はメニューの「カメラ」で見られます。</p>'
        . '<div class="wrap"><table class="mt"><tr>' . $mh('名前', '蜂場') . '<th class="pc">蜂場</th>' . $mh('つなぎ方', '温度') . '<th class="pc">ケースの温度</th>' . $mh('電池', '記録') . '<th class="pc">最後の記録</th></tr>';
    foreach ($myCams as $cid => $c) {
        $aid = (string)($c['apiary'] ?? '');
        $via = (string)($c['via'] ?? '');
        $le = (int)($c['last'] ?? 0);
        $late = cam_late($c, $now);
        $apL = isset($siteAp[$aid]) ? '<a href="' . h('apiary.php?' . http_build_query(['a' => $aid]) . '#a-' . $aid) . '">' . h((string)($siteAp[$aid]['name'] ?? '')) . '</a>' : '';
        $tcT = isset($c['tc']) ? h(number_format((float)$c['tc'], 1) . ' ℃') . (!empty($c['hotq']) ? '<br><span class="ng">熱くなっています</span>' : '') : '-';
        $camBad = $late > 0 ? '<span class="ng">届いていません</span>' : '';
        echo '<tr><td class="nm">' . h(cam_name($c, (string)$cid)) . ($apL !== '' ? '<span class="mo"><br>' . $apL . '</span>' : '') . '</td>'
            . '<td class="pc">' . ($apL !== '' ? $apL : '<span class="muted">-</span>') . '</td>'
            . '<td>' . ($via !== '' ? h((isset($hubs[$via]) ? $hubs[$via]['name'] : $via)) . ' 経由' : 'Wi-Fi (直接)')
                . (isset($c['rssi']) && $via === '' ? '<br>' . rssi_text((int)$c['rssi']) : '')
                . (isset($c['tc']) ? '<span class="mo"><br>ケース ' . $tcT . '</span>' : '') . '</td>'
            . '<td class="n pc">' . $tcT . '</td>'
            . '<td class="n">' . $battBtn('cam:' . $cid, isset($c['bv']) && (float)$c['bv'] > 0 ? h(number_format((float)$c['bv'], 2) . ' V') . ((float)$c['bv'] < (float)($GLOBALS['HPX_CAM_BATT_V'] ?? 4.2) ? ' <span class="warn">交換</span>' : '') : '-')
            . $agoMo($le, $now, $camBad) . '</td>'
            . '<td class="pc">' . h($le ? date('m-d H:i', $le) . ' (' . ago_text($le, $now) . ')' : '-')
            . ($camBad !== '' ? '<br>' . $camBad : '') . '</td></tr>';
    }
    echo '</table></div>';
}
$mails = read_mail_log($dir . '/mail.log');
// mail.log の1行を [日時, 送り方, 結果(sent|FAILED|SKIP), 件名] に分ける。
//   メールは "日 時 sent 件名"、LINE・プッシュ通知は "日 時 LINE sent 件名" / "日 時 PUSH sent 件名" の形
//   (2026-12-08 TARO: LINE・プッシュの行が「失敗」「件名 sent …」と出ていたので直した)
function mail_log_parts(string $ln): ?array
{
    $p = explode(' ', $ln, 5);
    if (count($p) < 4) return null;
    if (in_array($p[2], ['LINE', 'PUSH'], true) && count($p) >= 5) return [$p[0] . ' ' . $p[1], $p[2] === 'LINE' ? 'LINE' : 'プッシュ通知', $p[3], $p[4]];
    return [$p[0] . ' ' . $p[1], 'メール', $p[2], $p[3] . (isset($p[4]) ? ' ' . $p[4] : '')];
}
$fails = count(array_filter($mails, fn($ln) => (mail_log_parts($ln)[2] ?? '') === 'FAILED'));
// ---- お知らせの設定 (アカウントごと、2026-12-06 TARO。持ち主の値で判定し、共有蜂場のメンバーにも同じお知らせが届く) ----
echo '<h2 id="notify">お知らせの設定</h2><details' . (isset($_GET['nsaved']) ? ' open' : '') . '><summary><b>記録ストップ・電圧低下のアラートの値</b></summary>'
    . '<p class="muted">このアカウントの機器 (HPX-Core・センサ・カメラ) に使います。共有の蜂場のメンバーにも、ここの値で判定したお知らせが届きます。'
    . '変えていない欄は、サーバーの初期値を使います。</p>'
    . '<form method="post" action="' . h(self_url([], 'notify')) . '"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="action" value="ncfg">'
    . '<input type="hidden" name="hub" value="' . h($hubId) . '">';
$nSaved = notify_saved($UID);
foreach (NOTIFY_KEYS as $k) {
    $d = hpx_settings_def()[$k] ?? null;
    if (!$d || $k === 'HPX_TODO_MAIL_HOUR') continue;
    $mine = array_key_exists($k, $nSaved);
    echo '<p><label for="n_' . h($k) . '">' . h($d['l']) . '</label><input type="number" id="n_' . h($k) . '" name="nv[' . h($k) . ']" value="' . h(hpx_st_show($d, notify_v($UID, $k))) . '"'
        . ($d['t'] === 'float' ? ' step="0.01"' : ' step="1"') . (isset($d['min']) ? ' min="' . $d['min'] . '"' : '') . (isset($d['max']) ? ' max="' . $d['max'] . '"' : '')
        . ' style="width:7em"> ' . h((string)($d['u'] ?? ''))
        . ' <small class="muted">(初期値 ' . h(hpx_st_show($d, notify_base($k))) . ' ' . h((string)($d['u'] ?? '')) . ')</small>'
        . ($mine ? ' <label style="display:inline;font-weight:normal"><input type="checkbox" name="nreset[' . h($k) . ']" value="1"> 初期値に戻す</label>' : '')
        . (($d['hp'] ?? '') !== '' ? '<br><small class="muted">' . h($d['hp']) . '</small>' : '') . '</p>';
}
echo '<p><button type="submit">保存</button></p></form></details>';
echo '<h2 id="mail-log">アラート送信ログ</h2><details><summary><b>送信履歴</b> (新しい順、最大' . D_MAIL_MAX . '件)'
    . ($mails ? ' 最新 ' . h(substr($mails[0], 5, 11)) : '') . ($fails ? ' <span class="ng">失敗 ' . $fails . '件</span>' : '') . '</summary>';
echo '<form method="post" style="margin:8px 0"><input type="hidden" name="action" value="testmail"><input type="hidden" name="csrf" value="' . h($csrf) . '">'
    . '<input type="hidden" name="hub" value="' . h($hubId) . '"><button type="submit">テストメールを送る</button> <span class="muted">送り先: ' . h($notifyTo !== '' ? $notifyTo : '(未設定)') . ' <a href="account.php#notify">変える</a>' . '</span></form>';
if (!$mails) {
    echo '<p class="muted">まだメールを送っていません。</p>';
} else {
    echo '<div class="wrap"><table><tr><th>時刻</th><th>送り方</th><th>結果</th><th>件名</th></tr>';
    foreach ($mails as $ln) {
        $parts = mail_log_parts($ln);
        if (!$parts) continue;
        [$when, $how, $res, $subj] = $parts;
        $detail = '';   // 失敗の理由 (" | " の後ろ)
        if (($bar = strpos($subj, ' | ')) !== false) { $detail = substr($subj, $bar + 3); $subj = substr($subj, 0, $bar); }
        echo '<tr><td>' . h(substr($when, 0, 16)) . '</td><td>' . h($how) . '</td>'
            . '<td>' . ($res === 'sent' ? '<span class="ok">送信</span>' : ($res === 'SKIP' ? '<span class="muted">送らない</span>' : '<span class="ng">失敗</span>')) . '</td>'
            . '<td>' . h($subj) . ($detail !== '' && $res !== 'sent' ? '<br><small class="muted">' . h($detail) . '</small>' : '') . '</td></tr>';
    }
    echo '</table></div>';
}
echo '</details>';

// ---- グラフ ----
echo '<h2 id="g-weight">重量のグラフ</h2>' . $perLinks('pw', 'g-weight');
echo $wS ? chart_svg($wS, $range($per['pw']), $now, 'kg', 0.5, 2)
    : '<p class="muted">' . ($byKind['w'] ? '較正が済むと表示します。' : '重量センサの記録はまだありません。') . '</p>';
echo '<h2 id="g-temp">温度のグラフ</h2>' . $perLinks('pt', 'g-temp');
echo $tS ? chart_svg($tS, $range($per['pt']), $now, '℃', 2) : '<p class="muted">温湿度計の記録はまだありません。</p>';
echo '<h2 id="g-hum">湿度のグラフ</h2>' . $perLinks('ph', 'g-hum');
echo $hS ? chart_svg($hS, $range($per['ph']), $now, '%', 5, 0) : '<p class="muted">温湿度計の記録はまだありません。</p>';

// データダウンロードの選択 (定時記録データ / 全データ と間隔)。GET で sensor.php?download=1 を開く
function dl_form(string $hubId, int $guess): string
{
    $o = '<form method="get" action="sensor.php" style="margin-top:6px"><input type="hidden" name="hub" value="' . h($hubId) . '"><input type="hidden" name="download" value="1">'
        . '<label style="display:inline-flex;align-items:center;gap:4px;margin-right:12px"><input type="radio" name="kind" value="fixed" checked> 定時記録データ</label>'
        . '<select name="step" aria-label="間隔">';
    foreach (BLE_STEPS as $s => $lb) $o .= '<option value="' . $s . '"' . ($s === $guess ? ' selected' : '') . '>' . h($lb) . 'おき' . ($s === $guess ? ' (保存間隔)' : '') . '</option>';
    return $o . '</select><br><label style="display:inline-flex;align-items:center;gap:4px"><input type="radio" name="kind" value="all"> 全データ</label>'
        . '<p><button type="submit">CSV をダウンロード</button></p></form>';
}

// ---- データダウンロード・データクリア ----
echo '<h2 id="data">データ</h2>';
$size = @filesize($dir . '/ble.csv');
echo '<div class="card"><b>データダウンロード</b><br><span class="muted">' . h($hub['name']) . ' の全期間の記録を CSV で保存します'
    . ($size ? ' (約 ' . h(number_format(max(0.1, round($size / 1048576, 1)), 1)) . 'MB' . ($data['first'] ? '、' . h(date('Y-m-d', $data['first'])) . ' から' : '') . ')' : '')
    . '。</span><br>'
    . dl_form($hubId, ble_guess_step($data));
// 電圧の記録 (HPX-Core 本体の電池・12V バッテリー・パネル、HPX-CAM の電池) の CSV (2026-12-10 TARO)
$voltLinks = [];
$stv = is_array($hub['st'] ?? null) ? $hub['st'] : [];   // 電圧を送ってくる HPX-Core だけ (今の状態で見る。全記録は押したときに読む)
if (is_numeric($stv['vbat'] ?? null) || is_numeric($stv['vb'] ?? null) || is_numeric($stv['vpv'] ?? null)) $voltLinks[] = '<a href="' . h('sensor.php?' . http_build_query(['hub' => $hubId, 'volt' => 'core'])) . '">' . h($hub['name']) . ' (HPX-Core) の電圧</a>';
foreach (glob(cams_dir($UID) . '/*/status.csv') ?: [] as $sc) {
    $cid = basename(dirname($sc));
    if (cam_id_ok($cid) && is_file(dirname($sc) . '/cam.json')) $voltLinks[] = '<a href="' . h('sensor.php?' . http_build_query(['hub' => $hubId, 'volt' => 'cam:' . $cid])) . '">' . h(cam_name(cam_load($UID, $cid), $cid)) . ' (カメラ) の電池電圧</a>';
}
if ($voltLinks) echo '<p style="margin-top:10px"><b>電圧の記録 (CSV)</b><br><span class="muted">届いた時刻ごとに1行です。</span><br>' . implode('<br>', $voltLinks) . '</p>';
echo '</div>';
echo '<details><summary><b>データクリア</b></summary><div class="card danger">'
    . '<p>' . h($hub['name']) . ' の全記録を消します。<b>先に CSV をダウンロードしてください。</b><br>'
    . '<span class="muted">重量較正とセンサ登録設定は消えません。</span></p>'
    . '<form method="post" onsubmit="return window.confirm(\'' . h($hub['name']) . ' のデータをクリアします。よろしいですか?\')">'
    . '<input type="hidden" name="action" value="clear"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '">'
    . '<p>確認のため、機器名 <b>' . h($hub['name']) . '</b> を入れてください<br><input type="text" name="confirm_name" autocomplete="off" required></p>'
    . '<p>ログインのパスワード<br><input type="password" name="pw2" autocomplete="current-password" required></p>'
    . '<button type="submit">データをクリア</button></form></div></details>';
if (is_file($dir . '/.retired')) {
    echo '<div class="card"><b>外した HPX-Core</b><br><span class="muted">' . h(date('Y-m-d H:i', (int)@filemtime($dir . '/.retired'))) . ' に外しました。これまでの記録は、紐づけた巣箱・蜂場のグラフにそのまま出ます。'
        . '「届いていません」などのメールは出しません。この HPX-Core からまた届いても記録を保存するだけで、外したままです。もう一度使うときは「元に戻す」を押してください。</span>'
        . '<form method="post"><input type="hidden" name="action" value="unretire"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '">'
        . '<button type="submit">元に戻す</button></form></div>';
} else {
    echo '<details><summary><b>この HPX-Core をアカウントから外す</b></summary><div class="card danger">'
        . '<p>' . h($hub['name']) . ' をほかのアカウントのトークンに付け替えたときなどに使います。「届いていません」などのメールが止まり、蜂場・巣箱の設定の選択肢からも消えます。<br>'
        . '<span class="muted">これまでの記録と、巣箱・蜂場への紐づけはそのまま残すので、過去のグラフは見られます。センサページでは上の「外した HPX-Core」から開けます。'
        . 'HPX-Core の送信先を消す前に外しても、元に戻すまでは外したままです。</span></p>'
        . '<form method="post" onsubmit="return window.confirm(\'' . h($hub['name']) . ' をこのアカウントから外します。よろしいですか?\')">'
        . '<input type="hidden" name="action" value="remove"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '">'
        . '<p>確認のため、機器名 <b>' . h($hub['name']) . '</b> を入れてください<br><input type="text" name="confirm_name" autocomplete="off" required></p>'
        . '<p>ログインのパスワード<br><input type="password" name="pw2" autocomplete="current-password" required></p>'
        . '<button type="submit">アカウントから外す</button></form></div></details>';
}
// ---- センサの引っ越し (2026-12-18 TARO): 登録したセンサを、まとめて別の HPX-Core へ移す (hpx_sensor_move.php) ----
$smAll = smove_list(account_hubs_dir($UID));
$smMine = array_filter($smAll, fn($m) => is_array($m) && ((string)($m['from'] ?? '') === $hubId || (string)($m['to'] ?? '') === $hubId));
$smBusy = [];   // 移している途中のセンサ
foreach ($smAll as $m) if (is_array($m) && smove_active($m) && empty($m['cancel'])) $smBusy[(string)$m['mac']] = 1;
$smOpen = (bool)array_filter($smMine, fn($m) => smove_active($m)) || ($_POST['action'] ?? '') === 'smove';
$smKind = ['th' => '温湿度', 'w' => '重量', 'fa' => '電柵'];
$smNm = fn(string $id): string => isset($hubs[$id]) ? $hubs[$id]['name'] : $id;
echo '<details id="smove"' . ($smOpen ? ' open' : '') . '><summary><b>センサを別の HPX-Core へ移す</b></summary><div class="card">'
    . '<p>' . h($hub['name']) . ' に登録しているセンサを、まとめて別の HPX-Core へ移します。HPX-Core の管理画面で登録し直す必要はありません。<br>'
    . '移す先の HPX-Core が次にサーバーへ送信したときに登録され、そのセンサの記録が届いたら、この HPX-Core から削除されます。'
    . '風袋引き・差し引く重さ・温度と湿度の補正・巣箱と蜂場の紐づけも引き継ぎ、巣箱・蜂場のグラフはつながったままです。</p>'
    . '<p class="muted">・移す先の HPX-Core に、センサの電波が届く必要があります (届かないときは、この HPX-Core に残ったままです。「やめる」で取り消せます)。<br>'
    . '・両方の HPX-Core のファームが v1.61 以上である必要があります。<br>'
    . '・移すまでの時間は、それぞれの HPX-Core の送信の間隔 (15分〜1時間) くらいです。電池で動く HPX-Core は、次に起きたときです。<br>'
    . '・センサページのグラフと CSV は、移す前の分はこの HPX-Core に、移した後の分は移す先に出ます。</p>';
$smList = [];
foreach ($byKind as $k => $list) foreach ($list as $mac => $sx) if (!isset($smBusy[(string)$mac])) $smList[(string)$mac] = [$k, $sx];
$smTo = array_filter($hubs, fn($hb, $id) => $id !== $hubId && !is_file($hb['dir'] . '/.retired'), ARRAY_FILTER_USE_BOTH);
$smOld = fn(array $hb) => (int)($hb['st']['build'] ?? 0) < SMOVE_MIN_BUILD;
if ($smOld($hub)) {
    echo '<p class="warn">この HPX-Core のファームは ' . h((string)($st['fw'] ?? '古い版')) . ' です。v1.61 以上にすると移せます (自動更新か、管理画面のファームの更新で)。</p>';
} elseif (!$smList) {
    echo '<p class="muted">移せるセンサがありません。</p>';
} elseif (!$smTo) {
    echo '<p class="muted">移す先の HPX-Core がありません (このアカウントで送信している HPX-Core が、ほかにありません)。</p>';
} else {
    echo '<form method="post" onsubmit="if(!this.querySelector(\'input[name=&quot;macs[]&quot;]:checked\')){alert(\'移すセンサにチェックを入れてください。\');return false;}return window.confirm(\'チェックしたセンサを、選んだ HPX-Core へ移します。よろしいですか?\')">'
        . '<input type="hidden" name="action" value="smove"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '">'
        . '<table><tr><th><input type="checkbox" title="すべて選ぶ" onclick="var c=this.checked;this.closest(\'table\').querySelectorAll(\'input[name=&quot;macs[]&quot;]\').forEach(function(x){x.checked=c;})"></th><th>センサ</th><th>種類</th><th class="pc">紐づけ先</th></tr>';
    foreach ($smList as $mac => [$k, $sx]) {
        $w = $where[$hubId . '/' . $mac] ?? null;
        echo '<tr><td><input type="checkbox" name="macs[]" value="' . h($mac) . '"' . (in_array($mac, (array)($_POST['macs'] ?? []), true) ? ' checked' : '') . '></td>'
            . '<td>' . h((string)($sx['name'] ?? '') !== '' ? (string)$sx['name'] : $mac) . '<br><span class="muted" style="font-size:.8em">' . h($mac) . '</span>' . ($w ? '<span class="mo"><br>' . h($w[0]) . '</span>' : '') . '</td>'
            . '<td>' . h($smKind[$k] ?? $k) . '</td><td class="pc">' . ($w ? h($w[0]) : '<span class="muted">-</span>') . '</td></tr>';
    }
    echo '</table><p>移す先の HPX-Core<br><select name="to" required><option value="">選んでください</option>';
    foreach ($smTo as $id => $hb) {
        $old = $smOld($hb);
        echo '<option value="' . h($id) . '"' . ($old ? ' disabled' : '') . '>' . h($hb['name'] . ($old ? ' (ファームが古いので選べません。v1.61 以上に)' : '')) . '</option>';
    }
    echo '</select></p><button type="submit">移す</button></form>';
}
if ($smMine) {
    uasort($smMine, fn($a, $b) => (int)($b['t'] ?? 0) <=> (int)($a['t'] ?? 0));
    echo '<p style="margin-top:12px"><b>移している途中・移したセンサ</b> <span class="muted">(終わったものは 30 日で消えます)</span></p>'
        . '<table><tr><th>センサ</th><th>元 → 移す先</th><th>始めた日時</th><th>いまの様子</th></tr>';
    foreach ($smMine as $sid => $m) {
        $act = smove_active($m) && empty($m['cancel']) && empty($m['switched']);
        echo '<tr><td>' . h((string)($m['name'] ?? '') !== '' ? (string)$m['name'] : (string)$m['mac']) . '</td>'
            . '<td>' . h($smNm((string)$m['from'])) . ' → ' . h($smNm((string)$m['to'])) . '</td>'
            . '<td>' . h(date('Y-m-d H:i', (int)($m['t'] ?? 0))) . '</td>'
            . '<td>' . h(smove_status($m, $now))
            . (!empty($m['err']) && smove_active($m) ? '<br><span class="ng">HPX-Core から: ' . h((string)$m['err']) . '</span>' : '')
            . ($act ? '<form method="post" style="margin:4px 0 0" onsubmit="return window.confirm(\'このセンサの引っ越しをやめますか?\')"><input type="hidden" name="action" value="smove_cancel">'
                . '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '"><input type="hidden" name="id" value="' . h((string)$sid) . '">'
                . '<button type="submit">やめる</button></form>' : '')
            . '</td></tr>';
    }
    echo '</table>';
}
echo '</div></details>';

// ---- HPX-Core の引っ越し (2026-11-28) ----
$others = array_filter($hubs, fn($hb, $id) => $id !== $hubId && !is_file($hb['dir'] . '/.retired'), ARRAY_FILTER_USE_BOTH);
echo '<details id="move"><summary><b>HPX-Coreの入れ替え（引っ越し)</b></summary><div class="card danger">'
    . '<p>' . h($hub['name']) . ' のこれまでのすべての記録と設定などを、新しい HPX-Core へ丸ごと引き継ぎます。<br>'
    . '巣箱・蜂場のグラフは途切れずに継続します。</p>'
    . '<p>手順:<br><b>事前準備（HPX-Coreで行うこと）</b><br>'
    . '(1) 引っ越し元（この HPX-Core）の管理画面で「今すぐ計測してサーバーへ送信」を押す →<br>'
    . '(2) 引っ越し元（この HPX-Core）「設定の書き出し・読み込み」で設定を書き出す →<br>'
    . '(3) 引っ越し元（この HPX-Core）の電源を切る →<br>'
    . '(4) 新しい HPX-Core（引っ越し先） で設定を読み込む →</p>'
    . '<p><b>ここで行う手順</b><br>'
    . '(5) 下記で 新しい HPX-Coreを選択して、引っ越すボタンを押す。</p>';
if (!$others) {
    echo '<p>新しい HPX-Core からまだ届いていません。新しい HPX-Core をネットにつなぎ、このアカウントのトークンで一度送ってから開き直してください。</p>';
} else {
    echo '<form method="post" onsubmit="return window.confirm(\'' . h($hub['name']) . ' を、選んだ HPX-Core へ引っ越します。よろしいですか?\')">'
        . '<input type="hidden" name="action" value="coremove"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '">'
        . '<p>新しい HPX-Core<br><select name="to" required><option value="">選んでください</option>';
    foreach ($others as $id => $hb) {
        $last = (int)($hb['st']['last_rx'] ?? 0) ?: (int)@filemtime($hb['dir'] . '/state.json');
        echo '<option value="' . h($id) . '">' . h($hb['name'] . ' (' . $id . '、最後に届いた ' . date('Y-m-d H:i', $last) . ')') . '</option>';
    }
    echo '</select></p>'
        . '<p>ログインのパスワード<br><input type="password" name="pw2" autocomplete="current-password" required></p>'
        . '<button type="submit">引っ越す</button></form>';
}
echo '</div></details>';
$moves = core_moves(account_hubs_dir($UID));
if ($moves) {
    echo '<details><summary><b>引っ越し元のHPX-Core (' . count($moves) . ')の扱い</b></summary><div class="card">'
        . '<p class="muted">引っ越し元の古いHPX-Coreを、別の蜂場などでまた使うときの手順です。<br>'
        . '(1)工場出荷状態に戻す。（チップボードの電源を入れなおして（あるいはリセットボタンを押して）3秒以内にBootボタンを5秒長押しする。）<br>'
        . '(2)下の「また使う」を押してください。</p><table>'
        . '<tr><th>古い HPX-Core</th><th>引っ越し先</th><th>日時</th><th></th></tr>';
    foreach ($moves as $old => $e) {
        $to = (string)($e['to'] ?? '');
        echo '<tr><td>' . h(((string)($e['name'] ?? '') !== '' ? $e['name'] . ' ' : '') . '(' . $old . ')') . '</td>'
            . '<td>' . h(isset($hubs[$to]) ? $hubs[$to]['name'] : $to) . '</td><td>' . h((string)($e['time'] ?? '')) . '</td>'
            . '<td><form method="post" onsubmit="return window.confirm(\'この HPX-Core から届いたものを、また保存するようにします。よろしいですか?\')">'
            . '<input type="hidden" name="action" value="corerelease"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="hub" value="' . h($hubId) . '">'
            . '<input type="hidden" name="old" value="' . h((string)$old) . '"><button type="submit">また使う</button></form></td></tr>';
    }
    echo '</table></div></details>';
}
// ---- 電池のグラフのポップアップ (表の電池の値を押すと開く) ----
echo '<dialog id="bdlg" class="bdlg"><div class="bdlgh"><b id="bdlgt">電池電圧の変化</b><button type="button" class="bdlgx" aria-label="閉じる">×</button></div><div id="bdlgb"></div></dialog>'
    . '<script>(function(){'
    . 'var dlg=document.getElementById("bdlg"),body=document.getElementById("bdlgb"),tt=document.getElementById("bdlgt"),cur="",base=' . json_encode('sensor.php?' . http_build_query(['hub' => $hubId])) . ';'
    . 'function load(key,bp){cur=key;body.innerHTML="<p class=\"muted\">読み込み中…</p>";'
    . 'fetch(base+"&batt="+encodeURIComponent(key)+"&bp="+bp,{credentials:"same-origin",cache:"no-store"}).then(function(r){'
    . 'if(r.redirected)throw "login";if(!r.ok)throw "ng";return r.text();}).then(function(t){if(cur!==key)return;body.innerHTML=t;if(window.hpxTipInit)window.hpxTipInit(body);})'
    . '.catch(function(e){body.innerHTML=e==="login"?"<p class=\"ng\">ログインが切れました。ページを開き直してください。</p>":"<p class=\"ng\">読み込めませんでした。電波の状態を確かめて、もう一度押してください。</p>";});}'
    . 'document.addEventListener("click",function(ev){var b=ev.target.closest(".bbtn");if(b){ev.preventDefault();if(dlg.showModal)dlg.showModal();else dlg.setAttribute("open","");var k=b.getAttribute("data-batt");tt.textContent=k==="vb"?"バッテリー電圧の変化":(k==="vpv"?"ソーラーパネル電圧の変化":"電池電圧の変化");load(k,0);return;}'
    . 'var a=ev.target.closest("#bdlgb a[data-bp]");if(a){ev.preventDefault();load(cur,a.getAttribute("data-bp"));}});'
    . 'dlg.querySelector(".bdlgx").addEventListener("click",function(){dlg.close();});'
    . 'dlg.addEventListener("click",function(ev){if(ev.target===dlg)dlg.close();});'
    . '})();</script>';
echo chart_tip_js() . '</body></html>';
