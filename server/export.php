<?php
// データ一括ダウンロード: 蜂場・巣箱・メモ・タスク・作業記録・センサの記録を、Excel で開ける CSV にして1つの ZIP で返す。
//   設定ページ(account.php)のボタンから POST で呼ぶ。見えるのは、蜂場ページなどで見られるものと同じ(共有された蜂場の分も入る)。
//   センサの記録は自分の HPX-Core の分だけ(ble.csv の全期間。重量は較正があれば kg も付ける)。
//     定時記録データ (既定) … センサページの CSV と同じ形 (保存間隔の区切りごとに必ず1行、無い時刻は日時だけ)。sensor=all なら 1件1行の全データ
//   電圧の記録 (2026-12-10): HPX-Core 本体の電池・12V バッテリー・パネル (reports-*.jsonl) は 電圧_<HPX-Core名>.csv、HPX-CAM の電池 (status.csv) は カメラ_<名前>.csv
//   写真は「写真も入れる」にしたときだけ(蜂場の写真と、メモの写真)。
//   HPX-CAM の写真は「HPX-CAM の写真も入れる」にしたときだけ (2026-12-10 TARO)。選んだ期間の分を、新しい日から合計 1GB まで
//     (CAM_EXPORT_MAX_BYTES、hpx_cam.php)。写真はすでに縮めてある JPEG なので、ZIP では縮めずにそのまま入れる (速さのため)。
//   形式 (2026-12-10 TARO): format=csv … CSV を ZIP にまとめる (既定)。format=xlsx … 1つの Excel ファイル (.xlsx) で、CSV 1つが1枚のシート
//     (hpx_xlsx.php)。写真も選んだときは、xlsx と写真フォルダを ZIP に入れる。
//   CSV は UTF-8 (BOM付き)。ZIP・xlsx はデータフォルダの tmp/ に作り、送ったら消す。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';
require_once __DIR__ . '/hpx_sensor_csv.php';   // 定時記録データ (read_ble・ble_wide_csv)
require_once __DIR__ . '/hpx_xlsx.php';         // Excel (.xlsx) にする

if (!is_post()) redirect('account.php#export');
@set_time_limit(300);

$site = site_load();
$memos = memos_load();
$works = works_load();
$team = team_on();

$tmpDir = data_dir() . '/tmp';
@mkdir($tmpDir, 0755, true);
foreach (glob($tmpDir . '/export_*') ?: [] as $old) if (filemtime($old) < $now - 3600) @unlink($old);   // 送りそこねた古いもの
$zipPath = $tmpDir . '/export_' . bin2hex(random_bytes(6)) . '.zip';
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) redirect('account.php#export', 'ダウンロードの準備ができませんでした。');

$xlsx = ($_POST['format'] ?? '') === 'xlsx';
$csvList = [];   // 作った CSV [[ファイル名, 一時ファイル], ...]。最後に ZIP に入れるか、Excel のシートにする

// CSV を1つ作って一時ファイルに書き、$csvList に足す
function csv_add(string $name, array $head, array $rows): void
{
    global $csvList, $tmpDir;
    $tmp = $tmpDir . '/export_' . bin2hex(random_bytes(6)) . '.csv';
    $fh = fopen($tmp, 'wb');
    fwrite($fh, "\xEF\xBB\xBF");   // Excel で文字化けしないように(UTF-8 の印)
    fputcsv($fh, $head);
    foreach ($rows as $r) fputcsv($fh, array_map(fn($v) => is_array($v) ? implode('・', array_map('strval', $v)) : (string)$v, $r));
    fclose($fh);
    $csvList[] = [$name, $tmp];
}
$dt = fn($ep) => !empty($ep) ? date('Y-m-d H:i', (int)$ep) : '';
$who = fn($uid) => (string)$uid !== '' ? user_name((string)$uid) : '';
$aname = fn(string $aid) => $aid === '' ? 'すべて' : (string)($site['apiaries'][$aid]['name'] ?? '(削除した蜂場)');
$hname = fn(string $hid) => $hid === '' ? '' : (string)($site['hives'][$hid]['name'] ?? '(削除した巣箱)');
$hubs = hpx_hubs();
$sensors = hpx_sensors(true);   // 削除したセンサも、過去の紐づけの名前として出す
$sname = fn(string $k) => isset($sensors[$k]) ? $sensors[$k]['hubName'] . ' / ' . $sensors[$k]['name'] : (isset($hubs[$k]) ? $hubs[$k]['name'] : $k);

