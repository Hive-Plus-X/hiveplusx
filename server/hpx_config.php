<?php
// 設定の読み込み。config.php を読んだあと、歯車の「サーバーの設定」画面 (settings.php) で保存した値で上書きする。
//   画面で保存した値は データフォルダの server_settings.json {"HPX_MAIL_FROM": "...", ...} に置く (data/.htaccess で外から開けない)。
//   画面で保存していない項目は config.php の値のまま (書いていなければ初期値)。画面の「初期値に戻す」でそこへ戻る。
//   config.php に残すもの (画面では変えない): $HPX_DATA_DIR、初期設定の $HPX_VIEW_PASSWORD、前の版からの引き継ぎ用の
//   $HPX_TOKEN・$HPX_MAIL_TO、それと秘密 (トークン・API キー。HPX_SECRETS_ON_SCREEN を参照。メールのパスワードは画面でも入れられる)。
//   アプリ (hpx/) のページは hpx_auth.php から、サイト (hiveplusx.com) のページは直接これを読む。
declare(strict_types=1);

// 時刻は日本時間 (2026-12-08 TARO: config.php から外した。config.php に書けばそちらが優先)
date_default_timezone_set('Asia/Tokyo');
// エラーの記録 (hpx_errlog.php。PHP のエラーを data/errors/ に残す。サーバー管理者が歯車の「エラーの記録」で見る)
if (is_file(__DIR__ . '/hpx_errlog.php')) require_once __DIR__ . '/hpx_errlog.php';
require_once __DIR__ . '/config.php';
// config.php に書いていない項目の初期値 (2026-12-08: 配布する config.php を短くしたので、書いていなくても動くように)
//   データの保存先はこのフォルダの data/。前の版からの引き継ぎ用 ($HPX_TOKEN・$HPX_MAIL_TO) と情報サイト用の秘密は空
if (!isset($HPX_DATA_DIR) || trim((string)$HPX_DATA_DIR) === '') $HPX_DATA_DIR = __DIR__ . '/data';
foreach (['HPX_VIEW_PASSWORD', 'HPX_TOKEN', 'HPX_MAIL_TO', 'HPX_CRON_TOKEN', 'HPX_LINE_TOKEN', 'HPX_LINE_SECRET', 'HPX_AI_KEY',
          'HPX_SQUARE_TOKEN', 'HPX_SQUARE_SIG_KEY', 'HPX_HELP_KEY', 'HPX_HELP_GITHUB_TOKEN', 'HPX_REPORT_ADMIN_PW'] as $__hk) {
    if (!isset($GLOBALS[$__hk])) $GLOBALS[$__hk] = '';
}

// 秘密を画面で入れられるようにするか (false = config.php だけ。画面には「設定済み / 未設定」だけ出す)
const HPX_SECRETS_ON_SCREEN = false;

// 画面で変えられる項目。キー = config.php の変数名 ($ を除く)
//   g: 画面の欄、l: 名前、t: 種類 (str / email / url / int / float / bool / sel / text / terms / key / secret)、
//   key = 画面で入れられる API キー (読むだけの権限のキーなど、漏れても被害の小さいもの)。画面には末尾4文字だけ出し、空で保存すると今のまま、d: config.php に無いときの値、
//   o: 選択肢 (sel)、min・max: 数の範囲、u: 単位、hp: 説明
function hpx_settings_groups(): array
{
    return [
        'look' => 'HPX-note の表示',
        'mail' => 'メール設定',
        'notify' => 'お知らせの初期値',
        'users' => 'アカウントデータの設定',
        'cam' => 'HPX-CAM設定',
        'line' => 'LINE設定',
        'bear' => 'くまっぷ連携設定',
        'ai' => 'AI設定',
        'pay' => '有料プラン設定',
        'site_mail' => '情報サイトのメールの送り先',   // 情報サイトの管理ページで変える (2026-12-08 TARO)
        'help' => '情報サイトの AI ヘルプ',      // 情報サイトの管理ページ (report_admin.php) で変える
        'demo' => 'デモ用アカウント',            // 同上
        'secret' => 'パスワード・トークン・API キー (秘密)',
        'site_secret' => '情報サイトのパスワード・API キー (秘密)',   // 情報サイトの管理ページに出す
    ];
}

// 情報サイト (hiveplusx.com) の運営 (HPX の管理者) が決める欄。HPX-note の「サーバーの設定」には出さず、
// サイトの一番下の歯車から開く管理ページ (report_admin.php) で変える (2026-11-20 TARO 決定)
const HPX_SITE_GROUPS = ['site_mail', 'help', 'demo', 'site_secret'];

