<?php
// 有料プラン (利用料の支払い) の共通部分。2026-12-07 TARO 要望。
//   「サーバーの設定」の「有料プラン設定」で HPX_PAY_ON をオンにしたときだけ動く (初期はオフで、今までの動きは変わらない)。
//   カード番号は HPX-note では受け取らない。決済サービスの支払いページ (Square など) へ移し、
//   決済サービスからの知らせ (Webhook、pay_webhook.php) で支払いの状態を受けて、アカウントを使える / 使えないにする。
//
//   決済サービスごとの処理は hpx_pay_<名前>.php に分ける (今は hpx_pay_square.php だけ)。ほかのサービスを足すときは、
//   同じ名前の関数 (pay_<名前>_ready・_checkout・_cancel・_webhook・_test) を持つファイルを作り、PAY_PROVIDERS に1行足す。
//
//   支払いの状態は users.json の各アカウントの pay に置く:
//     pay: {prov: 'square', sub: 定期支払いのID, cust: お客さまID, st: ACTIVE / PENDING / PAUSED / CANCELED / DEACTIVATED / COMPLETED,
//           thru: 'YYYY-MM-DD' (支払い済みの最後の日), fail: 引き落としに失敗した日時 (epoch、成功で消す), t: 最後に変わった日時}
//     pay_free: true = 支払いなしで使える (ユーザー管理で切り替える。今までの利用者・協力者など)
//   サーバーの設定 data/server.json の pay_since = 有料プランを初めてオンにした日時 (それより前からの利用者のお試し期間の始まり)
declare(strict_types=1);

// 選べる決済サービス (キー = ファイル名の hpx_pay_<キー>.php)
const PAY_PROVIDERS = ['square' => 'Square'];

// 有料プランを使わなくても開けるページ (支払いが済んでいなくても開ける)
const PAY_OPEN_PAGES = ['plan.php', 'account.php', 'backup.php', 'export.php'];

function pay_provider(): string
{
    $p = (string)($GLOBALS['HPX_PAY_PROVIDER'] ?? 'square');
    return isset(PAY_PROVIDERS[$p]) ? $p : 'square';
}

function pay_load_provider(): string
{
    $p = pay_provider();
    require_once __DIR__ . '/hpx_pay_' . $p . '.php';
    return $p;
}

// 決済サービスの関数を呼ぶ (例 pay_call('checkout', $u) → pay_square_checkout($u))
function pay_call(string $fn, ...$args)
{
    $p = pay_load_provider();
    return ('pay_' . $p . '_' . $fn)(...$args);
}

// 有料プランを使うか (設定でオンにしたとき)。初めてオンになった日時を覚える
function pay_on(): bool
{
    if (empty($GLOBALS['HPX_PAY_ON'])) return false;
    if (function_exists('server_conf') && empty(server_conf()['pay_since'])) server_conf_set(['pay_since' => time()]);
    return true;
}

// 設定がそろっているか。足りないものの一覧 (空ならそろっている)
function pay_missing(): array
{
    return pay_call('ready');
}

// 支払いが要らないアカウントか (サーバー管理者・デモ用アカウント・ユーザー管理で「支払いなし」にした人)
function pay_exempt(array $u): bool
{
    return !empty($u['admin']) || is_demo($u) || !empty($u['pay_free']);
}

// 無料お試しが終わる日時 (お試しなしなら 0)
function pay_trial_end(array $u): int
{
    $days = max(0, (int)($GLOBALS['HPX_PAY_TRIAL_DAYS'] ?? 0));
    if ($days === 0) return 0;
    $start = max((int)($u['created'] ?? 0), (int)(server_conf()['pay_since'] ?? 0));
    return $start + $days * 86400;
}

// 引き落としに失敗したあと、使えるままにしておく最後の日時 (失敗していなければ 0)
function pay_grace_end(array $u): int
{
    $f = (int)($u['pay']['fail'] ?? 0);
    return $f > 0 ? $f + max(0, (int)($GLOBALS['HPX_PAY_GRACE_DAYS'] ?? 7)) * 86400 : 0;
}

