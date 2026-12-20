<?php
// 巣箱ページ: 上の蜂場のボタンで蜂場を、その下の四角い巣箱のボタンで巣箱を切り替えて、1つの巣箱を表示する。
//   巣箱ごとに温度・湿度・重量のグラフを出す(巣箱を切り替えてもグラフの位置は変わらない)。
//   HPX-Core と電柵アラートの状態は蜂場ページの「蜂場詳細」に出す。
//   温湿度センサと重量センサは巣箱に紐づける(1台のセンサは1つの巣箱にだけ)。
//   チームに共有された蜂場の巣箱も出す。巣箱の追加・変更・削除は、蜂場の持ち主とチーム管理者だけ。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';

$site = site_load();
$sensors = hpx_sensors();
$sensorsAll = hpx_sensors(true);   // グラフ用: HPX-Core で削除したセンサも、前にこの巣箱にあった間の記録を出す
$hubs = hpx_hubs();

$aid = (string)($_GET['a'] ?? $_POST['a'] ?? '');
// QRコードから開いたとき (hive.php?h=巣箱id だけ) は、その巣箱の蜂場を選ぶ
if ($aid === '' && isset($site['hives'][(string)($_GET['h'] ?? '')])) $aid = (string)$site['hives'][(string)$_GET['h']]['apiary'];
if (!isset($site['apiaries'][$aid])) $aid = (string)(array_key_first($site['apiaries']) ?? '');
$per = (int)($_GET['p'] ?? S_PERIOD_DEFAULT);
if (!array_key_exists($per, S_PERIODS)) $per = S_PERIOD_DEFAULT;
// 表示する巣箱(h)。'new' は巣箱の追加。指定が無いか違う蜂場のものなら、その蜂場の最初の巣箱
$hives = $aid !== '' ? hives_of($site, $aid) : [];
$hsel = (string)($_GET['h'] ?? '');
if ($hsel !== 'new' && !isset($hives[$hsel])) $hsel = (string)(array_key_first($hives) ?? 'new');
$selfUrl = fn(array $ch = [], string $anchor = '') => 'hive.php?' . http_build_query(array_merge(['a' => $aid, 'h' => $hsel, 'p' => $per], $ch)) . ($anchor !== '' ? '#' . $anchor : '');

if (is_post()) {
    $act = (string)($_POST['act'] ?? '');
    if ($act === 'hive_save') {
        $id = (string)($_POST['id'] ?? '');
        $name = str_in('name', 40);
        $to = (string)($_POST['apiary'] ?? '');
        if ($name === '' || !isset($site['apiaries'][$to])) redirect($selfUrl(), '巣箱の名前と蜂場を入れてください。');
        if ($id !== '' && !isset($site['hives'][$id])) redirect($selfUrl());
        // 巣箱を変えられるのは蜂場の持ち主とチーム管理者。ほかの人の蜂場へは移せない(巣箱は蜂場の持ち主のフォルダにある)
        $owner = apiary_owner($site, $to);
        if (!apiary_can_edit($site, $to) || ($id !== '' && (!apiary_can_edit($site, (string)$site['hives'][$id]['apiary']) || $site['hives'][$id]['_o'] !== $owner))) {
            redirect($selfUrl(), '巣箱を変えられるのは、蜂場の持ち主とチーム管理者だけです (ほかの人の蜂場へは移せません)。');
        }
        site_use($owner);
        // 選べるのは、移す先の蜂場の HPX-Core に登録されたセンサだけ。前からこの巣箱に紐づいているものは、そのまま残せる
        $apHubs = array_map('strval', (array)($site['apiaries'][$to]['hubs'] ?? []));
        $before = $id !== '' ? array_map('strval', (array)($site['hives'][$id]['sensors'] ?? [])) : [];
        $sel = array_values(array_filter((array)($_POST['sensors'] ?? []), fn($v) => in_array($sensors[(string)$v]['kind'] ?? '', ['th', 'w'], true) && $sensors[(string)$v]['o'] === $owner
            && (in_array((string)$sensors[(string)$v]['hub'], $apHubs, true) || in_array((string)$v, $before, true))));
        $state = (string)($_POST['state'] ?? '');
        if (!in_array($state, S_HIVE_STATES, true) && $state !== (string)($site['hives'][$id]['state'] ?? '')) $state = '';   // 外した状態も、前から付いていればそのまま
        $newId = $id !== '' ? $id : new_id();
        site_update('site', function (array $s) use ($newId, $name, $to, $sel, $state) {
            $s['hives'] = is_array($s['hives'] ?? null) ? $s['hives'] : [];
            foreach ($s['hives'] as $hid => &$x) {
                if ($hid !== $newId) $x['sensors'] = array_values(array_diff((array)($x['sensors'] ?? []), $sel));
            }
            unset($x);
            // 蜂場の温湿度センサ (蜂場の気温・湿度) に選ばれていたものは、蜂場から外す (1台は1か所にだけ)
            foreach ((array)($s['apiaries'] ?? []) as $aid => $a) {
                if (is_array($a) && isset($a['ths'])) $s['apiaries'][$aid]['ths'] = array_values(array_diff((array)$a['ths'], $sel));
            }
            $old = $s['hives'][$newId] ?? ['created' => time()];
            // 並び順は巣箱ボタンの「⇅ 並び替え」で決める。新しい巣箱と、別の蜂場へ移した巣箱は、その蜂場の最後に
            $order = (int)($old['order'] ?? 0);
            if (!isset($s['hives'][$newId]) || (string)($old['apiary'] ?? '') !== $to) {
                $os = array_map(fn($x) => (int)($x['order'] ?? 0), array_filter($s['hives'], fn($x, $k) => is_array($x) && (string)($x['apiary'] ?? '') === $to && (string)$k !== $newId, ARRAY_FILTER_USE_BOTH));
                $order = $os ? max($os) + 1 : 0;
            }
            $s['hives'][$newId] = array_merge($old, [
                'apiary' => $to, 'name' => $name, 'state' => $state, 'started' => date_in('started'),
                'queen' => str_in('queen', 200), 'box' => str_in('box', 200), 'note' => str_in('note'),
                'order' => $order, 'sensors' => $sel, 'updated' => time(),
            ]);
            return $s;
        });
        redirect('hive.php?' . http_build_query(['a' => $to, 'h' => $newId, 'p' => $per]), '巣箱「' . $name . '」を保存しました。');
    }
    // アラート設定(温度の上限・下限、基準日と重量の増減)。空の項目は見ない
    if ($act === 'alert_save') {
        $id = (string)($_POST['id'] ?? '');
        if (!isset($site['hives'][$id])) redirect($selfUrl());
        if (!apiary_can_edit($site, (string)$site['hives'][$id]['apiary'])) redirect($selfUrl(), 'アラートを設定できるのは、蜂場の持ち主とチーム管理者だけです。');
        $num = function (string $k, float $lo, float $hi): ?float {
            $v = trim(str_replace(',', '.', (string)($_POST[$k] ?? '')));
            return is_numeric($v) && (float)$v >= $lo && (float)$v <= $hi ? round((float)$v, 2) : null;
        };
        $al = ['t_hi' => $num('t_hi', -30, 80), 't_lo' => $num('t_lo', -30, 80), 'base' => date_in('base'),
            'base_h' => min(23, max(0, (int)($_POST['base_h'] ?? 0))),
            'w_up' => $num('w_up', 0.1, 200), 'w_dn' => $num('w_dn', 0.1, 200)];
        if ($al['t_hi'] !== null && $al['t_lo'] !== null && $al['t_lo'] >= $al['t_hi']) redirect($selfUrl([], 'alert'), '下限温度は上限温度より低くしてください。');
        // 「同じ蜂場の他の巣箱も同じ設定にする」にチェックがあれば、同じ蜂場の巣箱すべてに同じ設定を入れる
        $all = !empty($_POST['all_hives']);
        $ap = (string)$site['hives'][$id]['apiary'];
        site_use($site['hives'][$id]['_o']);
        $n = 0;
        site_update('site', function (array $s) use ($id, $al, $all, $ap, &$n) {
            $al = array_filter($al, fn($v) => $v !== null && $v !== '');
            foreach ($s['hives'] as $k => &$x) {
                if ((string)$k !== $id && !($all && (string)($x['apiary'] ?? '') === $ap)) continue;
                $x['alert'] = $al;
                $n++;
            }
            unset($x);
            return $s;
        });
        redirect($selfUrl([], 'h-' . $id), $all && $n > 1 ? 'アラート設定を、この蜂場の巣箱 ' . $n . ' 箱すべてに保存しました。' : 'アラート設定を保存しました。');
    }
    // 「要注意」マークの切り替え (押すたびに付ける・外す)。巣箱を見られる人 (チームのメンバーも) が切り替えられる
    if ($act === 'watch_toggle') {
        $id = (string)($_POST['id'] ?? '');
        if (!isset($site['hives'][$id])) redirect($selfUrl());
        $on = empty($site['hives'][$id]['watch']);
        site_use($site['hives'][$id]['_o']);
        site_update('site', function (array $s) use ($id, $on) {
            if (!isset($s['hives'][$id])) return $s;
            if ($on) $s['hives'][$id]['watch'] = true; else unset($s['hives'][$id]['watch']);
            return $s;
        });
        redirect($selfUrl());
    }
    // 巣箱ボタンの「並び替え」: この蜂場の巣箱の id を左上から順に。巣箱の order を 0, 1, 2… に付け直す (チームの人にも同じ順で見える)
    if ($act === 'hive_order') {
        if (!apiary_can_edit($site, $aid)) redirect($selfUrl(), '巣箱の並び順を変えられるのは、蜂場の持ち主とチーム管理者だけです。');
        $ids = array_values(array_unique(array_filter(explode(',', (string)($_POST['ids'] ?? '')), fn($x) => isset($hives[$x]))));
        if (!$ids) redirect($selfUrl());
        $ids = array_merge($ids, array_values(array_diff(array_map('strval', array_keys($hives)), $ids)));   // 送られてこなかった巣箱は後ろに
        site_use(apiary_owner($site, $aid));
        site_update('site', function (array $s) use ($ids) {
            foreach ($ids as $i => $hid) if (isset($s['hives'][$hid]) && is_array($s['hives'][$hid])) $s['hives'][$hid]['order'] = $i;
            return $s;
        });
        redirect($selfUrl(), '巣箱の並び順を保存しました。');
    }
    if ($act === 'hive_delete') {
        $id = (string)($_POST['id'] ?? '');
        if (!isset($site['hives'][$id])) redirect($selfUrl());
        if (!apiary_can_edit($site, (string)$site['hives'][$id]['apiary'])) redirect($selfUrl(), '巣箱を削除できるのは、蜂場の持ち主とチーム管理者だけです。');
        site_use($site['hives'][$id]['_o']);
        $name = (string)$site['hives'][$id]['name'];
        site_update('site', function (array $s) use ($id) { unset($s['hives'][$id]); return $s; });
        redirect($selfUrl(['h' => '']), '巣箱「' . $name . '」を削除しました (メモと作業記録は残っています)。');
    }
    redirect($selfUrl());
}

