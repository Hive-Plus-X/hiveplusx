<?php
// 有料プランの決済サービス: Square (https://developer.squareup.com/)。hpx_pay.php から読む。
//   支払い: サーバー管理者が Square の管理画面の「リンク決済」で作った定期支払いのリンク (HPX_SQUARE_LINK_URL) へ利用者を移す。
//     (最初は Checkout API で支払いリンクを作っていたが、2026-12-07 TARO の本番で Square の画面が「ご注文が完了しませんでした」になったので、管理画面のリンクだけにした)
//   知らせ: Webhook (pay_webhook.php) で subscription.created・subscription.updated・invoice.payment_made・invoice.scheduled_charge_failed を受ける。
//   相手のアカウントは、定期支払いのID (前に受けたもの) か、Square のお客さま情報のメールアドレス (= HPX-note のログインのメールアドレス) で探す。
//   ほかの用途 (お店の別の商品など) の定期支払いの知らせも同じ URL に届くので、設定したロケーション以外のものは無視する。
//   config.php: $HPX_SQUARE_TOKEN (アクセストークン)・$HPX_SQUARE_SIG_KEY (Webhook の署名キー)
//   サーバーの設定: HPX_PAY_MODE (sandbox = テスト / production = 本番)・HPX_SQUARE_LOCATION_ID・HPX_SQUARE_LINK_URL
//   2026-12-07 TARO が本番で、支払い → 知らせ → アカウントが使えるようになる まで確かめた。引き落としの失敗・解約は本物では未確認。
declare(strict_types=1);

const SQUARE_API_VERSION = '2026-11-18';   // Square の API の版 (Square-Version ヘッダー)

function square_base(): string
{
    $t = rtrim(trim((string)($GLOBALS['HPX_SQUARE_API'] ?? '')), '/');   // 試験用 (ふつうは書かない)
    if ($t !== '') return $t;
    return (string)($GLOBALS['HPX_PAY_MODE'] ?? 'sandbox') === 'production' ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';
}

// Square の API を呼ぶ。[HTTPの番号, 返事 (配列)]
function square_api(string $method, string $path, ?array $body = null): array
{
    $head = ['Content-Type: application/json', 'Accept: application/json', 'Square-Version: ' . SQUARE_API_VERSION,
        'Authorization: Bearer ' . trim((string)($GLOBALS['HPX_SQUARE_TOKEN'] ?? ''))];
    $url = square_base() . $path;
    $json = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $head, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8];
        if ($json !== null) $opt[CURLOPT_POSTFIELDS] = $json;
        curl_setopt_array($ch, $opt);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) return [0, ['errors' => [['detail' => $err]]]];
    } else {
        $ctx = ['method' => $method, 'header' => implode("\r\n", $head), 'timeout' => 20, 'ignore_errors' => true];
        if ($json !== null) $ctx['content'] = $json;
        $res = @file_get_contents($url, false, stream_context_create(['http' => $ctx]));
        $code = preg_match('#^HTTP/\S+\s+(\d+)#', (string)($http_response_header[0] ?? ''), $m) ? (int)$m[1] : 0;
        if ($res === false) return [0, ['errors' => [['detail' => '接続できませんでした']]]];
    }
    $j = json_decode((string)$res, true);
    return [$code, is_array($j) ? $j : []];
}

// エラーの文 (Square の返事から)
function square_err(int $code, array $j): string
{
    $e = $j['errors'][0] ?? [];
    return 'HTTP ' . $code . ' ' . trim((string)($e['code'] ?? '') . ' ' . (string)($e['detail'] ?? ''));
}

// 足りない設定の一覧
function pay_square_ready(): array
{
    $m = [];
    if (trim((string)($GLOBALS['HPX_SQUARE_TOKEN'] ?? '')) === '') $m[] = 'config.php の $HPX_SQUARE_TOKEN (アクセストークン)';
    if (trim((string)($GLOBALS['HPX_SQUARE_SIG_KEY'] ?? '')) === '') $m[] = 'config.php の $HPX_SQUARE_SIG_KEY (Webhook の署名キー)';
    if (trim((string)($GLOBALS['HPX_SQUARE_LOCATION_ID'] ?? '')) === '') $m[] = 'Square のロケーションID';
    if (square_link_url() === '') $m[] = 'Square の定期支払いのリンク';
    return $m;
}