function hpx_settings_def(): array
{
    $ai = ['claude-opus-5-5' => 'Opus 5.5 (いちばん正確・高い)', 'claude-sonnet-5-5' => 'Sonnet 5.5 (中くらい)', 'claude-haiku-5-5' => 'Haiku 5.5 (いちばん安い)'];
    return [
        // 表示
        'HPX_ORG_NAME' => ['g' => 'look', 'l' => 'このサーバーを運営する組織名・団体名', 't' => 'str', 'd' => '', 'len' => 12, 'zen' => 8, 'han' => 12, 'hp' => '入力すると、HPX-noteのタイトルバーのロゴの横に「× 組織名」と出ます。', 'hpimg' => 'img/org_name_sample.png', 'hp2' => '全角8文字、半角英数字12文字が上限'],
        // メール
        'HPX_SMTP_USER' => ['g' => 'mail', 'l' => '送信用メールサーバーのログイン名', 't' => 'str', 'd' => '', 'hp' => 'お知らせやアラート送信に使うメールアカウントのログイン名。'],
        // パスワードも画面で (2026-12-08 TARO)。入れるだけで画面には出さない。メールサーバー・ログイン名を変えたら消える (hpx_settings_save)
        'HPX_SMTP_PASS' => ['g' => 'mail', 'l' => '送信用メールサーバーのパスワード', 't' => 'key', 'pw' => true, 'd' => '', 'hp' => 'Gmail のとき: Googleアカウントで2段階認証をオンにし、https://myaccount.google.com/apppasswords で作った16文字のアプリパスワードを入力。', 'hp2' => '保存したパスワードは画面に出ません。メールサーバーかログイン名を変えると消えるので、入れ直してください。'],
        'HPX_MAIL_FROM' => ['g' => 'mail', 'l' => '差出人メールアドレス', 't' => 'email', 'd' => '', 'hp' => '受け取った人に見える差出人。未入力ならログイン名が使われます。'],
        'HPX_SMTP_HOST' => ['g' => 'mail', 'l' => '送信メールサーバー (SMTP サーバー)', 't' => 'str', 'd' => 'smtp.gmail.com', 'hp' => 'Gmail なら smtp.gmail.com、さくらのメールなら 初期ドメイン (例 xxx.sakura.ne.jp)。'],
        // SMTP のポート番号は画面に出さない (2026-12-05 TARO): 暗号化の方法で決まる (tls = 587、ssl = 465)。ほかの番号が要るときだけ config.php に $HPX_SMTP_PORT を書く
        'HPX_SMTP_SECURE' => ['g' => 'mail', 'l' => '暗号化の方法', 't' => 'sel', 'd' => 'tls', 'o' => ['tls' => 'tls (ポート587)', 'ssl' => 'ssl (ポート465)']],
        'HPX_CONTACT_TO' => ['g' => 'site_mail', 'l' => 'サイトのお問い合わせの送り先', 't' => 'email', 'd' => '', 'hp' => '空なら support@hiveplusx.com。'],
        'HPX_REPORT_TO' => ['g' => 'site_mail', 'l' => '「作った・使ったレポート」が届いたときの知らせ先', 't' => 'email', 'd' => '', 'hp' => '空ならお問い合わせの送り先。'],
        // お知らせの設定 (秒の項目は 'mul' => 60 で画面では分)
        'HPX_HUB_MISSING_S' => ['g' => 'notify', 'l' => 'HPX-Core から届かないとき', 't' => 'int', 'd' => 6000, 'mul' => 60, 'min' => 10, 'max' => 10080, 'u' => '分', 'hp' => 'この時間届かなければ知らせます。電池版 (30 分ごとに送る) が1〜2回送れなかっただけでは知らせないよう、初期値は 100 分です。'],
        'HPX_ALERT_MISSING_S' => ['g' => 'notify', 'l' => 'HPX-F の記録ストップのアラート', 't' => 'int', 'd' => 3600, 'mul' => 60, 'min' => 10, 'max' => 10080, 'u' => '分'],
        'HPX_SENSOR_MISSING_S' => ['g' => 'notify', 'l' => 'HPX-W・HPX-TH・温湿度計の記録ストップのアラート', 't' => 'int', 'd' => 86400, 'mul' => 60, 'min' => 10, 'max' => 10080, 'u' => '分', 'hp' => '1440 分 = 24時間。'],
        'HPX_ALERT_BATT_V' => ['g' => 'notify', 'l' => 'HPX-F の電池電圧低下アラート', 't' => 'float', 'd' => 2.6, 'min' => 1, 'max' => 5, 'u' => 'V'],
        'HPX_W_BATT_V' => ['g' => 'notify', 'l' => 'HPX-W の電池電圧低下アラート', 't' => 'float', 'd' => 2.8, 'min' => 1, 'max' => 5, 'u' => 'V'],
        'HPX_TH_BATT_V' => ['g' => 'notify', 'l' => 'HPX-TH の電池電圧低下アラート', 't' => 'float', 'd' => 2.7, 'min' => 1, 'max' => 5, 'u' => 'V'],
        'HPX_CAM_BATT_V' => ['g' => 'notify', 'l' => 'HPX-CAM の電池電圧低下アラート', 't' => 'float', 'd' => 4.2, 'min' => 3, 'max' => 6, 'u' => 'V'],
        'HPX_BATT12_WARN_V' => ['g' => 'notify', 'l' => '12V バッテリーの電圧低下アラート', 't' => 'float', 'd' => 12.0, 'min' => 9, 'max' => 15, 'u' => 'V'],
        'HPX_BATT12_OK_V' => ['g' => 'notify', 'l' => '12V バッテリー電圧の復帰のお知らせ', 't' => 'float', 'd' => 12.6, 'min' => 9, 'max' => 15, 'u' => 'V', 'hp' => '知らせたあと、これ以上に戻ったら「戻りました」を知らせます。'],
        'HPX_TODO_MAIL_HOUR' => ['g' => 'notify', 'l' => 'タスクのお知らせメールを送る時刻', 't' => 'int', 'd' => 7, 'min' => 0, 'max' => 23, 'u' => '時'],
        // アカウントと利用者
        // HPX-note の URL (メールのリンクの元) は画面に出さない (2026-12-06 TARO: 開いたページ・機器の送り先から自動で決まる)。要るときだけ config.php に $HPX_SITE_URL
        'HPX_MAX_HUBS' => ['g' => 'users', 'l' => '1つのアカウントにつなげる HPX-Core の台数', 't' => 'int', 'd' => 5, 'min' => 0, 'max' => 1000, 'u' => '台', 'hp' => '0 なら無制限。サーバー管理者はいつも無制限。'],
        'HPX_MAX_CAMS' => ['g' => 'users', 'l' => '1つのアカウントにつなげるカメラの台数', 't' => 'int', 'd' => 5, 'min' => 0, 'max' => 1000, 'u' => '台', 'hp' => '0 なら無制限。'],
        'HPX_CONSENT_TEXT' => ['g' => 'users', 'l' => '登録のときに同意してもらう「データの利用」の文', 't' => 'text', 'd' => '', 'hp' => '空なら初期定型文。', 'hp2' => defined('A_CONSENT_DEFAULT') ? A_CONSENT_DEFAULT : ''],
        'HPX_TERMS_URL' => ['g' => 'users', 'l' => '利用規約のページの URL', 't' => 'url', 'd' => '', 'hp' => '空なら同意の文にリンクを付けません。'],
        'HPX_EXPORT_REMIND_DAYS' => ['g' => 'users', 'l' => 'サーバー管理者に全データのダウンロードを促すまで', 't' => 'int', 'd' => 30, 'min' => 0, 'max' => 3650, 'u' => '日', 'hp' => '0 なら知らせません。'],
        'HPX_USER_DL_REMIND_DAYS' => ['g' => 'users', 'l' => '利用者に自分のデータのダウンロードを促すまで', 't' => 'int', 'd' => 90, 'min' => 0, 'max' => 3650, 'u' => '日', 'hp' => '0 なら知らせません。'],
        // カメラ
        'HPX_CAM_KEEP_DAYS' => ['g' => 'cam', 'l' => '写真を残す日数', 't' => 'int', 'd' => 365, 'min' => 0, 'max' => 36500, 'u' => '日', 'hp' => 'これより古い日の写真は自動で消します (0 なら消さない)。カメラ1台で1年 約2GB。'],
        'HPX_CAM_AI_MODEL' => ['g' => 'cam', 'l' => '大きな変化を確かめる AI のモデル', 't' => 'sel', 'd' => 'claude-haiku-5-5', 'o' => $ai, 'hp' => 'Haiku で1回 約0.05円、Sonnet で 約1円。'],
        'HPX_CAM_AI_DAY_MAX' => ['g' => 'cam', 'l' => '1台・1日に AI に聞く回数の上限', 't' => 'int', 'd' => 20, 'min' => 0, 'max' => 1000, 'u' => '回', 'hp' => '0 なら上限なし。'],
        // 知らせたあと同じカメラで知らせない時間は、カメラの設定ページでカメラごとに (2026-12-06 TARO、hpx_cam.php の cam_quiet)
        // LINE
        'HPX_LINE_ADD_URL' => ['g' => 'line', 'l' => '友だち追加の URL', 't' => 'url', 'd' => '', 'hp' => '例 https://line.me/R/ti/p/@222xdxtk。マイアカウントの LINE 連携の説明に出します。'],
        // くまっぷ連携設定
        'HPX_KUMAP_KEY' => ['g' => 'bear', 'l' => 'くまっぷの API キー', 't' => 'key', 'd' => '', 'hp' => 'くまっぷと契約し、テナント設定ページで権限「points:read」(読むだけ) のキーを作って貼ります (kumap_tk__ で始まる)。'],
        'HPX_BEAR_BLINK_DAYS' => ['g' => 'bear', 'l' => '新しい情報のあと、熊のマークを点滅させる日数', 't' => 'int', 'd' => 7, 'min' => 0, 'max' => 365, 'u' => '日'],
        'HPX_KUMAP_API' => ['g' => 'bear', 'l' => 'くまっぷ API の URL', 't' => 'url', 'd' => '', 'hp' => '空なら決まった URL。くまっぷから変更の案内があったときだけ入れます。'],
        'HPX_KUMAP_WEB' => ['g' => 'bear', 'l' => 'くまっぷの画面の URL (お知らせのリンク)', 't' => 'url', 'd' => '', 'hp' => '空なら https://kumap-xenon.web.app'],
        // AI メモ
        'HPX_AI_MODEL' => ['g' => 'ai', 'l' => '読み取りに使うモデル', 't' => 'sel', 'd' => 'claude-opus-5-5', 'o' => $ai, 'hp' => 'Haiku にすると利用料はずっと安くなります (正確さは少し下がるかもしれません)。'],
        'HPX_AI_DAY_MAX' => ['g' => 'ai', 'l' => '1人が1日に記録できる回数', 't' => 'int', 'd' => 50, 'min' => 0, 'max' => 10000, 'u' => '回'],
        'HPX_AI_TERMS' => ['g' => 'ai', 'l' => '養蜂の用語集に足す言葉', 't' => 'terms', 'd' => [], 'hp' => '1行に1語。「正しい言葉 = 化けやすい書き方, 化けやすい書き方」と書きます。例: 待ち箱 = 町箱'],
        // 有料プラン (hpx_pay.php、2026-12-07)。秘密 (アクセストークン・署名キー) は config.php
        'HPX_PAY_ON' => ['g' => 'pay', 'l' => '有料プランを使う', 't' => 'bool', 'd' => false, 'hp' => 'オンにすると、支払いの済んでいない一般アカウントは、ログインすると支払いのページだけが出ます (データは消えず、HPX-Core からの記録も受け付けます)。サーバー管理者・デモ用アカウント・ユーザー管理で「支払いなし」にした人は対象外です。'],
        'HPX_PAY_PROVIDER' => ['g' => 'pay', 'l' => '決済サービス', 't' => 'sel', 'd' => 'square', 'o' => ['square' => 'Square']],
        'HPX_PAY_MODE' => ['g' => 'pay', 'l' => 'テスト / 本番', 't' => 'sel', 'd' => 'sandbox', 'o' => ['sandbox' => 'テスト (サンドボックス。お金は動きません)', 'production' => '本番'], 'hp' => 'テストと本番では、アクセストークン・署名キー・ロケーションID・定期支払いのリンクがすべて別です。切り替えたら config.php の値も入れ替えてください。'],
        'HPX_SQUARE_LOCATION_ID' => ['g' => 'pay', 'l' => 'Square のロケーションID', 't' => 'str', 'd' => '', 'len' => 100, 'hp' => 'Square Developer Console → Applications で該当するものを Open (ない場合は新規で作成) → 左のメニューの Locations → Production ボタンを選ぶ (テストのときは Sandbox) → 店名の横の Location ID をコピーして貼ります。下の「つながるか確かめる」でも一覧が出ます。'],
        'HPX_SQUARE_LINK_URL' => ['g' => 'pay', 'l' => 'Square の定期支払いのリンク', 't' => 'url', 'd' => '', 'hp' => 'Square の管理画面の「リンク決済」で、定期的なお支払い (毎月・毎年など) のリンクを作り、その URL を貼ります。料金と支払いの間隔はこのリンクで決まります。利用者が「支払いページへ進む」を押すと、このリンクへ移ります。'],
        'HPX_PAY_PLAN_TEXT' => ['g' => 'pay', 'l' => '利用者に見せる説明', 't' => 'text', 'd' => '', 'hp' => '支払いのページに出します。例: 月額 500円 (税込)。毎月自動でお支払いいただきます。いつでも解約できます。'],
        'HPX_PAY_TRIAL_DAYS' => ['g' => 'pay', 'l' => '無料お試しの日数', 't' => 'int', 'd' => 0, 'min' => 0, 'max' => 365, 'u' => '日', 'hp' => '登録してからこの日数は支払いなしで使えます (有料プランをオンにした時点で前からあるアカウントは、オンにした日から数えます)。0 ならお試しなし。'],
        'HPX_PAY_GRACE_DAYS' => ['g' => 'pay', 'l' => '引き落としに失敗したあと待つ日数', 't' => 'int', 'd' => 7, 'min' => 0, 'max' => 60, 'u' => '日', 'hp' => 'この日数は使えるままにして、画面とメールでお知らせします。'],
        // AI ヘルプ
        'HPX_HELP_MODEL' => ['g' => 'help', 'l' => '答えに使うモデル', 't' => 'sel', 'd' => 'claude-haiku-5-5', 'o' => $ai, 'hp' => 'Sonnet は Haiku の約20倍の料金。'],
        'HPX_HELP_DAY_MAX' => ['g' => 'help', 'l' => '1台の端末が1日に質問できる回数', 't' => 'int', 'd' => 20, 'min' => 0, 'max' => 10000, 'u' => '回'],
        'HPX_HELP_IP_DAY_MAX' => ['g' => 'help', 'l' => '同じ接続元 (IP) から1日に質問できる回数', 't' => 'int', 'd' => 60, 'min' => 0, 'max' => 100000, 'u' => '回'],
        'HPX_HELP_SITE_DAY_MAX' => ['g' => 'help', 'l' => 'サイト全体で1日に答える回数', 't' => 'int', 'd' => 300, 'min' => 0, 'max' => 100000, 'u' => '回'],
        'HPX_HELP_TURN_MAX' => ['g' => 'help', 'l' => '1つの対話で続けて質問できる回数', 't' => 'int', 'd' => 8, 'min' => 1, 'max' => 100, 'u' => '回'],
        'HPX_HELP_CACHE_TTL' => ['g' => 'help', 'l' => 'サイトの内容をキャッシュしておく時間', 't' => 'sel', 'd' => '5m', 'o' => ['5m' => '5分', '1h' => '1時間 (質問が数十分おきに来るとき)']],
        'HPX_HELP_GITHUB' => ['g' => 'help', 'l' => '答えに使う GitHub のリポジトリ', 't' => 'str', 'd' => 'Hive-Plus-X/hiveplusx', 'hp' => '「持ち主/名前」。空なら使いません。'],
        // デモ
        'HPX_DEMO_EMAIL' => ['g' => 'demo', 'l' => 'デモ用アカウントのメールアドレス', 't' => 'email', 'd' => '', 'hp' => 'このアカウントはパスワードを公開して誰でも試せます。空ならデモなし。'],
        'HPX_DEMO_READONLY' => ['g' => 'demo', 'l' => '見るだけにする (書き込みもできない)', 't' => 'bool', 'd' => false],
        'HPX_DEMO_RESET_HOUR' => ['g' => 'demo', 'l' => '毎日初期状態に戻す時刻', 't' => 'int', 'd' => 3, 'min' => 0, 'max' => 23, 'u' => '時'],
        'HPX_DEMO_AI_DAY_MAX' => ['g' => 'demo', 'l' => 'デモで AI を使える回数 (デモ全体・1日)', 't' => 'int', 'd' => 20, 'min' => 0, 'max' => 1000, 'u' => '回', 'hp' => 'AIメモ・記録と質問をするの合計。0 ならデモでは AI を使えません。1回 数円〜十数円の利用料がかかります。'],
        'HPX_DEMO_AI_USER_MAX' => ['g' => 'demo', 'l' => 'デモで1人 (1つのブラウザ) が1日に AI を使える回数', 't' => 'int', 'd' => 3, 'min' => 0, 'max' => 100, 'u' => '回'],
        'HPX_DEMO_DUMMY' => ['g' => 'demo', 'l' => 'センサの記録を見本の値で作る', 't' => 'bool', 'd' => true, 'hp' => 'オフなら届いた記録を使います。'],
        // 秘密
        'HPX_CRON_TOKEN' => ['g' => 'secret', 'l' => 'hpx_cron.php を URL から呼ぶときのトークン', 't' => 'secret', 'd' => ''],
        'HPX_REPORT_ADMIN_PW' => ['g' => 'site_secret', 'l' => '「作った・使ったレポート」の管理ページのパスワード', 't' => 'secret', 'd' => ''],
        'HPX_LINE_TOKEN' => ['g' => 'secret', 'l' => 'LINE のチャネルアクセストークン', 't' => 'secret', 'd' => ''],
        'HPX_LINE_SECRET' => ['g' => 'secret', 'l' => 'LINE のチャネルシークレット', 't' => 'secret', 'd' => ''],
        'HPX_AI_KEY' => ['g' => 'secret', 'l' => 'Claude の API キー (AIメモ・記録・カメラ)', 't' => 'secret', 'd' => ''],
        'HPX_SQUARE_TOKEN' => ['g' => 'secret', 'l' => 'Square のアクセストークン (有料プラン)', 't' => 'secret', 'd' => ''],
        'HPX_SQUARE_SIG_KEY' => ['g' => 'secret', 'l' => 'Square の Webhook 署名キー (有料プラン)', 't' => 'secret', 'd' => ''],
        // カメラ用の $HPX_CAM_AI_KEY は画面に出さない (2026-12-06 TARO: 同じキーを使う)。config.php に書けば今までどおりカメラだけ別のキー
        'HPX_HELP_KEY' => ['g' => 'site_secret', 'l' => 'Claude の API キー (AI ヘルプ。空なら AIメモのキー)', 't' => 'secret', 'd' => ''],
        'HPX_HELP_GITHUB_TOKEN' => ['g' => 'site_secret', 'l' => 'GitHub の読み取り用トークン (非公開リポジトリのときだけ)', 't' => 'secret', 'd' => ''],
    ];
}

