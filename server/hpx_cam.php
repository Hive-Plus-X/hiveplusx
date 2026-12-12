<?php
// HPX-CAM (蜂場カメラ) の共通部分。cam_upload.php (写真の受け口) と camera.php (写真を見るページ)・apiary.php から読み込む。
//   保存先: アカウントの cams/<カメラのID (12けたの16進)>/
//     cam.json            カメラの情報 {name, apiary(蜂場id), last(最後に届いた時刻), shot(最後の写真の撮影時刻), n(通算の枚数),
//                         bv(電池電圧), rssi, via(中継した HPX-Core のID。直接なら ''), iv(撮影の間隔・分), h0/h1(撮影する時間帯の始め・終わりの時), gc(古い写真を消した日)}
//     status.csv          届くたびの 時刻epoch,電池V,電波dBm,ケース℃ (2026-12-01 から。センサページの電池のグラフ用)
//     <YYYYMMDD>/<HHMMSS>.jpg    届いた写真 (そのまま保存)
//     <YYYYMMDD>/<HHMMSS>_t.jpg  一覧用の小さい版 (長い辺 CAM_THUMB_PX。GD が無ければ作らず、元の写真を使う)
//   写真はデータフォルダにあるので、ブラウザからは camera.php を通してだけ見られる (ログインして、そのカメラを見られる人だけ)
declare(strict_types=1);
require_once __DIR__ . '/hpx_auth.php';

const CAM_THUMB_PX = 320;
const CAM_MAX_BYTES = 2 * 1024 * 1024;   // 1枚の上限 (QXGA 2048×1536 でも 0.5MB くらい)
const CAM_MAX_PER_DAY = 300;             // 1台・1日の上限 (5分ごと24時間で288枚)
const CAM_IVS = [5, 10, 15, 30, 60];     // 撮影の間隔 (分) の選択肢
const CAM_IV_DEFAULT = 10;
const CAM_H0_DEFAULT = 5;                // 撮影する時間帯 (この時から)
const CAM_H1_DEFAULT = 19;               //               (この時まで。19 なら 18:59 まで)

function cam_id_ok(string $id): bool { return (bool)preg_match('/^[0-9A-F]{12}$/', $id); }
function cams_dir(string $uid): string { return account_dir($uid) . '/cams'; }
function cam_dir(string $uid, string $id): string { return cams_dir($uid) . '/' . $id; }
function cam_load(string $uid, string $id): array { return json_load(cam_dir($uid, $id) . '/cam.json'); }
function cam_update(string $uid, string $id, callable $fn): bool { return json_update(cam_dir($uid, $id) . '/cam.json', $fn); }
function cam_name(array $c, string $id): string { return (string)($c['name'] ?? '') !== '' ? (string)$c['name'] : 'HPX-CAM ' . substr($id, -4); }