function pay_square_webhook_help(): string
{
    return "1. Square Developer Console (developer.squareup.com) を開いてログイン\n"
        . "2. 目的の Application を Open → 左のメニューの「Webhooks」>「Subscriptions」→「Add subscription」\n"
        . "3. 以下を入力\n"
        . "　Add subscription: 任意の名前\n"
        . "　Notification URL: 上記 URL を貼り付ける\n"
        . "　API version: そのまま\n"
        . "　Events: 以下4つにチェック\n"
        . "　・invoice.payment_made: 毎回の支払いが済んだ\n"
        . "　・invoice.scheduled_charge_failed: 引き落としに失敗した\n"
        . "　・subscription.created: 定期支払いが始まった\n"
        . "　・subscription.updated: 定期支払いの状態が変わった (解約など)\n"
        . "4. 右上の Save をクリック\n"
        . "5. 保存すると出る「Signature key (署名キー)」を、config.php の \$HPX_SQUARE_SIG_KEY に書く (テストと本番では、登録先も署名キーも別です)";
}

// Square の管理画面 (リンク決済) で作った定期支払いのリンク
function square_link_url(): string
{
    $u = trim((string)($GLOBALS['HPX_SQUARE_LINK_URL'] ?? ''));
    return preg_match('#^https://[^\s"\'<>]+$#', $u) ? $u : '';
}

// 支払いページの URL を作る。[URL (できなければ ''), エラーの文]
function pay_square_checkout(array $u): array
{
    if (pay_square_ready()) return ['', '有料プランの設定が終わっていません。サーバー管理者にお知らせください。'];
    pay_log('checkout link ' . $u['id']);
    return [square_link_url(), ''];
}

// 定期支払いを解約する (Square では今の支払い期間の終わりに止まる)。[成功したか, 文]
function pay_square_cancel(string $sub): array
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $sub)) return [false, 'IDが正しくありません'];
    [$code, $j] = square_api('POST', '/v2/subscriptions/' . $sub . '/cancel', []);
    if ($code !== 200) return [false, square_err($code, $j)];
    return [true, (string)($j['subscription']['canceled_date'] ?? '')];
}

// つながるか確かめる (ロケーションの一覧を読み、設定したロケーションIDがあるか)。[成功したか, 文]
function pay_square_test(): array
{
    if (trim((string)($GLOBALS['HPX_SQUARE_TOKEN'] ?? '')) === '') return [false, 'config.php に $HPX_SQUARE_TOKEN がありません。'];
    [$code, $j] = square_api('GET', '/v2/locations');
    if ($code !== 200) return [false, 'Square につながりませんでした (' . square_err($code, $j) . ')。アクセストークンと、テスト / 本番の選択が合っているか確かめてください。'];
    $loc = trim((string)($GLOBALS['HPX_SQUARE_LOCATION_ID'] ?? ''));
    $names = [];
    foreach ((array)($j['locations'] ?? []) as $l) $names[(string)($l['id'] ?? '')] = (string)($l['name'] ?? '');
    $mode = (string)($GLOBALS['HPX_PAY_MODE'] ?? 'sandbox') === 'production' ? '本番' : 'テスト';
    if ($loc === '') return [true, 'Square (' . $mode . ") につながりました。\nロケーションID: " . implode('、', array_map(fn($k, $v) => $k . ' (' . $v . ')', array_keys($names), $names)) . '。'];
    if (!isset($names[$loc])) return [false, 'Square (' . $mode . ') にはつながりましたが、ロケーションID ' . $loc . ' が見つかりません。あるのは: ' . implode('、', array_keys($names))];
    return [true, 'Square (' . $mode . ') につながりました。ロケーション「' . $names[$loc] . '」があります。'];
}