// ---- 蜂場 ----
$rows = [];
foreach ($site['apiaries'] as $aid => $a) {
    $rows[] = array_merge([$a['name'] ?? '', $a['address'] ?? '', $a['map_q'] ?? '', isset($a['hive_count']) ? (int)$a['hive_count'] : '', count(hives_of($site, (string)$aid)),
        $a['owner'] ?? '', $a['note'] ?? '', array_map($sname, (array)($a['hubs'] ?? [])), array_map($sname, (array)($a['fences'] ?? [])),
        array_map($sname, (array)($a['ths'] ?? [])), $dt($a['created'] ?? 0), $dt($a['updated'] ?? 0)], $team ? [$who($a['_o'])] : [], [(string)$aid]);
}
csv_add('蜂場.csv', array_merge(['蜂場', '所在地住所', '緯度・経度', '巣箱数 (手入力)', '登録した巣箱', '地主・連絡先', '説明・備考', 'HPX-Core', '電柵',
    '温湿度 (蜂場)', '作成', '更新'], $team ? ['持ち主'] : [], ['蜂場ID']), $rows);

// ---- 巣箱 ----
$rows = [];
foreach ($site['hives'] as $hid => $x) {
    $al = hive_alert_conf($x);
    $rows[] = [$aname((string)($x['apiary'] ?? '')), $x['name'] ?? '', $x['state'] ?? '', $x['started'] ?? '', $x['queen'] ?? '', $x['box'] ?? '', $x['note'] ?? '',
        array_map($sname, (array)($x['sensors'] ?? [])),
        $al['w_up'] ?? '', $al['w_dn'] ?? '', $al['base'] ?? '', $al['base'] !== '' ? $al['base_h'] : '', $al['t_hi'] ?? '', $al['t_lo'] ?? '',
        $dt($x['created'] ?? 0), $dt($x['updated'] ?? 0), (string)$hid];
}
csv_add('巣箱.csv', ['蜂場', '巣箱', '状態', '群を入れた日', '女王', '巣箱 (種類・段数など)', '備考', 'センサ',
    '警報 重量 上限 (+kg)', '警報 重量 下限 (-kg)', '警報 重量 基準日', '警報 重量 基準の時 (時)', '警報 温度 上限 (℃)', '警報 温度 下限 (℃)', '作成', '更新', '巣箱ID'], $rows);