function hive_form(array $hv, string $id, string $aid, array $site, array $sensors): string
{
    // 選べる蜂場とセンサは、その蜂場の持ち主のもので、自分が変えられる蜂場だけ
    $own = (string)$site['apiaries'][$aid]['_o'];
    $site = site_of_owner($site, $own);
    $site['apiaries'] = array_filter($site['apiaries'], fn($a) => in_array($a['_r'], ['owner', 'admin'], true));
    $sensors = array_filter($sensors, fn($sn) => $sn['o'] === $own);
    $owner = [];
    foreach ($site['hives'] as $hid => $x) foreach ((array)($x['sensors'] ?? []) as $v) $owner[$v] = $hid;
    $apTh = [];   // 蜂場の温湿度センサ (蜂場の気温・湿度) に選ばれているもの
    foreach ($site['apiaries'] as $x => $a) foreach ((array)($a['ths'] ?? []) as $v) $apTh[$v] = (string)$a['name'];
    $o = '<form method="post" class="form" data-cf>' . csrf_field() . '<input type="hidden" name="act" value="hive_save"><input type="hidden" name="id" value="' . h($id) . '">'
        . '<div class="grid2"><p><label>巣箱の名前 (必須)</label><input type="text" name="name" maxlength="40" required value="' . h((string)($hv['name'] ?? '')) . '"></p>'
        . '<p><label>蜂場</label><select name="apiary">';
    foreach ($site['apiaries'] as $x => $a) $o .= '<option value="' . h($x) . '" data-hubs="' . h(json_encode(array_values(array_map('strval', (array)($a['hubs'] ?? []))))) . '"'
        . ((($hv['apiary'] ?? $aid) === $x) ? ' selected' : '') . '>' . h((string)$a['name']) . '</option>';
    $o .= '</select></p><p><label>状態</label><select name="state"><option value="">-</option>';
    $sts = S_HIVE_STATES;
    if (($hv['state'] ?? '') !== '' && !in_array($hv['state'], $sts, true)) $sts[] = (string)$hv['state'];
    foreach ($sts as $st) $o .= '<option' . (($hv['state'] ?? '') === $st ? ' selected' : '') . '>' . h($st) . '</option>';
    $o .= '</select></p><p><label>群を入れた日</label><input type="date" name="started" value="' . h((string)($hv['started'] ?? '')) . '"></p></div>'
        . '<div class="grid2"><p><label>女王 (生まれ年・マーク・由来など)</label><input type="text" name="queen" value="' . h((string)($hv['queen'] ?? '')) . '"></p>'
        . '<p><label>巣箱 (種類・段数・巣枠の数など)</label><input type="text" name="box" value="' . h((string)($hv['box'] ?? '')) . '"></p></div>'
        . '<p><label>備考</label><textarea name="note">' . h((string)($hv['note'] ?? '')) . '</textarea></p>'
        . '<p><label>この蜂場のCoreに登録されたセンサ一覧</label>';
    $list = array_filter($sensors, fn($s) => $s['kind'] === 'th' || $s['kind'] === 'w');
    // 並び順 (2026-12-18 TARO要望): 種別 (温湿度 → 重量)、同じ種別の中はセンサ名の順 (数字は数の大きさで比べる)
    uasort($list, fn($x, $y) => (($x['kind'] === 'w') <=> ($y['kind'] === 'w')) ?: strnatcasecmp((string)$x['name'], (string)$y['name']));
    // 選んだ蜂場の HPX-Core のセンサだけを出す (core_filter_js)。JavaScript が動かないときは全部出る (保存のときにサーバーで確かめる)
    $o .= '<span class="muted cf-none">' . ($list ? 'この蜂場の HPX-Core に登録されたセンサがありません。蜂場の情報で「この蜂場の HPX-Core」を選ぶと、その HPX-Core のセンサが出ます。'
        : 'センサはまだ登録されていません (HPX-Core の管理画面で登録します)。') . '</span>';
    $mine = array_map('strval', (array)($hv['sensors'] ?? []));
    // 表示 (2026-12-20 TARO要望): 温湿度センサ・重量センサのグループに分け、センサ名の後ろは HPX-Core 名と今の巣箱名だけ
    $grp = '';
    foreach ($list as $k => $s) {
        $k = (string)$k;
        if ($s['retired'] && !in_array($k, $mine, true)) continue;   // アカウントから外した HPX-Core のセンサは、今この巣箱に付いているときだけ出す
        if ($s['kind'] !== $grp) {
            $o .= ($grp !== '' ? '</span>' : '') . '<span data-cfh style="display:block;margin:.4em 0 .2em"><b>' . ($s['kind'] === 'w' ? '重量センサ' : '温湿度センサ') . '</b>';
            $grp = $s['kind'];
        }
        $where = isset($owner[$k]) ? (string)($site['hives'][$owner[$k]]['name'] ?? '')
            : (isset($apTh[$k]) ? $apTh[$k] . ' (蜂場)' : '');
        $o .= '<span class="cf" style="display:block" data-hub="' . h($s['hub']) . '"' . (in_array($k, $mine, true) ? ' data-keep="1"' : '') . '>'
            . '<input type="checkbox" name="sensors[]" value="' . h($k) . '"' . (in_array($k, $mine, true) ? ' checked' : '') . '> '
            . h($s['name']) . ' <span class="muted">' . h($s['hubName']) . ($s['retired'] ? ' (外した)' : '') . ($where !== '' ? ' / ' . h($where) : '') . '</span>'
            . ' <span class="ng cf-x" style="display:none">(この蜂場の HPX-Core のセンサではありません。チェックを外して保存すると、もう選べません)</span>'
            . '</span>';
    }
    if ($grp !== '') $o .= '</span>';
    return $o . '</p><p><button type="submit">保存</button></p></form>' . core_filter_js();
}