function hpx_settings_path(): string
{
    return rtrim((string)($GLOBALS['HPX_DATA_DIR'] ?? (__DIR__ . '/data')), '/') . '/server_settings.json';
}

// 画面で保存した値 (無ければ空)
function hpx_settings_saved(): array
{
    $raw = @file_get_contents(hpx_settings_path());
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($j) ? $j : [];
}

// 画面で変えてよい項目か (秘密は HPX_SECRETS_ON_SCREEN のときだけ)
function hpx_setting_editable(array $d): bool
{
    return $d['t'] !== 'secret' || HPX_SECRETS_ON_SCREEN;
}

// 値を項目の種類に合わせる (おかしい値は null)
function hpx_setting_cast(array $d, $v)
{
    switch ($d['t']) {
        case 'int': return is_numeric($v) ? (int)$v : null;
        case 'float': return is_numeric($v) ? (float)$v : null;
        case 'bool': return (bool)$v;
        case 'terms':
            if (!is_array($v)) return null;
            $out = [];
            foreach ($v as $k => $vs) {
                if (!is_string($k) || $k === '') continue;
                $out[$k] = array_values(array_filter(array_map('strval', is_array($vs) ? $vs : [$vs]), fn($s) => $s !== ''));
            }
            return $out;
        case 'sel': return is_string($v) && isset($d['o'][$v]) ? $v : null;
        default: return is_scalar($v) ? (string)$v : null;
    }
}