// 撮影の間隔と時間帯 (カメラへの返事でも送る)
// 写真の大きさ (HPX-CAM v1.04 から)。HPX-note で選ぶと返事の "sz" でカメラに届き、カメラの管理画面の設定より優先する。
// 選ばない (-1) ときはカメラの管理画面の設定のまま。番号はファームと同じ
const CAM_SIZES = [0 => 'SVGA 800×600', 1 => 'XGA 1024×768', 2 => 'UXGA 1600×1200', 3 => 'QXGA 2048×1536 (OV3660・OV5640 だけ)'];
function cam_sz(array $c): int { return isset($c['sz']) && isset(CAM_SIZES[(int)$c['sz']]) ? (int)$c['sz'] : -1; }
// 写真の向き (HPX-CAM v1.07 から)。HPX-note で選ぶと返事の "fl" (1=上下を逆 2=左右を逆 の足し算) でカメラに届き、
// カメラの管理画面の設定より優先する。選ばない (-1) ときはカメラの管理画面の設定のまま
const CAM_FLIPS = [0 => 'そのまま', 2 => '左右を逆にする', 1 => '上下を逆にする', 3 => '上下も左右も逆にする (180度回す)'];
function cam_fl(array $c): int { return isset($c['fl']) && isset(CAM_FLIPS[(int)$c['fl']]) ? (int)$c['fl'] : -1; }
// ケースの温度 (HPX-CAM v1.05 から、起きた直後の ESP32-S3 のチップの温度 tc ℃。正確ではない目安)。
// これ以上になったら「機器の警報」でお知らせ。0 は知らせない。下がって CAM_HOT_BACK ℃ 下回ったら「戻りました」
const CAM_HOT_LEVELS = [0 => '知らせない', 45 => '45℃ 以上', 50 => '50℃ 以上', 55 => '55℃ 以上', 60 => '60℃ 以上', 65 => '65℃ 以上', 70 => '70℃ 以上'];
const CAM_HOT_DEFAULT = 60;
const CAM_HOT_BACK = 5;
function cam_hot(array $c): int { $v = (int)($c['hot'] ?? CAM_HOT_DEFAULT); return isset(CAM_HOT_LEVELS[$v]) ? $v : CAM_HOT_DEFAULT; }
// 写真の変化を知らせたあと、同じカメラで知らせない時間 (分)。カメラの設定ページでカメラごとに選ぶ (2026-12-06 TARO、cam.json wqm)。
// 選んでいないカメラは、前にサーバーの設定で保存した値 → config.php の $HPX_CAM_QUIET_MIN → 180分
const CAM_QUIET_OPTS = [0 => '間をあけない (変化のたびに知らせる)', 30 => '30分', 60 => '1時間', 120 => '2時間', 180 => '3時間', 360 => '6時間', 720 => '12時間', 1440 => '24時間'];
function cam_quiet(array $c): int
{
    if (isset($c['wqm'])) return max(0, min(10080, (int)$c['wqm']));
    $sv = function_exists('hpx_settings_saved') ? (hpx_settings_saved()['HPX_CAM_QUIET_MIN'] ?? null) : null;   // 前にサーバーの設定で保存した値も引き継ぐ
    return max(0, min(10080, (int)(is_numeric($sv) ? $sv : ($GLOBALS['HPX_CAM_QUIET_MIN'] ?? 180))));
}
function cam_iv(array $c): int { return in_array((int)($c['iv'] ?? 0), CAM_IVS, true) ? (int)$c['iv'] : CAM_IV_DEFAULT; }
function cam_hours(array $c): array
{
    $h0 = isset($c['h0']) ? max(0, min(23, (int)$c['h0'])) : CAM_H0_DEFAULT;
    $h1 = isset($c['h1']) ? max(1, min(24, (int)$c['h1'])) : CAM_H1_DEFAULT;
    return $h1 > $h0 ? [$h0, $h1] : [0, 24];
}

// 写真が届いていないか (camera.php の赤字と hpx_cron.php のお知らせで同じ決まりを使う)。
//   撮影の時間帯の中で、最後に届いてから「撮影の間隔の3倍」と「1時間」の長い方より時間がたったら、届いていない。
//   夜は撮らないので、朝は撮影を始める時刻から数える (毎朝お知らせが出ないように)。
//   届いていなければ待った秒数 (時間帯の中で数えたもの)、届いている・時間帯の外・まだ1枚も無いときは 0
function cam_late(array $c, int $now): int
{
    $last = (int)($c['last'] ?? 0);
    if ($last <= 0) return 0;
    [$h0, $h1] = cam_hours($c);
    $g = (int)date('G', $now);
    if ($g < $h0 || $g >= $h1) return 0;
    $from = max($last, (int)strtotime(date('Y-m-d', $now) . sprintf(' %02d:00:00', $h0)));
    $wait = $now - $from;
    return $wait > max(3 * cam_iv($c) * 60, 3600) ? $wait : 0;
}