// 署名を確かめる。Square の署名 = base64(HMAC-SHA256(署名キー, 登録した URL + 受け取った本文))
function square_sig_ok(string $raw, string $sig): bool
{
    $key = trim((string)($GLOBALS['HPX_SQUARE_SIG_KEY'] ?? ''));
    if ($key === '' || $sig === '') return false;
    // 登録した URL と1文字でも違うと合わないので、考えられる形を順に試す (config の $HPX_SQUARE_WEBHOOK_URL があればそれも)
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $urls = array_unique(array_filter([trim((string)($GLOBALS['HPX_SQUARE_WEBHOOK_URL'] ?? '')), pay_webhook_url(), 'https://' . $host . $uri, 'http://' . $host . $uri]));
    foreach ($urls as $u) if (hash_equals(base64_encode(hash_hmac('sha256', $u . $raw, $key, true)), $sig)) return true;
    return false;
}

// お客さまIDからメールアドレス
function square_customer_email(string $cust): string
{
    if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $cust)) return '';
    [$code, $j] = square_api('GET', '/v2/customers/' . $cust);
    return $code === 200 ? email_norm((string)($j['customer']['email_address'] ?? '')) : '';
}

// 定期支払いをアカウントに反映する。プランが違う (ほかの用途の) ものは無視
function square_take_subscription(array $s): void
{
    $sub = (string)($s['id'] ?? '');
    if ($sub === '') return;
    $u = pay_user_by_sub($sub);
    if (!$u) {
        // ほかの用途の定期支払いは無視する (ロケーションで見分ける)
        $loc = trim((string)($GLOBALS['HPX_SQUARE_LOCATION_ID'] ?? ''));
        if ($loc !== '' && (string)($s['location_id'] ?? '') !== $loc) { pay_log('ignore other location ' . $sub); return; }
        $email = square_customer_email((string)($s['customer_id'] ?? ''));
        $u = $email !== '' ? user_by_email($email) : null;
        if (!$u || ($u['status'] ?? '') === 'pending') { pay_unmatched('Square 定期支払い ' . $sub . ' (メール ' . ($email !== '' ? $email : '不明') . ')'); return; }
    }
    pay_apply_subscription((string)$u['id'], $sub, (string)($s['status'] ?? ''), (string)($s['charged_through_date'] ?? ''), (string)($s['customer_id'] ?? ''), (string)($s['canceled_date'] ?? ''));
}

// Webhook を受ける。[HTTPの番号, 返す文]
function pay_square_webhook(string $raw): array
{
    if (!square_sig_ok($raw, (string)($_SERVER['HTTP_X_SQUARE_HMACSHA256_SIGNATURE'] ?? ''))) {
        pay_log('webhook bad signature');
        return [403, 'bad signature'];
    }
    $e = json_decode($raw, true);
    if (!is_array($e)) return [400, 'bad json'];
    if (!pay_event_first((string)($e['event_id'] ?? ''))) return [200, 'dup'];
    $type = (string)($e['type'] ?? '');
    $obj = (array)($e['data']['object'] ?? []);
    if ($type === 'subscription.created' || $type === 'subscription.updated') {
        square_take_subscription((array)($obj['subscription'] ?? []));
    } elseif ($type === 'invoice.payment_made' || $type === 'invoice.scheduled_charge_failed') {
        $sub = (string)($obj['invoice']['subscription_id'] ?? '');
        $u = pay_user_by_sub($sub);
        if (!$u) {
            // 定期支払いの知らせより先に届いたとき: 定期支払いを読んで反映してみる
            if ($sub !== '' && preg_match('/^[A-Za-z0-9_-]{1,100}$/', $sub)) {
                [$code, $j] = square_api('GET', '/v2/subscriptions/' . $sub);
                if ($code === 200) square_take_subscription((array)($j['subscription'] ?? []));
                $u = pay_user_by_sub($sub);
            }
            if (!$u) return [200, 'ignored'];
        }
        $uid = (string)$u['id'];
        if ($type === 'invoice.payment_made') {
            pay_set($uid, ['fail' => null]);
            [$code, $j] = square_api('GET', '/v2/subscriptions/' . $sub);   // 支払い済みの最後の日を新しくする
            if ($code === 200) square_take_subscription((array)($j['subscription'] ?? []));
            pay_log('payment_made ' . $uid . ' ' . $sub);
        } else {
            if (empty($u['pay']['fail'])) {
                pay_set($uid, ['fail' => time()]);
                pay_mail($uid, 'fail');
            }
            pay_log('charge_failed ' . $uid . ' ' . $sub);
        }
    }
    return [200, 'ok'];
}
