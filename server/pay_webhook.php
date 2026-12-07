<?php
// 有料プランの決済サービスからの知らせ (Webhook) を受ける口。ログインはしない (決済サービスの署名で本物か確かめる)。
//   この URL を決済サービスの管理画面に登録する (サーバーの設定の「有料プラン設定」に出る)。中身は hpx_pay_<サービス>.php
declare(strict_types=1);
require __DIR__ . '/hpx_auth.php';

header('Content-Type: text/plain; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    echo 'ok';   // 決済サービスの管理画面から URL を確かめるとき
    exit;
}
$raw = (string)file_get_contents('php://input', false, null, 0, 1024 * 1024);
[$code, $msg] = pay_call('webhook', $raw);
http_response_code($code);
echo $msg;