// 届かないカメラのお知らせ (hpx_cron.php から15分ごと)。cam.json の missq に知らせた時刻を残し、1回だけ送る。
//   また届いたら (last が missq より後) 「戻りました」を送る。外したカメラ (cams_removed/) とデモ用アカウントは見ない
function cam_missing_check(string $uid, int $now): void
{
    if ($uid === '' || $uid === demo_uid()) return;
    foreach (glob(cams_dir($uid) . '/*/cam.json') ?: [] as $p) {
        $id = basename(dirname($p));
        if (!cam_id_ok($id)) continue;
        $msg = ''; $c = [];
        cam_update($uid, $id, function (array $x) use (&$msg, &$c, $now) {
            $late = cam_late($x, $now);
            if ($late > 0 && empty($x['missq'])) { $x['missq'] = $now; $msg = 'miss'; }
            elseif (!empty($x['missq']) && (int)($x['last'] ?? 0) > (int)$x['missq']) { unset($x['missq']); $msg = 'back'; }
            $c = $x;
            return $x;
        });
        if ($msg === '') continue;
        $nm = cam_name($c, $id);
        $aid = (string)($c['apiary'] ?? '');
        $where = $nm;
        if ($aid !== '' && ($ap = (array)(owner_site($uid)['apiaries'][$aid] ?? [])) && ($ap['name'] ?? '') !== '') $where = $ap['name'] . ' / ' . $nm;
        $last = (int)($c['last'] ?? 0);
        $url = site_url('camera.php?' . http_build_query(['c' => $id]));
        if ($msg === 'miss')
            hpx_alert_queue('【HPX】カメラ (' . $where . ') から届いていません',
                "HPX-CAM から写真が届いていません (撮影の時間帯の中で " . intdiv(cam_late($c, $now), 60) . " 分)。\n"
                . "電池・電源、Wi-Fi・ルーター (LTE-M の蜂場は HPX-Core) を確認してください。\n\n"
                . "カメラ: $where\n最後に届いた写真: " . date('Y-m-d H:i', $last) . "\n$url\n");
        else
            hpx_alert_queue('【HPX】カメラ (' . $where . ') からの写真が戻りました',
                "HPX-CAM からの写真がまた届くようになりました。\n\nカメラ: $where\n最後に届いた写真: " . date('Y-m-d H:i', $last) . "\n$url\n");
        hpx_alert_flush(account_site_dir($uid), apiary_alert_to($uid, $aid !== '' ? [$aid] : [], 'device'));
    }
}

// 電池電圧の記録 [[epoch, V], ...] (status.csv から、古い順)。$since より前は読まない
function cam_batt_series(string $dir, int $since = 0): array
{
    $out = [];
    $fh = @fopen($dir . '/status.csv', 'rb');
    if (!$fh) return $out;
    while (($ln = fgets($fh)) !== false) {
        $r = explode(',', trim($ln));
        $e = (int)($r[0] ?? 0);
        if ($e < $since || $e <= 0 || !is_numeric($r[1] ?? '') || (float)$r[1] <= 0) continue;
        $out[] = [$e, (float)$r[1]];
    }
    fclose($fh);
    return $out;
}

// 写真の一覧 (その日の、古い順)。返すのは "HHMMSS" の配列
function cam_day_list(string $dir, string $ymd): array
{
    if (!preg_match('/^\d{8}$/', $ymd)) return [];
    $out = [];
    foreach (glob($dir . '/' . $ymd . '/*.jpg') ?: [] as $p) {
        if (preg_match('/^(\d{6})\.jpg$/', basename($p), $m)) $out[] = $m[1];
    }
    sort($out);
    return $out;
}

// 写真のある日の一覧 ("YYYYMMDD" の配列、古い順)。$prefix に "YYYYMM" を渡すとその月だけ
function cam_days(string $dir, string $prefix = ''): array
{
    $out = [];
    foreach (glob($dir . '/' . $prefix . '*', GLOB_ONLYDIR) ?: [] as $p) {
        if (preg_match('/^\d{8}$/', basename($p))) $out[] = basename($p);
    }
    sort($out);
    return $out;
}

// ---- データ一括ダウンロードに HPX-CAM の写真を入れる (2026-12-10 TARO) ----
//   写真は最大 $HPX_CAM_KEEP_DAYS (初期 365) 日分あり、10分おき・5〜19時なら1日約84枚 (SVGA で約5MB、QXGA で約30MB) になる。
//   1年分では数 GB になり、さくらの時間・ディスクの制限で失敗するおそれがあるので、期間を選び、合計 CAM_EXPORT_MAX_BYTES までにする
//   (新しい日から入れ、超えたらそれより古い日は入れない)。小さい版 (_t) は入れない。
const CAM_EXPORT_PERIODS = [1 => '今日の分', 7 => '直近7日', 30 => '直近30日', 0 => 'すべて'];
const CAM_EXPORT_DEFAULT = 7;
const CAM_EXPORT_MAX_BYTES = 1024 * 1024 * 1024;   // 1回のダウンロードに入れるカメラの写真の上限 (1GB)

