<?php
// センサの引っ越し (2026-12-18 TARO): ある HPX-Core に登録したセンサを、まとめて別の HPX-Core へ移す。
//   センサは BLE の電波を流しているだけなので、センサ本体は何も変えない。移す先の Core に登録し、元の Core から削除すればよい。
//   その登録・削除を、HPX-Core の管理画面で1台ずつしなくてすむように、サーバーから Core へ頼む (HPX-Core v1.61 から)。
//
//   流れ (センサページの「センサを別の HPX-Core へ移す」で、センサにチェックを入れ、移す先を選んで「移す」):
//     1. 移す先の Core へ「このセンサを登録して」(名前・重量センサの較正つき) を頼む。
//        頼みごとは、Core がふだんの送信をしたときのサーバーの返事 (receive.php) に入れて渡す。
//        Core は本体に入れ、すぐもう1回送って、登録しているセンサの一覧 (ble_sensors) で入れたことを知らせる → added
//     2. 移す先の Core から、そのセンサの記録が初めて届いたら (その記録の時刻 = switched):
//        - 風袋引き・差し引く重さ・較正 (weight_cal.json)、温湿度の補正 (th_cal.json) を元の Core から写す
//        - 蜂場・巣箱の紐づけ (site.json) を「元の Core/MAC」から「移す先の Core/MAC」に付け替え、つながりの履歴 (links.json) にその時刻で書く
//          → 巣箱・蜂場のグラフは、その時刻までは元の Core の記録、その時刻からは移す先の記録になり、途切れも二重もない
//        - 元の Core から届く、そのセンサのこの時刻より後の記録は保存しない (二重にならないように)
//     3. 元の Core へ「このセンサを削除して」を頼む。一覧から消えたら終わり → done
//   移す先に記録が届くまでは、元の Core から削除しない (電波が届かなかったときにセンサの記録がなくならないように)。
//   それまでは「やめる」で取り消せる (移す先に登録した分は削除を頼む)。
//
//   hubs/sensor_moves.json: {"moves": {id: {mac, name, from, to, t, added?, pre?, switched?, deleted?, done?, cancel?, err?, err_t?}}}
//   終わったもの・取り消したものは 30 日たったら消す。
declare(strict_types=1);
require_once __DIR__ . '/hpx_auth.php';

const SMOVE_MIN_BUILD = 161;          // サーバーからの頼みごとを受け取れる HPX-Core の版 (FW_BUILD)
const SMOVE_KEEP_S = 30 * 86400;      // 終わった引っ越しを一覧に残す日数
const SMOVE_NO_DATA_S = 3 * 3600;     // 移す先に登録してから、この時間記録が届かなければ「届いていない」と出す

function smove_path(string $hubsDir): string { return $hubsDir . '/sensor_moves.json'; }

function smove_list(string $hubsDir): array
{
    $v = json_load(smove_path($hubsDir));
    return is_array($v['moves'] ?? null) ? $v['moves'] : [];
}

// まだ終わっていない (取り消しを含む) 引っ越しか
function smove_active(array $m): bool { return empty($m['done']); }

// 状態の文 (センサページの表)
function smove_status(array $m, int $now): string
{
    if (!empty($m['done'])) return !empty($m['cancel']) ? '取り消しました' : '移し終わりました';
    if (!empty($m['cancel'])) return '取り消し中 (移す先の HPX-Core から削除を待っています)';
    if (!empty($m['switched'])) return '移す先に届きました。元の HPX-Core から削除を待っています';
    if (!empty($m['added'])) {
        return $now - (int)$m['added'] > SMOVE_NO_DATA_S
            ? '移す先の HPX-Core に登録しましたが、センサの記録が届いていません (電波が届かないかもしれません)'
            : '移す先の HPX-Core に登録しました。センサの記録が届くのを待っています';
    }
    return '移す先の HPX-Core が次に送信するのを待っています';
}

// HPX-Core が登録しているセンサ (state.json の sensors のうち削除していないもの) の MAC
function smove_core_macs(array $st): array
{
    $out = [];
    foreach ((is_array($st['sensors'] ?? null) ? $st['sensors'] : []) as $mac => $s) if (is_array($s) && (string)$mac !== '' && empty($s['removed'])) $out[(string)$mac] = $s;
    return $out;
}

