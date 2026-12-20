<?php
// 巣箱の警報: 巣箱ごとに決めた温度の上限・下限と、基準日からの重量の増減を見て、超えたらメールで知らせる。
//   設定は巣箱(site.json の hives の alert)に持つ: t_hi・t_lo(℃)、base(基準日 Y-m-d)、base_h(基準の時 0〜23、無ければ 0)、w_up・w_dn(kg)。空の項目は見ない。
//   重量は「基準日時から24時間」の中の同時刻の値と今の値の差 (2026-12-18 TARO)。
//   例: 基準が 12/10 14時なら、今が 15:20 の記録は 12/10 15:20、今が 9:20 の記録は 12/11 9:20 にいちばん近い記録(前後1時間半まで)と比べる。
//   「超えました」を送ったら、同じ巣箱の同じセンサは24時間送らない (HA_MUTE_S、2026-12-20 TARO)。
//   hpx_cron.php(15分ごとなど)が check_hive_alerts() を呼ぶ。巣箱ページは hive_weight_base() で増減を表示する。
//   ログインしていなくても動くように、データはアカウントのフォルダから直接読む(hpx_auth.php だけを使う)。
declare(strict_types=1);
require_once __DIR__ . '/hpx_auth.php';

const HA_BASE_TOL = 5400;     // 基準日の同時刻の記録を探す幅(前後この秒数まで)
const HA_STALE_S = 7200;      // これより古い記録しかなければ警報を見ない(受信できていないことは別に知らせる)
const HA_T_HYST = 0.5;        // 温度が戻ったとみなす幅(上限 - 0.5℃ を下回ったら戻った、など)
const HA_W_HYST = 0.2;        // 重量の警報を解く幅(kg)
const HA_MUTE_S = 86400;      // 「超えました」を送ったら、同じ巣箱の同じセンサ (温度は温湿度計ごと、重量は巣箱ごと) はこの秒数送らない (2026-12-20 TARO)
//   止めている間に超えたときは送らずに覚えておき (状態 on の値 2)、止める時間が終わってもまだ超えていればそのとき送る。
//   「温度が戻りました」は、送った「超えました」(on の値 true) のあとに1回だけ送る。止めている間に超えて戻ったときは送らない

// 巣箱の警報の設定。数として正しいものだけを残す
function hive_alert_conf(array $hv): array
{
    $a = is_array($hv['alert'] ?? null) ? $hv['alert'] : [];
    $num = fn($k) => isset($a[$k]) && is_numeric($a[$k]) ? (float)$a[$k] : null;
    $base = (string)($a['base'] ?? '');
    $bh = isset($a['base_h']) && is_numeric($a['base_h']) ? (int)$a['base_h'] : 0;
    return ['t_hi' => $num('t_hi'), 't_lo' => $num('t_lo'), 'base' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $base) ? $base : '',
        'base_h' => $bh >= 0 && $bh <= 23 ? $bh : 0, 'w_up' => $num('w_up'), 'w_dn' => $num('w_dn')];
}

// 今の記録の時刻 $ep に当たる、基準 (基準日の base_h 時から24時間) の中の同時刻。
//   時刻が base_h 時より前なら基準日の翌日、base_h 時から後なら基準日の同時刻
function hive_base_at(array $conf, int $ep): int
{
    $d = (int)date('G', $ep) >= $conf['base_h'] ? $conf['base'] : date('Y-m-d', strtotime($conf['base'] . ' +1 day'));
    return (int)strtotime($d . ' ' . date('H:i:s', $ep));
}

// 基準の表し方。例: "12月10日 14時から24時間" ($fmt は日付の書き方)
function hive_base_label(array $conf, string $fmt = 'n月j日'): string
{
    return date($fmt, strtotime($conf['base'])) . ' ' . $conf['base_h'] . '時から24時間';
}