// 入力を項目の種類に合わせて確かめる。[値, エラーの文 (なければ '')]
function hpx_st_parse(array $d, string $raw): array
{
    $raw = str_replace("\r\n", "\n", $raw);
    $t = $d['t'];
    if ($t !== 'text' && $t !== 'terms') $raw = trim($raw);
    switch ($t) {
        case 'int':
        case 'float':
            if ($raw === '' || !is_numeric($raw)) return [null, '数を入れてください'];
            $v = $t === 'int' ? (int)$raw : (float)$raw;
            if ($t === 'int' && (string)(int)$raw !== ltrim($raw, '+')) return [null, '整数を入れてください'];
            if (isset($d['min']) && $v < $d['min']) return [null, $d['min'] . ' 以上にしてください'];
            if (isset($d['max']) && $v > $d['max']) return [null, $d['max'] . ' 以下にしてください'];
            if (isset($d['mul'])) $v = $v * $d['mul'];   // 画面の単位 (分) → 保存の単位 (秒)
            return [$v, ''];
        case 'bool': return [$raw === '1', ''];
        case 'key':
            if (!empty($d['pw'])) {   // パスワード: 空白も使える。Gmail のアプリパスワードの「abcd efgh ijkl mnop」は空白を除く
                if (preg_match('/^[a-z]{4}( [a-z]{4}){3}$/', $raw)) $raw = str_replace(' ', '', $raw);
                return preg_match('/^[^\x00-\x1f]{1,300}$/u', $raw) ? [$raw, ''] : [null, '1行で、300文字までで入れてください'];
            }
            return preg_match('/^[\x21-\x7e]{8,300}$/', $raw) ? [$raw, ''] : [null, '空白のない英数字・記号で入れてください (コピーしたキーをそのまま貼ります)'];
        case 'sel': return isset($d['o'][$raw]) ? [$raw, ''] : [null, '選びなおしてください'];
        case 'email':
            if ($raw !== '' && !filter_var($raw, FILTER_VALIDATE_EMAIL)) return [null, 'メールアドレスの形になっていません'];
            return [$raw, ''];
        case 'url':
            $raw = rtrim($raw, '/') === '' ? '' : $raw;
            if ($raw !== '' && !preg_match('#^https?://[^\s"\'<>]+$#', $raw)) return [null, 'http:// か https:// で始まる URL にしてください'];
            return [$raw, ''];
        case 'text':
            $raw = trim($raw);
            if (mb_strlen($raw) > 3000) return [null, '3000文字までにしてください'];
            return [$raw, ''];
        case 'terms':
            $out = [];
            foreach (explode("\n", $raw) as $i => $ln) {
                $ln = trim($ln);
                if ($ln === '') continue;
                $p = preg_split('/\s*[=＝]\s*/u', $ln, 2);
                $word = trim((string)$p[0]);
                if ($word === '') return [null, ($i + 1) . '行目: 正しい言葉がありません'];
                $alts = isset($p[1]) ? preg_split('/\s*[,、，]\s*/u', trim($p[1])) : [];
                $out[$word] = array_values(array_filter(array_map('trim', $alts), fn($s) => $s !== ''));
            }
            return [$out, ''];
        default:
            if (preg_match('/[\x00-\x1f]/', $raw)) return [null, '1行で入れてください'];
            $len = (int)($d['len'] ?? 300);
            if (mb_strlen($raw) > $len) return [null, $len . '文字までにしてください'];
            if (isset($d['zen'], $d['han']) && function_exists('text_fit_zh') && text_fit_zh($raw, (int)$d['zen'], (int)$d['han']) !== $raw) return [null, '全角なら' . (int)$d['zen'] . '文字、半角なら' . (int)$d['han'] . '文字までにしてください'];
            return [$raw, ''];
    }
}

