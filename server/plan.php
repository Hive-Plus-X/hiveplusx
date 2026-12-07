<?php
// 有料プランのページ (hpx_pay.php)。支払いの状態を見て、決済サービスの支払いページへ移る・解約する。
//   支払いが済んでいなくても開ける (PAY_OPEN_PAGES)。有料プランを使っていないサーバーでは、そう出すだけ。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';

$S = pay_status($ME);
// 支払いの確認が届いたか (下の自動の確認が使う)。JSON で返す
if (isset($_GET['st'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => $S['ok']]);
    exit;
}
$P = is_array($ME['pay'] ?? null) ? $ME['pay'] : [];
$subLive = (string)($P['sub'] ?? '') !== '' && in_array((string)($P['st'] ?? ''), ['ACTIVE', 'PENDING'], true);

if (is_post()) {
    $act = (string)($_POST['act'] ?? '');
    if (!pay_on() || pay_exempt($ME)) redirect('plan.php');
    if ($act === 'checkout') {
        if ($subLive && empty($P['fail']) && empty($P['cancel_at'])) redirect('plan.php', 'お支払いはもう済んでいます。');
        [$url, $err] = pay_call('checkout', $ME);
        if ($url === '') redirect('plan.php', $err);
        $_SESSION['pay_ck'] = time();   // 支払いから戻ってきたとき、確認を待つため
        header('Location: ' . $url);   // 決済サービスの支払いページへ (カード番号はそちらで入れる)
        exit;
    }
    if ($act === 'cancel' && $subLive) {
        if (empty($_POST['sure'])) redirect('plan.php#cancel', '「解約します」にチェックを入れてから押してください。');
        [$ok, $msg] = pay_call('cancel', (string)$P['sub']);
        pay_log('cancel by user ' . $UID . ' ' . ($ok ? 'ok ' . $msg : 'NG ' . $msg));
        if (!$ok) redirect('plan.php', '解約できませんでした (' . $msg . ')。サーバー管理者にお知らせください。');
        pay_set($UID, ['cancel_at' => $msg !== '' ? $msg : date('Y-m-d')]);
        redirect('plan.php', '解約の手続きをしました。' . ($msg !== '' ? date('Y年n月j日', (int)strtotime($msg)) . 'からは支払いが止まります。' : ''));
    }
    redirect('plan.php');
}

page_head('有料プラン', 'plan.php');
echo flash_html();
echo '<h2>有料プラン</h2><div class="card form">';
if (!pay_on()) {
    echo '<p>このサーバーでは有料プランを使っていません。支払いは要りません。</p></div></body></html>';
    exit;
}
// 支払いから戻ってきたとき (支払いページへ移ってから1時間のうち、または ?done=1) は、Square からの確認を待って自動で開き直す
if (!$S['ok'] && !pay_exempt($ME) && (isset($_GET['done']) || time() - (int)($_SESSION['pay_ck'] ?? 0) < 3600)) {
    echo '<p class="card flash" id="paywait">お手続きありがとうございます。お支払いの確認を待っています… <span class="muted">(ふつう数秒〜数分。確認できたら自動で蜂場のページへ移ります)</span></p>'
        . '<script>(function(){var n=0;function chk(){n++;fetch("plan.php?st=1",{cache:"no-store",credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){'
        . 'if(j.ok){location.href="apiary.php";return}if(n<60)setTimeout(chk,5000);else document.getElementById("paywait").innerHTML="お支払いの確認がまだ届いていません。しばらくしてから<a href=\\"plan.php\\">このページを開き直して</a>ください。"'
        . '}).catch(function(){if(n<60)setTimeout(chk,5000)})}setTimeout(chk,3000)})();</script>';
}
echo '<dl class="info"><dt>今の状態</dt><dd>' . ($S['ok'] ? '<span class="ok">' : '<span class="ng">') . h(pay_status_text($S)) . '</span>'
    . '</dd></dl>';
$text = trim((string)($HPX_PAY_PLAN_TEXT ?? ''));
if ($text !== '' && !pay_exempt($ME)) echo '<p>' . nl($text) . '</p>';

if (pay_exempt($ME)) {
    echo '<p class="muted">このアカウントは支払いなしで使えます。</p>';
} elseif (pay_missing()) {
    echo '<p class="warn">有料プランの準備がまだ終わっていません。サーバー管理者にお知らせください。</p>';
} else {
    $needPay = !$subLive || !empty($P['fail']) || !empty($P['cancel_at']);
    if ($needPay) {
        echo '<form method="post">' . csrf_field() . '<input type="hidden" name="act" value="checkout">'
            . '<p><button type="submit">' . h(PAY_PROVIDERS[pay_provider()]) . ' の支払いページへ進む</button></p></form>'
            . '<p style="color:#c62828;font-size:1.1em">メールアドレスは、HPX-note のログインと同じ <b>' . h((string)$ME['email']) . '</b> を使ってください (違うと、お支払いがこのアカウントに結びつきません)。</p>';
        if (!empty($P['fail'])) echo '<p class="muted">引き落としができなかったときは、ここから手続きし直すと、新しいカードで支払えます (前の定期支払いは自動で止まります)。</p>';
    }
    if ($subLive && empty($P['cancel_at'])) {
        echo '<details id="cancel" style="margin-top:1em"><summary class="muted">解約する</summary><form method="post">' . csrf_field() . '<input type="hidden" name="act" value="cancel">'
            . '<p class="muted">解約しても、支払い済みの期間の終わりまでは使えます。そのあとは、ログインするとこのページだけが出ます (データは消えません)。</p>'
            . '<p><label style="display:inline-flex;align-items:center;gap:4px"><input type="checkbox" name="sure" value="1"> 解約します</label></p>'
            . '<p><button type="submit">解約の手続きをする</button></p></form></details>';
    }
}
echo '</div>';
if (!$S['ok']) {
    echo '<p class="muted">データは消えていません。<a href="account.php">マイアカウント</a>からデータのダウンロードもできます。<a href="?logout=1">ログアウト</a></p>';
}
echo '</body></html>';