// 期間 (日数、0 = すべて) のいちばん古い日 "YYYYMMDD"
function cam_export_from(int $days, int $now): string
{
    return $days > 0 ? date('Ymd', $now - ($days - 1) * 86400) : '00000000';
}

// 入れる写真: [[カメラのフォルダ名 (ZIP の中), 日 YYYYMMDD, [写真のパス, ...]], ...] 新しい日から。自分のカメラだけ
function cam_export_days(string $uid, int $days, int $now): array
{
    $from = cam_export_from($days, $now);
    $out = [];
    foreach (glob(cams_dir($uid) . '/*/cam.json') ?: [] as $cj) {
        $dir = dirname($cj);
        $id = basename($dir);
        if (!cam_id_ok($id)) continue;
        $folder = (preg_replace('#[\\\\/:*?"<>|\s]+#u', '_', cam_name(json_load($cj), $id)) ?: $id) . '_' . substr($id, -4);
        foreach (cam_days($dir) as $d) {
            if ($d < $from) continue;
            $files = array_values(array_filter(glob($dir . '/' . $d . '/*.jpg') ?: [], fn($f) => !str_ends_with($f, '_t.jpg')));
            if ($files) $out[] = [$folder, $d, $files];
        }
    }
    usort($out, fn($a, $b) => strcmp($b[1], $a[1]));
    return $out;
}

// マイアカウントに出す目安: 期間 => [枚数, バイト数] (すべて は、直近30日の1日あたりから見積もる)。カメラが無ければ []
function cam_export_estimate(string $uid, int $now): array
{
    $nDays = 0;
    foreach (glob(cams_dir($uid) . '/*/cam.json') ?: [] as $cj) $nDays += count(cam_days(dirname($cj)));
    if ($nDays === 0) return [];
    $est = [];
    $perDay = [0, 0];   // 直近30日の 1日あたり [枚数, バイト]
    $d30 = 0;
    foreach (cam_export_days($uid, 30, $now) as [, $d, $files]) {
        $b = 0;
        foreach ($files as $f) $b += (int)@filesize($f);
        foreach ([1, 7, 30] as $k) {
            if ($d >= cam_export_from($k, $now)) { $est[$k][0] = ($est[$k][0] ?? 0) + count($files); $est[$k][1] = ($est[$k][1] ?? 0) + $b; }
        }
        $perDay[0] += count($files); $perDay[1] += $b; $d30++;
    }
    foreach ([1, 7, 30] as $k) $est[$k] ??= [0, 0];
    $est[0] = $d30 > 0 ? [(int)round($perDay[0] / $d30 * $nDays), (int)round($perDay[1] / $d30 * $nDays)] : [0, 0];
    return $est;
}

// その日の、12時にいちばん近い写真 ("HHMMSS")。無ければ ''
function cam_noon(string $dir, string $ymd): string
{
    $best = ''; $bd = PHP_INT_MAX;
    foreach (cam_day_list($dir, $ymd) as $t) {
        $s = (int)substr($t, 0, 2) * 3600 + (int)substr($t, 2, 2) * 60 + (int)substr($t, 4, 2);
        if (abs($s - 43200) < $bd) { $bd = abs($s - 43200); $best = $t; }
    }
    return $best;
}

// いちばん新しい写真 [YYYYMMDD, HHMMSS]。無ければ null
function cam_latest(string $dir): ?array
{
    $days = cam_days($dir);
    for ($i = count($days) - 1; $i >= 0; $i--) {
        $l = cam_day_list($dir, $days[$i]);
        if ($l) return [$days[$i], end($l)];
    }
    return null;
}