// 「要注意」ボタン (QR コードのマークの左)。押すたびに付ける・外す。付いているときは赤
function watch_button(array $hv, string $hid): string
{
    $on = !empty($hv['watch']);
    return '<form method="post" class="inl wtf">' . csrf_field() . '<input type="hidden" name="act" value="watch_toggle"><input type="hidden" name="id" value="' . h($hid) . '">'
        . '<button type="submit" class="wtb' . ($on ? ' on' : '') . '" aria-pressed="' . ($on ? 'true' : 'false') . '" title="' . ($on ? '押すと「要注意」を外します' : '押すと「要注意」の印を付けます') . '">'
        . '<span aria-hidden="true">⚠</span>要注意</button></form>';
}

// QR コードのマークと、押すと出るメニュー (この巣箱の PNG、この蜂場・すべての蜂場の巣箱の印刷用 PDF)。
// QR コードの中身は memo.php?qr=巣箱id の URL (その巣箱の内検メモを書く欄が開く)。ログインしていなければ、ログインのあとで開く
function qr_menu(array $site, string $aid, string $hid): string
{
    $item = function (string $id) use ($site): array {
        $hv = $site['hives'][$id];
        return ['name' => (string)$hv['name'], 'apiary' => (string)($site['apiaries'][$hv['apiary']]['name'] ?? ''), 'url' => site_url('memo.php?qr=' . $id)];
    };
    $here = []; $all = [];
    foreach ($site['apiaries'] as $x => $a) {
        foreach (hives_of($site, (string)$x) as $id => $hv) {
            $all[] = $item((string)$id);
            if ($x === $aid) $here[] = $item((string)$id);
        }
    }
    $me = $item($hid);
    $j = fn($v) => h(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $multi = count($site['apiaries']) > 1;
    return '<details class="qrm"><summary title="QRコード">'
        . '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M3 3h8v8H3zm2 2v4h4V5zm8-2h8v8h-8zm2 2v4h4V5zM3 13h8v8H3zm2 2v4h4v-4zm1-9h2v2H6zm10 0h2v2h-2zM6 16h2v2H6zm7-3h2v2h-2zm2 2h2v2h-2zm-2 2h2v2h-2zm4 0h2v2h-2zm2-2h2v2h-2zm0 4h2v2h-2zm-4 0h2v2h-2zm2-6h2v2h-2z"/></svg>'
        . '<span>QR</span></summary><div class="qrp">'
        . '<p class="qrt">巣箱に貼る QR コード</p>'
        . '<p class="muted" style="margin:.2em 0 .5em">スマホのカメラで読むと、この巣箱の内検メモを書く画面が開きます (ログインが必要です)。ラベルは 50mm 角です。</p>'
        . '<img class="qrimg" alt="この巣箱のQRコード" data-h="' . $j($me) . '">'
        . '<p><button type="button" data-qr="png" data-h="' . $j($me) . '">この巣箱の PNG</button></p>'
        . '<p style="margin:.6em 0 .2em"><b>印刷用 PDF</b> <span class="muted">(A4 に 15 枚)</span></p>'
        . '<p><button type="button" data-qr="pdf" data-f="' . h('QR_' . preg_replace('#[\\\\/:*?"<>|\s]+#u', '_', (string)$site['apiaries'][$aid]['name']) . '.pdf') . '" data-h="' . $j($here) . '">この蜂場の巣箱 (' . count($here) . ')</button></p>'
        . ($multi ? '<p><button type="button" data-qr="pdf" data-f="QR_all.pdf" data-h="' . $j($all) . '">すべての蜂場の巣箱 (' . count($all) . ')</button></p>' : '')
        . '<p class="muted" style="font-size:.8em;margin:.6em 0 0">屋外に貼るときは、耐水・屋外用のラベル用紙に印刷するか、上から透明の防水テープやラミネートで覆うと長持ちします。</p>'
        . '</div></details>';
}

page_head('巣箱 - ' . S_TITLE, 'hive.php');
echo '<style>.qrrow{display:flex;align-items:flex-start;gap:8px}.qrrow .per{flex:1}'
    . '.qrm{position:relative;margin:0}.qrm>summary{list-style:none;display:flex;align-items:center;gap:3px;padding:2px 8px;border:1px solid #bbc;border-radius:4px;background:#fff;color:#234;font-size:.85em}'
    . '.qrm>summary::-webkit-details-marker{display:none}.qrm[open]>summary{background:#234;color:#fff}.qrm>summary svg{background:none;border:0;width:22px;height:22px}'
    . '.qrp{position:absolute;right:0;top:calc(100% + 4px);z-index:20;width:260px;background:#fff;border:1px solid #bbc;border-radius:6px;padding:10px 12px;box-shadow:0 3px 12px rgba(0,0,0,.18)}'
    . '.qrp p{margin:.3em 0}.qrp .qrt{font-weight:bold;margin-top:0}.qrp button{width:100%}.qrimg{display:block;width:150px;height:150px;margin:0 auto 4px;border:1px solid #ddd}'
    // 「要注意」ボタンと、要注意の巣箱のボタン (枠と巣箱名を赤。選んでいるときは赤の地に白い字)
    . '.wtf{margin:0}button.wtb,button.wtb:hover{display:flex;align-items:center;gap:3px;padding:2px 8px;min-height:28px;border:1px solid #bbc;border-radius:4px;background:#fff;color:#234;font-size:.85em}'
    . '.wtb span{font-size:1.1em;line-height:1;color:#9aa3ad}button.wtb.on{background:#D32F2F;border-color:#D32F2F;color:#fff;font-weight:bold}.wtb.on span{color:#fff}.wtb:hover{background:#f1f4f2}button.wtb.on:hover{background:#b71c1c}'
    . '.hbtns a.watch{border-color:#D32F2F;color:#D32F2F}.hbtns a.watch.on{background:#D32F2F;border-color:#D32F2F;color:#fff}'
    // 巣箱の並び替え: 並び替え中はボタンを点線の枠にして、＋を隠す。つかんでいるボタンは薄い黄色
    . '.hord{margin:-2px 0 8px}.hord .hin,.hsorting .hord .hon{display:none}.hsorting .hord .hin{display:flex;flex-wrap:wrap;align-items:center;gap:6px;background:#fdf0c8;border:1px solid #e0c060;border-radius:6px;padding:4px 8px}'
    . '.hord .hon{font-size:.8em;padding:2px 10px}.hbtns a[data-id]{-webkit-user-select:none;user-select:none;-webkit-touch-callout:none}'
    . '.hsorting .hbtns a[data-id]{border-style:dashed;cursor:grab;touch-action:none}.hsorting .hbtns a.add{display:none}.hsorting .hbtns a.hdrag{background:#fdf0c8;color:#000;box-shadow:0 2px 8px rgba(0,0,0,.3);cursor:grabbing}</style>';
echo flash_html();

if (!$site['apiaries']) {
    echo '<p>まだ蜂場が登録されていません。<a href="apiary.php#new">蜂場ページ</a>で蜂場を登録してから、巣箱を登録してください。</p></body></html>';
    exit;
}

// ---- 蜂場のボタン ----
echo '<div class="tabs">';
foreach ($site['apiaries'] as $x => $a) {
    echo '<a href="' . h('hive.php?' . http_build_query(['a' => $x, 'p' => $per])) . '"' . ($x === $aid ? ' class="on"' : '') . '>'
        . h((string)$a['name']) . ' <span class="muted">' . count(hives_of($site, $x)) . '</span></a>';
}
echo '</div>';

$ap = $site['apiaries'][$aid];

// ---- 巣箱のボタン(四角)。最後の「＋」で巣箱を追加 ----
echo '<div class="hbtns">';
foreach ($hives as $x => $hv) {
    $cl = trim(($x === $hsel ? 'on' : '') . (!empty($hv['watch']) ? ' watch' : ''));
    echo '<a data-id="' . h((string)$x) . '" href="' . h($selfUrl(['h' => $x])) . '"' . ($cl !== '' ? ' class="' . $cl . '"' : '') . (!empty($hv['watch']) ? ' title="要注意"' : '') . '>' . h((string)$hv['name']) . '</a>';
}
$canEdit = apiary_can_edit($site, $aid);
if (!$canEdit && $hsel === 'new') $hsel = '';
if ($canEdit) echo '<a class="add' . ($hsel === 'new' ? ' on' : '') . '" href="' . h($selfUrl(['h' => 'new'])) . '" title="巣箱を追加">＋</a>';
echo '</div>';
// 巣箱の並び替え (2026-12-18 TARO要望): 「⇅ 並び替え」か巣箱ボタンの長押しで始め、ボタンをつかんで動かし、保存で送る
$hSortable = $canEdit && count($hives) >= 2 && !(is_demo($ME) && !empty($HPX_DEMO_READONLY));
if ($hSortable) {
    echo '<form method="post" id="hord" class="hord">' . csrf_field() . '<input type="hidden" name="act" value="hive_order">'
        . '<input type="hidden" name="a" value="' . h($aid) . '"><input type="hidden" name="ids" value="">'
        . '<button type="button" class="hon" onclick="hSort(1)">⇅ 並び替え</button>'
        . '<span class="hin"><span><b>並び替え中</b>: 巣箱のボタンをつかんで、置きたい場所へ動かしてください</span><button type="submit">保存</button> <button type="button" onclick="hSort(0)">やめる</button></span></form>';
    echo <<<'JS'
<script>(function(){
var B=document.querySelector('.hbtns'),F=document.getElementById('hord'),on=false,drag=null,lp=null,eat=false;
var btns=function(){return Array.prototype.slice.call(B.querySelectorAll('a[data-id]'));};
window.hSort=function(v){
  if(!v&&on){location.reload();return;}
  on=!!v;document.body.classList.toggle('hsorting',on);
  if(on&&navigator.vibrate)navigator.vibrate(30);
};
F.addEventListener('submit',function(){F.ids.value=btns().map(function(a){return a.dataset.id;}).join(',');});
// 長押しで並び替えを始める (そのままつかんで動かせる)
B.addEventListener('pointerdown',function(e){
  var a=e.target.closest('a[data-id]');
  if(on||e.button>0||!a)return;
  var x=e.clientX,y=e.clientY;clearTimeout(lp);
  lp=setTimeout(function(){lp=null;eat=true;hSort(1);},600);
  var stop=function(ev){if(ev.type!=='pointermove'||Math.abs(ev.clientX-x)+Math.abs(ev.clientY-y)>10){clearTimeout(lp);lp=null;
    ['pointermove','pointerup','pointercancel'].forEach(function(t){B.removeEventListener(t,stop);});}};
  ['pointermove','pointerup','pointercancel'].forEach(function(t){B.addEventListener(t,stop);});
});
B.addEventListener('click',function(e){if(eat||on){e.preventDefault();eat=false;}},true);
B.addEventListener('contextmenu',function(e){if(on||lp||eat)e.preventDefault();});
B.addEventListener('dragstart',function(e){e.preventDefault();});
// つかんで動かす: 指 (マウス) の下のボタンの左半分なら前へ、右半分なら後ろへ入れる
B.addEventListener('pointerdown',function(e){
  var a=e.target.closest('a[data-id]');if(!on||!a)return;
  e.preventDefault();drag=a;drag.classList.add('hdrag');a.setPointerCapture(e.pointerId);
});
B.addEventListener('pointermove',function(e){
  if(!drag)return;
  var t=btns().filter(function(a){if(a===drag)return false;var r=a.getBoundingClientRect();
    return e.clientX>=r.left&&e.clientX<=r.right&&e.clientY>=r.top&&e.clientY<=r.bottom;})[0];
  if(t){var r=t.getBoundingClientRect();B.insertBefore(drag,e.clientX<r.left+r.width/2?t:t.nextSibling);}
  if(e.clientY<70)window.scrollBy(0,-12);else if(e.clientY>window.innerHeight-50)window.scrollBy(0,12);
});
var end=function(){if(drag){drag.classList.remove('hdrag');drag=null;}};
B.addEventListener('pointerup',end);B.addEventListener('pointercancel',end);
})();</script>
JS;
}
if (!$hives && !$canEdit) echo '<p class="muted">この蜂場には巣箱が登録されていません。</p>';

// グラフの色 (hpx_site.php の S_C_*): 重量は黒、温度は赤、湿度は青。蜂場の気温はピンク、蜂場の湿度は水色。
//   1つの巣箱にセンサが2台以上あるときは、2台目から破線にする
const H_C_W = S_C_W;
const H_C_T = S_C_T;
const H_C_H = S_C_H;
const H_DASH = ['', '7 4', '2 3', '10 3 2 3'];
const H_C_ALERT = '#E00000';   // グラフに出すアラート設定の線 (細い破線)

// 重量のアラートの線: 時刻ごとに「基準 (基準日の base_h 時から24時間) の同時刻の巣箱の重さ」+上限 / -下限。
//   メールの判定 (hpx_hive_alert.php) と同じく、基準の同時刻の前後1.5時間で一番近い記録とくらべるので、線は基準日の1日の重さの動きをくり返す形になる
//   $pts: グラフの巣箱の重さ [[epoch, kg], ...]、$items: 重量センサごとの hub・mac・cal・per (hive_kg_series_periods 用)
function hive_weight_alert_lines(array $conf, array $pts, array $items, int $from, int $now): array
{
    if ($conf['base'] === '' || ($conf['w_up'] === null && $conf['w_dn'] === null) || !$pts || !$items) return [];
    $bA = (int)strtotime($conf['base'] . ' ' . sprintf('%02d:00:00', $conf['base_h']));
    if ($bA >= $now) return [];
    // 基準の24時間 (前後1.5時間を足す) の巣箱の重さ
    $bItems = [];
    foreach ($items as $it) {
        $bp = [];
        if ($it['cal']) foreach (ble_w_range($it['hub'], $bA - HA_BASE_TOL, $bA + 86400 + HA_BASE_TOL)[$it['mac']] ?? [] as $p) {
            $v = to_kg($p[1], $it['cal']);
            if ($v !== null) $bp[] = [$p[0], $v];
        }
        $bItems[] = ['pts' => $bp, 'cal' => $it['cal'], 'per' => $it['per']];
    }
    $base = hive_kg_series_periods($bItems);
    if (!$base) return [];
    $bt = array_column($base, 0);
    $up = []; $dn = [];
    foreach ($pts as $p) {
        if ($p[0] < $bA || $p[0] < $from) continue;
        $t = hive_base_at($conf, (int)$p[0]);
        // 二分探索で $t に一番近い基準の記録
        $lo = 0; $hi = count($bt) - 1;
        while ($lo < $hi) { $m = intdiv($lo + $hi, 2); if ($bt[$m] < $t) $lo = $m + 1; else $hi = $m; }
        $j = $lo;
        if ($j > 0 && abs($bt[$j - 1] - $t) <= abs($bt[$j] - $t)) $j--;
        if (abs($bt[$j] - $t) > HA_BASE_TOL) continue;
        if ($conf['w_up'] !== null) $up[] = [$p[0], $base[$j][1] + $conf['w_up']];
        if ($conf['w_dn'] !== null) $dn[] = [$p[0], $base[$j][1] - $conf['w_dn']];
    }
    $out = [];
    if (count($up) > 1) $out[] = [$up, H_C_ALERT, '上限 +' . $conf['w_up'] . 'kg'];
    if (count($dn) > 1) $out[] = [$dn, H_C_ALERT, '下限 -' . $conf['w_dn'] . 'kg'];
    return $out;
}
$memos = memos_load();
usort($memos, fn($x, $y) => [$y['date'] ?? '', $y['created'] ?? 0] <=> [$x['date'] ?? '', $x['created'] ?? 0]);
$since = $per === 0 ? 0 : $now - $per * 86400;

foreach (array_intersect_key($hives, [$hsel => 1]) as $hid => $hv) {
    // 巣箱名は上の巣箱のボタンで分かるので、ボックスには出さない
    echo '<div class="card hive" id="h-' . h($hid) . '">';
    // グラフの期間(巣箱名の下)。右端に「要注意」ボタンと QR コードのマーク
    echo '<div class="qrrow"><div class="per sq">';
    foreach (S_PERIODS as $v => $lb) echo '<a href="' . h($selfUrl(['p' => $v])) . '"' . ($per === $v ? ' class="on"' : '') . '>' . h($lb) . '</a>';
    echo '</div>' . watch_button($hv, (string)$hid) . qr_menu($site, $aid, $hid) . '</div>';
    // この巣箱に置いた HPX-CAM (カメラページの設定で巣箱を選んだもの)
    foreach (cams_visible() as $cmId => $cm) {
        if ((string)($cm['c']['hive'] ?? '') === (string)$hid && $cm['o'] === ($hv['_o'] ?? '')) echo CAM_LINK_CSS . cam_link_html((string)$cmId, $cm, (string)$hid);
    }
    // 群の詳細(グラフ・タスク・メモの後に出す)
    ob_start();
    $info = [];
    if (($hv['state'] ?? '') !== '') $info['状態'] = (string)$hv['state'];
    if (($hv['started'] ?? '') !== '') $info['群を入れた日'] = date('Y-m-d', strtotime((string)$hv['started']));
    if (($hv['queen'] ?? '') !== '') $info['女王'] = (string)$hv['queen'];
    if (($hv['box'] ?? '') !== '') $info['巣箱'] = (string)$hv['box'];
    echo '<p style="margin:.8em 0 .2em"><b>群の詳細</b></p>';
    if (!$info && ($hv['note'] ?? '') === '') echo '<p class="muted">まだ入力されていません。' . ($canEdit ? '下の「巣箱の情報を変更」で入れられます。' : '') . '</p>';
    if ($info) {
        echo '<dl class="info">';
        foreach ($info as $k => $v) echo '<dt>' . h($k) . '</dt><dd>' . h($v) . '</dd>';
        echo '</dl>';
    }
    if (($hv['note'] ?? '') !== '') echo '<p>' . nl((string)$hv['note']) . '</p>';

    // センサの今の値とグラフ
    $tS = []; $hS = []; $wS = []; $rows = [];
    $first = 0; $nt = 0; $nw = 0;
    $wSer = [];   // 今の重量センサごとの記録(kg)
    $wCals = [];  // 今の重量センサごとの較正 (巣箱全体を量る1台なら2倍にしない、hive_full_single)
    $wItems = []; // 重量センサごとの記録・較正・この巣箱にあった期間。巣箱の重さ (1台なら2倍、2台以上なら合計) を時刻ごとにまとめる
    $nwNow = 0;   // 今つながっている重量センサの数
    // 記録した時にこの巣箱に紐づいていたセンサの記録を出す (2026-11-29)。紐づけを外したり別の巣箱へ移したりしたセンサも、この巣箱にあった間の記録は残す
    $curKeys = array_values(array_filter(array_map('strval', (array)($hv['sensors'] ?? [])), fn($k) => isset($sensors[$k])));   // 削除したセンサは今はつながっていない
    $pastTh = 0; $pastW = 0;   // 前にこの巣箱に紐づいていたセンサの数 (温湿度・重量)
    foreach (link_periods((string)$hv['_o'], (string)$hid, $curKeys) as $k => $lp) {
        $k = (string)$k;
        if (!isset($sensorsAll[$k]) || !in_array($sensorsAll[$k]['kind'], ['th', 'w'], true)) continue;
        $sn = $sensorsAll[$k];
        $isNow = periods_end($lp) === null;
        if (!$isNow && max(array_column($lp, 1)) < $since) continue;   // 表示する期間より前に外したセンサ
        $nm = $sn['name'] . ($isNow ? '' : ' (〜' . date('n/j', (int)periods_end($lp)) . ')');
        $d = ble_data($sn['hub'], $since);
        $pFirst = (int)$lp[0][0];
        $df = $d['first'] ? max($d['first'], $pFirst) : 0;
        if ($df && (!$first || $df < $first)) $first = $df;
        $le = (int)($sn['s']['last_epoch'] ?? 0);
        $lastTxt = h($le ? date('m-d H:i', $le) . ' (' . ago_text($le, $now) . ')' : '-');
        if ($sn['kind'] === 'th') {
            $r = in_periods($d['th'][$sn['mac']] ?? [], $lp);
            $last = $r ? $r[count($r) - 1] : null;
            $dash = H_DASH[$nt++ % count(H_DASH)];
            if (!$isNow) {   // 前に紐づいていたセンサはグラフだけ
                $pastTh++;
                $tS[] = [$nm, H_C_T, array_map(fn($p) => [$p[0], $p[1]], $r), $dash];
                $hS[] = [$nm, H_C_H, array_values(array_map(fn($p) => [$p[0], $p[2]], array_filter($r, fn($p) => $p[2] !== null))), $dash];
                continue;
            }
            $rows[] = '<tr><td><span style="color:' . H_C_T . '">■</span> ' . h($sn['name']) . ($dash !== '' ? ' <span class="muted">(破線)</span>' : '') . '</td>'
                . '<td class="n">' . h($last ? number_format($last[1], 1) . ' ℃' : '-') . '</td>'
                . '<td class="n">' . h($last && $last[2] !== null ? number_format($last[2], 1) . ' %' : '-') . '</td>'
                . '<td class="n">' . ($last && $last[3] !== null ? h((int)$last[3] . ' %') . ($last[3] <= 20 ? ' <span class="warn">交換</span>' : '') : '-') . '</td>'
                . '<td>' . $lastTxt . ($le > 0 && $now - $le >= S_TH_MISSING_S ? ' <span class="ng">受信できていません</span>' : '') . '</td></tr>';
            $tS[] = [$sn['name'], H_C_T, array_map(fn($p) => [$p[0], $p[1]], $r), $dash];
            $hS[] = [$sn['name'], H_C_H, array_values(array_map(fn($p) => [$p[0], $p[2]], array_filter($r, fn($p) => $p[2] !== null))), $dash];
        } else {
            $c = cal_load($sn['hub'])[$sn['mac']] ?? null;
            $r = in_periods($d['w'][$sn['mac']] ?? [], $lp);
            $ok = $c && isset($c['per_kg']);
            $pts = [];
            if ($ok) foreach ($r as $p) { $v = to_kg($p[1], $c); if ($v !== null) $pts[] = [$p[0], $v]; }
            $wItems[] = ['pts' => $pts, 'cal' => $ok ? $c : null, 'per' => $lp, 'hub' => $sn['hub'], 'mac' => $sn['mac']];
            if (!$isNow) { $pastW++; continue; }   // 前に紐づいていたセンサは巣箱の重さにだけ入れる
            $nwNow++;
            $last = $r ? $r[count($r) - 1] : null;
            $kg = $last ? to_kg($last[1], $c) : null;
            $diff = null;   // 24時間前との差(22時間以上前の記録があるときだけ)
            if ($last && $kg !== null) {
                foreach ($r as $p) {
                    if ($p[0] < $last[0] - 86400) continue;
                    if ($p[0] <= $last[0] - 79200) $diff = $kg - (float)to_kg($p[1], $c);
                    break;
                }
            }
            $dash = H_DASH[$nw++ % count(H_DASH)];
            $rows[] = '<tr><td><span style="color:' . H_C_W . '">■</span> ' . h($sn['name']) . ($dash !== '' ? ' <span class="muted">(破線)</span>' : '') . '</td>'
                . '<td class="n" colspan="2">' . ($kg !== null ? '<b>' . h(number_format($kg, 2) . ' kg') . '</b>'
                    . ($diff !== null ? ' <span class="muted">(24時間 ' . h(($diff >= 0 ? '+' : '') . number_format($diff, 2)) . ')</span>' : '')
                    : ($last ? '<span class="muted">未較正</span>' : '-')) . '</td>'
                . '<td class="n">' . (isset($sn['s']['w_fail']) && (int)($sn['s']['w_fail_epoch'] ?? 0) >= $le ? '<span class="ng">' . ((int)$sn['s']['w_fail'] === 1 ? '電池切れ' : '測定エラー') . '</span>' : '-') . '</td>'
                . '<td>' . $lastTxt . ($le > 0 && $now - $le >= S_W_MISSING_S ? ' <span class="ng">受信できていません</span>' : '') . '</td></tr>';
            if ($ok) {
                $wSer[] = $pts;
                $wCals[] = $c;
            }
        }
    }
    $infoHtml = (string)ob_get_clean();
    // 巣箱の重さ: 重量センサ1台なら2倍、2台以上なら合計。較正していないセンサがあるときは出さない
    $wHow = '';
    //   センサを付け替えた巣箱は、時刻ごとにその時つながっていたセンサで出す (hive_kg_series_periods)
    if ($wItems) $wS[] = ['巣箱重量', H_C_W, hive_kg_series_periods($wItems), ''];
    if ($nwNow > 0 && count($wSer) === $nwNow) {
        $wHow = ' <span class="muted" style="font-size:.7em">' . h(hive_weight_how($nwNow, hive_full_single($wCals))) . '</span>';
    } elseif ($nwNow > 0) {
        $wHow = ' <span class="muted" style="font-size:.7em">較正していない重量センサがあるため、巣箱の重さを出せません</span>';
    }
    // 蜂場の温湿度センサ (蜂場ページで選んだもの) があれば、蜂場の気温 (ピンク) を温度のグラフに、湿度 (水色) を湿度のグラフに出す
    $atS = []; $ahS = [];
    $apTh = apiary_th($site['apiaries'][$aid] ?? [], $aid, $sensors, $sensorsAll, $since);
    foreach ($apTh as $i => $x) {
        $nm = '蜂場' . (count($apTh) > 1 ? ' ' . $x['name'] : '');
        $atS[] = [$nm, S_C_AT, $x['t'], H_DASH[$i % count(H_DASH)]];
        $ahS[] = [$nm, S_C_AH, $x['h'], H_DASH[$i % count(H_DASH)]];
    }
    foreach ($apTh as $x) if ($x['t'] && (!$first || $x['t'][0][0] < $first)) $first = $x['t'][0][0];
    // グラフは上から 重量、温度、湿度 (それぞれ別のグラフ)。記録が無くても枠は出す
    $from = $per === 0 ? ($first > 0 ? min($first, $now - 3600) : $now - 86400) : $since;
    // パソコン用とスマホ用(幅を狭くして、目盛りの数字が小さくなりすぎないようにしたもの)を作り、画面の幅で出し分ける
    // マウスを乗せる(スマホはタッチ)と日時と値を出す
    $dual = fn(array $l, array $r, float $ls, float $rs, string $lc, string $rc, array $tip, array $refs = []) =>
        '<div class="gw">' . chart_dual($l, $r, $from, $now, $ls, $rs, 600, 160, 8, $lc, $rc, $tip, $refs) . '</div>'
        . '<div class="gn">' . chart_dual($l, $r, $from, $now, $ls, $rs, 340, 120, 10, $lc, $rc, $tip, $refs) . '</div>';
    // 重量の見出しの右に、基準日と基準日の同時刻からの増減(巣箱の重さで)。温度の見出しの右に、警報の上限・下限
    $conf = hive_alert_conf($hv);
    $wb = '';
    if ($conf['base'] !== '') {
        $parts = [];
        $wbList = hive_weight_base((string)$hv['_o'], $hv);
        foreach ($wbList as [, , , , $diff]) {
            $parts[] = ($diff === null ? '<span class="muted">基準の同時刻の記録なし</span>'
                : '<b>' . h(($diff >= 0 ? '+' : '') . number_format($diff, 2)) . ' kg</b>');
        }
        $wb = '<span class="gx">基準: ' . h(date('n月j日', strtotime($conf['base'])) . ' ' . $conf['base_h'] . '時〜') . '　基準からの増減: ' . ($parts ? implode('　', $parts) : '<span class="muted">-</span>') . '</span>';
    }
    $tl = [];
    if ($conf['t_hi'] !== null) $tl[] = '上限 ' . h((string)$conf['t_hi']) . '℃';
    if ($conf['t_lo'] !== null) $tl[] = '下限 ' . h((string)$conf['t_lo']) . '℃';
    // アラート設定の値を、温度と重量のグラフに細い赤の破線で出す (2026-12-20 TARO要望)
    $tRef = [];
    foreach (['t_hi' => '上限', 't_lo' => '下限'] as $k => $lb) {
        if ($conf[$k] !== null) $tRef[] = [[[$from, $conf[$k]], [$now, $conf[$k]]], H_C_ALERT, $lb . ' ' . $conf[$k] . '℃'];
    }
    $wRef = hive_weight_alert_lines($conf, $wS ? $wS[0][2] : [], $wItems, $from, $now);
    echo '<p class="gt"><span style="color:' . H_C_W . '">重量 (kg)</span>' . $wHow . $wb . '</p>' . $dual($wS, [], 0.5, 0, H_C_W, '#666', ['l' => ['重量', 'kg', 2]], $wRef)
        . '<p class="gt"><span style="color:' . H_C_T . '">温度 (℃)</span>'
        . ($apTh ? '・<span style="color:' . S_C_AT . '">蜂場の気温</span>' : '') . '</p>'
        . $dual(array_merge($tS, $atS), [], 2, 0, H_C_T, '#666', ['l' => ['温度', '℃', 1]], $tRef)
        . '<p class="gt"><span style="color:' . H_C_H . '">湿度 (%)</span>'
        . ($apTh ? '・<span style="color:' . S_C_AH . '">蜂場の湿度</span>' : '') . '</p>'
        . $dual(array_merge($hS, $ahS), [], 5, 0, H_C_H, '#666', ['l' => ['湿度', '%', 1]]);
    if (count($apTh) > 1) {
        $lg = [];
        foreach ($atS as $i => $x) $lg[] = '<span style="color:' . S_C_AT . '">' . ($i === 0 ? '━' : '┅') . '</span> ' . h('蜂場 ' . $apTh[$i]['name']);
        echo '<p class="muted" style="margin:.2em 0">' . implode('　', $lg) . '</p>';
    }
    // センサが2台以上あるときだけ、線の種類とセンサ名の対応を出す
    $legend = [];
    foreach ([$wS, $tS] as $ser) {
        if (count($ser) < 2) continue;
        foreach ($ser as $x) $legend[] = '<span style="color:' . $x[1] . '">' . (($x[3] ?? '') === '' ? '━' : '┅') . '</span> ' . h($x[0]);
    }
    if ($legend) echo '<p class="muted" style="margin:.2em 0">' . implode('　', $legend) . '</p>';
    // センサの表はセンサページで見られるので、ここには出さない
    if (!$rows) echo '<p class="muted">センサは紐づいていません。' . ($canEdit ? '下の「巣箱の情報を変更」で選べます。' : '')
        . ($pastTh + $pastW ? '前にこの巣箱に紐づいていたセンサの、この巣箱にあった間の記録はグラフに出しています。' : '') . '</p>';
    else {
        if ($pastTh) echo '<p class="muted" style="margin:.2em 0">名前に「(〜月/日)」が付いた線は、前にこの巣箱に紐づいていたセンサの、この巣箱にあった間の記録です。</p>';
        if ($pastW) echo '<p class="muted" style="margin:.2em 0">巣箱の重さは、その時この巣箱に紐づいていた重量センサの記録で出しています (前に紐づいていたセンサの分も入ります)。</p>';
    }

    // アラート設定(メールで知らせる)
    $sum = [];
    if ($conf['base'] !== '' && ($conf['w_up'] !== null || $conf['w_dn'] !== null)) {
        $sum[] = '重量' . ($conf['w_up'] !== null ? ' +' . h((string)$conf['w_up']) . 'kg' : '') . ($conf['w_dn'] !== null ? ' -' . h((string)$conf['w_dn']) . 'kg' : '');
    }
    if ($tl) $sum[] = '温度 ' . implode('・', $tl);
    echo '<details class="alertset" id="alert"><summary>アラート設定: ' . ($sum ? implode('　', $sum) : '<span class="muted">設定なし</span>') . '</summary>';
    if ($canEdit) {
        $v = fn($k) => h($conf[$k] === null ? '' : (string)$conf[$k]);
        $hOpts = '';
        for ($i = 0; $i < 24; $i++) $hOpts .= '<option value="' . $i . '"' . ($i === $conf['base_h'] ? ' selected' : '') . '>' . $i . '時</option>';
        // 同じ蜂場に他の巣箱があるときだけ「同じ蜂場の他の巣箱も同じ設定にする」を出す
        $others = 0;
        foreach ($site['hives'] as $k => $x) if ((string)$k !== (string)$hid && (string)($x['apiary'] ?? '') === (string)$hv['apiary']) $others++;
        $allBox = $others > 0 ? '<p><label style="display:inline-flex;align-items:center;gap:4px;color:#1F2328"><input type="checkbox" name="all_hives" value="1"> 同じ蜂場の他の巣箱 (' . $others . ' 箱) も同じ設定にする</label></p>' : '';
        echo '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="act" value="alert_save"><input type="hidden" name="id" value="' . h($hid) . '">'
            . '<p class="muted" style="font-size:.85em">空欄の項目は通知しません。15分ごとの見回りで超えたときにメールを送ります。</p>'
            // 1行目が重量、2行目が温度(グラフの並び)。上限・下限の欄は2行でそろえる
            . '<div class="alg"><b>重量</b>'
            . '<label>上限<i>+</i><input type="number" name="w_up" step="0.1" min="0.1" value="' . $v('w_up') . '"> kg</label>'
            . '<label>下限<i>-</i><input type="number" name="w_dn" step="0.1" min="0.1" value="' . $v('w_dn') . '"> kg</label>'
            . '<label class="base">基準日時 (採蜜した日など) <input type="date" name="base" value="' . h($conf['base']) . '"> <select name="base_h">' . $hOpts . '</select></label>'
            . '<div class="muted alnote">重量は、基準日時から24時間の中の同じ時刻の重量からの増減で見ます。例: 12月10日 14時なら、15時の重量は12月10日 15時と、9時の重量は12月11日 9時とくらべます。</div>'
            . '<b>温度</b>'
            . '<label>上限<i></i><input type="number" name="t_hi" step="0.1" value="' . $v('t_hi') . '"> ℃</label>'
            . '<label>下限<i></i><input type="number" name="t_lo" step="0.1" value="' . $v('t_lo') . '"> ℃</label><span></span></div>'
            . $allBox . '<p><button type="submit">アラート設定を保存</button></p></form>';
    } else {
        echo '<p class="muted">アラート設定を変えられるのは、蜂場の持ち主とチーム管理者だけです。</p>';
    }
    echo '</details>';

    echo '<p style="margin:.8em 0 .2em"><b>タスク</b></p>' . todo_brief($site, $aid, $hid, false, $selfUrl([], 'h-' . $hid), 3);
    $mine = array_slice(array_values(array_filter($memos, fn($m) => ($m['hive'] ?? '') === $hid)), 0, 2);
    echo '<p style="margin:.8em 0 .2em"><b>最近のメモ</b></p>';
    if (!$mine) echo '<p class="muted">メモはありません。</p>';
    foreach ($mine as $m) {
        echo '<p style="margin:.3em 0"><span class="muted">' . h(date('n/j', strtotime((string)$m['date']))) . ' ' . h((string)($m['type'] ?? '')) . '</span> '
            . (!empty($m['photos']) ? '📷 ' : '') . h(mb_strimwidth(trim(implode('・', memo_chips($m)) . ' ' . (string)($m['text'] ?? '')), 0, 100, '…')) . '</p>';
    }
    echo '<p class="muted"><a href="memo.php?' . h(http_build_query(['a' => $aid, 'h' => $hid])) . '">メモをすべて見る</a>　'
        . '<a href="memo.php?' . h(http_build_query(['new' => $aid . '|' . $hid])) . '#memo-form">＋メモ (内検)</a>　'
        . '<a href="work.php?' . h(http_build_query(['new_log' => $aid . '|' . $hid])) . '#log-form">＋作業記録</a></p>';
    echo $infoHtml;

    if ($canEdit) echo '<details><summary>巣箱の情報を変更</summary>' . hive_form($hv, $hid, $aid, $site, $sensors)
        . '<form method="post" onsubmit="return confirm(\'この巣箱を削除しますか? (メモと作業記録は残ります)\');">' . csrf_field()
        . '<input type="hidden" name="act" value="hive_delete"><input type="hidden" name="id" value="' . h($hid) . '">'
        . '<button type="submit">この巣箱を削除</button></form></details>';
    echo '</div>';
}

if ($hsel === 'new') {
    echo '<div class="card hive" id="new"><h3>「' . h((string)$ap['name']) . '」に巣箱を追加</h3>' . hive_form([], '', $aid, $site, $sensors) . '</div>';
}
echo chart_tip_js();
// QR コード (ラベルの絵はブラウザで作る)
echo '<script src="js/qrcode.js"></script><script src="js/hpx_qr.js"></script><script>'
    . 'document.querySelectorAll("details.qrm").forEach(function(d){d.addEventListener("toggle",function(){var i=d.querySelector(".qrimg");if(d.open&&!i.src)hpxQr.preview(i,JSON.parse(i.dataset.h));});});'
    . 'document.addEventListener("click",function(e){if(!e.isTrusted)return;document.querySelectorAll("details.qrm[open]").forEach(function(d){if(!d.contains(e.target))d.open=false;});'
    . 'var b=e.target.closest("[data-qr]");if(!b)return;var h=JSON.parse(b.dataset.h),t=b.textContent;b.disabled=true;b.textContent="作成中…";'
    . '(b.dataset.qr==="png"?hpxQr.png(h):hpxQr.pdf(h,b.dataset.f)).catch(function(x){alert("作れませんでした: "+x);}).then(function(){b.disabled=false;b.textContent=t;});});'
    . '</script>';
echo '</body></html>';