// 巣箱の重さ: 重量センサが1台なら巣箱の片側に置く使い方 (巣箱の半分の重さがかかる) なので、センサの値の2倍。
//   2台以上なら (巣箱の両側に1台ずつなど、全体の重さがセンサにかかる) センサの値の合計 (BroodMinder は半分にしてから)。どれかのセンサの値が無ければ null
const HW_PAIR_S = 600;        // 2台以上のとき、同じ時刻の記録とみなす幅(前後この秒数まで)
//   $full: センサごとの「巣箱全体の重さが届く重量計か」(BroodMinder。w_full_place) の配列 ($kgs と同じ順)。bool なら全部同じ
//   計算のきまり (2026-12-05 TARO):
//     1台:  ふつうの重量センサ (HPX-W など、巣箱の片側) は値の2倍。BroodMinder (W5 も W4 なども巣箱全体の重さを送る) は値のまま
//     2台以上: ふつうの重量センサは値のまま、BroodMinder は値の半分にして、合計する (W5 2台なら平均、W5 + HPX-W なら W5 の半分 + HPX-W)
function hive_w_factor(int $n, bool $full): float
{
    return $n <= 1 ? ($full ? 1.0 : 2.0) : ($full ? 0.5 : 1.0);
}
function hive_w_fulls($full, int $n): array
{
    return is_array($full) ? array_values(array_map('boolval', $full)) + array_fill(0, $n, false) : array_fill(0, $n, (bool)$full);
}
function hive_kg(array $kgs, $full = false): ?float
{
    if (!$kgs || in_array(null, $kgs, true)) return null;
    $kgs = array_values($kgs);
    $fl = hive_w_fulls($full, count($kgs));
    $sum = 0.0;
    foreach ($kgs as $i => $v) $sum += hive_w_factor(count($kgs), $fl[$i]) * (float)$v;
    return $sum;
}
// 巣箱の重さの出し方の説明
function hive_weight_how(int $n, bool $full = false): string
{
    return $n <= 1 ? ($full ? '巣箱全体を量る重量センサ1台の値' : '重量センサ1台の値の2倍') : '重量センサ' . $n . '台の合計';
}
// 巣箱に紐づいた重量センサの較正の一覧から、「巣箱全体を量る1台だけ」か (2倍にしない) を返す
function hive_full_single(array $cals): bool
{
    return count($cals) === 1 && w_full_place(reset($cals));
}
// 較正の一覧から、センサごとの「巣箱全体の重さが届く重量計か」の配列
function hive_full_list(array $cals): array
{
    return array_map(fn($c) => w_full_place(is_array($c) ? $c : null), array_values($cals));
}
// センサごとの重さの記録 [[[epoch, kg], ...], ...] (それぞれ古い順) から、巣箱の重さの記録 [[epoch, kg], ...] を作る。
//   1台なら2倍。2台以上なら、1台目の記録の時刻に、ほかのセンサのいちばん近い記録 (前後 HW_PAIR_S 秒まで) を足す。どれかが無い時刻は出さない
function hive_kg_series(array $series, $full = false): array
{
    $series = array_values($series);
    if (!$series) return [];
    $nS = count($series);
    $fac = array_map(fn($f) => hive_w_factor($nS, $f), hive_w_fulls($full, $nS));
    if ($nS === 1) return array_map(fn($p) => [$p[0], $fac[0] * $p[1]], $series[0]);
    $out = [];
    $idx = array_fill(0, count($series), 0);
    foreach ($series[0] as $p) {
        $t = $p[0];
        $sum = $fac[0] * $p[1];
        for ($s = 1; $s < count($series); $s++) {
            $r = $series[$s];
            $n = count($r);
            if ($n === 0) return [];
            $i = $idx[$s];
            while ($i + 1 < $n && abs($r[$i + 1][0] - $t) <= abs($r[$i][0] - $t)) $i++;
            $idx[$s] = $i;
            if (abs($r[$i][0] - $t) > HW_PAIR_S) continue 2;
            $sum += $fac[$s] * $r[$i][1];
        }
        $out[] = [$t, $sum];
    }
    return $out;
}