// 引っ越しを始める。うまくいけば ''、だめならわけ
function smove_create(string $hubsDir, string $from, array $macs, string $to, int $now): string
{
    if (!preg_match('/^[0-9A-F]{12}$/', $from) || !preg_match('/^[0-9A-F]{12}$/', $to)) return '機器の番号が正しくありません。';
    if ($from === $to) return '移す先には、別の HPX-Core を選んでください。';
    $sf = json_load($hubsDir . '/' . $from . '/state.json');
    $stt = json_load($hubsDir . '/' . $to . '/state.json');
    if (!$sf) return '元の HPX-Core が見つかりません。';
    if (!$stt) return '移す先の HPX-Core が見つかりません。';
    if (is_file($hubsDir . '/' . $to . '/.retired')) return '移す先の HPX-Core はアカウントから外しています。';
    $old = fn(array $st) => (int)($st['build'] ?? 0) < SMOVE_MIN_BUILD;
    $ver = fn(array $st) => (string)($st['fw'] ?? '') !== '' ? (string)$st['fw'] : '古い版';
    if ($old($sf)) return '元の HPX-Core のファームが ' . $ver($sf) . ' です。v1.61 以上にしてから移してください (自動更新か、管理画面のファームの更新で)。';
    if ($old($stt)) return '移す先の HPX-Core のファームが ' . $ver($stt) . ' です。v1.61 以上にしてから移してください (自動更新か、管理画面のファームの更新で)。';
    $macs = array_values(array_unique(array_map(fn($m) => strtoupper(trim((string)$m)), $macs)));
    if (!$macs) return '移すセンサにチェックを入れてください。';
    $have = smove_core_macs($sf);
    foreach ($macs as $m) {
        if (!preg_match('/^[0-9A-F]{2}(:[0-9A-F]{2}){5}$/', $m) || !isset($have[$m])) return '元の HPX-Core に登録されていないセンサが入っています。ページを開き直してください。';
    }
    $err = '';
    $ok = json_update(smove_path($hubsDir), function (array $v) use ($from, $to, $macs, $have, $stt, $now, &$err) {
        $list = is_array($v['moves'] ?? null) ? $v['moves'] : [];
        $toMacs = smove_core_macs($stt);
        $adding = 0;
        foreach ($list as $m) {
            if (!smove_active($m) || !empty($m['cancel'])) continue;
            if (in_array((string)$m['mac'], $macs, true)) { $err = 'すでに移している途中のセンサが入っています (' . $m['mac'] . ')。'; return $v; }
            if ((string)$m['to'] === $to && empty($m['switched'])) $adding++;
        }
        $max = (int)($stt['ble_max'] ?? 32) ?: 32;
        $new = count(array_filter($macs, fn($m) => !isset($toMacs[$m])));
        if (count($toMacs) + $adding + $new > $max) { $err = '移す先の HPX-Core に登録できるのは ' . $max . ' 台までです。移す台数を減らすか、移す先の不要なセンサを削除してください。'; return $v; }
        foreach ($macs as $m) {
            $id = bin2hex(random_bytes(6));
            $e = ['mac' => $m, 'name' => (string)($have[$m]['name'] ?? ''), 'from' => $from, 'to' => $to, 't' => $now];
            if (isset($toMacs[$m])) $e += ['added' => $now, 'pre' => 1];   // 移す先にもう登録してあった (取り消しても削除しない)
            $list[$id] = $e;
        }
        $v['moves'] = $list;
        return $v;
    });
    if (!$ok) return '保存できませんでした(データフォルダに書き込めません)。';
    return $err;
}

// 取り消す (移す先に記録が届く前だけ)
function smove_cancel(string $hubsDir, string $id, int $now): string
{
    $err = '';
    $ok = json_update(smove_path($hubsDir), function (array $v) use ($id, $now, &$err) {
        $m = $v['moves'][$id] ?? null;
        if (!is_array($m) || !smove_active($m)) { $err = 'その引っ越しは見つかりません。ページを開き直してください。'; return $v; }
        if (!empty($m['switched'])) { $err = 'もう移す先に記録が届いているので取り消せません。元へ戻すときは、移す先の HPX-Core からもう一度移してください。'; return $v; }
        if (!empty($m['cancel'])) return $v;
        $m['cancel'] = $now;
        // 移す先にまだ何も頼んでいない (登録を知らせてこない)・もともと登録してあったなら、そのまま終わり
        if (!empty($m['pre'])) $m['done'] = $now;
        $v['moves'][$id] = $m;
        return $v;
    });
    if (!$ok) return '保存できませんでした(データフォルダに書き込めません)。';
    return $err;
}