// ---- メモ ----
$rows = [];
$ms = $memos;
usort($ms, fn($x, $y) => [$x['date'] ?? '', $x['created'] ?? 0] <=> [$y['date'] ?? '', $y['created'] ?? 0]);
foreach ($ms as $m) {
    $iv = (array)($m['inspect'] ?? []);
    $mt = (array)($m['mite'] ?? []);
    $r = [$m['date'] ?? '', $m['time'] ?? '', $aname((string)($m['apiary'] ?? '')), $hname((string)($m['hive'] ?? '')), $m['type'] ?? ''];
    foreach (array_keys(M_INSPECT) as $k) $r[] = $iv[$k] ?? '';
    $r[] = $mt['method'] ?? '';
    $r[] = $mt['bees'] ?? '';
    $r[] = $mt['mites'] ?? '';
    $r[] = isset($mt['bees'], $mt['mites']) && $mt['bees'] > 0 ? number_format($mt['mites'] / $mt['bees'] * 100, 1, '.', '') : '';
    $fl = (array)($m['flower'] ?? []);
    array_push($r, $fl['plant'] ?? '', $fl['stage'] ?? '', $fl['visit'] ?? '');
    array_push($r, (array)($m['tags'] ?? []), $m['text'] ?? '', count((array)($m['photos'] ?? [])), $who($m['by'] ?? ''), $dt($m['created'] ?? 0), $dt($m['updated'] ?? 0), (string)($m['id'] ?? ''));
    $rows[] = $r;
}
csv_add('メモ.csv', array_merge(['日付', '時刻', '蜂場', '巣箱', '内容'], array_map(fn($it) => $it[0], array_values(M_INSPECT)),
    ['ダニ調査 方法', 'ダニ調査 検査ミツバチ数', 'ダニ調査 ダニ数', 'ダニ寄生率 (%)', '開花 植物', '開花 咲き具合', '開花 ミツバチの訪花', 'タグ', 'メモ', '写真の枚数', '記入者', '作成', '更新', 'メモID']), $rows);

// ---- タスク ----
$rows = [];
foreach (todo_sort($works['todos']) as $t) {
    $rows[] = [$t['due'] ?? '', $aname((string)($t['apiary'] ?? '')), $hname((string)($t['hive'] ?? '')), (array)($t['tags'] ?? []), $t['title'] ?? '', $t['note'] ?? '',
        !empty($t['done']) ? '完了' : '未完了', $dt($t['done_at'] ?? 0), !empty($t['notify']) ? '知らせる' : '', implode('・', array_map('user_name', todo_assignees($t))), $who($t['by'] ?? ''),
        $dt($t['created'] ?? 0), (string)($t['id'] ?? '')];
}
csv_add('タスク.csv', ['期限', '蜂場', '巣箱', 'タグ', 'やること', 'メモ', '状態', '完了日時', 'メール', '担当者', '記入者', '作成', 'タスクID'], $rows);

// ---- 作業記録 ----
$rows = [];
$ls = $works['logs'];
usort($ls, fn($x, $y) => [$x['date'] ?? '', $x['start'] ?? ''] <=> [$y['date'] ?? '', $y['start'] ?? '']);
foreach ($ls as $l) {
    $rows[] = [$l['date'] ?? '', $aname((string)($l['apiary'] ?? '')), $hname((string)($l['hive'] ?? '')), $l['type'] ?? '', $l['start'] ?? '', $l['end'] ?? '',
        (int)($l['minutes'] ?? 0), (int)($l['people'] ?? 1), (int)($l['minutes'] ?? 0) * (int)($l['people'] ?? 1), implode('・', array_map('user_name', log_workers($l))), isset($l['honey_kg']) ? (string)$l['honey_kg'] : '', $l['note'] ?? '', $who($l['by'] ?? ''), (string)($l['id'] ?? '')];
}
csv_add('作業記録.csv', ['日付', '蜂場', '巣箱', '作業', '開始', '終了', '時間 (分)', '人数', 'のべ時間 (分)', '担当者', '採蜜量 (kg)', 'メモ', '記入者', '作業記録ID'], $rows);

// ---- センサの記録(自分の HPX-Core ごとに、ble.csv の全期間。見出しを日本語にし、重量は kg も付ける) ----
$label = ['time' => '日時', 'epoch' => 'epoch', 'seq' => 'seq', 'temp_c' => '温度 (℃)', 'humidity_pct' => '湿度 (%)', 'battery_pct' => '電池 (%)', 'rssi_dbm' => '電波 (dBm)',
    'ts_known' => '時刻確定', 'sensor' => 'センサ名', 'mac' => 'MAC', 'kind' => '種類', 'raw' => '重量 (生の値)', 'spread' => '重量のばらつき', 'batt_v' => '電池 (V)',
    'fence_state' => '電柵', 'fence_events' => '電柵 検出の通算回数', 'fence_ago' => '電柵 検出からの秒数', 'temp2_c' => 'サーミスター温度 (℃)'];