// 画面に出す形
function hpx_st_show(array $d, $v): string
{
    switch ($d['t']) {
        case 'bool': return $v ? 'オン' : 'オフ';
        case 'key': return trim((string)$v) === '' ? '' : (!empty($d['pw']) ? '設定済み' : '設定済み (末尾 ' . substr(trim((string)$v), -4) . ')');
        case 'sel': return (string)($d['o'][(string)$v] ?? (string)$v);
        case 'terms':
            $ls = [];
            foreach ((array)$v as $w => $alts) $ls[] = $w . ' = ' . implode(', ', (array)$alts);
            return implode("\n", $ls);
        default:
            if (isset($d['mul']) && is_numeric($v)) { $m = $v / $d['mul']; $v = $m == (int)$m ? (int)$m : round($m, 2); }   // 保存の単位 (秒) → 画面の単位 (分)
            $s = is_float($v) ? rtrim(rtrim(sprintf('%.2f', $v), '0'), '.') : (string)$v;
            return $s;
    }
}

function hpx_st_same(array $d, $a, $b): bool
{
    if ($d['t'] === 'float') return abs((float)$a - (float)$b) < 1e-9;
    if ($d['t'] === 'int') return (int)$a === (int)$b;
    if ($d['t'] === 'bool') return (bool)$a === (bool)$b;
    if ($d['t'] === 'key') return trim((string)$a) === trim((string)$b);
    return hpx_st_show($d, $a) === hpx_st_show($d, $b);
}