// 元の Core で、このあと保存しない記録: MAC => この時刻から (receive.php)
function smove_cut(string $hubsDir, string $core): array
{
    $out = [];
    foreach (smove_list($hubsDir) as $m) {
        if ((string)($m['from'] ?? '') !== $core || empty($m['switched'])) continue;
        $mac = (string)$m['mac'];
        $out[$mac] = isset($out[$mac]) ? min($out[$mac], (int)$m['switched']) : (int)$m['switched'];
    }
    return $out;
}

// 元の Core で、記録が途切れたお知らせを出さないセンサ (移している途中)
function smove_leaving(string $hubsDir, string $core): array
{
    $out = [];
    foreach (smove_list($hubsDir) as $m) if (smove_active($m) && empty($m['cancel']) && (string)($m['from'] ?? '') === $core && !empty($m['switched'])) $out[(string)$m['mac']] = 1;
    return $out;
}

// 重量センサの較正 (サーバーの weight_cal.json の値) を、Core へ渡す形にする。較正が無い・BroodMinder なら []
function smove_wcal_for_core(array $c): array
{
    if (!isset($c['per_kg'], $c['zero']) || !is_numeric($c['per_kg']) || (float)$c['per_kg'] == 0.0 || !empty($c['full_hive'])) return [];
    if (($c['src'] ?? '') !== 'HPX-core') return [];   // BroodMinder (機器の中で較正済み) などは渡さない
    $o = ['z' => (int)round((float)$c['zero']), 'k' => round((float)$c['per_kg'], 3), 'c' => !empty($c['common']) ? 1 : 0];
    if (empty($c['common']) && isset($c['cal_raw'], $c['cal_g'])) { $o['r'] = (int)$c['cal_raw']; $o['g'] = (int)round((float)$c['cal_g']); }
    $ts = strtotime((string)($c['updated'] ?? '')) ?: 0;
    $o['t'] = $ts;
    return $o;
}

// receive.php から (Core のフォルダのロックを持ったまま呼ぶ):
//   Core の報告で、頼んだことが済んだか確かめ、まだのことを返事に入れる頼みごととして返す。
//   $reg: 今回届いた登録センサの一覧 (MAC の配列、届かなかったら null)、$xerr: Core が知らせてきた、頼みごとをできなかったわけ
//   返り値: 返事に足す配列 (頼みごとが無ければ [])
function smove_core_ops(string $hubsDir, string $core, int $build, ?array $reg, string $xerr, int $now): array
{
    if (!is_file(smove_path($hubsDir))) return [];
    $ops = [];
    json_update(smove_path($hubsDir), function (array $v) use ($hubsDir, $core, $build, $reg, $xerr, $now, &$ops) {
        $list = is_array($v['moves'] ?? null) ? $v['moves'] : [];
        $errs = [];   // MAC => わけ
        foreach (preg_split('/;/', $xerr) ?: [] as $e) {
            if (preg_match('/^([0-9A-F]{2}(?::[0-9A-F]{2}){5})=(.{1,80})$/u', trim($e), $mm)) $errs[$mm[1]] = $mm[2];
        }
        $calCache = [];
        // 終わって 30 日たったものは消す
        $list = array_filter($list, fn($m) => is_array($m) && (empty($m['done']) || $now - (int)$m['done'] <= SMOVE_KEEP_S));
        foreach ($list as $id => &$m) {
            if (!empty($m['done'])) continue;
            $mac = (string)$m['mac'];
            $isTo = (string)$m['to'] === $core;
            $isFrom = (string)$m['from'] === $core;
            if (!$isTo && !$isFrom) continue;
            if (isset($errs[$mac])) { $m['err'] = $errs[$mac]; $m['err_t'] = $now; }
            $in = $reg !== null ? in_array($mac, $reg, true) : null;
            if ($isTo && !empty($m['cancel'])) {
                // 取り消し: 移す先から削除してもらう
                if ($in === false) { $m['done'] = $now; continue; }
                $ops[] = ['a' => 'del', 'm' => $mac];
            } elseif ($isTo && empty($m['switched'])) {
                if ($in === true && empty($m['added'])) { $m['added'] = $now; unset($m['err'], $m['err_t']); }
                if (empty($m['added'])) {
                    $op = ['a' => 'add', 'm' => $mac, 'n' => (string)$m['name']];
                    $from = (string)$m['from'];
                    $calCache[$from] ??= json_load($hubsDir . '/' . $from . '/weight_cal.json');
                    $w = smove_wcal_for_core(is_array($calCache[$from][$mac] ?? null) ? $calCache[$from][$mac] : []);
                    if ($w) $op['w'] = $w;
                    $ops[] = $op;
                }
            } elseif ($isFrom && !empty($m['switched']) && empty($m['cancel'])) {
                if ($in === false) { $m['deleted'] = $now; $m['done'] = $now; unset($m['err'], $m['err_t']); continue; }
                $ops[] = ['a' => 'del', 'm' => $mac];
            }
        }
        unset($m);
        $v['moves'] = $list;
        return $v;
    });
    if (!$ops || $build < SMOVE_MIN_BUILD) return [];
    // Core が読みやすいように、平らなキーで返す (HPX-Core の cfgStr・cfgNum で読む)
    $out = ['hpx_ops' => 1, 'xcnt' => count($ops)];
    foreach (array_values($ops) as $i => $op) {
        $out['xa' . $i] = $op['a'];
        $out['xm' . $i] = $op['m'];
        if ($op['a'] !== 'add') continue;
        $out['xn' . $i] = $op['n'];
        if (!empty($op['w'])) {
            $out['xz' . $i] = $op['w']['z'];
            $out['xk' . $i] = $op['w']['k'];
            $out['xc' . $i] = $op['w']['c'];
            $out['xt' . $i] = $op['w']['t'];
            if (isset($op['w']['r'])) { $out['xr' . $i] = $op['w']['r']; $out['xg' . $i] = $op['w']['g']; }
        }
    }
    return $out;
}