// 今の支払いの状態。['ok' => 使えるか, 'kind' => 種類, 'until' => 期限 (epoch、無ければ 0)]
//   kind: off (有料プランを使っていない) / free (支払いなし) / paid (支払い済み) / grace (引き落とし失敗・待っている間) /
//         canceled_left (解約したが支払い済みの期間が残っている) / trial (無料お試し中) / unpaid (使えない)
function pay_status(array $u): array
{
    if (!pay_on()) return ['ok' => true, 'kind' => 'off', 'until' => 0];
    if (pay_exempt($u)) return ['ok' => true, 'kind' => 'free', 'until' => 0];
    $p = is_array($u['pay'] ?? null) ? $u['pay'] : [];
    $st = (string)($p['st'] ?? '');
    $thru = (string)($p['thru'] ?? '');
    $thruEnd = preg_match('/^\d{4}-\d{2}-\d{2}$/', $thru) ? (int)strtotime($thru . ' 23:59:59') : 0;
    if (in_array($st, ['ACTIVE', 'PENDING'], true)) {
        $ca = (string)($p['cancel_at'] ?? '');
        if (empty($p['fail']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $ca)) {   // 解約の手続き済み: 止まる日の前日まで使える
            $caEnd = (int)strtotime($ca . ' 00:00:00') - 1;
            if (time() <= $caEnd) return ['ok' => true, 'kind' => 'canceled_left', 'until' => $caEnd];
        } elseif (empty($p['fail'])) return ['ok' => true, 'kind' => 'paid', 'until' => $thruEnd];
        $g = pay_grace_end($u);
        if (time() <= $g) return ['ok' => true, 'kind' => 'grace', 'until' => $g];
    } elseif ($thruEnd >= time()) {
        return ['ok' => true, 'kind' => 'canceled_left', 'until' => $thruEnd];
    }
    $te = pay_trial_end($u);
    if ($te > time()) return ['ok' => true, 'kind' => 'trial', 'until' => $te];
    return ['ok' => false, 'kind' => 'unpaid', 'until' => 0];
}

// 状態を人が読める文に
function pay_status_text(array $s): string
{
    $d = fn(int $t) => date('Y年n月j日', $t);
    switch ($s['kind']) {
        case 'off': return '有料プランは使っていません';
        case 'free': return '支払いは要りません';
        case 'paid': return '支払い済み' . ($s['until'] ? ' (' . $d($s['until']) . 'まで。続けて自動で支払われます)' : '');
        case 'grace': return '引き落としができませんでした。' . $d($s['until']) . 'までにお支払いください';
        case 'canceled_left': return '解約済み (' . $d($s['until']) . 'まで使えます)';
        case 'trial': return '無料お試し中 (' . $d($s['until']) . 'まで)';
        default: return 'お支払いが済んでいません';
    }
}

// auth_require() から呼ぶ。使えないアカウントは、支払いのページ (plan.php) へ移す
function pay_gate(array $u, string $page): void
{
    if (in_array($page, PAY_OPEN_PAGES, true)) return;
    if (pay_status($u)['ok']) return;
    header('Location: plan.php');
    exit;
}

// 上部に出す注意 (引き落とし失敗・お試しの残りが少ないとき)。無ければ ''
function pay_notice_html(array $u): string
{
    $s = pay_status($u);
    if ($s['kind'] === 'grace') return '<p class="card" style="border-color:#e0b4b4;background:#fff7f7">利用料の引き落としができませんでした。' . h(date('n月j日', $s['until'])) . 'までにお支払いがないと使えなくなります。<a href="plan.php">お支払いの手続き</a></p>';
    if ($s['kind'] === 'trial' && $s['until'] - time() < 7 * 86400) return '<p class="card">無料お試しは ' . h(date('n月j日', $s['until'])) . ' までです。<a href="plan.php">有料プランの手続き</a></p>';
    return '';
}