// 巣箱ページに出すカメラへのリンク (いちばん新しい写真の小さい版つき)
//   $hid を渡すと、カメラページに「巣箱のページへ戻る」が出て、ほかのカメラへの切り替えは出ない
function cam_link_html(string $id, array $cm, string $hid = ''): string
{
    $lt = cam_latest($cm['dir']);
    $url = 'camera.php?' . http_build_query(['c' => $id] + ($hid !== '' ? ['h' => $hid] : []) + ($lt ? ['d' => date('Y-m-d', strtotime($lt[0])), 'f' => $lt[1]] : []));
    return '<a class="camlnk" href="' . h($url) . '">'
        . ($lt ? '<img src="' . h('camera.php?' . http_build_query(['c' => $id, 'img' => $id, 'd' => $lt[0], 'f' => $lt[1], 't' => 1])) . '" alt="" loading="lazy">' : '')
        . '<span>📷 ' . h(cam_name($cm['c'], $id)) . '<br><small>' . ($lt ? '最新 ' . h(date('n/j H:i', (int)strtotime($lt[0] . ' ' . $lt[1]))) : 'まだ写真がありません') . '</small></span></a>';
}
const CAM_LINK_CSS = '<style>.camlnk{display:inline-flex;align-items:center;gap:8px;margin:.3em 8px .4em 0;padding:4px 10px 4px 4px;border:1px solid #cfd6cf;border-radius:6px;background:#fff;color:#1F2328;text-decoration:none;vertical-align:top}.camlnk:hover{background:#f4f8f4}.camlnk img{width:80px;height:60px;object-fit:cover;border-radius:4px;display:block}.camlnk small{color:#666}</style>';

// 小さい版を作る (GD)。作れなければ false (そのときは元の写真を出す)
function cam_thumb(string $src, string $dst): bool
{
    if (!function_exists('imagecreatefromjpeg')) return false;
    $im = @imagecreatefromjpeg($src);
    if (!$im) return false;
    $w = imagesx($im); $hh = imagesy($im); $k = min(1, CAM_THUMB_PX / max($w, $hh));
    $tw = max(1, (int)round($w * $k)); $th = max(1, (int)round($hh * $k));
    $t = imagecreatetruecolor($tw, $th);
    imagecopyresampled($t, $im, 0, 0, 0, 0, $tw, $th, $w, $hh);
    $ok = imagejpeg($t, $dst . '.tmp', 75) && rename($dst . '.tmp', $dst);
    imagedestroy($im); imagedestroy($t);
    return $ok;
}

// 古い写真を消す (config.php の $HPX_CAM_KEEP_DAYS より前の日のフォルダ。0 なら消さない)
function cam_gc(string $dir, int $now): void
{
    $keep = (int)($GLOBALS['HPX_CAM_KEEP_DAYS'] ?? 365);
    if ($keep <= 0) return;
    $limit = date('Ymd', $now - $keep * 86400);
    foreach (cam_days($dir) as $d) {
        if ($d >= $limit) break;
        dir_remove($dir . '/' . $d);
    }
}

// 見られるカメラ: id => [o(持ち主), dir, c(cam.json), own(自分のか)]
//   自分のカメラはすべて。ほかの人のカメラは、共有された蜂場に紐づいているものだけ (site_load() を使うので hpx_site.php を読んだページから呼ぶ)
function cams_visible(): array
{
    global $UID;
    static $out = null;
    if ($out !== null) return $out;
    $out = [];
    if ($UID === demo_uid()) demo_cam_fill();
    $aps = site_load()['apiaries'];
    foreach (array_merge([$UID], shared_owners($UID)) as $o) {
        foreach (glob(cams_dir((string)$o) . '/*/cam.json') ?: [] as $p) {
            $id = basename(dirname($p));
            if (!cam_id_ok($id) || isset($out[$id])) continue;
            $c = json_load($p);
            $aid = (string)($c['apiary'] ?? '');
            if ($o !== $UID && !(isset($aps[$aid]) && $aps[$aid]['_o'] === $o)) continue;
            $out[$id] = ['o' => (string)$o, 'dir' => dirname($p), 'c' => $c, 'own' => $o === $UID];
        }
    }
    uasort($out, fn($a, $b) => strcmp(cam_name($a['c'], ''), cam_name($b['c'], '')));
    return $out;
}