// 配列の中の、ちょうど $old と同じ文字列を $new にする (キーは変えない)
function smove_replace_exact($v, string $old, string $new)
{
    if (is_string($v)) return $v === $old ? $new : $v;
    if (!is_array($v)) return $v;
    foreach ($v as $k => $x) $v[$k] = smove_replace_exact($x, $old, $new);
    return $v;
}

// receive.php から (移す先の Core のフォルダのロックを持ったまま呼ぶ):
//   移す先の Core に、移しているセンサの記録が初めて届いた → 付け替える。$first: MAC => 今回届いた一番古い記録の時刻
function smove_on_records(string $owner, string $hubsDir, string $core, array $first, int $now): void
{
    if (!$first || !is_file(smove_path($hubsDir))) return;
    $sw = [];   // 付け替えるもの: [from, mac, 時刻]
    json_update(smove_path($hubsDir), function (array $v) use ($core, $first, $now, &$sw) {
        foreach ((is_array($v['moves'] ?? null) ? $v['moves'] : []) as $id => $m) {
            if (!is_array($m) || !smove_active($m) || !empty($m['cancel']) || !empty($m['switched']) || (string)$m['to'] !== $core) continue;
            $mac = (string)$m['mac'];
            if (!isset($first[$mac])) continue;
            $t = min((int)$first[$mac], $now);
            $v['moves'][$id]['switched'] = $t;
            $v['moves'][$id]['added'] ??= $now;
            $sw[] = [(string)$m['from'], $mac, $t];
        }
        return $v;
    });
    if (!$sw) return;
    $nd = $hubsDir . '/' . $core;
    // 付け替える前のつながりを、まず履歴に入れておく (履歴にまだ無いと、元の Core の記録が巣箱のグラフから消えるので)
    $tMin = min(array_column($sw, 2));
    if ($owner !== '' && function_exists('link_log_sync')) link_log_sync($owner, $tMin - 1);
    foreach ($sw as [$from, $mac, $t]) {
        $od = $hubsDir . '/' . $from;
        // 風袋引き・差し引く重さ・較正、温湿度の補正を写す (移す先にもう値があっても、元の Core のものを使う)
        foreach (['weight_cal.json', 'th_cal.json'] as $f) {
            $a = json_load($od . '/' . $f);
            if (!isset($a[$mac])) continue;
            $b = json_load($nd . '/' . $f);
            $b[$mac] = $a[$mac];
            json_save($nd . '/' . $f, $b);
        }
        // 蜂場・巣箱の紐づけを付け替える
        if ($owner !== '' && is_file(account_site_dir($owner) . '/site.json'))
            json_update(account_site_dir($owner) . '/site.json', fn(array $v) => smove_replace_exact($v, $from . '/' . $mac, $core . '/' . $mac));
    }
    // つながりの履歴に、移す先に記録が届いた時刻で書く (巣箱のグラフがその時刻で切り替わる)
    if ($owner !== '' && function_exists('link_log_sync')) link_log_sync($owner, $tMin);
}