// 紐づけの期間つきの巣箱の重さの記録 (2026-11-29、link_periods)。センサを外したり付け替えたりしても、その巣箱にあった間の記録で重さを出す。
//   $items: [['pts' => [[epoch, kg], ...], 'cal' => 較正 (較正していなければ null), 'per' => [[から, まで], ...]], ...]
//   時刻ごとに、その時つながっていた重量センサだけで巣箱の重さを出す (1台なら2倍 (巣箱全体を量る重量計ならそのまま)、2台以上なら合計)。
//   その時つながっていたセンサに較正していないものがあれば、その間は出さない
function hive_kg_series_periods(array $items): array
{
    $bs = [];
    foreach ($items as $it) foreach ($it['per'] as [$a, $b]) { $bs[$a] = 1; $bs[$b] = 1; }
    $bs = array_keys($bs);
    sort($bs);
    $out = [];
    for ($i = 0; $i + 1 < count($bs); $i++) {
        [$a, $b] = [$bs[$i], $bs[$i + 1]];
        $act = array_values(array_filter($items, function ($it) use ($a, $b) {
            foreach ($it['per'] as [$x, $y]) if ($x <= $a && $b <= $y) return true;
            return false;
        }));
        if (!$act || in_array(null, array_column($act, 'cal'), true)) continue;
        $ser = array_map(fn($it) => array_values(array_filter($it['pts'], fn($p) => $p[0] >= $a && $p[0] < $b)), $act);
        foreach (hive_kg_series($ser, hive_full_list(array_column($act, 'cal'))) as $p) $out[] = $p;
    }
    return $out;
}

function ha_kg(int $raw, ?array $c): ?float
{
    if (!$c || !isset($c['zero'], $c['per_kg']) || (float)$c['per_kg'] == 0.0) return null;
    return ($raw - (float)$c['zero']) / (float)$c['per_kg'] - (float)($c['offset_kg'] ?? 0);
}

// ble.csv を1回読んで、mac ごとの最新の記録([epoch, 値]。温湿度計は温度、重量は生の値)と、
// $at に挙げた [mac, epoch] にいちばん近い重量の記録を返す
function ha_scan(string $hubDir, array $at = []): array
{
    $out = ['latest' => [], 'at' => []];
    $fh = @fopen($hubDir . '/ble.csv', 'rb');
    if (!$fh) return $out;
    $hd = fgetcsv($fh);
    $col = is_array($hd) ? array_flip($hd) : [];
    if (!isset($col['epoch'], $col['mac'], $col['kind'])) { fclose($fh); return $out; }
    $best = [];
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) < count($hd)) continue;
        $ep = (int)$r[$col['epoch']];
        $mac = (string)$r[$col['mac']];
        $kind = (string)$r[$col['kind']];
        if ($ep <= 0 || $kind === 'fa') continue;
        $v = $kind === 'w' ? ($r[$col['raw'] ?? -1] ?? '') : ($r[$col['temp_c'] ?? -1] ?? '');
        if ($kind !== 'w' && is_numeric($r[$col['temp2_c'] ?? -1] ?? '')) $v = $r[$col['temp2_c']];   // HPX-TH はサーミスターの温度で見る
        if (!is_numeric($v)) continue;
        if ($kind !== 'w') $v = (float)$v + th_temp_corr($hubDir, $mac, !is_numeric($r[$col['temp2_c'] ?? -1] ?? '') && !is_numeric($r[$col['batt_v'] ?? -1] ?? ''));   // 機種ごとの補正(Inkbird・HPX-TH)と温湿度計ごとの補正
        if (!isset($out['latest'][$mac]) || $ep >= $out['latest'][$mac][0]) $out['latest'][$mac] = [$ep, $kind === 'w' ? (int)$v : (float)$v];
        if ($kind !== 'w') continue;
        foreach ($at as $key => [$m, $t]) {
            if ($m !== $mac || abs($ep - $t) > HA_BASE_TOL) continue;
            if (!isset($best[$key]) || abs($ep - $t) < abs($best[$key][0] - $t)) $best[$key] = [$ep, (int)$v];
        }
    }
    fclose($fh);
    $out['at'] = $best;
    return $out;
}