$nSensorFiles = 0;
$sensorAll = ($_POST['sensor'] ?? '') === 'all';
$stepNote = [];   // 定時記録データの間隔 (はじめにお読みください 用)
foreach ($hubs as $hubId => $hb) {
    if ($hb['o'] !== $UID || !is_file($hb['dir'] . '/ble.csv')) continue;
    $hbName = preg_replace('#[\\\\/:*?"<>|]#u', '_', $hb['name']) ?: $hubId;
    if (!$sensorAll) {
        $bd = read_ble($hb['dir'] . '/ble.csv', 0);
        if (!$bd['th'] && !$bd['w'] && !$bd['fa']) continue;
        $step = ble_guess_step($bd);
        $st = json_decode((string)@file_get_contents($hb['dir'] . '/state.json'), true);
        [$head, $lines] = ble_wide_csv($bd, is_array($st['sensors'] ?? null) ? $st['sensors'] : [], cal_load((string)$hubId), $step,
            is_file($hb['dir'] . '/.retired') ? 0 : $now - 300, ble_link_names($UID, (string)$hubId, ble_macs($bd)));
        csv_add('センサ_' . $hbName . '.csv', $head, $lines);
        $stepNote[] = $hb['name'] . ' ' . BLE_STEPS[$step] . 'おき';
        $nSensorFiles++;
        continue;
    }
    $in = @fopen($hb['dir'] . '/ble.csv', 'rb');
    $hd = $in ? fgetcsv($in) : false;
    if (!is_array($hd)) { if ($in) fclose($in); continue; }
    $col = array_flip($hd);
    $cal = cal_load((string)$hubId);
    $tmp = $tmpDir . '/export_' . bin2hex(random_bytes(6)) . '.csv';
    $out = fopen($tmp, 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    $head = [];
    foreach ($hd as $k) {
        $head[] = $label[$k] ?? $k;
        if ($k === 'raw') $head[] = '重量 (kg)';
    }
    fputcsv($out, $head);
    while (($r = fgetcsv($in)) !== false) {
        if (count($r) < count($hd)) continue;
        $line = [];
        foreach ($hd as $i => $k) {
            $v = (string)$r[$i];
            if ($k === 'kind') $v = ['th' => '温湿度', 'w' => '重量', 'fa' => '電柵アラート'][$v] ?? $v;
            if ($k === 'fence_state' && $v !== '') $v = (int)$v === 0 ? '正常' : '異常';
            $line[] = $v;
            if ($k === 'raw') {
                $kg = is_numeric($v) ? to_kg((int)$v, $cal[(string)($r[$col['mac'] ?? -1] ?? '')] ?? null) : null;
                $line[] = $kg === null ? '' : number_format($kg, 2, '.', '');
            }
        }
        fputcsv($out, $line);
    }
    fclose($in);
    fclose($out);
    $csvList[] = ['センサ_' . $hbName . '.csv', $tmp];
    $nSensorFiles++;
}

// ---- 電圧の記録 (2026-12-10 TARO): HPX-Core 本体の電池・12V バッテリー・パネル (状態の履歴 reports-*.jsonl)、HPX-CAM の電池 (status.csv) ----
$voltFiles = [];
foreach ($hubs as $hubId => $hb) {
    if ($hb['o'] !== $UID || !($vc = core_volt_csv($hb['dir']))) continue;
    $fn = '電圧_' . (preg_replace('#[\\\\/:*?"<>|]#u', '_', $hb['name']) ?: $hubId) . '.csv';
    csv_add($fn, $vc[0], $vc[1]);
    $voltFiles[] = $fn;
}
foreach (glob(cams_dir($UID) . '/*/cam.json') ?: [] as $cj) {
    $cid = basename(dirname($cj));
    if (!cam_id_ok($cid) || !($cc = cam_status_csv(dirname($cj)))) continue;
    $fn = 'カメラ_' . (preg_replace('#[\\\\/:*?"<>|]#u', '_', cam_name(cam_load($UID, $cid), $cid)) ?: $cid) . '_' . substr($cid, -4) . '.csv';
    csv_add($fn, $cc[0], $cc[1]);
    $voltFiles[] = $fn;
}

// ---- 写真(選んだときだけ) ----
if (!empty($_POST['photos'])) {
    foreach ($site['apiaries'] as $aid => $a) {
        $ext = (string)($a['photo'] ?? '');
        $p = site_dir_of((string)$a['_o']) . '/photos/' . $aid . '.' . $ext;
        if ($ext !== '' && preg_match('/^[a-z]+$/', $ext) && is_file($p)) $zip->addFile($p, '写真/蜂場_' . preg_replace('#[\\\\/:*?"<>|]#u', '_', (string)$a['name']) . '_' . $aid . '.' . $ext);
    }
    foreach ($memos as $m) {
        foreach (array_values((array)($m['photos'] ?? [])) as $i => $nm) {
            $p = site_dir_of((string)$m['_o']) . '/memo_photos/' . $nm . '.jpg';
            if (preg_match('/^[0-9a-f]+_[0-9a-f]+$/', (string)$nm) && is_file($p)) $zip->addFile($p, '写真/メモ_' . ($m['date'] ?? '') . '_' . ($m['id'] ?? '') . '_' . ($i + 1) . '.jpg');
        }
    }
}

// ---- HPX-CAM の写真(選んだときだけ、2026-12-10 TARO) ----
$camNote = '';
if (!empty($_POST['cam_photos'])) {
    $camPer = (int)($_POST['cam_days'] ?? CAM_EXPORT_DEFAULT);
    if (!isset(CAM_EXPORT_PERIODS[$camPer])) $camPer = CAM_EXPORT_DEFAULT;
    $camN = 0; $camB = 0; $camCut = ''; $camFirst = ''; $camLast = '';
    foreach (cam_export_days($UID, $camPer, $now) as [$folder, $d, $files]) {
        $b = 0;
        foreach ($files as $f) $b += (int)@filesize($f);
        if ($camB + $b > CAM_EXPORT_MAX_BYTES) { $camCut = $d; break; }   // 上限を超える日から前は入れない
        foreach ($files as $f) $zip->addFile($f, 'カメラの写真/' . $folder . '/' . $d . '/' . basename($f));
        $camN += count($files); $camB += $b;
        $camLast = $camLast === '' ? $d : max($camLast, $d);
        $camFirst = $camFirst === '' ? $d : min($camFirst, $d);
    }
    $ymd = fn(string $d) => substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2);
    $camNote = $camN > 0
        ? '・カメラの写真フォルダに、HPX-CAM の写真 ' . $camN . ' 枚 (' . $ymd($camFirst) . ' 〜 ' . $ymd($camLast) . '、約 ' . max(1, (int)round($camB / 1048576)) . 'MB) が入っています。カメラ名_ID下4けた/日付/時刻.jpg です。'
            . ($camCut !== '' ? '1回に入れられるのは 1GB までなので、' . $ymd($camCut) . ' 以前の写真は入れていません。' : '') . "\r\n"
        : "・HPX-CAM の写真は、選んだ期間 (" . CAM_EXPORT_PERIODS[$camPer] . ") にありませんでした。\r\n";
}
if (method_exists($zip, 'setCompressionIndex')) for ($i = 0; $i < $zip->numFiles; $i++) $zip->setCompressionIndex($i, ZipArchive::CM_STORE);   // ここまでは写真だけ。JPEG は縮まないのでそのまま入れる