// 定期支払いのIDから、そのアカウントを探す
function pay_user_by_sub(string $sub): ?array
{
    if ($sub === '') return null;
    foreach (users_all() as $id => $u) if ((string)($u['pay']['sub'] ?? '') === $sub) return $u + ['id' => (string)$id];
    return null;
}

// アカウントの pay を書きかえる
function pay_set(string $uid, array $fields): void
{
    $u = user_get($uid);
    if (!$u) return;
    $p = is_array($u['pay'] ?? null) ? $u['pay'] : [];
    foreach ($fields as $k => $v) {
        if ($v === null) unset($p[$k]); else $p[$k] = $v;
    }
    $p['t'] = time();
    user_set($uid, ['pay' => $p]);
}

// 記録 (data/pay.log)。秘密は書かない
function pay_log(string $s): void
{
    @file_put_contents(data_dir() . '/pay.log', date('Y-m-d H:i:s') . ' ' . str_replace(["\r", "\n"], ' ', $s) . "\n", FILE_APPEND);
}

// 同じ知らせが2回届いたときは2回目を無視する (決済サービスは届いたと分かるまで送り直す)。初めてなら true
function pay_event_first(string $eventId): bool
{
    if ($eventId === '') return true;
    $first = true;
    json_update(data_dir() . '/pay_events.json', function (array $v) use ($eventId, &$first) {
        if (isset($v[$eventId])) { $first = false; return $v; }
        $v[$eventId] = time();
        if (count($v) > 2000) { asort($v); $v = array_slice($v, -1500, null, true); }
        return $v;
    });
    return $first;
}

// 支払いの状態が変わったときに本人へ送るメール
function pay_mail(string $uid, string $kind): void
{
    $u = user_get($uid);
    if (!$u) return;
    $plan = site_url('plan.php');
    $g = (int)($GLOBALS['HPX_PAY_GRACE_DAYS'] ?? 7);
    $m = [
        'paid' => ['【HPX】有料プランのお支払いを受け付けました', "有料プランのお支払いを受け付けました。ありがとうございます。\nこのまま HPX-note をお使いいただけます。\n\n" . site_url('apiary.php')],
        'fail' => ['【HPX】利用料の引き落としができませんでした', "有料プランの利用料の引き落としができませんでした。\nカードの有効期限や残高をお確かめください。" . $g . "日のうちにお支払いがないと、HPX-note が使えなくなります (データは消えません)。\n\nお支払いの手続き:\n" . $plan],
        'end' => ['【HPX】有料プランが終わりました', "有料プランが終わりました。HPX-note を続けて使うには、もう一度お手続きください (データは残っています)。\n\n" . $plan],
    ][$kind] ?? null;
    if ($m) account_mail((string)$u['email'], $m[0], $m[1] . "\n");
}

// 決済サービスから届いた定期支払いの状態を、アカウントに反映する (各決済サービスのファイルから呼ぶ)
//   $uid: 相手のアカウント、$sub: 定期支払いのID、$st: 状態、$thru: 支払い済みの最後の日、$cust: お客さまID、$cancelAt: 解約で止まる日
function pay_apply_subscription(string $uid, string $sub, string $st, string $thru, string $cust, string $cancelAt = ''): void
{
    $u = user_get($uid);
    if (!$u) return;
    $before = pay_status($u)['ok'];
    $old = (string)($u['pay']['sub'] ?? '');
    $oldSt = (string)($u['pay']['st'] ?? '');
    // 別の定期支払いに切り替わったとき (手続きをやり直したとき) は、前のものを止める
    if ($old !== '' && $old !== $sub && in_array($oldSt, ['ACTIVE', 'PENDING'], true) && in_array($st, ['ACTIVE', 'PENDING'], true)) {
        [$ok, $msg] = pay_call('cancel', $old);
        pay_log('old subscription cancel ' . $old . ' ' . ($ok ? 'ok' : 'NG ' . $msg));
    }
    $f = ['prov' => pay_provider(), 'sub' => $sub, 'st' => $st, 'cust' => $cust];
    if ($thru !== '') $f['thru'] = $thru;
    $f['cancel_at'] = $cancelAt !== '' ? $cancelAt : null;
    if ($old !== $sub) $f['fail'] = null;
    pay_set($uid, $f);
    $after = pay_status(user_get($uid) ?? [])['ok'];
    if ($old !== $sub && in_array($st, ['ACTIVE', 'PENDING'], true)) pay_mail($uid, 'paid');   // 新しく手続きしたとき
    if ($before && !$after) pay_mail($uid, 'end');
    pay_log('subscription ' . $uid . ' ' . $sub . ' ' . $st . ' thru=' . $thru);
}