// 巣箱の重さ (hive_kg) の、基準 (基準日時から24時間) の同時刻からの増減。[[key, 出し方の説明, kg(今), base_kg, diff, epoch(今の記録), base_epoch]] (1つだけ)
//   基準日の記録が無いときは base_kg・diff が null。基準日が無い、または今の重さを出せない (較正していないセンサがあるなど) ときは空
function hive_weight_base(string $owner, array $hv): array
{
    $conf = hive_alert_conf($hv);
    if ($conf['base'] === '') return [];
    $byHub = [];
    foreach ((array)($hv['sensors'] ?? []) as $k) {
        [$hub, $mac] = array_pad(explode('/', (string)$k, 2), 2, '');
        if ($hub !== '' && $mac !== '') $byHub[$hub][] = $mac;
    }
    $kgs = []; $bkgs = []; $eps = []; $beps = []; $cals = [];
    foreach ($byHub as $hub => $macs) {
        $dir = account_hubs_dir($owner) . '/' . $hub;
        $st = json_load($dir . '/state.json');
        $macs = array_values(array_filter($macs, fn($m) => ($st['sensors'][$m]['kind'] ?? '') === 'w' && empty($st['sensors'][$m]['removed'])));   // 削除したセンサは数えない
        if (!$macs) continue;
        $cal = json_load($dir . '/weight_cal.json');
        $now = ha_scan($dir);   // まず今の記録を見て、その時刻から基準日の同時刻を決める
        $at = [];
        foreach ($macs as $m) {
            if (!isset($now['latest'][$m])) continue;
            $at[$m] = [$m, hive_base_at($conf, (int)$now['latest'][$m][0])];
        }
        $base = $at ? ha_scan($dir, $at)['at'] : [];
        foreach ($macs as $m) {
            $l = $now['latest'][$m] ?? null;
            $cals[] = is_array($cal[$m] ?? null) ? $cal[$m] : [];
            $kgs[] = $l ? ha_kg((int)$l[1], $cal[$m] ?? null) : null;
            $b = $base[$m] ?? null;
            $bkgs[] = $b ? ha_kg($b[1], $cal[$m] ?? null) : null;
            $eps[] = $l ? (int)$l[0] : 0;
            $beps[] = $b ? (int)$b[0] : (int)($at[$m][1] ?? 0);
        }
    }
    $full = hive_full_list($cals);
    $kg = hive_kg($kgs, $full);
    if ($kg === null) return [];
    $bkg = hive_kg($bkgs, $full);
    return [['hive', hive_weight_how(count($kgs), hive_full_single($cals)), $kg, $bkg, $bkg !== null ? $kg - $bkg : null, min($eps), min($beps)]];
}