$readme = BRAND_NAME . " データ一括ダウンロード\r\n"
    . '作成: ' . date('Y-m-d H:i', $now) . ' / ' . (string)($ME['email'] ?? '') . "\r\n\r\n"
    . ($xlsx ? "・Excel ファイル (.xlsx) です。下の「〇〇.csv」は、同じ名前のシートです。1枚に入りきらない記録は「名前 (2)」のシートに続きます。\r\n"
        : "・CSV は Excel でそのまま開けます (UTF-8)。\r\n")
    . "・蜂場・巣箱・メモ・タスク・作業記録は、蜂場ページなどで見られるもの (チームで共有された蜂場の分も含む) です。\r\n"
    . "・センサ_<HPX-Core名>.csv は、自分の HPX-Core の全期間の記録です。重量 (kg) は較正を入れたセンサだけ出ます。センサ1台にかかる重さなので、巣箱の重さは重量センサ1台なら2倍 (巣箱全体の重さを送ってくる BroodMinder はそのまま)、2台なら合計にしてください。\r\n"
    . ($sensorAll ? "・センサの記録は「全データ」です。入れ直した時や「今すぐ記録」の分も含め、1件1行です。\r\n"
        : "・センサの記録は「定時記録データ」です。保存間隔の区切りごとに必ず1行で、記録が無い時刻は日時だけ書いて値は空です (" . implode('、', $stepNote) . ")。見出しの次の行は紐づけた巣箱・蜂場で、途中で付け替えたセンサは紐づけ先ごとに列を分けています。\r\n")
    . "・電圧_<HPX-Core名>.csv は、HPX-Core 本体の電池 (電池版・LTE-M 版)、12V バッテリーとソーラーパネル (電圧チェック版・ソーラー版) の電圧の記録です。HPX-Core から届くたびに1行です。電圧を送らない HPX-Core の分はありません。\r\n"
    . "・カメラ_<カメラ名>.csv は、HPX-CAM の電池電圧・電波・ケース内の温度の記録です。写真が届くたびに1行です (2026-12-01 からの記録)。\r\n"
    . (!empty($_POST['photos']) ? "・写真フォルダに、蜂場の写真とメモの写真が入っています。\r\n" : '')
    . $camNote;
