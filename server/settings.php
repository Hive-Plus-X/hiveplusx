<?php
// サーバーの設定 (サーバー管理者だけ): config.php の設定のうち、画面で変えてよいものをここで変える。
//   保存した値はデータフォルダの server_settings.json に置き、config.php の値より優先する (hpx_config.php)。
//   config.php と同じ値にしたとき・「初期値に戻す」を選んだときは、保存した値を消す (config.php の値か初期値に戻る)。
//   秘密 (トークン・API キー) は config.php に書く。ここには設定済みかどうかだけ出す (HPX_SECRETS_ON_SCREEN)。メールのパスワードは画面で入れられる (2026-12-08)。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';
require_once __DIR__ . '/hpx_bear.php';   // クマの出没情報の取り込み状況
if (empty($ME['admin'])) {
    http_response_code(403);
    exit('このページはサーバー管理者だけが開けます。');
}

$DEFS = hpx_settings_def();
$GROUPS = array_diff_key(hpx_settings_groups(), array_flip(HPX_SITE_GROUPS));   // AI ヘルプ・デモは情報サイトの管理ページで

if (is_post()) {
    $act = (string)($_POST['act'] ?? '');
    if ($act === 'save') {
        $g = (string)($_POST['g'] ?? '');
        if (!isset($GROUPS[$g])) redirect('settings.php');   // 情報サイトの欄はここでは保存しない
        $in = is_array($_POST['v'] ?? null) ? $_POST['v'] : [];
        $reset = is_array($_POST['reset'] ?? null) ? $_POST['reset'] : [];
        $errs = hpx_settings_save($g, $in, $reset);
        redirect('settings.php#g_' . $g, $errs ? '保存しましたが、次の項目は直してください (前の値のままです)。 ' . implode(' / ', $errs) : '「' . $GROUPS[$g] . '」を保存しました。');
    }
    if ($act === 'testmail') {
        $to = (string)($ME['email'] ?? '');
        [$ok, $msg] = hpx_smtp_send([$to], (string)($HPX_MAIL_FROM ?? ''), '【HPX】テストメール',
            "サーバーの設定画面から送ったテストメールです。\nこのメールが届いていれば、メールの送信の設定は正しく動いています。\n\n" . site_url('settings.php') . "\n");
        redirect('settings.php#g_mail', $ok ? $to . ' にテストメールを送りました。届いたか確かめてください (迷惑メールのフォルダも)。' : 'テストメールを送れませんでした: ' . $msg);
    }
    if ($act === 'paytest') {
        [$ok, $msg] = pay_call('test');
        $_SESSION['paytest'] = [$ok, $msg];   // 結果はボタンのすぐ下に出す (ページの上の知らせはスクロールで見えないため)
        redirect('settings.php#paytest');
    }
    redirect('settings.php');
}

$saved = hpx_settings_saved();
page_head('サーバーの設定', 'settings.php');
echo flash_html();
echo '<style>.st-row{border-top:1px solid #eee;padding:8px 0}.st-row:first-of-type{border-top:0}.st-ch{display:inline-block;font-size:.8em;background:#F2A900;color:#1F2328;border-radius:10px;padding:0 8px;margin-left:6px}'
    . '.st-in input[type=text],.st-in input[type=number],.st-in select,.st-in textarea{max-width:100%}.st-in input[type=text]{width:28em}.st-in textarea{width:100%;min-height:5em}'
    . '.st-toc a{display:inline-block;margin:2px 10px 2px 0}details.stg{margin:0}details.stg>summary{cursor:pointer;list-style:none;border-bottom:2px solid #ccd;margin-top:1.2em}details.stg>summary::-webkit-details-marker{display:none}details.stg>summary h2{display:inline;border:0;margin:0;padding:0}details.stg>summary::before{content:"▶";display:inline-block;width:1.2em;color:#567;font-size:.9em}details.stg[open]>summary::before{content:"▼"}.st-cf{font-size:.85em;color:#777}</style>';
echo '<div class="card"><p class="st-toc">';
foreach ($GROUPS as $g => $gl) echo '<a href="#g_' . $g . '">' . h($gl) . '</a>';
echo '</p></div>';

foreach ($GROUPS as $g => $gl) {
    $items = array_filter($DEFS, fn($d) => $d['g'] === $g);
    $editable = array_filter($items, 'hpx_setting_editable');
    echo '<details class="stg" id="g_' . $g . '"><summary><h2>' . h($gl) . '</h2></summary><div class="card form">';
    if ($editable) echo '<form method="post">' . csrf_field() . '<input type="hidden" name="act" value="save"><input type="hidden" name="g" value="' . $g . '">';
    if ($g === 'notify') echo '<p class="muted">アカウントごとの値は、各自のセンサページの「お知らせの設定」(タスクのメールの時刻はマイアカウント) で変えられます。ここは、変えていないアカウントが使う初期値です。</p>';
    echo hpx_settings_rows($g);
    if ($editable) echo '<p><button type="submit">「' . h($gl) . '」を保存</button></p></form>';
    if ($g === 'line') {   // Webhook URL は LINE 側に貼るもの (2026-12-08 TARO: config.php の説明から移した)
        echo '<div class="st-row"><b>Webhook URL</b> <span class="muted">(LINE Developers に貼ります)</span><br><input type="text" readonly value="' . h(site_url('line_webhook.php')) . '" onclick="this.select()" style="width:100%;max-width:36em">'
            . '<div class="muted">LINE Developers → このチャネル →「Messaging API設定」の「Webhook URL」にこの URL を貼って「更新」し、「Webhookの利用」をオンにします。チャネルアクセストークン (長期) とチャネルシークレットは config.php に書きます。'
            . ' 今の状態: アクセストークン ' . (trim((string)($HPX_LINE_TOKEN ?? '')) !== '' ? '設定済み' : '未設定') . '、シークレット ' . (trim((string)($HPX_LINE_SECRET ?? '')) !== '' ? '設定済み' : '未設定') . '</div></div>';
    }
    if ($g === 'bear') echo bear_status_html();
    if ($g === 'pay') echo pay_admin_html();   // Webhook の URL・設定の確認・つながるか (hpx_pay.php)
    if ($g === 'mail') {
        echo '<form method="post" class="inl">' . csrf_field() . '<input type="hidden" name="act" value="testmail">'
            . '<button type="submit">自分 (' . h((string)($ME['email'] ?? '')) . ') にテストメールを送る</button></form> <span class="muted">保存してから押してください。</span>';
    }
    if ($g === 'secret' && !HPX_SECRETS_ON_SCREEN) {
        echo '<p class="muted">管理者のアカウントが乗っ取られたときに情報が漏れないよう、これらの項目はこの画面では扱いません。サーバーの config.php を直接書き換えてください。</p>';
    }
    echo '</div></details>';
}
// 欄はたたんでおき、押すと開く (2026-12-07 TARO 要望)。上の目次・保存のあとの #g_… では、その欄を開く
echo '<script>(function(){function op(){var h=location.hash.slice(1);if(!h)return;var e=document.getElementById(h);var d=e&&(e.tagName==="DETAILS"?e:e.closest("details.stg"));if(d){d.open=true;e.scrollIntoView();}}'
    . 'window.addEventListener("hashchange",op);op();})();</script>';
echo '</body></html>';