// どのアカウントか分からなかった知らせ (支払いのときに別のメールアドレスを入れた場合など)。サーバーの設定に出す
function pay_unmatched(string $what): void
{
    pay_log('UNMATCHED ' . $what);
    json_update(data_dir() . '/pay_unmatched.json', function (array $v) use ($what) {
        $v[] = ['t' => time(), 'w' => $what];
        return array_slice($v, -50);
    });
}

// 決済サービスに渡す Webhook の URL (この URL を決済サービスの管理画面に登録する)
function pay_webhook_url(): string
{
    return site_url('pay_webhook.php');
}

// サーバーの設定の「有料プラン設定」の下に出す、状態と手順
function pay_admin_html(): string
{
    $o = '<div class="st-row"><b>決済サービスの管理画面に登録する Webhook の URL</b><br><input type="text" readonly value="' . h(pay_webhook_url()) . '" onclick="this.select()" style="width:100%">'
        . '<div class="muted">' . nl2br(h(pay_call('webhook_help'))) . '</div></div>';
    $miss = pay_missing();
    $o .= '<div class="st-row"><b>設定の確認</b><br>' . ($miss ? '<span class="ng">まだ足りません:</span> ' . h(implode('、', $miss)) : '<span class="ok">必要な設定はそろっています</span>')
        . (empty($GLOBALS['HPX_PAY_ON']) ? ' <span class="muted">(「有料プランを使う」がオフなので、まだ動いていません)</span>' : '') . '<div class="muted">ここは入れた値の一覧です。足りない値は、下のボタンで調べられます。</div></div>';
    $o .= '<form method="post" class="inl" id="paytest">' . csrf_field() . '<input type="hidden" name="act" value="paytest"><button type="submit">決済サービスにつながるか確かめる</button></form>'
        . '<div class="muted">ロケーションID とプランのバリエーションID が分からないときも、アクセストークンを config.php に書いて「テスト / 本番」を保存すれば、このボタンで一覧が出ます。</div>';
    $r = $_SESSION['paytest'] ?? null;
    unset($_SESSION['paytest']);
    if (is_array($r)) $o .= '<div class="card" style="margin-top:6px;' . ($r[0] ? 'background:#eef8f1;border-color:#b5dcc2' : 'background:#fff7f7;border-color:#e0b4b4') . '"><b>確かめた結果</b><br>'
        . nl2br(h(($r[0] ? '' : 'うまくいきませんでした: ') . (string)$r[1])) . '</div>';
    $un = json_load(data_dir() . '/pay_unmatched.json');
    if ($un) {
        $o .= '<details style="margin-top:8px"><summary class="warn">どのアカウントか分からなかった支払い (' . count($un) . ')</summary><div class="muted">支払いのときに、HPX-note に登録したものと違うメールアドレスが入れられた可能性があります。本人に確かめ、ユーザー管理でそのアカウントを「支払いなし」にするなどしてください。</div><ul>';
        foreach (array_reverse($un) as $e) $o .= '<li>' . h(date('Y-m-d H:i', (int)($e['t'] ?? 0)) . ' ' . (string)($e['w'] ?? '')) . '</li>';
        $o .= '</ul></details>';
    }
    return $o;
}