// 1つの欄 ($g) の入力を保存する。$in = $_POST['v']、$reset = $_POST['reset']。直してほしい項目の文の一覧を返す
//   config.php と同じ値のとき・「config.php の値に戻す」のときは、保存した値を消す
function hpx_settings_save(string $g, array $in, array $reset): array
{
    $errs = [];
    $set = [];
    $unset = [];
    foreach (hpx_settings_def() as $k => $d) {
        if ($d['g'] !== $g || !hpx_setting_editable($d)) continue;
        if (!empty($reset[$k])) { $unset[] = $k; continue; }
        if ($d['t'] !== 'bool' && !array_key_exists($k, $in)) continue;
        if ($d['t'] === 'key' && trim((string)($in[$k] ?? '')) === '') continue;   // 空なら今のキーのまま
        [$v, $err] = hpx_st_parse($d, (string)($in[$k] ?? ''));
        if ($err !== '') { $errs[] = $d['l'] . ': ' . $err; continue; }
        if (hpx_st_same($d, $v, $GLOBALS['HPX_CONFIG_FILE'][$k] ?? $d['d'])) $unset[] = $k;
        else $set[$k] = $v;
    }
    $path = hpx_settings_path();
    if (!is_dir(dirname($path))) @mkdir(dirname($path), 0755, true);
    $lock = @fopen($path . '.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    $c = hpx_settings_saved();
    // メールサーバーかログイン名が変わったら、画面で保存したパスワードを消す (2026-12-08)。
    //   乗っ取られた管理者アカウントでメールサーバーを別のものに変え、パスワードをそこへ送らせないため
    if ($g === 'mail' && !isset($set['HPX_SMTP_PASS'])) {
        foreach (['HPX_SMTP_HOST', 'HPX_SMTP_USER'] as $k) {
            $now = $GLOBALS[$k] ?? ($GLOBALS['HPX_CONFIG_FILE'][$k] ?? '');   // 今使っている値 (config.php にも画面にも無ければ初期値)
            $new = array_key_exists($k, $set) ? $set[$k] : (in_array($k, $unset, true) ? ($GLOBALS['HPX_CONFIG_FILE'][$k] ?? '') : $now);
            if (trim((string)$new) !== trim((string)$now)) { $unset[] = 'HPX_SMTP_PASS'; break; }
        }
    }
    foreach ($unset as $k) unset($c[$k]);
    $c = array_merge($c, $set);
    $tmp = $path . '.tmp';
    if (@file_put_contents($tmp, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) @rename($tmp, $path);
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    return $errs;
}

function hpx_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

// 1つの欄 ($g) の項目の入力欄 (HPX-note の settings.php と、情報サイトの report_admin.php で使う)
function hpx_settings_rows(string $g): string
{
    $o = '';
    $saved = hpx_settings_saved();
    foreach (array_filter(hpx_settings_def(), fn($d) => $d['g'] === $g) as $k => $d) {
        $cur = array_key_exists($k, $GLOBALS['HPX_SETTINGS_SHOWN'] ?? []) ? $GLOBALS['HPX_SETTINGS_SHOWN'][$k] : ($GLOBALS[$k] ?? $d['d']);
        $cfg = ($GLOBALS['HPX_CONFIG_FILE'][$k] ?? $d['d']);
        $changed = array_key_exists($k, $saved) && hpx_setting_editable($d);
        $o .= '<div class="st-row st-in"><label for="f_' . $k . '"><b>' . hpx_h($d['l']) . '</b>' . ($changed ? '<span class="st-ch">画面で変更</span>' : '') . '</label>';
        if (!hpx_setting_editable($d)) {
            $has = trim((string)(is_scalar($cur) ? $cur : '')) !== '';
            $o .= '<div>' . ($has ? '<span class="ok">設定済み</span>' : '<span class="muted">未設定</span>') . ' <span class="st-cf">config.php の $' . hpx_h($k) . ' に書きます</span></div></div>';
            continue;
        }
        $name = 'v[' . $k . ']';
        $id = ' id="f_' . $k . '"';
        switch ($d['t']) {
            case 'bool':
                $o .= '<label style="display:inline-flex;align-items:center;gap:4px"><input type="checkbox"' . $id . ' name="' . $name . '" value="1"' . ($cur ? ' checked' : '') . '> オン</label>';
                break;
            case 'sel':
                $o .= '<select' . $id . ' name="' . $name . '">';
                $opts = $d['o'];
                if (!isset($opts[(string)$cur])) $opts = [(string)$cur => (string)$cur] + $opts;
                foreach ($opts as $ov => $ol) $o .= '<option value="' . hpx_h((string)$ov) . '"' . ((string)$ov === (string)$cur ? ' selected' : '') . '>' . hpx_h((string)$ol) . '</option>';
                $o .= '</select>';
                break;
            case 'text':
            case 'terms':
                $o .= '<textarea' . $id . ' name="' . $name . '">' . hpx_h(hpx_st_show($d, $cur)) . '</textarea>';
                break;
            case 'key':
                $o .= '<input type="password"' . $id . ' name="' . $name . '" value="" autocomplete="new-password" spellcheck="false" style="width:100%;max-width:28em" placeholder="'
                    . hpx_h(hpx_st_show($d, $cur) !== '' ? hpx_st_show($d, $cur) : (!empty($d['pw']) ? 'パスワードを入れる' : 'キーを貼り付ける')) . '">';
                break;
            case 'int':
            case 'float':
                $o .= '<input type="number"' . $id . ' name="' . $name . '" value="' . hpx_h(hpx_st_show($d, $cur)) . '"' . ($d['t'] === 'float' ? ' step="0.01"' : ' step="1"')
                    . (isset($d['min']) ? ' min="' . $d['min'] . '"' : '') . (isset($d['max']) ? ' max="' . $d['max'] . '"' : '') . ' style="width:9em"> ' . hpx_h((string)($d['u'] ?? ''));
                break;
            default:
                $o .= '<input type="text"' . $id . ' name="' . $name . '" value="' . hpx_h(hpx_st_show($d, $cur)) . '"' . ($d['t'] === 'email' ? ' inputmode="email"' : ($d['t'] === 'url' ? ' inputmode="url"' : '')) . (isset($d['len']) ? ' maxlength="' . (int)$d['len'] . '"' : '') . '>';
        }
        if (!empty($d['hp'])) $o .= '<div class="muted">' . hpx_h($d['hp'])
            . (!empty($d['hpimg']) ? '<br><img src="' . hpx_h($d['hpimg']) . '" alt="見本" style="display:block;max-width:100%;height:auto;margin:4px 0">' : '')
            . (!empty($d['hp2']) ? (empty($d['hpimg']) ? '<br>' : '') . hpx_h($d['hp2']) : '') . '</div>';
        // 「config.php の値」は出さない (2026-12-05 TARO: 配布する config.php にはこの画面の項目を書かないため)。画面で変えた項目だけ、初期値 (config.php に書いてあればその値) に戻すチェックを出す
        if ($changed) $o .= '<div class="st-cf"><label style="display:inline-flex;align-items:center;gap:4px"><input type="checkbox" name="reset[' . $k . ']" value="1"> ' . ($d['t'] === 'key' ? (!empty($d['pw']) ? 'パスワードを消す' : 'キーを消す (この機能を止める)') : '初期値に戻す') . '</label></div>';
        $o .= '</div>';
    }
    return $o;
}

// config.php に書いてある値 (画面で上書きする前)。画面の「config.php の値」に出す
$HPX_CONFIG_FILE = [];
foreach (hpx_settings_def() as $__hk => $__hd) {
    $HPX_CONFIG_FILE[$__hk] = array_key_exists($__hk, $GLOBALS) ? $GLOBALS[$__hk] : $__hd['d'];
}
// 画面で保存した値で上書きする
foreach (hpx_settings_saved() as $__hk => $__hv) {
    $__hd = hpx_settings_def()[$__hk] ?? null;
    if ($__hd === null || !hpx_setting_editable($__hd)) continue;
    $__hv = hpx_setting_cast($__hd, $__hv);
    if ($__hv !== null) $GLOBALS[$__hk] = $__hv;
}
unset($__hk, $__hd, $__hv);
// 送り元が空なら、メールサーバーのログイン名 (メールアドレスの形のとき) を使う。画面には空のまま出す (HPX_SETTINGS_SHOWN)
$HPX_SETTINGS_SHOWN = ['HPX_MAIL_FROM' => $GLOBALS['HPX_MAIL_FROM'] ?? ''];
if (trim((string)($GLOBALS['HPX_MAIL_FROM'] ?? '')) === '' && filter_var(trim((string)($GLOBALS['HPX_SMTP_USER'] ?? '')), FILTER_VALIDATE_EMAIL)) {
    $GLOBALS['HPX_MAIL_FROM'] = trim((string)$GLOBALS['HPX_SMTP_USER']);
}