// すべてのアカウントの巣箱の警報を見て、超えた・戻ったときにメールを送る(hpx_cron.php から)
//   状態はアカウントの site/hive_alert_state.json に、巣箱と項目ごと (温度は温湿度計ごと) に持つ。設定を変えたらその巣箱の状態は初めから
function check_hive_alerts(int $now): void
{
    if (!users_exist()) return;
    foreach (users_all() as $uid => $u) {
        $uid = (string)$uid;
        if (($u['status'] ?? '') !== 'active' || !is_uid($uid)) continue;
        $siteDir = account_site_dir($uid);
        $site = json_load($siteDir . '/site.json');
        $statePath = $siteDir . '/hive_alert_state.json';
        $state = json_load($statePath);
        $newState = [];
        foreach ((is_array($site['hives'] ?? null) ? $site['hives'] : []) as $hid => $hv) {
            $hid = (string)$hid;
            if (!is_array($hv)) continue;
            $conf = hive_alert_conf($hv);
            if ($conf['t_hi'] === null && $conf['t_lo'] === null && ($conf['base'] === '' || ($conf['w_up'] === null && $conf['w_dn'] === null))) continue;
            // base_h が 0 (前からの設定と同じ見方) のときは、前の状態をそのまま使えるように sig に入れない
            $sig = md5(json_encode($conf['base_h'] === 0 ? array_diff_key($conf, ['base_h' => 0]) : $conf));
            $old = ($state[$hid]['sig'] ?? '') === $sig ? (array)($state[$hid]['on'] ?? []) : [];
            $on = [];
            // 止める時間 (センサごとの「この時刻まで送らない」)。設定を変えても続ける
            $mute = array_filter((array)($state[$hid]['mute'] ?? []), fn($u) => is_numeric($u) && (int)$u > $now);
            $where = (string)($site['apiaries'][$hv['apiary'] ?? '']['name'] ?? '') . ' / ' . (string)($hv['name'] ?? '');
            $url = site_url('hive.php?' . http_build_query(['a' => (string)($hv['apiary'] ?? ''), 'h' => $hid]));
            // 温度(温湿度計ごとの最新の記録)
            if ($conf['t_hi'] !== null || $conf['t_lo'] !== null) {
                $byHub = [];
                foreach ((array)($hv['sensors'] ?? []) as $k) {
                    [$hub, $mac] = array_pad(explode('/', (string)$k, 2), 2, '');
                    if ($hub !== '' && $mac !== '') $byHub[$hub][] = $mac;
                }
                foreach ($byHub as $hub => $macs) {
                    $dir = account_hubs_dir($uid) . '/' . $hub;
                    $st = json_load($dir . '/state.json');
                    $scan = null;
                    foreach ($macs as $m) {
                        if (($st['sensors'][$m]['kind'] ?? 'th') !== 'th' || !empty($st['sensors'][$m]['removed'])) continue;
                        $scan ??= ha_scan($dir);
                        $l = $scan['latest'][$m] ?? null;
                        $key = $hub . '/' . $m;
                        $nm = (string)(($st['sensors'][$m]['name'] ?? '') !== '' ? $st['sensors'][$m]['name'] : $m);
                        if (!$l || $now - $l[0] > HA_STALE_S) {   // 記録が古いときは今の状態を保つ
                            foreach (['t_hi', 't_lo'] as $t) if (!empty($old[$t . '|' . $key])) $on[$t . '|' . $key] = $old[$t . '|' . $key];
                            continue;
                        }
                        $v = (float)$l[1];
                        $tx = number_format($v, 1) . '℃';
                        foreach ([['t_hi', '上限', fn($x, $h) => $x > $h, fn($x, $h) => $x < $h - HA_T_HYST],
                                  ['t_lo', '下限', fn($x, $h) => $x < $h, fn($x, $h) => $x > $h + HA_T_HYST]] as [$t, $lb, $over, $back]) {
                            if ($conf[$t] === null) continue;
                            $id = $t . '|' . $key;
                            $mk = 't|' . $key;
                            $was = !empty($old[$id]);
                            $silent = $was && $old[$id] !== true;   // 止めている間に超えて、まだ送っていない
                            if ((!$was || ($silent && !$back($v, $conf[$t]))) && ($was || $over($v, $conf[$t])) && (int)($mute[$mk] ?? 0) > $now) {
                                $on[$id] = 2;   // 止めている間なので送らない
                            } elseif ((!$was && $over($v, $conf[$t])) || ($silent && !$back($v, $conf[$t]))) {
                                $on[$id] = true;
                                $mute[$mk] = $now + HA_MUTE_S;
                                hpx_alert_queue("【HPX】$where の温度が{$lb}を" . ($t === 't_hi' ? '超えました' : '下回りました') . " ($tx)",
                                    "巣箱の温度が、設定した{$lb}温度 (" . $conf[$t] . "℃) を" . ($t === 't_hi' ? '超えました' : '下回りました') . "。\n\n"
                                    . "巣箱: $where\nセンサ: $nm\n温度: $tx (" . date('Y-m-d H:i', $l[0]) . ")\n\n"
                                    . "このセンサの温度のアラートは、このあと24時間は送りません (戻ったときのお知らせは1回送ります)。\n\n$url\n");
                            } elseif ($was && $back($v, $conf[$t])) {
                                if (!$silent) hpx_alert_queue("【HPX】$where の温度が戻りました ($tx)",
                                    "巣箱の温度が、設定した{$lb}温度 (" . $conf[$t] . "℃) の内側に戻りました。\n\n"
                                    . "巣箱: $where\nセンサ: $nm\n温度: $tx (" . date('Y-m-d H:i', $l[0]) . ")\n\n$url\n");
                            } elseif ($was) {
                                $on[$id] = $old[$id];
                            }
                        }
                    }
                }
            }
            // 重量(基準日時から24時間の中の同時刻からの増減)。戻ったときのメールは出さず、内側に戻ったら次に超えたときにまた知らせる
            if ($conf['base'] !== '' && ($conf['w_up'] !== null || $conf['w_dn'] !== null)) {
                foreach (hive_weight_base($uid, $hv) as [$key, $nm, $kg, $bkg, $diff, $ep, $bep]) {
                    if ($diff === null || $now - $ep > HA_STALE_S) {
                        foreach (['w_up', 'w_dn'] as $t) if (!empty($old[$t . '|' . $key])) $on[$t . '|' . $key] = $old[$t . '|' . $key];
                        continue;
                    }
                    foreach ([['w_up', '増えました', $conf['w_up'] !== null && $diff >= $conf['w_up'], $conf['w_up'] !== null && $diff < $conf['w_up'] - HA_W_HYST],
                              ['w_dn', '減りました', $conf['w_dn'] !== null && $diff <= -$conf['w_dn'], $conf['w_dn'] !== null && $diff > -$conf['w_dn'] + HA_W_HYST]] as [$t, $verb, $over, $back]) {
                        if ($conf[$t] === null) continue;
                        $id = $t . '|' . $key;
                        $mk = 'w|' . $key;
                        $was = !empty($old[$id]);
                        $silent = $was && $old[$id] !== true;   // 止めている間に超えて、まだ送っていない
                        $d = ($diff >= 0 ? '+' : '') . number_format($diff, 2) . 'kg';
                        if (((!$was && $over) || ($silent && !$back)) && (int)($mute[$mk] ?? 0) > $now) {
                            $on[$id] = 2;   // 止めている間なので送らない
                        } elseif ((!$was && $over) || ($silent && !$back)) {
                            $on[$id] = true;
                            $mute[$mk] = $now + HA_MUTE_S;
                            hpx_alert_queue("【HPX】$where の重量が基準から{$verb} ($d)",
                                "巣箱の重量が、基準 (" . hive_base_label($conf, 'n/j') . ") の同時刻から設定した値 ("
                                . ($t === 'w_up' ? '+' : '-') . $conf[$t] . "kg) を超えて{$verb}。\n\n"
                                . "巣箱: $where\n重量: $nm\n基準の同時刻: " . number_format((float)$bkg, 2) . "kg (" . date('Y-m-d H:i', $bep) . ")\n"
                                . "今: " . number_format($kg, 2) . "kg (" . date('Y-m-d H:i', $ep) . ")\n増減: $d\n\n"
                                . "この巣箱の重量のアラートは、このあと24時間は送りません。\n\n$url\n");
                        } elseif ($was && !$back) {
                            $on[$id] = $old[$id];
                        }
                    }
                }
            }
            $newState[$hid] = ['sig' => $sig, 'on' => $on] + ($mute ? ['mute' => $mute] : []);
            // 送り先は巣箱ごと: 持ち主と、その蜂場を見られるチームの人
            hpx_alert_flush($siteDir, apiary_alert_to($uid, [(string)($hv['apiary'] ?? '')], 'hive'));
        }
        json_save($statePath, $newState);
    }
}