// メニューに「カメラ」を出すか。hpx_site.php を読まないページ (sensor.php) 用で、cams_visible() と同じ決まり
//   (自分のカメラ、またはチームで見られる蜂場に置いた共有のカメラが1台でもあれば true)
function cams_in_menu(): bool
{
    global $UID;
    if (function_exists('site_load')) return (bool)cams_visible();
    if ($UID === demo_uid()) demo_cam_fill();
    foreach (array_merge([$UID], shared_owners($UID)) as $o) {
        foreach (glob(cams_dir((string)$o) . '/*/cam.json') ?: [] as $p) {
            if (!cam_id_ok(basename(dirname($p)))) continue;
            if ((string)$o === $UID) return true;
            $aid = (string)(json_load($p)['apiary'] ?? '');
            if ($aid !== '' && apiary_role((string)$o, $aid, $UID) !== null) return true;
        }
    }
    return false;
}

// デモ用アカウントの見本の写真: img/demo_cam/ の写真 (何枚でも) を順に使い、3日前・2日前・きのうの 5:00〜18:50 に10分ごとの写真として
//   見本のカメラに入れる (朝夕は少し暗く、日ごとに少しずつ明るさを変える)。日付が変わったら入れ直す (いつも直近の3日分)。
//   写真が無い・GD が無い・$HPX_DEMO_DUMMY = false なら何もしない
//   img/demo_cam/<番号>/ ごとに1台 (DEMO_CAMS の名前、ID は DE000000CA<番号2けた>)
const DEMO_CAMS = [1 => '山の巣箱１', 2 => '巣箱２', 3 => '巣箱３'];
function demo_cam_fill(): void
{
    $uid = demo_uid();
    if ($uid === '' || !demo_dummy_on() || !function_exists('imagecreatefromjpeg')) return;
    foreach (DEMO_CAMS as $no => $name) {
        $srcs = glob(__DIR__ . '/img/demo_cam/' . $no . '/*.jpg') ?: [];
        if ($srcs) demo_cam_fill_one(sprintf('DE000000CA%02d', $no), $name, $srcs);
    }
}
function demo_cam_fill_one(string $camId, string $camName, array $srcs): void
{
    $uid = demo_uid();
    sort($srcs);
    $dir = cam_dir($uid, $camId);
    $today = date('Ymd');
    $flag = $dir . '/.demo_day';
    $mark = $today . '|v3';   // 作り方を変えたら v の数を上げる (その日のうちでも作り直す)
    if ((string)@file_get_contents($flag) === $mark) return;
    @mkdir($dir, 0700, true);
    $lock = fopen($dir . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return;
    if ((string)@file_get_contents($flag) !== $mark) {
        @set_time_limit(120);
        foreach (cam_days($dir) as $d) dir_remove($dir . '/' . $d);
        $ims = array_values(array_filter(array_map(fn($p) => @imagecreatefromjpeg($p), $srcs)));
        $shot = 0; $n = 0; $i = 0;
        for ($k = 3; $k >= 1 && $ims; $k--) {
            $day = date('Ymd', strtotime('-' . $k . ' day', strtotime($today)));
            @mkdir($dir . '/' . $day, 0700, true);
            for ($m = 5 * 60; $m < 19 * 60; $m += 10) {
                $f = sprintf('%02d%02d00', intdiv($m, 60), $m % 60);
                $src = $ims[intdiv($i++, 3) % count($ims)];   // 3枚ずつ同じ写真
                $im = imagecreatetruecolor(imagesx($src), imagesy($src));
                imagecopy($im, $src, 0, 0, 0, 0, imagesx($src), imagesy($src));
                // 明るさ: 12時がいちばん明るく、朝夕は暗い。日ごとにも少し変える
                $b = (int)round(-70 * (abs($m - 720) / 420) ** 2 + ($k - 2) * 8 + (crc32($day . $f) % 7) - 3);
                if ($b !== 0) imagefilter($im, IMG_FILTER_BRIGHTNESS, $b);
                $to = $dir . '/' . $day . '/' . $f . '.jpg';
                if (imagejpeg($im, $to, 80)) {
                    cam_thumb($to, substr($to, 0, -4) . '_t.jpg');
                    $shot = max($shot, (int)strtotime($day . ' ' . $f));
                    $n++;
                }
                imagedestroy($im);
            }
        }
        foreach ($ims as $im) imagedestroy($im);
        // 置き場所: 巣箱のあるいちばん上の蜂場の巣箱。カメラと同じ名前の巣箱、無ければ n台目を n番目の巣箱に (デモでは設定を変えられないので毎回決め直す)
        $sj = json_load(account_site_dir($uid) . '/site.json');
        $aps = is_array($sj['apiaries'] ?? null) ? $sj['apiaries'] : [];
        $hv = is_array($sj['hives'] ?? null) ? $sj['hives'] : [];
        $byOrder = fn($a, $b) => ((int)($a['order'] ?? 0) <=> (int)($b['order'] ?? 0)) ?: strcmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
        uasort($aps, $byOrder); uasort($hv, $byOrder);
        $ord = is_array($sj['apiary_order'] ?? null) ? array_map('strval', $sj['apiary_order']) : [];
        $apIds = array_values(array_unique(array_merge(array_values(array_filter($ord, fn($k) => isset($aps[$k]))), array_map('strval', array_keys($aps)))));
        $apSel = $apIds[0] ?? ''; $hvIds = [];
        foreach ($apIds as $k) {
            $ids = array_map('strval', array_keys(array_filter($hv, fn($h) => is_array($h) && (string)($h['apiary'] ?? '') === $k)));
            if ($ids) { $apSel = $k; $hvIds = $ids; break; }
        }
        $camNo = (int)substr($camId, -2);
        $hvSel = (string)($hvIds[$camNo - 1] ?? '');
        foreach ($hvIds as $k) if ((string)($hv[$k]['name'] ?? '') === $camName) $hvSel = $k;
        cam_update($uid, $camId, function (array $x) use ($shot, $n, $apSel, $hvSel, $camName) {
            $x['name'] = $camName;
            $x['apiary'] = $apSel;
            $x['hive'] = $hvSel;
            $x['last'] = time(); $x['shot'] = $shot; $x['n'] = $n; $x['via'] = ''; $x['bv'] = 4.62; $x['rssi'] = -64;
            $x['w'] = 640; $x['h'] = 480; $x['iv'] = 10; $x['h0'] = 5; $x['h1'] = 19;
            $x['created'] = $x['created'] ?? time();
            return $x;
        });
        file_put_contents($flag, $mark);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

// --- ファームの自動更新の確認 (HPX-CAM v1.14 から。HPX-Core v1.55〜 と同じ名前で写真といっしょに届く) ---
// otar = 0 まだ / 1 最新 / 2 更新を始めた / -1 マニフェストを読めない / -2 ダウンロード・書き込みの失敗
// otat = 確認した時刻、otasb = サーバーの版、otae = 失敗の番号、otakb = 受け取れた KB、otanext = 次の確認の時刻
// otaoff = 確認しない理由 (1 チェックがオフ / 2 送信先が https でない / 3 HPX-Core 中継)
const CAM_OTA_MIN_VBAT = 4.0;   // HPX-CAM のファームの OTA_MIN_VBAT と同じ (これより電池が低いと自動更新しない)
function cam_ota_from_get(): ?array
{
    $g = fn(string $k) => (isset($_GET[$k]) && is_numeric($_GET[$k])) ? (int)$_GET[$k] : null;
    if ($g('otaoff') !== null) return ['off' => max(1, min(3, (int)$g('otaoff')))];
    if ($g('otar') === null) return null;
    return [
        'r' => max(-2, min(2, (int)$g('otar'))),
        't' => (int)($g('otat') ?? 0),
        'sb' => (int)($g('otasb') ?? 0),
        'e' => (int)($g('otae') ?? 0),
        'next' => (int)($g('otanext') ?? 0),
        'kb' => $g('otakb') !== null ? max(0, min(65535, (int)$g('otakb'))) : null,
    ];
}

// 届いた fw・ota を cam.json に入れる (版が変わったら前の版と時刻も)。送ってこない古い版は消す
function cam_ota_apply(array $x, int $now): array
{
    $fw = (isset($_GET['fw']) && ctype_digit((string)$_GET['fw']) && (int)$_GET['fw'] > 0 && (int)$_GET['fw'] < 100000) ? (int)$_GET['fw'] : 0;
    if ($fw > 0 && isset($x['fw']) && (int)$x['fw'] > 0 && (int)$x['fw'] !== $fw) { $x['fw_prev'] = (int)$x['fw']; $x['fw_at'] = $now; }
    $o = cam_ota_from_get();
    if ($o !== null) $x['ota'] = $o; else unset($x['ota']);
    return $x;
}

function cam_fw_text(int $b): string { return 'v' . intdiv($b, 100) . '.' . sprintf('%02d', $b % 100); }

// カメラのページに出す「自動更新」の行 (HTML)。出すものが無ければ ''
function cam_ota_html(array $c): string
{
    $cur = (int)($c['fw'] ?? 0);
    if ($cur <= 0) return '';
    $srv = 0;
    $mf = @file(__DIR__ . '/firmware/manifest_cam.txt', FILE_IGNORE_NEW_LINES);
    if (is_array($mf) && isset($mf[0])) $srv = (int)trim(preg_replace('/^\xEF\xBB\xBF/', '', $mf[0]));
    $parts = [];
    if ($srv > 0) $parts[] = 'サーバーの最新 ' . cam_fw_text($srv) . ($cur < $srv ? ' <span class="ng">まだ更新されていません</span>' : '');
    if (!empty($c['fw_prev']) && !empty($c['fw_at'])) $parts[] = h(date('n/j H:i', (int)$c['fw_at'])) . ' に ' . cam_fw_text((int)$c['fw_prev']) . ' から変わりました';
    $o = $c['ota'] ?? null;
    if (is_array($o)) {
        if (isset($o['off'])) {
            $t = [1 => 'しない (カメラの動作設定で「ファームウェアを自動更新する」がオフ)', 2 => 'しない (送信先のURLが https:// でない)',
                  3 => 'しない (HPX-Core 中継のときは、カメラの管理画面から手で入れます)'][(int)$o['off']] ?? 'しない';
        } else {
            $ot = (int)($o['t'] ?? 0) > 0 ? date('n/j H:i', (int)$o['t']) . ' ' : '';
            $sb = (int)($o['sb'] ?? 0); $er = (int)($o['e'] ?? 0);
            switch ((int)($o['r'] ?? 0)) {
                case 1: $t = h($ot) . '最新です'; break;
                case 2: $t = h($ot) . cam_fw_text($sb) . ($sb <= $cur ? ' に更新しました' : ' に更新しようとしました <span class="ng">(終わる前に止まった可能性があります)</span>'); break;
                case -1: $t = h($ot) . '<span class="ng">マニフェスト (firmware/manifest_cam.txt) を読めませんでした (番号 ' . $er . ')</span>'; break;
                case -2: $t = h($ot) . '<span class="ng">' . cam_fw_text($sb) . ' のダウンロード・書き込みに失敗しました (番号 ' . $er
                    . (isset($o['kb']) && $o['kb'] !== null ? '、受け取れたのは約 ' . (int)$o['kb'] . ' KB' : '') . ')</span>'; break;
                default: $t = 'まだ確認していません';
            }
            $nx = (int)($o['next'] ?? 0);
            if ($nx > 0 && (int)($o['r'] ?? 0) !== 1) $t .= ' ・ 次の確認 ' . h(date('n/j H:i', $nx)) . ' ごろより後の撮影のとき';
            if (isset($c['bv']) && (float)$c['bv'] > 1 && (float)$c['bv'] < CAM_OTA_MIN_VBAT)
                $t .= ' ・ <span class="ng">電池が ' . number_format(CAM_OTA_MIN_VBAT, 1) . 'V より低いので、自動更新しません</span>';
        }
        $parts[] = '自動更新の確認: ' . $t;
    } elseif ($cur < 114) {
        $parts[] = 'カメラを v1.14 以降にすると、ここに自動更新の確認の結果が出ます';
    }
    return $parts ? 'ファームの更新: ' . implode(' ・ ', $parts) : '';
}