$base = 'hpx_data_' . date('Ymd_Hi', $now);
$xlsxPath = '';
if ($xlsx) {
    // Excel: 最初のシートに「はじめにお読みください」、そのあと CSV を1つずつシートに
    $xlsxPath = $tmpDir . '/export_' . bin2hex(random_bytes(6)) . '.xlsx';
    $ok = xlsx_from_csvs($xlsxPath, $csvList, 'はじめにお読みください', explode("\r\n", rtrim($readme)), $tmpDir);
    foreach ($csvList as [, $t]) @unlink($t);
    if (!$ok) { $zip->close(); @unlink($zipPath); @unlink($xlsxPath); redirect('account.php#export', 'Excel ファイルを作れませんでした。'); }
    if ($zip->numFiles > 0) $zip->addFile($xlsxPath, $base . '.xlsx');   // 写真があるときだけ ZIP に入れる
} else {
    foreach ($csvList as [$nm, $t]) $zip->addFile($t, $nm);
    $zip->addFromString('はじめにお読みください.txt', "\xEF\xBB\xBF" . $readme);
}
$nInZip = $zip->numFiles;
$zip->close();
foreach ($csvList as [, $t]) @unlink($t);

// Excel で写真が無いときは xlsx をそのまま送る。それ以外は ZIP
$single = $xlsx && $nInZip === 0;
$send = $single ? $xlsxPath : $zipPath;
header('Content-Type: ' . ($single ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/zip'));
dl_mark_user($UID);   // ダウンロードした日 (お知らせ用、hpx_dl_remind.php)
header('Content-Disposition: attachment; filename="' . $base . ($single ? '.xlsx' : '.zip') . '"');
header('Content-Length: ' . filesize($send));
header('Cache-Control: no-store');
readfile($send);
@unlink($zipPath);
if ($xlsxPath !== '') @unlink($xlsxPath);
