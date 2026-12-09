// ====================================================================
// HPX_Core_v1_54.ino   Hive Plus X  (ESP32 養蜂IoT コア)
//
// v1.54 の変更 (TARO 2026-12-09: BroodMinder 重量計の電池が、30分の記録ごとに約70%と約95%を行き来する)
//   * BroodMinder は電池の値を2種類 (電圧からの残量% と、使った時間からの残りの量%) ほぼ交互に送ってくる。
//     v1.33 から「2種類の最後の値の低いほう」を記録しているが、覚えておく場所がふつうのメモリだったので、
//     記録のあいだ眠る使い方 (電池版・LTE-M版など) や再起動のたびに忘れ、そのとき先に届いた1種類だけが記録されていた。
//     覚えておく場所を眠っても消えないメモリ (RTC_DATA_ATTR) にした。電源を切るまでは2種類を覚えている
//
// v1.53 の変更 (TARO 2026-12-09: LTE-M版で「HPX-Core の時計が 540 分遅れています」)
//   * LTE-M の時刻合わせ(CatM の NTP、AT+CNTP)で、日本時間のつもりで読んでいた時刻が世界標準時(UTC)で返ってきて、
//     時計がちょうど9時間遅れていた。CatM には時差 0 で頼み、返ってきた時刻を UTC として読むようにした
//     (CatM が時差を足しても足さなくても同じ結果になる)
//   * LTE-M でもサーバーの返事の時刻(Date)を読むようにした(これまでは Wi-Fi・有線LAN だけ)
//   * 時刻合わせ(NTP)が成功したことになっていても、サーバーの時刻と2分以上ちがえばサーバーの時刻に合わせ直す
//
// v1.52 の変更 (TARO 2026-12-08: 設定画面に IIJmio の APN も書いて)
//   * 動作設定の APN の説明に IIJmio (iijmio.jp / mio@iij / iij) を足した(TARO の実機でタイプD がつながった)
//   * 「SORACOM を入れる」「IIJmio を入れる」ボタンで、APN・ユーザー名・パスワードの欄に入れられるようにした
//
// v1.51 の変更 (TARO 2026-12-08: LTE-M版の実機で CatM が返事をしなくなった)
//   * CatM (SIM7080G) との線の速さを 115200bps のままにした(921600bps に上げない)。
//     TARO の基板では 921600bps が通じず、そのとき元に戻す命令を 115200bps で送っていたので届かず、
//     SIM7080G が 921600bps を覚えたまま返事をしなくなっていた
//   * 115200bps で返事がないときは、921600・460800・230400bps で「115200bps に戻して」(AT+IPR=115200) を送る
//     (前の版で速さが変わってしまった CatM も自動で元に戻る)
//
// v1.50 の変更 (TARO 2026-12-08: センサの台数の上限を増やしたい → A 案に決定)
//   * 登録できるBLEセンサを 10台 → 32台 にした(受信済みの印を 16ビット → 32ビットに)。周辺検索の一覧も 12台 → 40台
//   * 記録の保存のしかたを変えた: 1つの大きなファイル → 小分けのファイル(/bl/、1つ204件 = 4080バイト、最大24個)
//       - 古い記録は一番古いファイルを消すだけ。今までは整理のたびに丸ごとコピーしていたので、128KB の半分しか使えなかった
//       - ためておける件数: 2400件 → 約4700〜4900件(PC で LittleFS を同じ設定で動かして、いっぱいにならないことを確かめた)
//       - v1.49 までの記録は、起動したときに小分けのファイルへ移す(送っていない記録もそのまま送られる)
//       - 書けなかったときは一番古いファイルを消してもう1回書く
//   * 「通信が途切れたときに本体にためておける記録: 約○日」を管理画面と「各種BLEセンサの記録」に出す
//     (登録台数と保存間隔から計算。1日より短いときは赤字で注意)。サーバーへ "keep_h"(時間)と "ble_max"(登録できる台数)を送る
//   ★ 実機では確かめていない
//
// v1.49 の変更 (TARO 2026-12-08: LTE-M の蜂場でも HPX-CAM の写真を送りたい。HPX-Core が起きている間だけ Wi-Fi の親機になって受け取る)
//   * 動作設定に「LTE-M のとき、HPX-CAM の写真を中継する」(初めはオフ)を足した
//   * ディープスリープで起きて、BLE センサを受け取り、LTE-M でサーバーへ送ったあと、管理用 Wi-Fi と同じ「HPX-Setup-xxxx」
//     (パスワードも同じ)を出して、HPX-CAM の写真を受け付ける。HPX-CAM が来なければ約45秒、写真を受けたら HPX-CAM が
//     離れて約12秒でやめる(長くても3分)。BLE の受信が終わってから出すので、BLE とは重ならない
//   * 写真は HPX-Core にためない。HPX-CAM から受け取りながら(1KB ずつ)、CatM でサーバーの cam_upload.php へそのまま送り、
//     サーバーの返事をそのまま HPX-CAM へ返す(送れなかった写真は HPX-CAM の microSD に残り、次に送り直す)。
//     送り先は送信先URLと同じフォルダの cam_upload.php、&core=<この Core の固有ID> を付ける(HPX-note のカメラの記録に残る)
//   * サーバーの返事の撮影の時間帯 (h0・h1) を覚えて、その外では Wi-Fi を出さない(電池を守る)
//   * HPX-CAM へ返事のヘッダー X-HPX-Relay で「起きる間隔(分)・起きてから中継を始めるまでの秒数」を伝える
//     (HPX-CAM v1.13 はこれに合わせて、HPX-Core が起きる区切りだけ、ちょうどよいころにつなぎに来る)
//   * HPX-CAM の時計合わせ用に /hpxtime (この Core の時刻) を足した
//   * 管理画面を開いている間(電源を入れてから約10分・常時稼働)も、管理用 Wi-Fi で中継する(HPX-CAM の接続テスト用)
//   * 管理画面のメイン画面に中継の状態(枚数・最後の時刻)、サーバーへ "crly"・"crlyng"(中継できた・できなかった枚数)
//   * LTE-M の送り方を「始める・本文・返事」の3つに分けた(中身の動きは同じ)
//   ★ 実機では確かめていない
//
// v1.48 の変更 (TARO 2026-12-08: 電池版がときどき送れず「届いていません」になる。12/5 から時計も少しずつずれている)
//   * 送れなかったとき、その場でもう1回だけやり直す(ディープスリープ・常時稼働とも)
//       - Wi-Fi につながらなかった: Wi-Fi をいったん切り、前回の親機の指定を使わずにつなぎ直す(最長 10 秒)
//       - サーバーへ送れなかった(返事がない・5xx): 2 秒待ってもう一度送る(Wi-Fi が切れていればつなぎ直す)
//   * 送れなかった理由を覚えておき、次に送るときにサーバーへ知らせる(HPX-note のセンサページ「受信の途切れ」に出す)
//       "lf" = 最後に送れなかった理由(wifi=Wi-Fi につながらない / http:数字=送信の結果。-1 はつながらない・名前が引けない等)
//       "lfb" = そのときの起動回数、"nf" = 電源を入れてから送れなかった回数、"nr" = やり直して送れた回数、"ntpf" = 時計合わせの失敗の続いた回数
//   * インターネットの時計(NTP)で合わせられないときは、サーバーの返事の時刻(Date)で時計を合わせる
//     (時計がずれると、起きる時刻と記録の時刻がずれる。TARO の実機で 12/5 から約 10 分早くなっていた)
//   ★ 実機では確かめていない
//
// v1.47 の変更 (TARO 2026-12-08: 電池版の電池の電圧を測りたい)
//   * 動作設定「電圧の測り方」に「電池版（FireBeetle）」「電池版（Olimex）」を足した。選ぶと本体の電池(単三3本)の
//     電圧を測ってサーバーへ "vbat" で送る(HPX-note のセンサページに「電池電圧」とグラフが出る)。配線は変えない。
//       - FireBeetle 2 ESP32-E: VCC につないだ電池は基板の中のスイッチ(Q3)を通って電池コネクタの線(VBAT)にも来る。
//         VBAT → 1MΩ → IO34 → 1MΩ → GND(基板にある)なので、IO34 の値を2倍する(DFRobot DFR0654 回路図 V1.0)。
//       - Olimex ESP32-DevKit-LiPo (Rev.B 以降): 5V 端子 → 220kΩ → はんだジャンパー PWR_SENS_E1 → GPIO39 → 470kΩ → GND
//         (基板にある)。ジャンパー(基板の裏、初めは切れている)をはんだでつなぐ。値を 690/470 倍する。
//         ESP32 が読める上限のため、約4.5V より上は「4.5V 以上」としか分からない(電池が減ったときは正しく測れる)。
//         Rev.A にはこのジャンパーと抵抗が無い。
//   * 電池版を選んだときは、自動更新をしない電圧を 3.9V(単三3本で1本約1.3V)にした(今までの 3.7V は充電池1本用)。
//     通信せずに長く眠る電圧 3.3V は同じ。
//   * 「設定の書き出し・読み込み」でもこの選択を移す
//   ★ 実機では確かめていない
//
// v1.46 の変更 (TARO 2026-12-07: 設定画面の「電圧の測り方」の選択肢をわかりやすい名前にしたい)
//   * 選択肢の文言を機器の版の名前にした(ピン番号は画面から外した)
//       - 「12V バッテリー・パネル（…GPIO35＝バッテリー、GPIO39＝パネル）」→「ソーラーシステム版（12V鉛バッテリー・ソーラーパネル）」
//       - 「HPX-Solar の電池・パネル（USB-C の D+＝GPIO39、D−＝GPIO36）」→「LTE-M版（内蔵充電池・ソーラーパネル）」
//   * 下の説明文の「HPX-Solar の代わりに」を「LTE-M版で、ソーラーパネルの代わりに」にした
//   * 動き・設定の保存は v1.45 と同じ
//
// v1.45 の変更 (TARO 2026-12-05: 引っ越しで機器IDもコピーすると、同じ名前の機器が2つできて混乱する)
//   * 「設定の書き出し・読み込み」で機器IDを移さないようにした。新しい HPX-Core は自分の機器IDのまま。
//       - 書き出すファイルに機器IDを入れない
//       - v1.43/v1.44 で書き出した(機器IDの入った)ファイルを読み込んでも、機器IDは使わない
//   * 画面の「移さないもの」に機器IDを足した
//   * ほかは v1.44 と同じ
//
// v1.44 の変更 (TARO 2026-12-05: Arduino IDE でコンパイルすると「'BleBuf' does not name a type」などのエラー)
//   * v1.40 で足した bleInUse() の1行を、型(BleBuf など)の定義のあとへ移した。
//     Arduino IDE はファイルで最初に出てくる関数の位置に関数の一覧を差し込むため、型より前に関数を置くとエラーになる。
//   * 動きは v1.43 と同じ(v1.43 の機器を自動更新で上げられるように番号を変えた)
//
// v1.43 の変更 (TARO 2026-11-28: HPX-Core を入れ替えるとき、センサなどを新しい Core に登録し直すのがたいへん)
//   * 管理画面に「設定の書き出し・読み込み」(/cfg) を足した(HPX-Core の引っ越し・控え)
//       - 「設定を書き出す」: センサの登録(名前)・重量センサの較正・接続方法と Wi-Fi・管理画面のパスワード・動作モード・
//         保存間隔・送信先とトークン・自動更新・LTE-M の APN・電圧チェックのオン/オフを1つのファイル(.json)に保存する
//       - 「設定を読み込む」: そのファイルを選ぶと本体に入れて再起動する(この機器にたまっていた記録は消す)
//       - 移さないもの: 設定用 Wi-Fi のパスワード(機器のラベル)、電圧チェックの補正値(基板ごとのくせ)、まだ送っていない記録
//       - 機器ID は自分で変えていたときだけ移す
//   * まだ何も設定していない機器は、設定用 Wi-Fi のネットワーク設定の画面からも読み込める
//   * サーバー側は HPX-note のセンサページの「HPX-Core の引っ越し」で、古い Core の紐づけと記録を新しい Core へ引き継ぐ
//   * ほかは v1.42 と同じ
//
// v1.42 の変更 (TARO 2026-11-25: Core が receive.php を補えば、入力が減り、間違いも減らせる)
//   * データ送信先URLは、サーバーのフォルダ(…/hpx/ や …/hpx)まで入れればよくなった。
//     最後が .php で終わらないときは、Core が receive.php を補って送る:
//       https://hiveplusx.com/hpx/  → https://hiveplusx.com/hpx/receive.php
//       https://hiveplusx.com/hpx   → https://hiveplusx.com/hpx/receive.php
//       https://hiveplusx.com/hpx/receive.php → そのまま(前の版の設定もそのまま動く)
//   * 自動更新の確認先(firmware/manifest.txt)も、補ったあとのURLから決める
//       …/hpx/ でも …/hpx でも …/hpx/receive.php でも → https://hiveplusx.com/hpx/firmware/manifest.txt
//   * 動作設定の入力欄の説明と例を「…/hpx/ まででよい」にし、実際の送り先を下に出す
//   * ほかは v1.41 と同じ
//
// v1.41 の変更 (TARO 2026-11-24: サーバーの hpx フォルダと firmware フォルダの位置は決まっているので、
//               ファームウェア自動更新サーバーのURLは打ち込まなくてよいのでは)
//   * 動作設定の「ファームウェア自動更新サーバーのURL」の入力欄をなくし、「自動更新する」のチェックにした
//   * 確認する場所は、データ送信先URLから自動で決める:
//       送信先 https://hiveplusx.com/hpx/receive.php → https://hiveplusx.com/hpx/firmware/manifest.txt
//     (送信先URLの最後の「/」までに firmware/manifest.txt を付ける。送信先が https:// のときだけ)
//   * 前の版からの引き継ぎ: 前の版で自動更新のURLを入れていた機器は「自動更新する」がオン、空欄だった機器はオフ。
//     まだ何も設定していない機器はオン。前に入れたURL(murl)は使わなくなり、次に動作設定を保存したときに消す
//   * ほかは v1.40 と同じ
//
// v1.40 の変更 (TARO 2026-11-24: v1.38/v1.39 にしたら BLE が何も受信できない。診断「Bluetooth を始められませんでした」、電源を入れ直しても同じ)
//   * 原因: arduino-esp32 3.3.x は、起動のとき「Bluetooth のライブラリを使っていない」と判断すると、
//     Bluetooth 用のメモリを手放してしまう(使っている印 bleInUse() を立てるのは、コア付属の BLE ライブラリだけ)。
//     NimBLE-Arduino 2.3.6 はこの印を立てないので、Bluetooth を始めようとしても必ず失敗していた。
//   * スケッチの中で bleInUse() を「使っている」と答えるようにして、メモリを手放さないようにした
//   * ほかは v1.39 と同じ
//
// v1.39 の変更 (TARO 2026-11-24: やはり自動更新されない)
//   * 自動更新が止まる不具合を直した: 常時稼働では、起動直後の時刻合わせ(NTP)に1回失敗すると、
//     「8回に1回だけ試す」の数え方が起動回数(常時稼働では増えない)だったため、二度と時刻合わせをしなかった。
//     時刻が合っていないと自動更新の確認を黙って飛ばすので、ずっと自動更新されなかった。
//     常時稼働では毎回の区切りで時刻合わせをやり直すようにした(ディープスリープはこれまでどおり)
//   * メイン画面の「自動更新の確認」に、確認できない理由(時刻が合っていない など)と次の自動確認までの時間を出す
//   * ほかは v1.38 と同じ
//
// v1.38 の変更 (TARO 2026-11-24: さくらに v1.37 と manifest.txt を置いても、すぐには自動更新されなかった。
//               置き方は正しく、常時稼働は6時間ごと・起動後10分は確認しないしくみのため)
//   * 管理画面のメイン画面と「ファームウェア更新」の画面に「今すぐ更新を確認」ボタンを足した。
//     押すと、その場でマニフェスト(manifest.txt)を読み、新しい版があれば「更新します」と出してから
//     ダウンロード・書き込み・再起動する(1〜2分。LTE-M は数分)。同じか古ければ「最新です」と、
//     サーバーの番号とこの機器の番号を出す。読めなかったときは理由を出す。
//     起動後10分・6時間の間隔・時刻合わせの待ちには関係なく、すぐ確認する(電池が少ないときはしない)
//   * メイン画面に「自動更新の確認」(最後に確認した時刻と結果)を出す
//   * ほかは v1.37 と同じ
//
// v1.37 の変更 (TARO 2026-11-23: ＋有線LAN＆ソーラーシステムチェックで、12.1V のバッテリーが 24V、
//               つないでいないパネルが 1.87V と出た)
//   * パネル 1.87V の原因: ESP32 の ADC は 0V でも「約0.14V」と答えるくせがある(0V 付近は測れない)。
//     それに分圧の比 13.2 を掛けて 1.87V になっていた。ADC の生の値(0〜4095)がほとんど 0 のときは 0V にした
//     (HPX-Solar の電池・パネルも同じ)。パネルの 8.2kΩ が GND への抵抗(プルダウン)なので、部品の追加は要らない
//   * バッテリー 24V の原因: ADC が測れる上限(ピンで約3.1V)に張りついている(3.13V × 7.67 ≒ 24V)。
//     12.1V なら IO35 は 約1.58V になるはずなので、15kΩ が GND(マイナス)につながっていない・抵抗の値や向きが違う・
//     IO35 が 3.3V とくっついている、など配線側の問題とみる(ファームの比 100k/15k は配線図と同じ)。
//     上限に張りついたときは画面に「測れる上限を超えています(配線を確かめてください)」と出し、サーバーへは送らない
//     (でたらめな値でメールが出ないように)。テスターの値で合わせる補正も、このときは受け付けない
//     (12.1 ÷ 24 = 0.504 で、これまでは補正の範囲 0.5〜2倍に入ってしまい、配線のまちがいが隠れた)
//   * ほかは v1.36 と同じ
//
// v1.36 の変更 (TARO 2026-11-23: 有線LANにすると、再起動後に「HPX-Setup-xxxx」でネットワーク設定の画面しか出ず、
//               保存→再起動→また設定画面、のくり返しになって管理画面に入れない)
//   * 原因: 有線LAN・LTE-M で起動時につながらなかったとき(LANケーブルが抜けている・IPアドレスをもらえない・
//     W5500 が動かない)、管理画面ではなく初回設定と同じ「ネットワーク設定」の画面だけを出していた。
//     つながったときに出る管理画面用の Wi-Fi と名前が同じなので、利用者からは区別がつかなかった。
//   * 有線LAN・LTE-M でつながらなかったときも、「HPX-Setup-xxxx」でいつもの管理画面を開けるようにした
//     (動作設定の「管理画面用の Wi-Fi を出す」を外していても、つながらないときは出す)。
//     管理画面のいちばん上に、つながらない理由(W5500 が見つからない / LANケーブルがつながっていない /
//     IPアドレスをもらえない / LTE-M がつながらない)を赤字で出す。センサの記録はつながらなくても続ける。
//   * 有線LANはうしろで自動でつなぎ直す(ケーブルを挿せば IPアドレスをもらい、次の区切りから送信する)。
//     LTE-M は再起動でつなぎ直す。
//   * つながっていない間も、管理用 Wi-Fi にスマートフォンがつながっているあいだは、ディープスリープ・再起動しない
//     (誰もいなければ、これまでどおり約10分でスリープ、常時稼働は30分で再起動してつなぎ直す)
//   * 有線LAN・LTE-M の管理用 Wi-Fi を、ネットにつなぐ「前」に出すようにした
//     (TARO 2026-11-23 実機: 有線LANがつながったあとに出すと、iPhone は 192.168.4.2 をもらえるのに
//      http://192.168.4.1/ がずっと読み込み中のままだった。有線LAN側 http://hpx-core2.local/ は開けた。原因は確認中)
//   * 管理用 Wi-Fi も初回設定の Wi-Fi と同じ手順(WiFi.disconnect → AP)で出し、DNS にすべて 192.168.4.1 と答える
//     (TARO 2026-11-23 実機: 順番を変えても、LANケーブルを抜いても 192.168.4.1 が開かなかった。
//      動いていた初回設定の Wi-Fi との違いは DNS の答えの有無。iPhone は答えが無いと開けないとみて対応、推測)。
//     管理用 Wi-Fi から来た知らない URL は管理画面へ案内する(つないだときにログインが自動で出る)
//   * 管理用 Wi-Fi から開いたときは、ブラウザのパスワードの窓(BASIC 認証)ではなく、画面の入力欄でログインする
//     (TARO 2026-11-23 実機: iPhone は管理用 Wi-Fi ではパスワードの窓を出さず、真っ白・読み込み中のままだった。
//      シリアルでは iPhone の問い合わせは届き、HPX-Core はパスワードを求め続けていた。これが原因)。
//     ログインはクッキー(再起動で消える)。有線LAN・Wi-Fi 側からは今までどおりパスワードの窓でも入れる
//   * 診断のため、管理画面の有線LANの欄に「管理用Wi-Fiの診断」(ネットワークの口の一覧)を出し、
//     管理用 Wi-Fi を出しているときは画面を開きに来た相手の IPアドレスをシリアルに出す
//   * Wi-Fi のときは、これまでどおり(つながらなければ設定用の画面を出す)
//   * ほかは v1.34 と同じ (v1.35 は取り下げた版なので番号を飛ばした)
//
// v1.34 の変更 (TARO 2026-11-21: v1.31・v1.33 で、しばらくすると周辺検索でもセンサが見つからず、記録もされなくなった)
//   * これまでの受信は「アクティブスキャン」だけだった。この方式では、センサが電波(広告)を出すと HPX-Core が
//     「スキャン要求」を返し、センサの「スキャン応答」が届いてはじめて値を読む(NimBLE の onResult はそれまで呼ばれない)。
//     スキャン応答が届かない状態が続くと、広告そのものは届いていても1台も見つからない。
//     v1.34 からは、前半はこれまでどおりアクティブスキャン、そこで全台そろわなければ後半はパッシブスキャン
//     (広告だけで読む。スキャン応答を待たない。同じ機器の広告を何度でも受け取る)に切り替える。
//     BroodMinder・Inkbird・HPX-W/TH/F は値が広告に入っているので、パッシブでも読める
//     (SwitchBot は後半だと電池%が無しになることがある。名前で見分ける周辺検索の tps/sps/HPX は前半で見つける)
//   * 登録したセンサの受信でも、同じ機器の広告を何度でも受け取るようにした(1回目の広告が読めなくても次の広告で読める)
//   * 受信の結果の診断を、「各種BLEセンサの記録」と周辺検索の画面に出すようにした
//     (周辺の Bluetooth 機器の数、BroodMinder の電波の数と読めなかった数・最後に読めなかった電波の中身、
//      後半のパッシブで読めた台数、BLE を始められなかったとき)。次に同じことが起きたら、この表示で原因を切り分ける
//   * BroodMinder の電池の関数 bleBmBattery を bleAlloc の後ろへ移した(Arduino IDE でコンパイルすると
//     「'BleBuf' does not name a type」になっていたため。v1.33 も同じ)
//   * ほかは v1.33 と同じ
//
// v1.33 の変更 (TARO 2026-11-21: BroodMinder の重量計の電池が途中から出なくなった)
//   * BroodMinder の電池の値 101〜125 (新しいファームの「残りの使える量」、100 + 残量%÷4) も読むようにした。
//     これまでは 0〜100 (電圧からの残量%) だけを読み、101〜125 は捨てていたので、電池が「-」になっていた。
//   * BroodMinder はこの2種類をほぼ交互に送ってくるので、センサごとに両方の最後の値を覚えて、低いほうを電池% にする
//     (Home Assistant の BroodMinder 受信プログラム sandersmeenk/home_assistant-broodminder と同じ考え方)
//   * ほかは v1.32 と同じ
//
// v1.32 の変更 (TARO 2026-11-21: 重量計なども登録できるので「温湿度計」ではなく「センサ」と書く)
//   * 管理画面の文言の「温湿度計」を「センサ」に(状態「センサが見つかりません」、「センサの登録」、記録の表の見出し、
//     周辺検索の画面、登録を外す確認、名前を付けずに登録したときの名前「センサ1」など)
//   * 製品名の「SwitchBot 温湿度計」「BroodMinder 温湿度計」はそのまま
//   * ほかは v1.31 と同じ
//
// v1.31 の変更 (TARO 2026-11-21: 管理画面のボタンを分かりやすく)
//   * メイン画面の「今すぐ計測・送信」を「今すぐ計測してサーバーへ送信」に改名。
//     これまでは保存間隔の区切りが来ていないとセンサを受信せず、たまった記録を送るだけだった。
//     v1.31 からは押すと必ずセンサを受信して記録し(最長約10秒)、そのあとサーバーへ送る
//   * 「各種BLEセンサの記録」の「今すぐ受信して保存(最長約10秒)」ボタンを削除(上のボタンで同じことができるため)
//   * 「各種BLEセンサの記録」の「CSVで表示」「温湿度計の登録」「管理画面へ戻る」を記録の表の上に移した
//   * ほかは v1.30 と同じ
//
// v1.30 の変更 (TARO 2026-11-20: BroodMinder-W3/W4 は巣箱全体を乗せるので、巣箱の重さを2倍にしない)
//   * BroodMinder の重量計の記録に機種番号を入れ(h100。これまで 0)、サーバーへ "bmm" として送るようにした。
//     サーバーは機種 49 (W3/W4、ロードセル4個で巣箱全体を量る) のとき、巣箱にその1台だけでも重さを2倍にしない。
//     43 (W)・57 (W+・W5)・58 (DIY) は巣箱の片側に置く使い方なので、これまでどおり1台なら2倍
//   * ほかは v1.29 と同じ
//
// v1.29 の変更 (TARO 2026-11-20: BroodMinder の重量センサ・温湿度センサの電波も受け取りたい)
//   * BroodMinder(米国 IF, LLC の巣箱センサ)の BLE 広告を受け取れるようにした。接続(ペアリング)はしない。
//       - 読み方は BroodMinder 公式のユーザーガイド「BLE Advertising Information」(自作の受信機向けに公開されている)
//         https://github.com/broodminder/userguide/blob/master/docs/en/87_physics_and_tech_stuff.md
//       - メーカーデータ: [0..1] 会社ID 0x028D(8D 02)、そのあと [2]機種 [3]版(小) [4]版(大) [6]電池%
//           [9..10]温度 [12..13]重量L [14..15]重量R [16]湿度% [17..20]重量L2・R2(W3/W4・W2・DIY)
//       - 機種: 41・47=T(温度)、42・56=TH(温湿度)、43=W、57=W2、49=W3/W4、58=DIY(重量)。
//         SubHub(52)などのハブは、ほかの機器の値を代わりに流すので読まない
//       - 温度: 機種 41・42・43 は 値÷65536×165−40 ℃、ほかは (値−5000)÷100 ℃。湿度は % そのまま
//       - 重量: 各チャンネル (値−32767)÷100。BroodMinder の中で較正済みの値(コミュニティの受信プログラムはどれも kg として扱う。
//         公式には単位の記載がない)。W5 は機種番号 57 で届き、L だけを使う(R は 0x7FFF、L2・R2 は 0x0000)。HPX-Core はチャンネルの合計を 0.01kg 単位の整数で記録し、"raw" として送る
//         (サーバーは機種 "bm" の重量センサを「ゼロ点0・1kgあたり100」として自動で kg にする。HPX-W のような較正は要らない)
//   * 周辺検索で [BroodMinder 温湿度計] [BroodMinder 重量計] と出る。登録は今までと同じ画面で、名前を付けて登録する
//   * 記録には新しい印 BLE_F_BM を付ける(重量は BLE_F_WGT と一緒)。電池は % のまま。サーバーへは機種 "m":"bm" を送る
//   * 実機の BroodMinder ではまだ確かめていない(公式の資料どおりに作った)
//
// v1.28 の変更 (TARO 2026-11-16: 管理画面の「保存」などの決定ボタンを大きく、文字も大きく)
//   * 管理画面の全ページに見た目の決まり(CSS、PAGE_CSS)を入れた。スマートフォンで押しやすく、読みやすくするため。
//       - 文字の大きさを 18px に(これまではブラウザまかせで、スマートフォンでは小さく見えた)
//       - 「保存」「保存して再起動」「更新」「OK(Wi-Fiを切り替える)」などの決定ボタンは、横幅いっぱいの緑の大きなボタンに
//       - ほかのボタン・入力欄・選択欄も大きく(高さ 44px 以上)。チェックボックスと丸い選択ボタンも大きく
//   * 動きは v1.27 と同じ(画面の見た目だけの変更)
//
// v1.27 の変更 (TARO 2026-11-16: 管理画面でセンサを削除しても、HPX-note の蜂場・巣箱・センサの画面に残る件)
//   * 登録しているセンサの一覧("ble_sensors")を、送る記録が無いときも毎回サーバーへ送るようにした。
//     これまでは記録を送るときだけ一緒に送っていたので、センサを全部削除すると、サーバーは削除に気づけなかった。
//     サーバー(receive.php)は、この一覧に無いセンサを「削除した」として画面に出さない(過去の記録は消さない)。
//   * 管理画面でセンサを登録・削除したら、次の区切りを待たずにすぐサーバーへ送る(ネットにつながっているとき)。
//   * ほかは v1.26 と同じ
//
// v1.26 の変更 (TARO 2026-11-14: USB 以外の電源 (ブレッドボード用電源モジュールなど) だと管理画面が開けない件)
//   * 電源を入れた直後に電圧が一瞬下がって「ブラウンアウト(電圧低下)リセット」や「panic(クラッシュ)」で始まったときも、
//     電源を入れたときと同じように保守モード(管理画面を約10分出す)で始めるようにした。
//     これまでは、ディープスリープの設定だと保守モードにならず、計測・送信だけしてすぐ眠っていた
//     (眠っていても基板の電源ランプはつくので、動いていないように見える)。
//     電池で長く動いている機器が電池切れ間際にブラウンアウト・クラッシュしたときは、これまでどおり保守モードにしない(電池を守るため)。
//   * 管理画面のトップに「前回の起動のきっかけ」(電源オン・ブラウンアウト・タイマーなど)を出す。
//   * 管理画面に「前回の起動で最後にしていたこと」(ネット接続・送信など)を出す。止まって再起動したとき、どこで止まったか分かる
//   * https の最初のやりとり(TLS ハンドシェイク)の待ち時間を 120秒(初期値)→20秒にした。Wi-Fi が不安定なとき、
//     ウォッチドッグ(60秒)より長く待って「task_wdt」で再起動していた可能性があるため(TARO 2026-11-14: 電源モジュールで RESET すると task_wdt)
//   * ピンなど、ほかは v1.25 と同じ
//
// v1.25 の変更 (TARO 2026-11-13: 開発ボードを DFRobot FireBeetle 2 ESP32-E (DFR0654) に変えた)
//   * ピンの番号だけを変えた(ほかの動きは v1.24 と同じ)。基板の図は hardware/wiring/HPX-Core_*_pcb.png
//       - 有線LAN (W5500): INT=GPIO25、CS=GPIO26、SCK=GPIO14、MOSI=GPIO13、MISO=GPIO19、RST=GPIO23
//         (FireBeetle の GPIO5 は基板の RGB LED が使っていてピンが出ていないため。6本とも 18ピンの列にそろえた)
//       - 12V バッテリー・パネルの電圧チェック: パネル GPIO34 → GPIO39(バッテリーは GPIO35 のまま)
//       - HPX-Solar の電池の電圧(USB-C の D+): GPIO34 → GPIO39(パネルの D− は GPIO36 のまま)
//         (FireBeetle の GPIO34 には、基板の上で電池コネクタの電圧を 1/2 にする抵抗がつながっているため)
//       - 工場出荷リセット: BOOT(GPIO0) に加えて、FireBeetle のボタン(GPIO27)の長押しでもできる
//       - LTE-M (M5Stamp CatM) の GPIO16・17・4 はそのまま
//   * ELEGOO ESP-32・Olimex・Freenove で作るときも、このピンで描き直した図(hardware/wiring/HPX-Core_*_elegoo_*・*_olimex_*)
//     のとおりに組めば v1.25 で動く。2026-11-12 までの図で組んだ ＋有線LAN・＋有線LAN＆ソーラーシステムチェック・
//     HPX-Solar の電圧は、v1.24 までを使う(ピンが違うため)。Wi-Fi だけの版(基本モデル・＋防水)はどのボードでも v1.25 で動く
//
// v1.24 の変更
//   * 「＋LTE-M」版 (電源は HPX-Solar) に対応した。LTE ルーターなしで、LTE-M 通信モジュール M5Stamp CatM (SIMCom SIM7080G) から
//     直接サーバーへ送る。接続方法に「LTE-M」を足した(初回設定の画面か「動作設定」で選ぶ。Wi-Fi・有線LAN はこれまでどおり)。
//       - 配線: CatM の TX → GPIO16(D16)、CatM の RX ← GPIO17(D17)、CatM の 5V のスイッチ(P-MOSFET)← GPIO4(D4)
//         (hardware/wiring/HPX-Core_LTE_wiring.png・HPX-Core_LTE_pcb.png。Olimex ESP32-DevKit-LiPo を使う)
//       - 送るときだけ D4 で CatM の 5V を入れて動かし、送り終わったら AT+CPOWD=1 で止めて 5V を切る。
//         眠っている間は D4 をその値のまま固定する(gpio_hold)
//       - 線(UART)は 115200bps (v1.24〜1.50 は AT+IPR で 921600bps に上げていたが、v1.51 で上げないようにした)
//       - HTTPS は CatM の中の TLS を使う(AT+CAOPEN など)。ESP32 側の暗号の処理は使わない。HTTP のリダイレクトと
//         chunked(長さを書かない返事)には対応していない(送信先とファーム更新のURLは、転送しない本当の場所を書く)
//       - 時刻は CatM の NTP (AT+CNTP) で合わせる
//       - APN は動作設定で変えられる。初期値は SORACOM (soracom.io / sora / sora)。IIJmio は iijmio.jp / mio@iij / iij (v1.52 でボタン)
//       - サーバーへ "net":"lte" と電波の強さ "rssi"(dBm)を送る
//   * HPX-Solar(小型ソーラー電源)の電池とパネルの電圧を測れるようにした(動作設定「電圧の測り方」で選ぶ。TARO 2026-11-10)。
//     HPX-Solar とは USB-C ケーブル1本でつなぎ、5V の線で電気をもらい、D+ で電池の電圧(HPX-Solar の中で 1/2)、
//     D− でパネルの電圧(HPX-Solar の中で 1/6)を受け取る。D+ → GPIO34、D− → GPIO36(＋LTE-M・＋防水 の USB-C 口)。
//     サーバーへは "vbat"(電池)と "vpv"(パネル)を送る。HPX-Solar 以外(USB 充電器など)をつなぐときは「測らない」にする
//     (充電器は D+・D− に独自の電圧を出すことがあり、でたらめな値になるため)
//       - LTE-M のときも、管理画面を開くための Wi-Fi「HPX-Setup-xxxx」を出す(有線LANと同じ。動作設定で止められる)
//   * 見直し(シェイプアップ): postJson() の http と https で同じだった処理を1つにまとめた
//   ★ 実機では確かめていない(M5Stamp CatM の AT コマンドの返事の形は SIM7080G の資料から書いた)
//
// v1.23 の変更
//   * 電柵アラートの機器名を HPX-A から HPX-F (Fence = 電柵) に変えた。ほかの機器 (TH=温湿度、W=重さ、B=バッテリー) と同じく
//     「見ているもの」の頭文字にそろえるため。
//       - 広告の種類の文字を 'A' から 'F' に、広告の名前を "HPX-alert" から "HPXF" に変えた (HPXW・HPXT と同じ形)
//       - HPX-F のファーム HPX_F_v1_04 以降と組み合わせて使う。
//         ★これまでの HPX_Alert v1.03 以前 ('A'・"HPX-alert") は受け取れない。HPX_F_v1_04 を書き込み直すこと
//       - サーバーへ送るデータの形 ("al"・"ev"・"ago") は変えていない
//
// v1.22 の変更
//   * 「有線LAN＋電圧チェック版」に対応した。ソーラーパネルで充電する 12V バッテリーの電圧と、パネルの電圧を測って送る。
//       - 動作設定の「バッテリー・パネルの電圧を測る」にチェックしたときだけ測る(初期値はオフ。ほかの版はこれまでどおり)
//       - 配線: バッテリー＋ → 100kΩ → GPIO35(D35) → 15kΩ → GND(約1/7.67)、
//               パネル＋   → 100kΩ → GPIO34(D34) → 8.2kΩ → GND(約1/13.2)。どちらも GPIO と GND の間に 0.1µF
//               (hardware/wiring/HPX-Core_LANV_pcb.png。GPIO34・35 は有線LAN版で空いている ADC1 のピン)
//       - この版の ESP-32 は USB ではなく、バッテリーから BP5293-50 で作った 5V を VIN に入れて動かす(マイナスをそろえるため)
//       - 抵抗の誤差は、動作設定でテスターの値を入れると1回で合わせられる(倍率を保存する)
//       - サーバーへ "vb"(バッテリー電圧 V)と "vpv"(パネル電圧 V)を送る。管理画面の最初のページにも出す
//       - これまでの "vbat"(ESP32 の電池。BATT_ADC_PIN)とは別のもの。BATT_CRIT_V などの判定には使わない
//
// v1.21 の変更
//   * 初回設定(設定用Wi-Fi「HPX-Setup-xxxx」)で Wi-Fi を保存したら、すぐには切り替えず、まずその Wi-Fi に試しにつなぐ。
//     つながったら、自宅Wi-Fi側の管理画面のURL(http://<IPアドレス>/ と http://<機器ID>.local/)を画面に出し、
//     「URLを控えました」にチェックして「OK(切り替える)」を押したときに再起動して切り替える。
//     つながらなかったときは、その場で SSID・パスワードを直せる。
//     途中でスマートフォンの接続が切れたら、HPX-Setup-xxxx につなぎ直して http://192.168.4.1/ を開くと結果の画面に戻る。
//   * サーバーへ送るデータに、管理画面の場所を足した: "ip"(ルーターが割り当てたIPアドレス)、"host"(<機器ID>.local の機器ID部分)、
//     "pm"("always"=常時稼働 / "sleep"=ディープスリープ)、有線LANで管理用Wi-Fiを出しているときは "lanap"(そのWi-Fiの名前)。
//     HPX-note のセンサページに「管理画面を開く」ボタンを出すのに使う。
//   * 動作設定の「ファーム更新マニフェストのURL」の表記を「ファームウェア自動更新サーバーのURL」にした(中身は同じ)。
//
// 対象   : DFRobot FireBeetle 2 ESP32-E (ESP32-WROOM-32E, 4MB。v1.25 から。ほかの ESP32 開発ボードでも Wi-Fi は動く) / ボード "ESP32 Dev Module"
//          arduino-esp32 3.3.x / Partition "Minimal SPIFFS (1.9MB APP with OTA/128KB SPIFFS)"
//
// v1.20 の変更
//   * 有線LAN(W5500 SPIモジュール)でも送信できるようにした。Wi-Fi の無い LTE ルーターに LAN ケーブルでつなげる。
//       - 接続方法(Wi-Fi / 有線LAN)は、初回設定の画面か「動作設定」で選ぶ。初期値は Wi-Fi(これまでどおり)
//       - 配線(W5500 → ESP32): SCK→GPIO18(D18), MISO(MI)→GPIO4(D4), MOSI(MO)→GPIO23(D23), CS→GPIO5(D5),
//         INT→GPIO17(TX2), RST→GPIO16(RX2), 3.3V(V)→3V3, GND(G)→GND(ETH_*_PIN で変えられる)
//         6×8cm 基板の配線図(hardware/wiring/HPX-Core_LAN_pcb.png)で裏の線が交わらないように選んだピン
//       - 有線LANのときは、管理画面を開くための Wi-Fi「HPX-Setup-xxxx」を出したままにする(LTE ルーターに Wi-Fi が無いため)。
//         スマートフォンをこの Wi-Fi につなぎ、http://192.168.4.1/ を開く。動作設定で止めることもできる
//       - サーバーへ "net"("wifi" / "lan")を送る。有線LANのときは電波の強さ "rssi" は送らない
//       - ディープスリープ(電池)でも動くが、W5500 は眠っている間も電気を使う(約0.1A)ので、有線LANは常時稼働(USB電源)で使うこと
//   * 「Wi-Fi再設定」を「ネットワーク再設定」にした(Wi-Fi の設定と接続方法を消して、設定用の Wi-Fi を出す)。
//
// v1.19 の変更
//   * 登録できるBLEセンサを 8台 → 10台 にした(受信済みの印を 8ビット → 16ビットに)。
//       記録の件数の上限(BLE_LOG_HARD_MAX 2400件)は変えない。通信が途切れたときにためておけるのは、
//       10台なら 15分ごとで約2〜2.5日分(上限を超えたら3/4に整理するため)、30分ごとで3日分(BLE_KEEP_DAYS)。
//   * 保存間隔の初期値を 15分 → 30分 にした。保存済みの設定がある機器は、その設定のまま(初期化したときだけ30分になる)。
//
// v1.18 の変更
//   * 「BLEセンサの記録」と「周辺検索」で、HPX-TH の温度を「サーミスター 〇〇℃」「本体 〇〇℃」(本体=SHT40)と並べて出すようにした。
//   * 温湿度計の記録に機種 "m" を付けてサーバーへ送るようにした("ink"=Inkbird、"sb"=SwitchBot 温湿度計、"sbw"=SwitchBot 防水温湿度計)。
//       サーバーは機種ごとに温度・湿度を補正する。
//       SwitchBot の記録には BLE_F_SB、防水温湿度計にはさらに BLE_F_SBW の印を付ける(防水かどうかはスキャン応答で分かるので、取りこぼした回は "sb" になる)(記録の大きさは変わらないので、v1.17 までの記録はそのまま。印の無い記録は Inkbird として送る)
//
// v1.17 の変更
//   * 動作設定の「計測・送信の間隔」をなくした。保存間隔(15分/30分/1時間)ごとに、センサを受信して記録し、そのまま送信する。
//   * 「センサのデータを受信して保存する」のチェックをなくし、常に受信・保存するようにした(センサが未登録なら受信しない)。
//   * 旧版で保存した設定("intv" "bleon")は読まずに、次に動作設定を保存したときに消す。
//
// v1.16 の変更
//   * 温湿度センサ HPX-TH(Seeed XIAO nRF52840 + SHT40 + サーミスター。広告の名前 "HPXT")のデータも受け取れるようにした。
//       - 温湿度計と同じ「温湿度計の登録」画面で、周辺検索 → 名前を付けて登録する([温湿度センサ HPX-TH] と表示される)
//       - 広告(メーカーデータ16バイト): [0..1]0xFFFF [2]'T' [3]版(1) [4..5]通し番号 [6..7]SHT40の温度×100(int16)
//           [8..9]湿度×100(uint16) [10..11]サーミスターの温度×100(int16) [12..13]ノード内温度×100 [14..15]電池 mV
//           (温度は 0x7FFF、湿度は 0xFFFF のとき「測れなかった」)
//       - サーバーへは温度 "t"・湿度 "h" に加えて、サーミスターの温度 "t2" と電池電圧 "bv" を送る(receive.php の対応が必要)
//   * 記録の大きさ(20バイト)は変わらないので、v1.15で溜めた記録はそのまま引き継ぐ。
//
// v1.15 の変更
//   * SwitchBot の温湿度計(防水温湿度計・温湿度計・温湿度計プラス)のデータも受け取れるようにした。
//       - Inkbird と同じ「温湿度計の登録」画面で、周辺検索 → 名前を付けて登録する([SwitchBot 防水温湿度計] などと表示される)
//       - 記録は Inkbird と同じ「温度・湿度・電池%」なので、サーバーは変更不要。温度は0.1℃、湿度は1%刻み
//       - 広告の読み方(SwitchBot公式のBLE仕様 OpenWonderLabs/SwitchBotAPI-BLE と pySwitchbot に合わせた):
//           メーカーデータ(会社ID 0x0969): [2..7]MAC [10]bit3:0=温度の小数 [11]bit7=1で0℃以上・bit6:0=温度の整数 [12]bit6:0=湿度
//           サービスデータ(UUID 0xFD3D、旧 0x0D00。スキャン応答): [0]bit6:0=機種('w'防水 'T'温湿度計 'i'プラス) [2]bit6:0=電池%
//                                              温湿度計・プラスは [3..5] にも同じ形で温湿度が入っている
//       - SwitchBot アプリでファームウェアを新しくしておくこと(古い版は会社IDやUUIDが違い、防水温湿度計は読めないことがある)
//
// v1.14 の変更
//   * 管理画面に「重量センサの較正」を追加した。パソコンをつながずに、ここで較正できる。
//       - 重量センサ(HPX-WeightNode v1.01 以降)は、電池を入れてから10分間だけ2秒ごとに測る。その間にこの画面で
//         「ゼロ点を取る」(何も載せない)→ 重りを載せて重さ(g)を入れて「較正する」を押す。押すと約10秒(WCAL_COLLECT_MS)
//         値を集めて平均する
//       - 重りを使わず、全台共通の「1kgあたりの値」とゼロ点だけで較正することもできる(共通の値は較正済みの平均から作れる)
//       - 較正の結果は本体(NVS)に保存し、次の送信でサーバーへ "wcal" として送る(サーバーが kg に換算する)。
//         保存した直後にも1回送信する。送れるまで毎回送り直す
//
// v1.13 の変更
//   * 重量ノード→重量センサ
// v1.12 の変更
//   * HPX-A(Seeed XIAO nRF52840 + 光センサ。広告の名前 "HPX-alert")のデータも受け取れるようにした。
//       - StaFIX フェンスアラートの LED の点滅(電柵の電圧低下)をノードが数え、状態を広告で出している
//       - 温湿度計・重量センサと同じ「温湿度計の登録」画面で、周辺検索 → 名前を付けて登録する([電柵アラート] と表示される)
//       - 記録の間隔は温湿度計と共通(15分にすると、電圧低下は最大15分ほどでサーバーに届く)
//       - サーバーへは sensors.ble の記録に "al"(状態) "ev"(電圧低下の回数) "bl"(直近の点滅回数) "ago"(最後の点滅からの秒数) を付けて送る。
//         メールでの通知はサーバー側(hpx_alert.php)で行う
//   * 記録の大きさ(20バイト)は変わらないので、v1.11で溜めた記録はそのまま引き継ぐ。
//
// v1.11 の変更
//   * 巣箱の重量センサ(Seeed XIAO nRF52840 + HX711 + ロードセル。広告の名前 "HPXW")のデータも受け取れるようにした。
//       - 温湿度計と同じ「温湿度計の登録」画面で、周辺検索 → 名前を付けて登録する(重量センサは [重量センサ] と表示される)
//       - 重量は「生の値(HX711のカウント)」のまま記録・送信する。kgへの換算(ゼロ点・校正・温度補正)はサーバーの閲覧画面で行う
//       - 重量センサの記録: 温度=ノード内部の温度、ばらつき=読み取りの最大-最小、電池電圧=ノードの電池
//   * 登録できる台数を 4 → 8 台に増やした。
//   * 記録を 16 → 20 バイトにした(生の値の分)。保存ファイルが新しくなるため、v1.10で溜めていた未送信の記録は破棄される。
//
// v1.10 の変更
//   * 温湿度計を1台の機器につき最大4台まで登録できるようにした(名前は全角12文字まで)。
//       - 管理画面「温湿度計の登録」で、周辺を探して(温度とRSSIが見える)名前を付けて登録する
//       - 1回の受信で登録した全台を取る(全台そろえば早く終わる。最長 BLE_SCAN_MS)。全台とも同じ時刻(区切り)で記録する
//       - 保存間隔は全台共通(15分/30分/1時間)
//   * 記録の保存先を NVS から LittleFS(「Minimal SPIFFS」の128KB領域)に変えた。
//       - 3日分(BLE_KEEP_DAYS)を残し、通信が途切れていても溜めておいて、つながったときにまとめて送る
//       - サーバーへは BLE_UPLOAD_CHUNK 件ずつ分けて送る(送れた分から「送信済み」にする)
//       - 旧版(v1.09以前)のNVSの記録は引き継がない(破棄する)。旧版で温湿度計を1台指定していた場合は、1台目として自動登録する
//   * Wi-Fiにつながらない起動でも、保存間隔になっていれば温湿度計の記録は取る(オフラインのまま3日分たまる)
//   * 初めて動かすときは、LittleFSの初期化(数秒)が一度だけ走る
//
// v1.09 の変更
//   * BLEセンサの記録を、保存間隔に合わせた「時計の区切り」(30分なら毎時00分・30分、15分なら00・15・30・45分、
//     1時間なら毎時00分)で取るようにした。起動した時刻からの間隔ではなくなる。
//       - ディープスリープは、次の区切りの時刻に起きる(眠る秒数を「次の区切りまで」で計算する)
//       - 記録の時刻は区切りの時刻(例 10:30:00)にそろえる(区切りから5分以内に取れたとき)
//       - 時計のずれを抑えるため、保存の起床ごとにNTPで時刻を合わせる
//       - 電源投入・RESET直後の記録(動作確認用)だけは、その時刻のまま1件保存する
//   * 詳しくは BLE_ALIGN_TO_CLOCK / BLE_SAVE_ON_BOOT / BLE_SNAP_LATE_S の説明を参照
//
// v1.08 の変更
// Wi-Fiの初期パスワードを全機共通の12345678に変更
//
// v1.06 の変更
//   * BLE記録の保存件数を 10 → 100 件に増やした(BLE_LOG_MAX / BLE_LOG_CAP)。
//   * 記録を扱う配列(1.6KB)を、スタックではなくヒープに取り、std::unique_ptr で自動的に解放するようにした。
//     メモリが足りないときはリセットせずに、その処理だけをやめる。
//
// v1.05 の変更
//   * BLEの実装を、Arduino標準のBLEライブラリ(Bluedroid)から NimBLE-Arduino に変更した(プログラムサイズを大きく減らすため)。
//     ★ライブラリマネージャーで「NimBLE-Arduino」(h2zero 作、バージョン 2.x)をインストールしてからコンパイルすること。
//     機能は v1.04 と同じ。
//
// v1.04 の追加機能
//   * 保存したBLE温湿度計の記録のうち、まだ送っていないものを、定期レポートのJSON(sensors.ble)に載せてサーバーへ送る。
//     送信が成功(HTTP 2xx)した記録は「送信済み」として次回から送らない。失敗したら次回に再送する(サーバー側で重複を除く)。
//
// v1.03 の追加機能
//   * BLE温湿度計(Inkbird IBS-TH2 / IBS-TH2 PLUS)の広告データを受信し、フラッシュ(NVS)に保存する
//       保存間隔 15分 / 30分 / 1時間 を管理画面「動作設定」で選ぶ。ペアリング・接続は不要(広告を聞くだけ)
//       保存は最新 BLE_LOG_MAX 件(初期値10件)。超えたら古いものから消す
//       保存内容は管理画面の「BLE温湿度計の記録」で表示・CSV取得できる
//
// v1.01 からの主な変更
//   * 動作モードを2つ持つ(管理画面の「設定」で切替)
//       常時稼働(商用電源)       : 管理画面を常時公開し、一定間隔で計測・送信する
//       ディープスリープ(電池)   : 通常は「計測 → 送信 → スリープ」だけを繰り返す。
//                                  管理画面は保守モード(RESETボタン後の約10分間)だけ公開する
//   * 設定用APを機器ごとのSSID/パスワードにし、キャプティブポータル化
//   * 管理画面にBASIC認証(ユーザー名 admin)。初期設定で管理パスワードを決める
//   * 停電復帰などでWi-Fiに繋がらなくても、設定用APから自動で元の動作に戻る
//   * OTAロールバック(新ファームが正常と確認できなければ前のバージョンに戻る)
//   * ウォッチドッグ、連続クラッシュ時のスリープ
//   * 計測データ(ハートビート)のHTTPS送信、HTTPS経由の遠隔ファーム更新(OTA)
//   * 機器IDの初期値を MAC 由来にし、固有ID(MAC)をデータに含める
//
// 保守のしかた(ディープスリープ中の機器)
//   RESET(EN)ボタンを押す → 保守モードで起動し、管理画面(http://<機器ID>.local/)が約10分間使える。
//   画面で「保守を終了してスリープ」を押すか、操作が10分なければ自動でスリープに戻る。
//   工場出荷リセット: RESETを押して離し、3秒以内にBOOTボタンを5秒間長押し。
//
// 遠隔更新(HTTPS OTA)の手順
//   1. FW_BUILD を +1、FW_VERSION を更新する
//   2. [スケッチ]>[コンパイル済みバイナリをエクスポート] で *.ino.bin を作る
//   3. その .bin を HTTPS で取得できる場所に置く
//   4. マニフェスト(2行のテキスト)を更新する
//        1行目: ビルド番号(整数)   2行目: .bin の URL(https)
//   5. マニフェストは、送信先URLと同じフォルダの firmware/manifest.txt に置く(v1.41〜)。
//      管理画面「動作設定」で「自動更新する」にチェックしておく。端末は電池なら1日1回、商用電源なら6時間ごとに確認する
// ====================================================================

#include <WiFi.h>
#include <WebServer.h>
#include <DNSServer.h>
#include <Preferences.h>
#include <Update.h>
#include <ESPmDNS.h>
#include <HTTPClient.h>
#include <HTTPUpdate.h>
#include <WiFiClientSecure.h>
#include <ETH.h>              // 有線LAN(W5500)。arduino-esp32 3.x に入っている
#include <SPI.h>
#include "lwip/netif.h"   // v1.36: 管理用 Wi-Fi の診断(通り道の一覧)
#include <esp_ota_ops.h>
#include <esp_task_wdt.h>
#include <esp_sleep.h>
#include <esp_system.h>
#include <esp_sntp.h>
#include <driver/gpio.h>     // 眠っている間 D4 を固定する(LTE-M)
#include <NimBLEDevice.h>   // ライブラリ「NimBLE-Arduino」(2.x)

// v1.40: arduino-esp32 3.3.x は起動時、bleInUse() が false だと Bluetooth(BLE)用のメモリを解放する(esp32-hal-misc.c の initArduino)。
// NimBLE-Arduino はこの印を立てないため、解放されて NimBLEDevice::init() が必ず失敗していた。ここで「使う」と答える
// v1.40 の bleInUse() はこの下(BleBuf の定義のあと)に移した。Arduino IDE は最初の関数の位置に関数の一覧を入れるので、型より前に関数を置かない。
#include <LittleFS.h>        // 記録の保存先(パーティション「spiffs」)
#include <strings.h>
#include <time.h>
#include <memory>
#include <new>

// ====================================================================
// 0. 定数
// ====================================================================

// 変更時は必ず両方を更新すること(FW_BUILDは遠隔更新の新旧判定に使う)
#define FW_VERSION "HPX-Core.1.54"
#define FW_BUILD 154

constexpr uint8_t BOOT_BUTTON_PIN = 0;
constexpr uint8_t USER_BUTTON_PIN = 27;   // v1.25: FireBeetle 2 ESP32-E のボタン(押すと GND)。ほかのボードでは何もつながない
constexpr uint8_t STATUS_LED = 2;
constexpr unsigned long FACTORY_RESET_HOLD_MS = 5000;
constexpr unsigned long FACTORY_RESET_WINDOW_MS = 3000;

constexpr uint8_t MODE_ALWAYS_ON = 0;   // 常時稼働(商用電源)
constexpr uint8_t MODE_DEEPSLEEP = 1;   // ディープスリープ(バッテリー)

// Wi-Fi
constexpr uint32_t WIFI_CONNECT_TIMEOUT_MS = 20000;  // 保守・常時稼働での接続待ち
constexpr uint32_t WIFI_MEASURE_TIMEOUT_MS = 15000;  // スリープ復帰時の接続待ち
constexpr uint32_t WIFI_FAST_TIMEOUT_MS = 6000;      // 前回のチャンネル/BSSID指定での高速接続の待ち
constexpr uint32_t WIFI_DOWN_RESTART_MS = 30UL * 60 * 1000;  // 常時稼働で切れっぱなしなら再起動(有線LANも同じ)

// 接続方法
constexpr uint8_t NET_WIFI = 0;
constexpr uint8_t NET_LAN = 1;
constexpr uint8_t NET_LTE = 2;     // v1.24: LTE-M(M5Stamp CatM)

// LTE-M(M5Stamp CatM = SIM7080G)のピンと時間。基板の配線図(HPX-Core_LTE_pcb)に合わせてある
constexpr int LTE_RX_PIN = 16;                  // D16 ← CatM の TX
constexpr int LTE_TX_PIN = 17;                  // D17 → CatM の RX
constexpr int LTE_PWR_PIN = 4;                  // D4 → 10kΩ → NPN → P-MOSFET(CatM の 5V を入り切りする。HPX-Core_LTE_pcb。有線LAN の MISO と同じピンだが LTE の基板に W5500 はない)
constexpr uint8_t LTE_PWR_ON_LEVEL = HIGH;      // High で ON(基板のスイッチの組み方。眠っている間と起動直後は 100kΩ で OFF)
constexpr uint32_t LTE_BAUD_DEFAULT = 115200;   // SIM7080G が電源を入れたときの速さ
constexpr uint32_t LTE_BAUD_FAST = 0;           // AT+IPR で上げる速さ(0 = 上げない。v1.51 から 0。921600 は基板によって通じない)
constexpr uint32_t LTE_BAUD_RESCUE[] = {921600, 460800, 230400};   // ここに変わってしまった CatM を 115200bps に戻す(v1.51)
constexpr uint32_t LTE_POWER_SETTLE_MS = 500;   // 5V を入れてから話しかけるまで
constexpr uint32_t LTE_BOOT_MS = 20000;         // AT が通じるまでの待ち
constexpr uint32_t LTE_CONNECT_TIMEOUT_MS = 120000;  // 電源を入れてから回線につながるまで(初回は長くかかる)
constexpr uint16_t LTE_CHUNK = 1024;            // 1回に送る・受け取る大きさ(CASEND は 1460 まで)
constexpr uint32_t LTE_HTTP_IDLE_MS = 20000;    // 返事が来なくなってから諦めるまで
// HPX-Solar の電圧(USB-C の D+・D−。分圧の抵抗は HPX-Solar の中にある。HPX-Solar_pcb)
constexpr uint8_t SOLAR_BATT_PIN = 39;          // v1.25: 34→39。D+ ← 18650 ＋ → 100kΩ → D+ → 100kΩ → GND
constexpr float SOLAR_BATT_RATIO = 2.0f;
constexpr uint8_t SOLAR_PV_PIN = 36;            // D− ← パネル＋ → 100kΩ → D− → 20kΩ → GND
constexpr float SOLAR_PV_RATIO = (100.0f + 20.0f) / 20.0f;   // 6.0(6V で 1.0V)
constexpr float SOLAR_BATT_MIN_V = 2.5f;        // これ未満は「HPX-Solar がつながっていない」とみる(18650 の保護回路が切る電圧)

// 有線LAN(W5500 SPIモジュール)のピン。基板の配線図(HPX-Core_LAN_pcb)に合わせてある
constexpr int ETH_SCK_PIN = 14;    // v1.25 FireBeetle 2: IO14
constexpr int ETH_MISO_PIN = 19;   // IO19(ESP32 はどのピンでも SPI に使える)
constexpr int ETH_MOSI_PIN = 13;   // IO13
constexpr int ETH_CS_PIN = 26;     // IO26
constexpr int ETH_INT_PIN = 25;    // IO25。-1 にすると INT を使わず定期的に確認する(配線を1本減らせる)
constexpr int ETH_RST_PIN = 23;    // IO23。-1 にすると RST を使わない
constexpr uint8_t ETH_SPI_MHZ = 16;  // MISO を本来のピン以外にしたので、余裕をみて 16MHz
constexpr uint32_t LAN_CONNECT_TIMEOUT_MS = 15000;  // LAN ケーブル接続 → IPアドレスをもらうまでの待ち

// 設定用AP
constexpr uint32_t AP_FALLBACK_TIMEOUT_MS = 5UL * 60 * 1000;   // 元の設定がある状態でのAP(誰も来なければ戻る)
constexpr uint32_t AP_SETUP_TIMEOUT_MS = 30UL * 60 * 1000;     // 未設定でのAP(電池なら長時間スリープ)
constexpr uint32_t AP_SETUP_SLEEP_S = 6UL * 3600;

// 保守モード(スリープ機が管理画面を出している時間)
constexpr uint32_t MAINT_IDLE_MS = 10UL * 60 * 1000;

// 時刻
constexpr uint32_t NTP_WAIT_MS = 8000;
constexpr uint32_t NTP_RESYNC_S = 6UL * 3600;

// 遠隔OTA
constexpr uint32_t OTA_INTERVAL_BATT_S = 24UL * 3600;
constexpr uint32_t OTA_INTERVAL_MAINS_S = 6UL * 3600;
constexpr uint32_t OTA_MIN_UPTIME_MS = 10UL * 60 * 1000;  // 保守起動直後はOTAしない

// ロールバック判定
constexpr uint32_t VALIDATE_STABLE_MS = 30UL * 1000;
constexpr uint32_t VALIDATE_DEADLINE_MS = 5UL * 60 * 1000;

constexpr uint32_t WDT_TIMEOUT_MS = 60UL * 1000;
constexpr unsigned long TLS_HANDSHAKE_S = 20;   // v1.26: https の最初のやりとりの待ち時間(秒)。ウォッチドッグより短くする

// BLEセンサ(Inkbird IBS-TH2 / TH2 PLUS)
constexpr uint8_t BLE_MAX_SENSORS = 32;           // 登録できるBLEセンサの台数(v1.50 で10→32。32まで。BleMask が32ビット)
typedef uint32_t BleMask;                         // 登録スロットごとの印(ビット)
constexpr uint8_t BLE_NAME_MAX = 36;              // 名前の最大バイト数(UTF-8。全角12文字)
constexpr uint32_t BLE_KEEP_DAYS = 3;             // 記録を残す日数
constexpr uint16_t BLE_SEG_RECS = 204;            // v1.50: 小分けファイル1つの件数(20バイト×204=4080バイト。フラッシュの1区画4096バイトに収まる)
constexpr uint8_t BLE_SEG_MAX = 24;               // v1.50: 小分けファイルの数の上限(超えたら一番古いファイルを消す。128KB の保存領域で約27区画を使う。PC で確かめた)
constexpr uint8_t BLE_SEG_LIST_MAX = BLE_SEG_MAX + 8;
constexpr uint32_t BLE_LOG_SAFE_RECS = (uint32_t)BLE_SEG_RECS * (BLE_SEG_MAX - 1);   // 少なくとも残せる件数(4692件。ためておける時間の計算に使う)
constexpr uint16_t BLE_UPLOAD_CHUNK = 50;         // 1回のPOSTに載せる記録の件数
constexpr uint32_t BLE_UPLOAD_MAX_MS = 45000;     // 1回の起床で分割送信にかけてよい最長時間
constexpr uint32_t BLE_VIEW_MAX = 120;            // 管理画面の記録一覧に出す件数(新しい側)
constexpr uint32_t BLE_DISC_MS = 8000;            // 登録用の周辺検索の時間
constexpr uint8_t BLE_DISC_MAX = 40;              // 周辺検索で一覧にする最大台数(v1.50 で12→40。登録済みの32台もここに入るため)
constexpr uint32_t BLE_SCAN_MS = 10000;           // 1回の受信待ち時間(見つかり次第すぐ終了)
constexpr uint32_t BLE_DUE_SLACK_S = 90;          // 起床時刻のぶれを吸収する余裕(区切りの何秒前に起きても、その区切りとみなす)
constexpr bool BLE_ALIGN_TO_CLOCK = true;         // true: 時計の区切り(毎時00分・30分など)で記録 / false: 起動からの間隔
constexpr uint32_t BLE_SNAP_LATE_S = 300;         // 区切りから何秒以内に取れた記録なら、時刻を区切りの時刻にそろえるか
constexpr bool BLE_SAVE_ON_BOOT = true;           // true: 電源投入・RESET直後にも1件保存する(動作確認用。時刻はその時のまま)
constexpr uint16_t BLE_DEFAULT_INTERVAL_MIN = 30; // 15 / 30 / 60 のいずれか
constexpr uint32_t WCAL_COLLECT_MS = 10000;       // 重量センサの較正で値を集める時間(重量センサは較正モードで2秒ごとに測る)
constexpr uint8_t WCAL_MIN_SAMPLES = 3;           // 較正に使うのに要る測定の回数(これ未満なら較正しない)
constexpr uint8_t WCAL_MAX_SAMPLES = 16;
constexpr int32_t WCAL_WARN_RANGE = 2000;         // 集めた値の最大-最小がこれを超えたら「揺れています」と出す(約50g)
constexpr uint32_t BLE_MIN_HEAP = 40000;          // BLE停止後の空きヒープがこれ未満なら(常時稼働のとき)再起動

// 設定用APのパスワード。nullptr なら機器ごとにランダムな8桁を自動生成して保存する。
// 全台共通の固定値にしたい場合は 8文字以上の文字列を入れる。
static const char* FIXED_AP_PASSWORD = "12345678";

// 電池電圧(ADC1のピンのみ使用可: 32〜39)。-1 なら電池電圧は測らない。
// 分圧抵抗の比(Vbat / ADC入力電圧)を BATT_DIV_RATIO に入れる。
constexpr int BATT_ADC_PIN = -1;
constexpr float BATT_DIV_RATIO = 2.0f;
constexpr float BATT_CRIT_V = 3.30f;     // これ以下は通信せず長時間スリープ(電池の種類に合わせる)
constexpr float BATT_OTA_MIN_V = 3.70f;  // これ未満ならOTAをしない
#define BATT_OTA_MIN_NOW (batAaBoard ? BATAA_OTA_MIN_V : BATT_OTA_MIN_V)   // v1.47: 電池版は単三3本用
constexpr uint32_t BATT_CRIT_SLEEP_S = 6UL * 3600;
// v1.47: 電池版(単三リチウム3本を VCC／5V 端子へ直結)の本体の電池の電圧。基板にもともとある分圧を使う
constexpr uint8_t BATAA_FB_PIN = 34;                          // FireBeetle 2 ESP32-E: VBAT → 1MΩ → IO34 → 1MΩ → GND
constexpr float BATAA_FB_RATIO = 2.0f;
constexpr uint8_t BATAA_OL_PIN = 39;                          // Olimex (Rev.B〜): 5V → 220kΩ → PWR_SENS_E1 → GPIO39 → 470kΩ → GND
constexpr float BATAA_OL_RATIO = (220.0f + 470.0f) / 470.0f;  // 約 1.468(4.5V で 3.07V。これより上は ADC の上限で頭打ち)
constexpr float BATAA_OTA_MIN_V = 3.90f;                      // 電池版はこれ未満なら自動更新しない(単三3本で1本約1.3V)

// 有線LAN＋電圧チェック版(v1.22): 12V バッテリーとソーラーパネルの電圧(ADC1 のピン)。動作設定でオンにしたときだけ測る
constexpr uint8_t VCHK_BATT_PIN = 35;                        // バッテリー＋ → 100kΩ → GPIO35 → 15kΩ → GND
constexpr uint8_t VCHK_PV_PIN = 39;                          // v1.25: 34→39。パネル＋ → 100kΩ → GPIO39 → 8.2kΩ → GND
constexpr float VCHK_BATT_RATIO = (100.0f + 15.0f) / 15.0f;  // 約 7.67(18V で 2.35V)
constexpr float VCHK_PV_RATIO = (100.0f + 8.2f) / 8.2f;      // 約 13.2(30V で 2.27V)

// TLSのルートCA(PEM)。定義すると証明書を検証する。未定義の間は検証しない(開発用)。
// 本番運用の前に必ず設定すること。
// #define SERVER_ROOT_CA R"(-----BEGIN CERTIFICATE-----
// ...
// -----END CERTIFICATE-----)"
// #define OTA_ROOT_CA R"(...)"
#ifdef SERVER_ROOT_CA
static const char* const kServerCa = SERVER_ROOT_CA;
#else
static const char* const kServerCa = nullptr;
#endif
#ifdef OTA_ROOT_CA
static const char* const kOtaCa = OTA_ROOT_CA;
#else
static const char* const kOtaCa = nullptr;
#endif

// ====================================================================
// 1. グローバル変数
// ====================================================================

WebServer server(80);
DNSServer dnsServer;
Preferences preferences;

// 設定(NVS "wifi-config")
String cfgSsid;
String cfgPass;
String deviceID;       // 利用者が決める名前(mDNS名にもなる)
String adminPass;      // 管理画面のパスワード(空=未設定)
String apPass;         // 設定用APのパスワード
String serverUrl;      // データ送信先
String serverToken;    // 送信時の Bearer トークン
String otaUrl;         // OTAマニフェストのURL(v1.41: 送信先URLから自動で決める。自動更新しないときは空)
bool autoOta = true;   // v1.41: 自動更新する(NVS "ota")
String otaUrlFromServer(const String& surl);   // v1.41
uint8_t powerMode = MODE_DEEPSLEEP;
uint16_t bleIntervalMin = BLE_DEFAULT_INTERVAL_MIN;
uint8_t netType = NET_WIFI;   // 接続方法(NET_WIFI / NET_LAN / NET_LTE)
String lteApn = "soracom.io"; // LTE-M の APN(初期値は SORACOM)
String lteUser = "sora";
String ltePassw = "sora";
bool lanApOn = true;          // 有線LANのとき、管理用の Wi-Fi(HPX-Setup-xxxx)を出す
bool vchkOn = false;          // 12V バッテリー・パネルの電圧を測る(v1.22、有線LAN＋電圧チェック版)
bool camRelayOn = false;      // v1.49: LTE-M のとき HPX-CAM の写真を中継する(NVS "camrly")
RTC_DATA_ATTR int8_t rtcCamH0 = -1;           // HPX-CAM の撮影の時間帯(サーバーの返事 h0・h1 から。-1 = まだ分からない)
RTC_DATA_ATTR int8_t rtcCamH1 = -1;
RTC_DATA_ATTR uint16_t rtcRelayReadyS = 0;    // 前に中継を始めたのは起きてから何秒後か(HPX-CAM へ伝える)
RTC_DATA_ATTR int64_t rtcRelayLastT = 0;      // 最後に写真を中継できた時刻
RTC_DATA_ATTR uint16_t rtcRelayOk = 0;        // 中継できた枚数(電源を入れてから)
RTC_DATA_ATTR uint16_t rtcRelayNg = 0;        // 中継できなかった枚数
RTC_DATA_ATTR int16_t rtcRelayLastCode = 0;   // 最後の中継のサーバーの返事
bool vsolOn = false;          // HPX-Solar の電池・パネルの電圧を USB-C の D+・D− で測る(v1.24)
uint8_t batAaBoard = 0;       // v1.47: 電池版の本体の電池を測る(0=測らない 1=FireBeetle IO34 2=Olimex GPIO39)
float vchkCalB = 1.0f;        // バッテリー電圧の補正の倍率(テスターの値 ÷ 測った値)
float vchkCalP = 1.0f;        // パネル電圧の補正の倍率

String deviceUid;      // MAC由来の固有ID(12桁・大文字)
String mdnsHost = "hpx";
bool mdnsStarted = false;

// 起動の種類
bool timerWake = false;
bool powerOnBoot = false;
bool maintenanceBoot = false;

// 実行状態
bool apMode = false;
bool apFallback = false;

// 初回設定で保存した Wi-Fi に、切り替える前に試しにつなぐ(v1.21)
enum TrialState : uint8_t { TRIAL_NONE = 0, TRIAL_CONNECTING, TRIAL_OK, TRIAL_FAIL };
TrialState trialState = TRIAL_NONE;
uint32_t trialStartMs = 0;
String trialSsid;
String trialIp;
constexpr uint32_t TRIAL_TIMEOUT_MS = 25000;   // これだけ待ってつながらなければ失敗とする
uint32_t apLastBusyMs = 0;
uint32_t lastActivityMs = 0;
uint32_t nextCycleMs = 0;
bool sleepRequested = false;
bool pendingVerify = false;
uint32_t wifiDownSinceMs = 0;
bool ethStarted = false;      // W5500 を動かしたか
bool lanApStarted = false;    // 有線LANのときの管理用 Wi-Fi を出したか
uint32_t lastReconnectMs = 0;

bool otaReady = false;
bool otaSuccess = false;
volatile bool otaBusy = false;
String otaMessage;
String otaCheckText = "まだ確認していません";   // v1.38: 最後の自動更新の確認の結果(メイン画面に出す)
bool otaNowPending = false;   // v1.38: 「今すぐ更新を確認」で新しい版があったとき、画面を返してから loop で更新する

String lastReportText = "未実行";
int lastPostCode = 0;   // v1.48: 最後の送信の結果(HTTP の番号。負はつながらない等)
String bleStatusText = "未実行";

// ディープスリープをまたいで保持する値(RTCメモリ)
constexpr uint32_t RTC_MAGIC = 0x48505804;  // レイアウトを変えたら値を変える
RTC_DATA_ATTR uint32_t rtcMagic = 0;
RTC_DATA_ATTR uint32_t rtcBootCount = 0;
// v1.26: いま何をしているか(止まって再起動したとき、どこで止まったかを管理画面に出すため)。
// RTC_NOINIT はクラッシュ・ソフトの再起動では消えない(電源を切る・RST(EN)ボタンでは消える)
RTC_NOINIT_ATTR uint32_t rtcStage;
uint32_t lastStage = 0;   // 前回の起動で最後に通った場所
// ここに関数を書くと、Arduino IDE が自動で作る関数の宣言が構造体より前に入ってコンパイルできなくなるので、マクロにする
#define stage(s) (rtcStage = 0x5A000000UL | (uint32_t)(s))
const char* stageText(uint32_t s);   // 名前の表は setup() の前
RTC_DATA_ATTR uint8_t rtcCrashCount = 0;
RTC_DATA_ATTR uint8_t rtcFailStreak = 0;
RTC_DATA_ATTR uint8_t rtcNtpFail = 0;
RTC_DATA_ATTR char rtcLastFail[12] = "";   // v1.48: 最後に送れなかった理由(wifi / http:-1 など)
RTC_DATA_ATTR uint32_t rtcLastFailBoot = 0; // v1.48: そのときの起動回数
RTC_DATA_ATTR uint16_t rtcNumFail = 0;      // v1.48: 送れなかった回数(電源を入れてから)
RTC_DATA_ATTR uint16_t rtcNumRetryOk = 0;   // v1.48: やり直して送れた回数
RTC_DATA_ATTR bool rtcChanValid = false;
RTC_DATA_ATTR uint8_t rtcChannel = 0;
RTC_DATA_ATTR uint8_t rtcBssid[6] = {0, 0, 0, 0, 0, 0};
RTC_DATA_ATTR int64_t rtcLastNtp = 0;
RTC_DATA_ATTR int64_t rtcLastOta = 0;
RTC_DATA_ATTR int64_t rtcLastBle = 0;   // 最後にBLEの記録を保存した時刻(UNIX秒)

// BLEセンサの記録の型(Arduino IDEの自動プロトタイプ生成より前に置く必要があるため、ここで定義する)
struct BleRec
{
  uint32_t seq;     // 通し番号
  uint32_t ts;      // UNIX時刻(0=時刻不明)
  int16_t t100;     // 温度 ×100 [℃]
  uint16_t h100;    // 湿度 ×100 [%]
  int8_t rssi;      // 受信強度 [dBm]
  uint8_t bat;      // 電池残量 [%]
  uint8_t flags;    // bit0:湿度あり bit1:電池あり
  uint8_t sid;      // 温湿度計の固有番号(登録時に付ける。消しても再利用しない)
  int32_t raw;      // 重量センサの生の値(HX711のカウント)。温湿度計では 0
};
static_assert(sizeof(BleRec) == 20, "BleRec size");


constexpr uint8_t BLE_F_HUM = 0x01;
constexpr uint8_t BLE_F_BAT = 0x02;
constexpr uint8_t BLE_F_WGT = 0x04;   // 重量センサの記録(t100=ノード内温度, h100=ばらつき, bat=(電池mV-2000)/10, raw=生の値)
constexpr uint8_t BLE_F_ALR = 0x08;   // 電柵アラートの記録(t100=ノード内温度, h100=最後の点滅からの秒数, bat=(電池mV-2000)/10,
                                      //   raw=状態 | 直近の点滅回数<<8 | 電圧低下の回数<<16)
constexpr uint8_t BLE_F_THX = 0x10;   // 温湿度センサ HPX-TH の記録(t100=SHT40の温度(BLE_NO_TEMP=測れず), h100=湿度,
                                      //   bat=(電池mV-2000)/10, raw=サーミスターの温度×100(BLE_NO_TEMP=測れず))
constexpr uint8_t BLE_F_SB = 0x20;    // SwitchBot の温湿度計の記録(そのほかは Inkbird と同じ)
constexpr uint8_t BLE_F_SBW = 0x40;   // そのうち防水温湿度計と分かった記録
constexpr uint8_t BLE_F_BM = 0x80;    // BroodMinder の記録(v1.29)。温湿度計は Inkbird と同じ形(電池は%)。
                                      //   重量計は BLE_F_WGT も付ける(raw=重量の合計 0.01kg 単位、t100=温度、h100=機種番号(v1.30 から。v1.29 は 0)、bat=電池%)
constexpr int16_t BLE_NO_TEMP = 0x7FFF;


struct BleSample
{
  int16_t t100;
  uint16_t h100;
  uint8_t bat;
  uint8_t flags;
  int rssi;
  int32_t raw;
  char mac[18];
};

// 登録した温湿度計(sid=0 は空き)
struct BleSensor
{
  uint8_t sid;
  char mac[18];     // "AA:BB:CC:DD:EE:FF"
  char name[40];    // UTF-8
};

// 周辺検索の結果1台分
struct BleDisc
{
  char mac[18];
  int8_t rssi;
  int16_t t100;
  uint16_t h100;
  uint8_t flags;
  uint8_t kind;     // 0=温湿度計(Inkbird) 1=重量センサ 2=電柵アラート 3=SwitchBot 温湿度計 4=SwitchBot 防水温湿度計 5=HPX-TH
                    // 6=BroodMinder 温湿度計 7=BroodMinder 重量計
  int32_t raw;
};

// 重量センサの較正(重量センサごとに NVS の "hpxwcal" に保存。キーは "m" + アドレスの12桁)
constexpr uint8_t WCAL_F_ZERO = 0x01;     // ゼロ点あり
constexpr uint8_t WCAL_F_SPAN = 0x02;     // 1kgあたりの値あり
constexpr uint8_t WCAL_F_PENDING = 0x04;  // サーバーへまだ送っていない
constexpr uint8_t WCAL_F_COMMON = 0x08;   // 1kgあたりの値は全台共通の値を使った
struct WCal
{
  int32_t zero;     // 何も載せないときの生の値
  int32_t calRaw;   // 重りを載せたときの生の値(共通の値のときは 0)
  uint32_t calG;    // 重りの重さ [g](共通の値のときは 0)
  float perKg;      // 1kgあたりの生の値
  uint32_t ts;      // 較正した時刻(UNIX秒。時刻不明なら 0)
  uint8_t flags;
  uint8_t pad[3];
};

BleSensor bleSens[BLE_MAX_SENSORS];
uint8_t bleSensNext = 1;   // 次に付ける sid

// BroodMinder の電池 (v1.33): センサごとに、2種類の残量の最後の値 (0xFF = まだ無い) と、そのときの sid
// v1.54: 眠り (deep sleep) や再起動のあとも覚えているよう RTC_DATA_ATTR にした (電源を入れたときは 0 = まだ無い扱い)
RTC_DATA_ATTR uint8_t bmBatSid[BLE_MAX_SENSORS] = {0};
RTC_DATA_ATTR uint8_t bmBatVolt[BLE_MAX_SENSORS] = {0};     // 電圧からの残量%
RTC_DATA_ATTR uint8_t bmBatRemain[BLE_MAX_SENSORS] = {0};   // 残りの使える量%

// 記録用のバッファはヒープに取り、使い終わると自動で解放する(確保できなければ nullptr)。
// Arduino IDEの自動プロトタイプ生成より前に型を置く必要があるため、ここで定義する。
typedef std::unique_ptr<BleRec[]> BleBuf;
// v1.50: LTE-M の返事を受け取る関数の型(Arduino IDE は最初の関数の前にプロトタイプを入れるので、型はここで定義する)
typedef bool (*LteSink)(const uint8_t* d, size_t n, int32_t total, void* ctx);
// v1.40: arduino-esp32 3.3.x が BLE のメモリを手放さないよう「使っている」と答える。消さないこと。
// v1.50: NimBLE-Arduino 2.6 以降はライブラリが同じ関数(true を返す)を持つので、ぶつからないよう weak にした
//        (2.6 以降はライブラリの方が使われ、2.3.x ではこちらが使われる)
extern "C" __attribute__((weak)) bool bleInUse(void) { return true; }
static inline BleBuf bleAlloc(size_t n)
{
  return BleBuf(new (std::nothrow) BleRec[n]);
}

// BroodMinder の電池の値 (届いた数 0〜125) を % にして、2種類の最後の値の低いほうを返す。i は登録の番号
static uint8_t bleBmBattery(int i, uint8_t b)
{
  if (bmBatSid[i] != bleSens[i].sid)   // 登録が変わったら覚えた値を捨てる
  {
    bmBatSid[i] = bleSens[i].sid;
    bmBatVolt[i] = 0xFF;
    bmBatRemain[i] = 0xFF;
  }
  if (b <= 100) bmBatVolt[i] = b;
  else
  {
    const int pct = (b - 100) * 4;
    bmBatRemain[i] = (uint8_t)(pct > 100 ? 100 : pct);
  }
  if (bmBatVolt[i] == 0xFF) return bmBatRemain[i];
  if (bmBatRemain[i] == 0xFF) return bmBatVolt[i];
  return bmBatVolt[i] < bmBatRemain[i] ? bmBatVolt[i] : bmBatRemain[i];
}

// OTAの正常確認は自分で行う(Arduinoコアの自動確定を止める)
extern "C" bool verifyRollbackLater() { return true; }

// 関数プロトタイプ
void handleSetupPage();
void handleSetupSave();
void handleTrialResult();
void handleTrialFinish();
void startTrial(const String& ssid, const String& pass);
void trialLoop(uint32_t now);
void handleCaptive();
void handleMainPage();
String netTroubleHtml();
String netifDiagText();
void handleSettingsPage();
void handleSettingsSave();
void handleDeviceIDPage();
void handleSaveDeviceID();
void handleUpdatePage();
void handleUpdateUpload();
void handleUpdateFinish();
void handleWiFiResetPage();
void handleWiFiReset();
void handleFactoryResetPage();
void handleFactoryReset();
void handleRunNow();
void handleOtaCheckNow();
void handleSleepNow();
bool runCycle(bool allowOta);
void goToSleep(uint32_t sec);

// ====================================================================
// 2. ユーティリティ
// ====================================================================

const char* resetReasonStr()
{
  switch (esp_reset_reason())
  {
    case ESP_RST_POWERON:   return "poweron";
    case ESP_RST_EXT:       return "ext";
    case ESP_RST_SW:        return "sw";
    case ESP_RST_PANIC:     return "panic";
    case ESP_RST_INT_WDT:   return "int_wdt";
    case ESP_RST_TASK_WDT:  return "task_wdt";
    case ESP_RST_WDT:       return "wdt";
    case ESP_RST_DEEPSLEEP: return "deepsleep";
    case ESP_RST_BROWNOUT:  return "brownout";
    default:                return "other";
  }
}

String htmlEscape(const String& s)
{
  String o;
  o.reserve(s.length() + 8);
  for (unsigned int i = 0; i < s.length(); i++)
  {
    char c = s.charAt(i);
    switch (c)
    {
      case '&':  o += "&amp;";  break;
      case '<':  o += "&lt;";   break;
      case '>':  o += "&gt;";   break;
      case '"':  o += "&quot;"; break;
      case '\'': o += "&#39;";  break;
      default:   o += c;        break;
    }
  }
  return o;
}

bool timeValid()
{
  return time(nullptr) > 1700000000;  // 2023-11以降なら時刻設定済み
}

String nowText()
{
  if (!timeValid()) return "未同期";
  time_t t = time(nullptr);
  struct tm tmv;
  localtime_r(&t, &tmv);
  char buf[32];
  // strftime は使わない(使うと IRAM に約3KB載り、有線LANのドライバーと合わせて入りきらなくなるため)
  snprintf(buf, sizeof(buf), "%04d-%02d-%02d %02d:%02d:%02d", tmv.tm_year + 1900, tmv.tm_mon + 1, tmv.tm_mday,
           tmv.tm_hour, tmv.tm_min, tmv.tm_sec);
  return String(buf);
}

void initDeviceUid()
{
  uint64_t m = ESP.getEfuseMac();
  char buf[13];
  snprintf(buf, sizeof(buf), "%02X%02X%02X%02X%02X%02X",
           (uint8_t)(m), (uint8_t)(m >> 8), (uint8_t)(m >> 16),
           (uint8_t)(m >> 24), (uint8_t)(m >> 32), (uint8_t)(m >> 40));
  deviceUid = String(buf);
}

String defaultDeviceId()
{
  String tail = deviceUid.substring(6);
  tail.toLowerCase();
  return "hpx-" + tail;
}

// 機器IDからmDNSホスト名を作成
String makeMdnsHost(const String& source)
{
  String result = source;
  if (result.length() == 0 || result == "unset") return "hpx";
  if (result.length() > 63) result = result.substring(0, 63);
  return result;
}

void touch()
{
  lastActivityMs = millis();
  // v1.36 診断: 有線LAN・LTE-M で管理用 Wi-Fi を出しているときは、どこから画面を開きに来たかをシリアルに出す
  if (lanApStarted)
    Serial.println("HTTP " + server.uri() + " from " + server.client().remoteIP().toString());
}

void initRtc(bool force)
{
  if (force || rtcMagic != RTC_MAGIC)
  {
    rtcMagic = RTC_MAGIC;
    rtcBootCount = 0;
    rtcCrashCount = 0;
    rtcFailStreak = 0;
    rtcNtpFail = 0;
    rtcLastFail[0] = 0;
    rtcLastFailBoot = 0;
    rtcNumFail = 0;
    rtcNumRetryOk = 0;
    rtcChanValid = false;
    rtcChannel = 0;
    memset(rtcBssid, 0, sizeof(rtcBssid));
    rtcLastNtp = 0;
    rtcLastOta = 0;
    rtcLastBle = 0;
  }
}

void setupWdt()
{
  esp_task_wdt_config_t cfg;
  memset(&cfg, 0, sizeof(cfg));
  cfg.timeout_ms = WDT_TIMEOUT_MS;
  cfg.idle_core_mask = 0;
  cfg.trigger_panic = true;
  if (esp_task_wdt_reconfigure(&cfg) != ESP_OK) esp_task_wdt_init(&cfg);
  esp_task_wdt_add(NULL);
}

// ====================================================================
// 3. 設定(NVS)
// ====================================================================

void loadConfig()
{
  preferences.begin("wifi-config", false);
  cfgSsid = preferences.getString("ssid", "");
  cfgPass = preferences.getString("password", "");
  deviceID = preferences.getString("deviceID", "");
  adminPass = preferences.getString("adminpw", "");
  apPass = preferences.getString("appw", "");
  serverUrl = preferences.getString("surl", "");
  serverToken = preferences.getString("stoken", "");
  // v1.41: 自動更新する/しない。前の版からは「URL を入れていたらオン」で引き継ぐ。何も設定していない機器はオン
  if (preferences.isKey("ota")) autoOta = preferences.getBool("ota", true);
  else autoOta = preferences.getString("murl", "").length() > 0 || serverUrl.length() == 0;
  powerMode = preferences.getUChar("mode", MODE_DEEPSLEEP);
  bleIntervalMin = preferences.getUShort("bleiv", BLE_DEFAULT_INTERVAL_MIN);
  netType = preferences.getUChar("net", NET_WIFI);
  lanApOn = preferences.getBool("lanap", true);
  lteApn = preferences.getString("apn", "soracom.io");
  lteUser = preferences.getString("apnu", "sora");
  ltePassw = preferences.getString("apnp", "sora");
  vchkOn = preferences.getBool("vchk", false);
  camRelayOn = preferences.getBool("camrly", false);   // v1.49
  vsolOn = preferences.getBool("vsol", false) && !vchkOn;   // GPIO39 を両方で使うので、どちらか1つだけ
  batAaBoard = (vchkOn || vsolOn) ? 0 : preferences.getUChar("vbb", 0);   // v1.47: 電池版。ほかの測り方とはどれか1つだけ
  if (batAaBoard > 2) batAaBoard = 0;
  vchkCalB = preferences.getFloat("vcalb", 1.0f);
  vchkCalP = preferences.getFloat("vcalp", 1.0f);
  bleSensLoad(preferences);   // 登録済みの温湿度計(旧版の blemac は1台目として引き継ぐ)
  preferences.end();
  otaUrl = autoOta ? otaUrlFromServer(serverUrl) : String("");

  if (deviceID.length() == 0 || deviceID == "unset") deviceID = defaultDeviceId();
  if (powerMode != MODE_ALWAYS_ON) powerMode = MODE_DEEPSLEEP;
  if (netType != NET_LAN && netType != NET_LTE) netType = NET_WIFI;
  if (bleIntervalMin != 15 && bleIntervalMin != 30 && bleIntervalMin != 60) bleIntervalMin = BLE_DEFAULT_INTERVAL_MIN;
  if (!(vchkCalB > 0.5f && vchkCalB < 2.0f)) vchkCalB = 1.0f;
  if (!(vchkCalP > 0.5f && vchkCalP < 2.0f)) vchkCalP = 1.0f;
  mdnsHost = makeMdnsHost(deviceID);

  if (FIXED_AP_PASSWORD != nullptr && strlen(FIXED_AP_PASSWORD) >= 8) apPass = String(FIXED_AP_PASSWORD);
}

// 設定用APのパスワードを用意する(無ければ生成して保存)。Wi-Fi起動後に呼ぶと乱数の質が良い。
void ensureApPass()
{
  if (apPass.length() >= 8) return;
  char b[9];
  snprintf(b, sizeof(b), "%08lu", (unsigned long)(esp_random() % 100000000UL));
  apPass = String(b);
  preferences.begin("wifi-config", false);
  preferences.putString("appw", apPass);
  preferences.end();
}

// 起床(または計測サイクル)の間隔[秒]。保存間隔と同じ(記録して、そのまま送信する)。
uint32_t cycleSec()
{
  return (uint32_t)bleIntervalMin * 60UL;
}

// 区切りの何秒前までを「その区切り」とみなすか(周期が短いときは周期の1/4まで)
uint32_t alignEarlyS(uint32_t periodS)
{
  uint32_t e = BLE_DUE_SLACK_S;
  if (e > periodS / 4) e = periodS / 4;
  return e;
}

// 時計の区切りに合わせて動かすか
bool bleAlignedNow()
{
  return BLE_ALIGN_TO_CLOCK && timeValid();
}

// 次の区切りまでの秒数(今が区切りの少し前でも、その区切りは済んだものとして次の区切りを返す)
uint32_t secToNextBoundary()
{
  const int64_t p = (int64_t)cycleSec();
  const int64_t t = (int64_t)time(nullptr);
  const int64_t k = (t + (int64_t)alignEarlyS((uint32_t)p)) / p;
  return (uint32_t)((k + 1) * p - t);
}

// 次の計測サイクルまでの秒数(区切りに合わせるときは次の区切りまで、そうでなければ一定間隔)
uint32_t secToNextCycle()
{
  if (bleAlignedNow()) return secToNextBoundary();
  return cycleSec();
}

// Wi-Fi設定・機器ID・各種設定を消す(設定用APのパスワードは残す)
void doFactoryReset()
{
  preferences.begin("wifi-config", false);
  String keep = preferences.getString("appw", "");
  preferences.clear();
  if (keep.length() > 0) preferences.putString("appw", keep);
  preferences.end();
}

// v1.42: 入力されたデータ送信先URLから、実際に送るURLを決める
//   最後が .php で終わればそのまま。そうでなければ receive.php を補う(フォルダまでの入力でよい)
//     https://hiveplusx.com/hpx/ → https://hiveplusx.com/hpx/receive.php
//     https://hiveplusx.com/hpx  → https://hiveplusx.com/hpx/receive.php
//   ? から後ろ(あれば)はそのまま後ろに残す。空欄なら空
String postUrlFrom(const String& surl)
{
  String u = surl;
  u.trim();
  if (u.length() == 0) return "";
  String tail;
  int q = u.indexOf('?');
  if (q < 0) q = u.indexOf('#');
  if (q >= 0) { tail = u.substring(q); u = u.substring(0, q); }
  String low = u;
  low.toLowerCase();
  if (low.endsWith(".php")) return u + tail;
  if (!u.endsWith("/")) u += "/";
  return u + "receive.php" + tail;
}

// v1.41: データ送信先URLから、自動更新のマニフェストの場所を決める
//   https://hiveplusx.com/hpx/receive.php → https://hiveplusx.com/hpx/firmware/manifest.txt
//   送信先URLの最後の「/」までに firmware/manifest.txt を付ける(? や # から後ろは捨てる)。https:// でなければ空
//   v1.42: receive.php を補ったあとのURLで決めるので、…/hpx や …/hpx/ でも同じ場所になる
String otaUrlFromServer(const String& surl)
{
  String u = postUrlFrom(surl);
  int q = u.indexOf('?');
  if (q >= 0) u = u.substring(0, q);
  q = u.indexOf('#');
  if (q >= 0) u = u.substring(0, q);
  if (!u.startsWith("https://")) return "";
  const int hostStart = 8;   // "https://" の後ろ
  if (u.length() <= (unsigned)hostStart) return "";
  int slash = u.lastIndexOf('/');
  if (slash < hostStart) u += "/";            // https://example.com だけのとき
  else u = u.substring(0, slash + 1);
  return u + "firmware/manifest.txt";
}

// 自動更新しない理由(画面に出す)。自動更新するときは空
String otaOffReason()
{
  if (!autoOta) return "しない(動作設定の「自動更新する」がオフ)";
  if (serverUrl.length() == 0) return "しない(データ送信先URLが空欄)";
  if (otaUrl.length() == 0) return "しない(データ送信先URLが https:// でない)";
  return "";
}

bool validUrl(const String& u, bool httpsOnly)
{
  if (u.length() == 0) return true;
  if (u.length() > 200) return false;
  if (u.startsWith("https://")) return true;
  if (!httpsOnly && u.startsWith("http://")) return true;
  return false;
}

// 起動直後の救済時間内にBOOTボタンが5秒長押しされたか確認
// 注意：BOOTを押したまま電源投入・RESETすると書込みモードに入ることがあるため、
// 通常起動後、シリアルに案内が出てからBOOTを長押しする。
void checkBootFactoryReset()
{
  pinMode(BOOT_BUTTON_PIN, INPUT_PULLUP);
  pinMode(USER_BUTTON_PIN, INPUT_PULLUP);
  pinMode(STATUS_LED, OUTPUT);
  digitalWrite(STATUS_LED, LOW);

  Serial.println("Factory reset: press BOOT within 3 seconds.");

  unsigned long windowStart = millis();
  unsigned long pressStart = 0;
  bool counting = false;

  while (millis() - windowStart < FACTORY_RESET_WINDOW_MS)
  {
    esp_task_wdt_reset();
    bool pressed = (digitalRead(BOOT_BUTTON_PIN) == LOW || digitalRead(USER_BUTTON_PIN) == LOW);

    if (pressed)
    {
      if (!counting)
      {
        counting = true;
        pressStart = millis();
        Serial.println("BOOT detected. Hold for 5 seconds.");
      }

      // 受付時間内に押し始めた場合、受付時間を過ぎても5秒間の長押しを認める
      while (counting)
      {
        esp_task_wdt_reset();
        if (digitalRead(BOOT_BUTTON_PIN) != LOW && digitalRead(USER_BUTTON_PIN) != LOW)
        {
          Serial.println("Factory reset canceled.");
          counting = false;
          digitalWrite(STATUS_LED, LOW);
          break;
        }

        bool blink = ((millis() / 250) % 2) == 0;
        digitalWrite(STATUS_LED, blink ? HIGH : LOW);

        if (millis() - pressStart >= FACTORY_RESET_HOLD_MS)
        {
          Serial.println("Factory reset started.");
          doFactoryReset();
          digitalWrite(STATUS_LED, HIGH);
          Serial.println("Factory reset complete. Restarting...");
          delay(1000);
          ESP.restart();
        }
        delay(10);
      }
    }
    delay(10);
  }

  digitalWrite(STATUS_LED, LOW);
  Serial.println("Factory reset window closed.");
}

// ====================================================================
// 4. OTAの正常確認(ロールバック)
// ====================================================================

void checkPendingVerify()
{
  const esp_partition_t* running = esp_ota_get_running_partition();
  esp_ota_img_states_t st;
  if (running != nullptr && esp_ota_get_state_partition(running, &st) == ESP_OK)
  {
    pendingVerify = (st == ESP_OTA_IMG_PENDING_VERIFY);
    Serial.printf("OTA: running=%s state=%d pending_verify=%d\n",
                  running->label, (int)st, (int)pendingVerify);
  }
  else
  {
    Serial.println("OTA: state not available (rollback not enabled?)");
  }
}

void markValid()
{
  if (!pendingVerify) return;
  esp_ota_mark_app_valid_cancel_rollback();
  pendingVerify = false;
  Serial.println("OTA: new firmware validated");
}

// 保守・常時稼働モードでの確認(起動後30秒ネット接続またはAP稼働なら正常)
void validateLoop()
{
  if (!pendingVerify) return;
  uint32_t now = millis();
  bool stable = apMode || netConnected();
  if (stable && now >= VALIDATE_STABLE_MS)
  {
    markValid();
  }
  else if (now >= VALIDATE_DEADLINE_MS)
  {
    Serial.println("OTA: validation failed, rolling back");
    esp_ota_mark_app_invalid_rollback_and_reboot();
  }
}

// ====================================================================
// 5. 電池・センサー
// ====================================================================

float vchkReadRaw(uint8_t pin, float ratio);

float readBatteryV()
{
  if (vsolOn)   // v1.24: HPX-Solar の 18650 の電圧。つながっていないときは NAN(電池切れの判定に使わない)
  {
    const float v = vchkReadRaw(SOLAR_BATT_PIN, SOLAR_BATT_RATIO);
    return v < SOLAR_BATT_MIN_V ? NAN : v;
  }
  if (batAaBoard)   // v1.47: 電池版。2.5V 未満は「測れていない」とみる(ジャンパーのつなぎ忘れ・選びまちがいで眠り続けないように)
  {
    const float v = (batAaBoard == 1) ? vchkReadRaw(BATAA_FB_PIN, BATAA_FB_RATIO) : vchkReadRaw(BATAA_OL_PIN, BATAA_OL_RATIO);
    return v < SOLAR_BATT_MIN_V ? NAN : v;
  }
  if (BATT_ADC_PIN < 0) return NAN;
  uint32_t sum = 0;
  for (int i = 0; i < 8; i++)
  {
    sum += analogReadMilliVolts((uint8_t)BATT_ADC_PIN);
    delay(2);
  }
  return (sum / 8.0f) * BATT_DIV_RATIO / 1000.0f;
}

// v1.37: ADC の生の値(0〜4095)の目安。
//   ESP32 の ADC は 0V 付近を測れず、0V でも analogReadMilliVolts は約0.1〜0.15V を返す(個体差あり)。
//   生の値がこれより小さいときは 0V(線がつながっていない・発電していない)とする
constexpr int VCHK_RAW_ZERO = 40;
//   生の値がこれ以上なら、ピンの電圧が測れる上限(約3.1V)を超えている(配線のまちがいのおそれ)
constexpr int VCHK_RAW_FULL = 4050;
bool vchkLastOver = false;    // 直前の vchkReadRaw が上限に張りついていたか
bool vchkBattOver = false;    // 直前の vchkBattV が上限に張りついていたか
bool vchkPvOver = false;      // 直前の vchkPvV が上限に張りついていたか

// 12V バッテリー・パネルの電圧(v1.22)。補正なしの値(分圧の比だけ掛けた値)。ADC の値を 16回平均する
float vchkReadRaw(uint8_t pin, float ratio)
{
  uint32_t sum = 0, rawSum = 0;
  for (int i = 0; i < 16; i++)
  {
    rawSum += analogRead(pin);
    sum += analogReadMilliVolts(pin);
    delay(2);
  }
  const int rawAvg = (int)(rawSum / 16);
  vchkLastOver = (rawAvg >= VCHK_RAW_FULL);
  if (rawAvg < VCHK_RAW_ZERO) return 0.0f;   // v1.37: 0V 付近は ADC のくせで約0.14V と出るので 0 にする
  return (sum / 16.0f) * ratio / 1000.0f;
}

// 補正した値。オフのときは NAN。線が外れているなど 0.3V 未満は 0 にする。
// 上限に張りついたときは vchkBattOver / vchkPvOver が true になる(値は使わないこと)
float vchkBattV()
{
  if (!vchkOn) return NAN;
  float v = vchkReadRaw(VCHK_BATT_PIN, VCHK_BATT_RATIO) * vchkCalB;
  vchkBattOver = vchkLastOver;
  return v < 0.3f ? 0.0f : v;
}

float vchkPvV()
{
  if (!vchkOn) return NAN;
  float v = vchkReadRaw(VCHK_PV_PIN, VCHK_PV_RATIO) * vchkCalP;
  vchkPvOver = vchkLastOver;
  return v < 0.3f ? 0.0f : v;
}

// 画面に出す文字(v1.37)。上限に張りついたときは値ではなく注意を出す
String vchkText(float v, bool over)
{
  if (over) return "<b style='color:#c62828'>測れる上限を超えています(配線を確かめてください)</b>";
  return String(v, 2) + " V";
}

// ここに重量(HX711)・温湿度・電気柵電圧などの読み取りを追加し、JSONオブジェクト文字列で返す。
// 例: {"w_kg":42.35,"t_in":34.5,"h_in":62.0,"fence_v":7.8}
String bleSensorsJson();   // 5b. BLEセンサの未送信記録
String collectSensorsJson()
{
  return bleSensorsJson();   // ここに重量・電柵などを足すときは、キーを増やして {"ble":[...],"w_kg":..} の形にする
}


// ====================================================================
// 5b. BLEセンサ(Inkbird IBS-TH2 / IBS-TH2 PLUS) 最大 BLE_MAX_SENSORS 台
//   温湿度計は一定間隔で「広告パケット」を送っており、その中に温度・湿度・電池残量が入っている。
//   ESP32は接続せずに広告を聞くだけなので、ペアリングも温湿度計側の設定も不要。
//   広告データ(メーカーデータ全9バイト。先頭2バイトも温度の一部として使われる):
//     [0..1] 温度 ×100 (int16, リトルエンディアン)
//     [2..3] 湿度 ×100 (uint16, リトルエンディアン)  ※湿度なしの機種・状態では 0
//     [7]    電池残量 % (0〜100)
//   このレイアウトは公開されているオープンソース(inkbird-ble)の実装に基づく。
//   実機で値が合わないときは、シリアルモニターの "BLE raw:" の行を確認すること。
//
//   記録は LittleFS(フラッシュの「spiffs」領域)の小分けのファイル(/bl/、1つ BLE_SEG_RECS 件)に、20バイトの記録を追記していく(v1.49)。
//   古い記録は BLE_KEEP_DAYS 日分だけ残し、それより古い記録だけのファイルや、BLE_SEG_MAX を超えた分は古いファイルごと消す。
//   送信済みの印(通し番号)は NVS("blelog" の "sent")に持つ。
// ====================================================================

// ---- 登録センサー(スロット番号 0〜3。sid は消しても再利用しない固有番号で、記録に付ける) ----

int bleSensIndexByMac(const char* mac)
{
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid != 0 && strcasecmp(bleSens[i].mac, mac) == 0) return i;
  }
  return -1;
}

int bleSensIndexBySid(uint8_t sid)
{
  if (sid == 0) return -1;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid == sid) return i;
  }
  return -1;
}

uint8_t bleSensCount()
{
  uint8_t n = 0;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid != 0) n++;
  }
  return n;
}

BleMask bleWantMaskAll()
{
  BleMask m = 0;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid != 0) m = (BleMask)(m | (1u << i));
  }
  return m;
}

// 名前から、JSON/CSV/HTMLで困る文字と制御文字を除き、BLE_NAME_MAX バイト以内(UTF-8の文字の途中では切らない)にする
String bleCleanName(const String& src)
{
  String o;
  for (unsigned int i = 0; i < src.length(); i++)
  {
    char c = src.charAt(i);
    if ((uint8_t)c < 0x20 || c == 0x7F) continue;
    if (c == '"' || c == '\\' || c == '<' || c == '>' || c == '&' || c == '\'' || c == ',') continue;
    o += c;
  }
  o.trim();
  if (o.length() > BLE_NAME_MAX)
  {
    int n = BLE_NAME_MAX;
    while (n > 0 && (((uint8_t)o.charAt(n)) & 0xC0) == 0x80) n--;
    o = o.substring(0, n);
    o.trim();
  }
  return o;
}

// "aa:bb:cc:dd:ee:ff" → 大文字にそろえる。形式が正しくなければ false
bool bleNormalizeMac(String& m)
{
  m.trim();
  m.toUpperCase();
  if (m.length() != 17) return false;
  for (int i = 0; i < 17; i++)
  {
    char c = m.charAt(i);
    if (i % 3 == 2) { if (c != ':') return false; }
    else if (!((c >= '0' && c <= '9') || (c >= 'A' && c <= 'F'))) return false;
  }
  return true;
}

void bleSensPersist(Preferences& p)
{
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    p.putUChar(("bi" + String(i)).c_str(), bleSens[i].sid);
    p.putString(("bm" + String(i)).c_str(), String(bleSens[i].mac));
    p.putString(("bn" + String(i)).c_str(), String(bleSens[i].name));
  }
  p.putUChar("bnext", bleSensNext);
}

void bleSensSave()
{
  preferences.begin("wifi-config", false);
  bleSensPersist(preferences);
  preferences.end();
}

// 設定を読み込んだ直後に呼ぶ(preferences が開いている間に)。旧版の1台指定(blemac)は1台目として引き継ぐ。
void bleSensLoad(Preferences& p)
{
  memset(bleSens, 0, sizeof(bleSens));
  bleSensNext = p.getUChar("bnext", 1);
  if (bleSensNext == 0) bleSensNext = 1;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    bleSens[i].sid = p.getUChar(("bi" + String(i)).c_str(), 0);
    String m = p.getString(("bm" + String(i)).c_str(), "");
    String n = p.getString(("bn" + String(i)).c_str(), "");
    if (bleSens[i].sid != 0 && !bleNormalizeMac(m)) bleSens[i].sid = 0;
    if (bleSens[i].sid == 0) continue;
    strncpy(bleSens[i].mac, m.c_str(), sizeof(bleSens[i].mac) - 1);
    strncpy(bleSens[i].name, n.c_str(), sizeof(bleSens[i].name) - 1);
  }
  if (bleSensCount() == 0)
  {
    String old = p.getString("blemac", "");
    if (bleNormalizeMac(old))
    {
      bleSens[0].sid = bleSensNext++;
      if (bleSensNext == 0) bleSensNext = 1;
      strncpy(bleSens[0].mac, old.c_str(), sizeof(bleSens[0].mac) - 1);
      strncpy(bleSens[0].name, "センサー1", sizeof(bleSens[0].name) - 1);
      bleSensPersist(p);
      p.remove("blemac");
    }
  }
}

uint8_t bleNextSid()
{
  for (int guard = 0; guard < 300; guard++)
  {
    uint8_t s = bleSensNext++;
    if (bleSensNext == 0) bleSensNext = 1;
    if (s != 0 && bleSensIndexBySid(s) < 0) return s;
  }
  return 1;
}

// 追加、または(登録済みなら)名前の変更。失敗したら理由を err に入れる。
bool bleSensAdd(String mac, const String& nameIn, String& err)
{
  if (!bleNormalizeMac(mac))
  {
    err = "Bluetoothアドレスの形式が正しくありません。";
    return false;
  }
  int idx = bleSensIndexByMac(mac.c_str());
  if (idx < 0)
  {
    for (int i = 0; i < BLE_MAX_SENSORS; i++)
    {
      if (bleSens[i].sid == 0) { idx = i; break; }
    }
    if (idx < 0)
    {
      err = "登録できるのは最大 " + String((int)BLE_MAX_SENSORS) + " 台です。先に不要なものを削除してください。";
      return false;
    }
    memset(&bleSens[idx], 0, sizeof(bleSens[idx]));
    bleSens[idx].sid = bleNextSid();
    strncpy(bleSens[idx].mac, mac.c_str(), sizeof(bleSens[idx].mac) - 1);
  }
  String nm = bleCleanName(nameIn);
  if (nm.length() == 0) nm = "センサ" + String(idx + 1);
  memset(bleSens[idx].name, 0, sizeof(bleSens[idx].name));
  strncpy(bleSens[idx].name, nm.c_str(), sizeof(bleSens[idx].name) - 1);
  bleSensSave();
  return true;
}

bool bleSensDel(const String& mac)
{
  int idx = bleSensIndexByMac(mac.c_str());
  if (idx < 0) return false;
  memset(&bleSens[idx], 0, sizeof(bleSens[idx]));
  bleSensSave();
  return true;
}

// 記録に付いた sid から名前を引く(削除済みなら nullptr)
const char* bleSensNameBySid(uint8_t sid)
{
  int i = bleSensIndexBySid(sid);
  return (i >= 0) ? bleSens[i].name : nullptr;
}

// ---- 受信 ----

static volatile BleMask bleFoundMask = 0;   // 受信タスクが書き、メインが読む(登録スロットごとのビット)
static BleMask bleWantMask = 0;
static BleSample bleHits[BLE_MAX_SENSORS];
static bool bleDiscMode = false;            // true: 周辺検索(登録用)
// v1.34: 受信の診断(受信タスクが書き、メインが読む)。受信を始めるたびに 0 に戻す
static volatile uint32_t bleDiagDev = 0;      // 周辺で見つかった Bluetooth 機器(前半・後半それぞれで数えた延べ台数)
static volatile uint32_t bleDiagBm = 0;       // 受け取った BroodMinder の電波の数
static volatile uint32_t bleDiagBmBad = 0;    // そのうち読めなかった数
static volatile bool bleDiagPassive = false;  // true: 後半(パッシブスキャン)の最中
static volatile BleMask bleDiagPassiveMask = 0;   // 後半で読めた登録センサ
static volatile uint8_t bleDiagPassiveDisc = 0;   // 周辺検索で、後半で初めて見つかった台数
static char bleDiagBmRaw[24 * 3 + 1] = "";    // 最後に読めなかった BroodMinder の電波(メーカーデータ16進)
static char bleDiagBmMac[18] = "";
static String bleDiagText = "";               // 最後の受信の診断の文
static BleDisc bleDisc[BLE_DISC_MAX];
static volatile uint8_t bleDiscN = 0;
static bool bleCalMode = false;             // true: 重量センサの較正(1台の値を集める)
static char bleCalMac[18];
static int32_t bleCalRaw[WCAL_MAX_SAMPLES];
static uint16_t bleCalLastSeq = 0;
static volatile uint8_t bleCalN = 0;        // 集めた測定の回数(較正を始めた後に測った分だけ)
static volatile bool bleCalSeen = false;    // 電波を受けたか
static volatile bool bleCalHaveSeq = false;
static volatile uint8_t bleCalFail = 0;     // 測定停止の印を受けた(1=電池電圧が低い 2=HX711の読み取り失敗)
static volatile int8_t bleCalRssi = 0;
static volatile uint16_t bleCalMv = 0;

// 電柵アラートの記録の raw から取り出す
// (Arduino IDEの自動プロトタイプ生成で型より前に関数が来ないよう、型の定義より後に置く)
inline uint8_t bleAlrState(int32_t raw) { return (uint8_t)((uint32_t)raw & 0xFF); }           // 0=正常 1=電圧低下 2=常時点灯
inline uint8_t bleAlrBlinks(int32_t raw) { return (uint8_t)(((uint32_t)raw >> 8) & 0xFF); }
inline uint16_t bleAlrEvents(int32_t raw) { return (uint16_t)(((uint32_t)raw >> 16) & 0xFFFF); }
inline const char* bleAlrText(uint8_t st) { return st == 0 ? "正常" : st == 1 ? "電圧低下" : st == 2 ? "常時点灯(遮光・配線を確認)" : "不明"; }

// メーカーデータ(9バイト)から温度・湿度・電池を読む。範囲外(壊れたパケット)なら false
static bool bleParse(const std::string& md, BleSample& s)
{
  if (md.length() != 9) return false;
  const uint8_t b0 = (uint8_t)md[0], b1 = (uint8_t)md[1], b2 = (uint8_t)md[2], b3 = (uint8_t)md[3], b7 = (uint8_t)md[7];
  const int16_t t = (int16_t)((uint16_t)b0 | ((uint16_t)b1 << 8));
  const uint16_t h = (uint16_t)((uint16_t)b2 | ((uint16_t)b3 << 8));
  if (t < -4000 || t > 12000) return false;   // -40〜120℃の範囲外
  s.t100 = t;
  s.flags = 0;
  s.h100 = 0;
  if (h != 0 && h <= 10000)
  {
    s.h100 = h;
    s.flags |= BLE_F_HUM;
  }
  s.bat = 0;
  if (b7 <= 100)
  {
    s.bat = b7;
    s.flags |= BLE_F_BAT;
  }
  return true;
}

// 重量センサの広告(メーカーデータ16バイト)を読む。
//   [0..1] 0xFFFF  [2] 'W'  [3] 版(1)  [4..5] 通し番号  [6..9] 生の値(int32)
//   [10..11] ノード内温度×100(int16)  [12..13] ばらつき(uint16)  [14..15] 電池 mV(uint16)
static bool bleParseW(const std::string& md, BleSample& s)
{
  if (md.length() != 16) return false;
  if ((uint8_t)md[2] != 'W' || (uint8_t)md[3] != 1) return false;
  const uint32_t u = (uint32_t)(uint8_t)md[6] | ((uint32_t)(uint8_t)md[7] << 8) | ((uint32_t)(uint8_t)md[8] << 16) | ((uint32_t)(uint8_t)md[9] << 24);
  s.raw = (int32_t)u;
  s.t100 = (int16_t)((uint16_t)(uint8_t)md[10] | ((uint16_t)(uint8_t)md[11] << 8));
  s.h100 = (uint16_t)((uint16_t)(uint8_t)md[12] | ((uint16_t)(uint8_t)md[13] << 8));
  const uint16_t mv = (uint16_t)((uint16_t)(uint8_t)md[14] | ((uint16_t)(uint8_t)md[15] << 8));
  s.flags = BLE_F_WGT;
  s.bat = 0;
  if (mv >= 2000)
  {
    uint32_t v = (uint32_t)(mv - 2000) / 10;
    s.bat = (uint8_t)(v > 255 ? 255 : v);
    s.flags |= BLE_F_BAT;
  }
  return true;
}

// 電柵アラートの広告(メーカーデータ16バイト)を読む。
//   [0..1] 0xFFFF  [2] 'F'  [3] 版(1)  [4..5] 通し番号  [6] 状態(0=正常 1=電圧低下 2=常時点灯)
//   [7] 直近の点滅回数  [8..9] 電圧低下の回数(uint16)  [10..11] ノード内温度×100(int16)
//   [12..13] 最後の点滅からの秒数(uint16, 0xFFFF=点滅なし)  [14..15] 電池 mV(uint16)
static bool bleParseF(const std::string& md, BleSample& s)
{
  if (md.length() != 16) return false;
  if ((uint8_t)md[2] != 'F' || (uint8_t)md[3] != 1) return false;
  const uint8_t st = (uint8_t)md[6];
  if (st > 2) return false;
  const uint8_t blinks = (uint8_t)md[7];
  const uint16_t ev = (uint16_t)((uint16_t)(uint8_t)md[8] | ((uint16_t)(uint8_t)md[9] << 8));
  s.raw = (int32_t)((uint32_t)st | ((uint32_t)blinks << 8) | ((uint32_t)ev << 16));
  s.t100 = (int16_t)((uint16_t)(uint8_t)md[10] | ((uint16_t)(uint8_t)md[11] << 8));
  s.h100 = (uint16_t)((uint16_t)(uint8_t)md[12] | ((uint16_t)(uint8_t)md[13] << 8));
  const uint16_t mv = (uint16_t)((uint16_t)(uint8_t)md[14] | ((uint16_t)(uint8_t)md[15] << 8));
  s.flags = BLE_F_ALR;
  s.bat = 0;
  if (mv >= 2000)
  {
    uint32_t v = (uint32_t)(mv - 2000) / 10;
    s.bat = (uint8_t)(v > 255 ? 255 : v);
    s.flags |= BLE_F_BAT;
  }
  return true;
}

// 温湿度センサ HPX-TH の広告(メーカーデータ16バイト)を読む。
//   [0..1] 0xFFFF  [2] 'T'  [3] 版(1)  [4..5] 通し番号  [6..7] SHT40の温度×100(int16, 0x7FFF=測れず)
//   [8..9] 湿度×100(uint16, 0xFFFF=測れず)  [10..11] サーミスターの温度×100(int16, 0x7FFF=測れず)
//   [12..13] ノード内温度×100(int16、記録しない)  [14..15] 電池 mV(uint16)
static bool bleParseT(const std::string& md, BleSample& s)
{
  if (md.length() != 16) return false;
  if ((uint8_t)md[2] != 'T' || (uint8_t)md[3] != 1) return false;
  const int16_t t = (int16_t)((uint16_t)(uint8_t)md[6] | ((uint16_t)(uint8_t)md[7] << 8));
  const uint16_t h = (uint16_t)((uint16_t)(uint8_t)md[8] | ((uint16_t)(uint8_t)md[9] << 8));
  const int16_t t2 = (int16_t)((uint16_t)(uint8_t)md[10] | ((uint16_t)(uint8_t)md[11] << 8));
  const uint16_t mv = (uint16_t)((uint16_t)(uint8_t)md[14] | ((uint16_t)(uint8_t)md[15] << 8));
  s.flags = BLE_F_THX;
  s.t100 = (t >= -4000 && t <= 12000) ? t : BLE_NO_TEMP;
  s.raw = (t2 >= -4000 && t2 <= 12000) ? t2 : BLE_NO_TEMP;
  s.h100 = 0;
  if (s.t100 != BLE_NO_TEMP && h <= 10000)
  {
    s.h100 = h;
    s.flags |= BLE_F_HUM;
  }
  s.bat = 0;
  if (mv >= 2000)
  {
    uint32_t v = (uint32_t)(mv - 2000) / 10;
    s.bat = (uint8_t)(v > 255 ? 255 : v);
    s.flags |= BLE_F_BAT;
  }
  return true;
}

// BroodMinder の広告か(メーカーデータの会社ID 0x028D = IF, LLC。機種・版・電池まで入っている長さ)
static bool bleIsBM(const std::string& md)
{
  return md.length() >= 7 && (uint8_t)md[0] == 0x8D && (uint8_t)md[1] == 0x02;
}

// BroodMinder の重量の1チャンネル(0.01kg 単位)。値なし(0xFFFF)は false。
//   追加のチャンネルは 0x7FFF と 0x0000 もつながっていない印(W5 はロードセル1個で、L2・R2 に 0x0000 が入る。TARO の実機 2026-11-20)
static bool bleBmWeight(const std::string& md, size_t lo, bool extra, int32_t& out)
{
  if (md.length() < lo + 2) return false;
  const uint16_t v = (uint16_t)((uint16_t)(uint8_t)md[lo] | ((uint16_t)(uint8_t)md[lo + 1] << 8));
  if (v == 0xFFFF) return false;
  if (extra && (v == 0x7FFF || v == 0x0000)) return false;
  out = (int32_t)v - 32767;
  return true;
}

// BroodMinder の広告(メーカーデータ。会社IDの2バイトを含む)を読む。読めない機種・壊れた値なら false
//   md の位置 = 公式の表の「Byte」− 8([0..1]会社ID [2]機種 [3]版小 [4]版大 [5]即時温度の下位 [6]電池%
//   [7..8]経過 [9..10]温度 [11]即時温度の上位 [12..13]重量L [14..15]重量R [16]湿度 [17..20]重量L2・R2 [21..22]即時の合計重量)
static bool bleParseBM(const std::string& md, BleSample& s)
{
  if (!bleIsBM(md) || md.length() < 11) return false;
  const uint8_t model = (uint8_t)md[2];
  const bool isT = (model == 41 || model == 47);
  const bool isTH = (model == 42 || model == 56);
  const bool isW = (model == 43 || model == 57 || model == 49 || model == 58);
  if (!isT && !isTH && !isW) return false;   // SubHub(52)・ハブ(54・60)・BeeDar(63)などは読まない

  // 温度
  const uint16_t tr = (uint16_t)((uint16_t)(uint8_t)md[9] | ((uint16_t)(uint8_t)md[10] << 8));
  if (tr == 0xFFFF) return false;
  float tc;
  if (model == 41 || model == 42 || model == 43) tc = (float)tr / 65536.0f * 165.0f - 40.0f;
  else tc = ((float)tr - 5000.0f) / 100.0f;
  if (tc < -40.0f || tc > 120.0f) return false;
  s.t100 = (int16_t)lroundf(tc * 100.0f);

  s.flags = BLE_F_BM;
  s.h100 = 0;
  s.raw = 0;
  s.bat = 0;
  const uint8_t b = (uint8_t)md[6];
  if (b <= 125)   // 0〜100 = 電圧からの残量%、101〜125 = 新しいファームの残りの使える量 (100 + 残量%÷4)。
  {               // ここでは届いた数のまま入れ、登録したセンサの記録にするときに bleBmBattery() で % にする
    s.bat = b;
    s.flags |= BLE_F_BAT;
  }

  if (isW)
  {
    int32_t l = 0, r = 0, l2 = 0, r2 = 0;
    if (!bleBmWeight(md, 12, false, l) || !bleBmWeight(md, 14, false, r)) return false;
    int32_t sum = l + r;
    if (model == 49 || model == 57 || model == 58)
    {
      if (bleBmWeight(md, 17, true, l2)) sum += l2;
      if (bleBmWeight(md, 19, true, r2)) sum += r2;
    }
    if (sum < -50000 || sum > 100000) return false;   // −500kg〜1000kg の外は読み違いとして捨てる
    s.raw = sum;
    s.h100 = model;   // 機種番号(サーバーが W3/W4 (49) かを見分ける)
    s.flags |= BLE_F_WGT;
    return true;
  }

  if (isTH && md.length() >= 17)
  {
    const uint8_t hum = (uint8_t)md[16];
    if (hum > 0 && hum <= 100)
    {
      s.h100 = (uint16_t)(hum * 100);
      s.flags |= BLE_F_HUM;
    }
  }
  return true;
}

// 温湿度計(9バイト)・重量センサ/電柵アラート/HPX-TH(16バイト。[2]が 'W' か 'F' か 'T')・BroodMinder のどれでも読む
static bool bleParseAny(const std::string& md, BleSample& s)
{
  s.raw = 0;
  if (bleIsBM(md)) return bleParseBM(md, s);
  if (md.length() == 9) return bleParse(md, s);
  if (md.length() == 16 && (uint8_t)md[2] == 'W') return bleParseW(md, s);
  if (md.length() == 16 && (uint8_t)md[2] == 'F') return bleParseF(md, s);
  if (md.length() == 16 && (uint8_t)md[2] == 'T') return bleParseT(md, s);
  return false;
}

// SwitchBot 温湿度計の温度・湿度の3バイト(小数 / 符号+整数 / 湿度)を読む。範囲外なら false
static bool bleSbTempHum(uint8_t b0, uint8_t b1, uint8_t b2, BleSample& s)
{
  const uint8_t dec = (uint8_t)(b0 & 0x0F);
  const uint8_t ip = (uint8_t)(b1 & 0x7F);
  const uint8_t hum = (uint8_t)(b2 & 0x7F);   // bit7 は本体の表示単位(℃/℉)。値はいつも℃
  if (dec > 9 || ip > 120 || hum > 100) return false;
  int t = (int)ip * 100 + (int)dec * 10;
  if (!(b1 & 0x80)) t = -t;                    // bit7=1 で0℃以上、0 で氷点下
  if (t < -4000) return false;
  s.t100 = (int16_t)t;
  s.h100 = (uint16_t)(hum * 100);
  s.flags = BLE_F_HUM | BLE_F_SB;
  s.bat = 0;
  s.raw = 0;
  return true;
}

// SwitchBot 温湿度計の広告を読む。SwitchBot でなければ 0、読めたら kind(3=温湿度計 4=防水温湿度計)を返す。
//   md: メーカーデータ(無ければ空)。requireType=true なら、サービスデータの機種が温湿度計のときだけ読む(周辺検索用)。
//   登録済みのアドレスに対しては、スキャン応答を取りこぼしてもメーカーデータだけで読む(電池%は無しになる)。
static uint8_t bleParseSB(const NimBLEAdvertisedDevice* dev, const std::string& md, bool requireType, BleSample& s)
{
  std::string sd = dev->getServiceData(NimBLEUUID((uint16_t)0xFD3D));
  if (sd.length() < 3) sd = dev->getServiceData(NimBLEUUID((uint16_t)0x0D00));
  uint8_t type = 0;
  if (sd.length() >= 3)
  {
    type = (uint8_t)(sd[0] & 0x7F);
    if (type != 'T' && type != 't' && type != 'i' && type != 'I' && type != 'w' && type != 'W') return 0;
  }
  else if (requireType)
  {
    return 0;
  }
  const bool outdoor = (type == 'w' || type == 'W');

  // 会社ID 0x0969 のメーカーデータ(13バイト以上)。Inkbird の9バイト(先頭が温度)と取り違えないよう長さも見る
  const bool sbMd = md.length() >= 13 && (uint8_t)md[0] == 0x69 && (uint8_t)md[1] == 0x09;
  bool ok = false;
  if (sbMd) ok = bleSbTempHum((uint8_t)md[10], (uint8_t)md[11], (uint8_t)md[12], s);
  if (!ok && !outdoor && sd.length() >= 6) ok = bleSbTempHum((uint8_t)sd[3], (uint8_t)sd[4], (uint8_t)sd[5], s);
  if (!ok) return 0;

  if (outdoor) s.flags |= BLE_F_SBW;
  if (sd.length() >= 3)
  {
    const uint8_t b = (uint8_t)(sd[2] & 0x7F);
    if (b <= 100)
    {
      s.bat = b;
      s.flags |= BLE_F_BAT;
    }
  }
  return outdoor ? 4 : 3;
}

class HpxBleCb : public NimBLEScanCallbacks
{
 public:
  // v1.34: 機器の広告を初めて受け取ったとき(スキャン応答を待たずに)呼ばれる。診断用に数えるだけ
  void onDiscovered(const NimBLEAdvertisedDevice* dev) override
  {
    (void)dev;
    bleDiagDev = bleDiagDev + 1;
  }

  // 1台分の受信が完了するたびに呼ばれる(アクティブスキャンではスキャン応答が届いたとき、パッシブでは広告のたび)
  void onResult(const NimBLEAdvertisedDevice* dev) override
  {
    std::string md;
    if (dev->haveManufacturerData()) md = dev->getManufacturerData(0);
    if (bleIsBM(md))   // v1.34: 診断用に BroodMinder の電波を数え、読めなかったものの中身を残す
    {
      bleDiagBm = bleDiagBm + 1;
      BleSample t;
      if (!bleParseBM(md, t))
      {
        bleDiagBmBad = bleDiagBmBad + 1;
        char* p = bleDiagBmRaw;
        for (size_t k = 0; k < md.length() && k < 24; k++, p += 3) snprintf(p, 4, "%02X ", (uint8_t)md[k]);
        *p = 0;
        strncpy(bleDiagBmMac, dev->getAddress().toString().c_str(), sizeof(bleDiagBmMac) - 1);
        bleDiagBmMac[sizeof(bleDiagBmMac) - 1] = 0;
      }
    }
    const bool sbCand = dev->haveServiceData() || (md.length() >= 13 && (uint8_t)md[0] == 0x69 && (uint8_t)md[1] == 0x09);
    if (md.length() != 9 && md.length() != 16 && !sbCand && !bleIsBM(md)) return;
    std::string addr = dev->getAddress().toString();

    if (bleCalMode)
    {
      // 重量センサの較正: 指定の1台の、新しい測定(通し番号が変わったもの)だけを集める
      if (strcasecmp(addr.c_str(), bleCalMac) != 0) return;
      if (md.length() != 16 || (uint8_t)md[2] != 'W') return;
      BleSample s;
      if (!bleParseW(md, s)) return;
      const uint16_t seq = (uint16_t)((uint16_t)(uint8_t)md[4] | ((uint16_t)(uint8_t)md[5] << 8));
      bleCalSeen = true;
      bleCalRssi = (int8_t)dev->getRSSI();
      bleCalMv = (s.flags & BLE_F_BAT) ? (uint16_t)(2000 + s.bat * 10) : 0;
      if (!bleCalHaveSeq)
      {
        // 最初に受けた値は、ボタンを押す前に測ったものかもしれないので使わない
        bleCalLastSeq = seq;
        bleCalHaveSeq = true;
        return;
      }
      if (seq == bleCalLastSeq) return;   // 同じ測定の広告の繰り返し
      bleCalLastSeq = seq;
      if (s.h100 == 0xFFFF)               // 測定停止の印
      {
        bleCalFail = (uint8_t)s.raw;
        return;
      }
      const uint8_t n = bleCalN;
      if (n >= WCAL_MAX_SAMPLES) return;
      bleCalRaw[n] = s.raw;
      bleCalN = (uint8_t)(n + 1);
      return;
    }

    if (bleDiscMode)
    {
      // 周辺検索: 名前が tps / sps(温湿度計)・HPXW(重量ノード)・HPXF(電柵アラート HPX-F)・HPXT(HPX-TH)の機器と、
      //           SwitchBot の温湿度計(サービスデータの機種で見分ける)を一覧にする
      BleSample s;
      uint8_t kind = 0;
      if (bleIsBM(md))
      {
        // BroodMinder: 名前は機器の番号("42:30:07" など)なので、会社IDで見分ける
        if (!bleParseBM(md, s)) return;
        kind = (s.flags & BLE_F_WGT) ? 7 : 6;
      }
      else kind = bleParseSB(dev, md, true, s);
      if (kind == 0)
      {
        if (!dev->haveName()) return;
        std::string nm = dev->getName();
        if (nm != "tps" && nm != "sps" && nm != "HPXW" && nm != "HPXF" && nm != "HPXT") return;
        if (!bleParseAny(md, s)) return;
        kind = (s.flags & BLE_F_ALR) ? 2 : (s.flags & BLE_F_WGT) ? 1 : (s.flags & BLE_F_THX) ? 5 : 0;
      }
      int idx = -1;
      const uint8_t n = bleDiscN;
      for (int i = 0; i < (int)n; i++)
      {
        if (strcasecmp(bleDisc[i].mac, addr.c_str()) == 0) { idx = i; break; }
      }
      if (idx < 0)
      {
        if (n >= BLE_DISC_MAX) return;
        idx = n;
        memset(&bleDisc[idx], 0, sizeof(bleDisc[idx]));
        strncpy(bleDisc[idx].mac, addr.c_str(), sizeof(bleDisc[idx].mac) - 1);
        for (char* p = bleDisc[idx].mac; *p; p++) *p = (char)toupper((unsigned char)*p);
        bleDisc[idx].t100 = s.t100;
        bleDisc[idx].h100 = s.h100;
        bleDisc[idx].flags = s.flags;
        bleDisc[idx].kind = kind;
        bleDisc[idx].raw = s.raw;
        bleDisc[idx].rssi = dev->getRSSI();
        bleDiscN = (uint8_t)(n + 1);   // 中身を埋めてから件数を増やす
        if (bleDiagPassive) bleDiagPassiveDisc = (uint8_t)(bleDiagPassiveDisc + 1);
        return;
      }
      bleDisc[idx].t100 = s.t100;
      bleDisc[idx].h100 = s.h100;
      bleDisc[idx].flags = s.flags;
      bleDisc[idx].raw = s.raw;
      bleDisc[idx].rssi = dev->getRSSI();
      return;
    }

    // 通常: 登録済みで、まだ受け取っていない機器だけを拾う
    for (int i = 0; i < BLE_MAX_SENSORS; i++)
    {
      if (!(bleWantMask & (1u << i))) continue;
      if (bleFoundMask & (1u << i)) continue;
      if (strcasecmp(addr.c_str(), bleSens[i].mac) != 0) continue;
      BleSample s;
      if (bleParseSB(dev, md, false, s) == 0 && !bleParseAny(md, s)) continue;
      Serial.printf("BLE raw: %s", addr.c_str());
      for (size_t k = 0; k < md.length() && k < 24; k++) Serial.printf(" %02X", (uint8_t)md[k]);
      Serial.println();
      if ((s.flags & BLE_F_BM) && (s.flags & BLE_F_BAT)) s.bat = bleBmBattery(i, s.bat);
      s.rssi = dev->getRSSI();
      strncpy(s.mac, addr.c_str(), sizeof(s.mac) - 1);
      s.mac[sizeof(s.mac) - 1] = 0;
      bleHits[i] = s;
      if (bleDiagPassive) bleDiagPassiveMask = (BleMask)(bleDiagPassiveMask | (1u << i));
      bleFoundMask = (BleMask)(bleFoundMask | (1u << i));   // スキャンの停止はメイン側で行う
    }
  }
};

static HpxBleCb bleCb;

// BLEを使い終わったら止めてメモリを返す。常時稼働でヒープが減っていたら再起動する。
static void bleShutdown(NimBLEScan* sc)
{
  if (sc != nullptr)
  {
    sc->stop();
    sc->clearResults();
  }
  NimBLEDevice::deinit(true);
  uint32_t heap = ESP.getFreeHeap();
  Serial.printf("BLE: free_heap=%lu\n", (unsigned long)heap);
  if (heap < BLE_MIN_HEAP && powerMode == MODE_ALWAYS_ON)
  {
    Serial.println("BLE: low heap. Restarting.");
    delay(200);
    ESP.restart();
  }
}

// v1.34: 診断の数を 0 に戻す
static void bleDiagReset()
{
  bleDiagDev = 0;
  bleDiagBm = 0;
  bleDiagBmBad = 0;
  bleDiagPassive = false;
  bleDiagPassiveMask = 0;
  bleDiagPassiveDisc = 0;
  bleDiagBmRaw[0] = 0;
  bleDiagBmMac[0] = 0;
}

// v1.34: スキャンを始める。active=true はアクティブ(スキャン応答も受け取る)、false はパッシブ(広告だけで読む)。
//   同じ機器の広告は何度でも受け取る(1回目が読めなくても次で読めるように)。始められなければ false
static bool bleScanStart(NimBLEScan* sc, bool active, uint32_t ms)
{
  sc->setScanCallbacks(&bleCb, true);
  sc->setActiveScan(active);
  sc->setInterval(100);
  sc->setWindow(99);
  bleDiagPassive = !active;
  return sc->start(ms, false, true);   // 非同期で開始。終了はこちらで時間を計って止める(時間の単位に依存しない)
}

// v1.34: 前半のアクティブスキャンを止めて、残りの時間をパッシブスキャンにする
static bool bleScanToPassive(NimBLEScan* sc, uint32_t ms)
{
  sc->stop();
  sc->clearResults();
  delay(20);
  Serial.println("BLE: switch to passive scan");
  return bleScanStart(sc, false, ms);
}

// v1.34: 最後の受信の診断の文を作る(管理画面とシリアルに出す)
static void bleDiagMake(bool initOk, bool startOk, uint8_t passiveHits)
{
  if (!initOk)
  {
    bleDiagText = "Bluetooth を始められませんでした(メモリ不足など。電源を入れ直してください)";
  }
  else
  {
    bleDiagText = "周辺の Bluetooth 機器 延べ " + String((unsigned long)bleDiagDev) + " 台 / BroodMinder の電波 " +
                  String((unsigned long)bleDiagBm) + " 回 (読めない " + String((unsigned long)bleDiagBmBad) + " 回) / " +
                  "後半(スキャン応答を待たない受信)で読めた " + String((int)passiveHits) + " 台";
    if (!startOk) bleDiagText += " / 受信を始められないことがありました";
    if (bleDiagBmRaw[0]) bleDiagText += " / 読めなかった BroodMinder の電波 " + String(bleDiagBmMac) + ": " + String(bleDiagBmRaw);
  }
  bleDiagText += " (" + nowText() + ")";
  Serial.println("BLE diag: " + bleDiagText);
}

static uint8_t bleCountBits(uint32_t m)
{
  uint8_t c = 0;
  for (; m; m &= m - 1) c++;
  return c;
}

// 登録済みの want 台を ms ミリ秒まで待って受信する。全部そろったらすぐ終わる。1台でも取れれば true。
//   v1.34: 前半はアクティブスキャン、全台そろわなければ後半はパッシブスキャン
bool bleScanMulti(BleMask want, uint32_t ms)
{
  bleWantMask = want;
  bleFoundMask = 0;
  bleDiscMode = false;
  memset(bleHits, 0, sizeof(bleHits));
  bleDiagReset();

  if (!NimBLEDevice::init(""))
  {
    Serial.println("BLE: init failed");
    bleDiagMake(false, false, 0);
    return false;
  }
  NimBLEScan* sc = NimBLEDevice::getScan();
  bool startOk = bleScanStart(sc, true, ms);   // 名前などのスキャン応答も受け取る

  const uint32_t t0 = millis();
  bool passive = false;
  while ((bleFoundMask & want) != want && (millis() - t0) < ms)
  {
    if (!passive && (millis() - t0) >= ms / 2)
    {
      passive = true;
      if (!bleScanToPassive(sc, ms - (millis() - t0) + 100)) startOk = false;
    }
    delay(50);
    esp_task_wdt_reset();
  }
  bleShutdown(sc);
  bleDiagMake(true, startOk, bleCountBits(bleDiagPassiveMask & want));
  Serial.printf("BLE: found mask=0x%08lX want=0x%08lX passive=0x%08lX\n", (unsigned long)bleFoundMask, (unsigned long)want, (unsigned long)bleDiagPassiveMask);
  return (bleFoundMask & want) != 0;
}

// 周辺の tps / sps を ms ミリ秒探して bleDisc に入れる(登録画面用)。電波の強い順に並べて件数を返す。
//   v1.34: 前半はアクティブスキャン(名前を受け取る)、後半はパッシブスキャン(スキャン応答が届かない機器も見つける)
uint8_t bleDiscover(uint32_t ms)
{
  bleDiscN = 0;
  memset(bleDisc, 0, sizeof(bleDisc));
  bleDiscMode = true;
  bleDiagReset();

  if (!NimBLEDevice::init(""))
  {
    bleDiscMode = false;
    Serial.println("BLE: init failed");
    bleDiagMake(false, false, 0);
    return 0;
  }
  NimBLEScan* sc = NimBLEDevice::getScan();
  bool startOk = bleScanStart(sc, true, ms);   // 同じ機器の最新の値を何度も受け取る

  const uint32_t t0 = millis();
  bool passive = false;
  while ((millis() - t0) < ms)
  {
    if (!passive && (millis() - t0) >= ms / 2)
    {
      passive = true;
      if (!bleScanToPassive(sc, ms - (millis() - t0) + 100)) startOk = false;
    }
    delay(50);
    esp_task_wdt_reset();
  }
  bleShutdown(sc);
  bleDiscMode = false;
  bleDiagMake(true, startOk, bleDiagPassiveDisc);

  uint8_t n = bleDiscN;
  for (int i = 1; i < (int)n; i++)   // 挿入ソート(RSSIの大きい順)
  {
    BleDisc t = bleDisc[i];
    int j = i - 1;
    while (j >= 0 && bleDisc[j].rssi < t.rssi)
    {
      bleDisc[j + 1] = bleDisc[j];
      j--;
    }
    bleDisc[j + 1] = t;
  }
  return n;
}

// 重量センサ1台(mac)の新しい測定を ms ミリ秒集めて bleCalRaw に入れる。集めた回数を返す。
uint8_t bleCalCollect(const String& mac, uint32_t ms)
{
  memset(bleCalMac, 0, sizeof(bleCalMac));
  strncpy(bleCalMac, mac.c_str(), sizeof(bleCalMac) - 1);
  bleCalN = 0;
  bleCalSeen = false;
  bleCalHaveSeq = false;
  bleCalFail = 0;
  bleCalMv = 0;
  bleCalMode = true;

  if (!NimBLEDevice::init(""))
  {
    bleCalMode = false;
    Serial.println("BLE: init failed");
    return 0;
  }
  NimBLEScan* sc = NimBLEDevice::getScan();
  sc->setScanCallbacks(&bleCb, true);   // 同じ機器の広告を何度も受け取る(通し番号で新しい測定を見分ける)
  sc->setActiveScan(false);              // 名前は要らないので、スキャン応答を待たない
  sc->setInterval(100);
  sc->setWindow(99);
  sc->start(ms, false, true);

  const uint32_t t0 = millis();
  while ((millis() - t0) < ms)
  {
    delay(50);
    esp_task_wdt_reset();
  }
  bleShutdown(sc);
  bleCalMode = false;
  Serial.printf("WCAL: %s samples=%u seen=%d fail=%u\n", bleCalMac, (unsigned)bleCalN, (int)bleCalSeen, (unsigned)bleCalFail);
  return bleCalN;
}

// ---- フラッシュ(LittleFS)への保存 ----
// v1.50: 記録を1つの大きなファイルから、小分けのファイル(/bl/通し番号.bin、1つ BLE_SEG_RECS 件)に変えた。
//   古い記録は一番古いファイルを消すだけで済み、整理のための丸ごとコピーが要らなくなったので、
//   128KB の保存領域のほとんどを記録に使える(2400件 → 約4700〜4900件)。
//   ファイル名は、そのファイルの最初の記録の通し番号。ファイルの中は古い順。

static const char* const BLE_SEG_DIR = "/bl";
static const char* const BLE_OLD_PATH = "/ble20.bin";   // v1.11〜v1.49 の1ファイルの記録(起動時に小分けに移す)
static const char* const BLE_OLD_TMP = "/ble20.tmp";
static bool bleFsReady = false;
static uint32_t bleSegIds[BLE_SEG_LIST_MAX];   // 小分けファイルの番号(古い順)。bleSegList() が埋める

uint32_t bleNvsGet(const char* key)
{
  Preferences bp;
  bp.begin("blelog", false);
  uint32_t v = bp.getUInt(key, 0);
  bp.end();
  return v;
}

void bleNvsPut(const char* key, uint32_t v)
{
  Preferences bp;
  bp.begin("blelog", false);
  bp.putUInt(key, v);
  bp.end();
}

String bleSegPath(uint32_t id)
{
  return String(BLE_SEG_DIR) + "/" + String((unsigned long)id) + ".bin";
}

// 小分けファイルの番号を古い順に ids へ並べ、数を返す(入りきらない分は新しい側を捨てる。ふつうは起きない)
uint8_t bleSegListTo(uint32_t* ids, uint8_t maxN)
{
  uint8_t n = 0;
  File d = LittleFS.open(BLE_SEG_DIR);
  if (!d || !d.isDirectory()) return 0;
  File e = d.openNextFile();
  while (e)
  {
    if (!e.isDirectory())
    {
      const char* nm = e.name();
      const char* sl = strrchr(nm, '/');
      if (sl) nm = sl + 1;
      char* endp = nullptr;
      const unsigned long id = strtoul(nm, &endp, 10);
      if (endp != nm && id > 0)
      {
        // 古い順に差し込む
        int j = (int)n - 1;
        if (n < maxN) n++;
        else if (id > ids[maxN - 1]) { e.close(); e = d.openNextFile(); continue; }
        else j = (int)maxN - 2;
        while (j >= 0 && ids[j] > id) { ids[j + 1] = ids[j]; j--; }
        ids[j + 1] = (uint32_t)id;
      }
    }
    e.close();
    e = d.openNextFile();
  }
  d.close();
  return n;
}

uint8_t bleSegList()
{
  return bleSegListTo(bleSegIds, BLE_SEG_LIST_MAX);
}

uint32_t bleSegSize(uint32_t id)
{
  File f = LittleFS.open(bleSegPath(id), FILE_READ);
  if (!f) return 0;
  const uint32_t s = (uint32_t)f.size();
  f.close();
  return s;
}

// 小分けファイルの最後の記録を読む
bool bleSegLastRec(uint32_t id, BleRec& r)
{
  File f = LittleFS.open(bleSegPath(id), FILE_READ);
  if (!f) return false;
  const size_t n = f.size() / sizeof(BleRec);
  bool ok = false;
  if (n > 0)
  {
    f.seek((n - 1) * sizeof(BleRec));
    ok = f.read((uint8_t*)&r, sizeof(r)) == sizeof(r);
  }
  f.close();
  return ok;
}

void bleSegRemoveAll()
{
  const uint8_t n = bleSegList();
  for (uint8_t i = 0; i < n; i++) LittleFS.remove(bleSegPath(bleSegIds[i]));
}

// v1.49 までの1ファイルの記録を小分けのファイルへ移す(1回だけ)
void bleMigrateOldLog()
{
  if (!LittleFS.exists(BLE_OLD_PATH) && LittleFS.exists(BLE_OLD_TMP)) LittleFS.rename(BLE_OLD_TMP, BLE_OLD_PATH);
  LittleFS.remove(BLE_OLD_TMP);
  if (!LittleFS.exists(BLE_OLD_PATH)) return;
  bleSegRemoveAll();   // 前回の移し替えが途中で止まっていた分(古いファイルが残っている間は、新しい形の記録は作られない)
  File in = LittleFS.open(BLE_OLD_PATH, FILE_READ);
  if (in)
  {
    BleRec r;
    File out;
    uint16_t inSeg = 0;
    uint32_t moved = 0, lastSeq = 0;
    while (in.read((uint8_t*)&r, sizeof(r)) == sizeof(r))
    {
      if (!out || inSeg >= BLE_SEG_RECS)
      {
        if (out) out.close();
        out = LittleFS.open(bleSegPath(r.seq), FILE_WRITE);
        inSeg = 0;
        if (!out) break;
      }
      if (out.write((const uint8_t*)&r, sizeof(r)) != sizeof(r)) break;
      inSeg++;
      moved++;
      lastSeq = r.seq;
      if ((moved & 0xFF) == 0) esp_task_wdt_reset();
    }
    if (out) out.close();
    in.close();
    if (lastSeq != 0 && lastSeq > bleNvsGet("seq")) bleNvsPut("seq", lastSeq);
    Serial.printf("BLE: moved %lu record(s) to %s/\n", (unsigned long)moved, BLE_SEG_DIR);
  }
  LittleFS.remove(BLE_OLD_PATH);
}

bool bleFsBegin()
{
  if (bleFsReady) return true;
  if (!LittleFS.begin(true))   // 初回は自動で初期化する
  {
    Serial.println("BLE: LittleFS mount failed");
    return false;
  }
  bleFsReady = true;
  // v1.10までの16バイト記録のファイルは引き継がずに消す
  LittleFS.remove("/blelog.bin");
  LittleFS.remove("/blelog.tmp");
  if (!LittleFS.exists(BLE_SEG_DIR)) LittleFS.mkdir(BLE_SEG_DIR);
  bleMigrateOldLog();
  // 旧版(v1.09以前)がNVSに置いた記録は引き継がずに消す
  Preferences bp;
  bp.begin("blelog", false);
  if (bp.isKey("recs")) bp.remove("recs");
  bp.end();
  return true;
}

uint32_t bleLogCount()
{
  if (!bleFsBegin()) return 0;
  const uint8_t n = bleSegList();
  uint32_t c = 0;
  for (uint8_t i = 0; i < n; i++) c += bleSegSize(bleSegIds[i]) / sizeof(BleRec);
  return c;
}

uint32_t bleLogLastSeq()
{
  if (!bleFsBegin()) return 0;
  const uint8_t n = bleSegList();
  BleRec r;
  for (int i = (int)n - 1; i >= 0; i--)
  {
    if (bleSegLastRec(bleSegIds[i], r)) return r.seq;
  }
  return 0;
}

// 次に使う通し番号(記録の最後・NVSの控え・送信済みの印のうち最大のものの次)
uint32_t bleNextSeq()
{
  uint32_t a = bleLogLastSeq();
  uint32_t b = bleNvsGet("seq");
  uint32_t c = bleNvsGet("sent");
  if (b > a) a = b;
  if (c > a) a = c;
  return a + 1;
}

// 一番古い小分けファイルを消す(最後の1つは消さない)。消せたら true
bool bleSegDropOldest()
{
  const uint8_t n = bleSegList();
  if (n <= 1) return false;
  BleRec r;
  if (bleSegLastRec(bleSegIds[0], r) && r.seq > bleNvsGet("seq")) bleNvsPut("seq", r.seq);
  LittleFS.remove(bleSegPath(bleSegIds[0]));
  Serial.printf("BLE: dropped oldest segment #%lu\n", (unsigned long)bleSegIds[0]);
  return true;
}

bool bleLogAppendRec(const BleRec& r)
{
  if (!bleFsBegin()) return false;
  for (int attempt = 0; attempt < 2; attempt++)
  {
    uint8_t n = bleSegList();
    uint32_t id = r.seq;
    if (n > 0)
    {
      const uint32_t sz = bleSegSize(bleSegIds[n - 1]);
      // いっぱいでなく、書きかけの端数(書き込み中の電源断)も無ければ、最新のファイルに足す
      if (sz < (uint32_t)BLE_SEG_RECS * sizeof(BleRec) && (sz % sizeof(BleRec)) == 0) id = bleSegIds[n - 1];
    }
    const bool fresh = (n == 0 || id != bleSegIds[n - 1]);
    File f = LittleFS.open(bleSegPath(id), FILE_APPEND);
    size_t w = 0;
    if (f)
    {
      w = f.write((const uint8_t*)&r, sizeof(r));
      f.close();
    }
    if (w == sizeof(r))
    {
      // 数が多すぎたら古い方から消す(保存できる件数の上限)
      if (fresh) n++;
      while (n > BLE_SEG_MAX && bleSegDropOldest()) n--;
      return true;
    }
    // 書けなかった(いっぱい?)ときは、一番古いファイルを消してもう1回
    Serial.println("BLE: append failed (flash full?)");
    if (!bleSegDropOldest()) break;
  }
  return false;
}

// 保存のたびに呼ぶ。BLE_KEEP_DAYS 日より古い記録だけになった小分けファイルを消す。
void bleLogMaintain(uint32_t nowTs)
{
  if (!bleFsBegin()) return;
  const uint32_t keepS = BLE_KEEP_DAYS * 86400UL;
  if (nowTs <= keepS) return;   // 時刻が分からない
  const uint32_t minTs = nowTs - keepS;
  const uint8_t n = bleSegList();
  for (uint8_t i = 0; i + 1 < n; i++)   // 最新のファイルは残す
  {
    BleRec r;
    if (!bleSegLastRec(bleSegIds[i], r)) continue;
    if (r.ts == 0 || r.ts >= minTs) break;   // 時刻不明の記録は残す(上限の件数で消える)
    if (r.seq > bleNvsGet("seq")) bleNvsPut("seq", r.seq);
    LittleFS.remove(bleSegPath(bleSegIds[i]));
    Serial.printf("BLE: removed old segment #%lu\n", (unsigned long)bleSegIds[i]);
  }
}

void bleLogClear()
{
  if (!bleFsBegin()) return;
  uint32_t last = bleLogLastSeq();
  if (last != 0) bleNvsPut("seq", last);
  bleSegRemoveAll();
}

// ---- 記録を古い順に1件ずつ読む(同時に1か所だけで使う) ----
static uint32_t bleRdIds[BLE_SEG_LIST_MAX];
static uint8_t bleRdN = 0;
static uint8_t bleRdK = 0;
static File bleRdF;

// afterSeq より後の記録だけを読みたいときは、その番号を渡す(それ以前だけのファイルを読み飛ばす。中の1件ずつの確認は呼ぶ側で)
bool bleRdBegin(uint32_t afterSeq)
{
  if (bleRdF) bleRdF.close();
  bleRdN = 0;
  bleRdK = 0;
  if (!bleFsBegin()) return false;
  bleRdN = bleSegListTo(bleRdIds, BLE_SEG_LIST_MAX);
  // ファイル k の記録の番号は bleRdIds[k] 〜 bleRdIds[k+1]-1
  while (afterSeq > 0 && bleRdK + 1 < bleRdN && bleRdIds[bleRdK + 1] <= afterSeq + 1) bleRdK++;
  return true;
}

bool bleRdNext(BleRec& r)
{
  while (bleRdK < bleRdN)
  {
    if (!bleRdF)
    {
      bleRdF = LittleFS.open(bleSegPath(bleRdIds[bleRdK]), FILE_READ);
      if (!bleRdF) { bleRdK++; continue; }
    }
    if (bleRdF.read((uint8_t*)&r, sizeof(r)) == sizeof(r)) return true;
    bleRdF.close();
    bleRdK++;
  }
  return false;
}

void bleRdEnd()
{
  if (bleRdF) bleRdF.close();
  bleRdN = 0;
  bleRdK = 0;
}

// 新しい側から最大 maxN 件を古い順に out へ読む(画面表示用)。読めた件数を返す。
uint32_t bleLogTail(BleRec* out, uint32_t maxN)
{
  const uint32_t total = bleLogCount();
  uint32_t skip = (total > maxN) ? (total - maxN) : 0;
  if (!bleRdBegin(0)) return 0;
  uint32_t got = 0;
  BleRec r;
  while (got < maxN && bleRdNext(r))
  {
    if (skip > 0) { skip--; continue; }
    out[got++] = r;
  }
  bleRdEnd();
  return got;
}

// 通信が途切れたときに本体にためておける時間(時間単位)。登録台数と保存間隔から計算する(最低でも保証できる件数で)
uint32_t bleKeepHours()
{
  const uint32_t n = bleSensCount();
  const uint32_t keepH = BLE_KEEP_DAYS * 24;
  if (n == 0 || bleIntervalMin == 0) return keepH;
  const uint32_t perHour = n * 60UL / bleIntervalMin;   // 1時間に増える件数
  if (perHour == 0) return keepH;
  const uint32_t h = BLE_LOG_SAFE_RECS / perHour;
  return h < keepH ? h : keepH;
}

String bleKeepText()
{
  const uint32_t h = bleKeepHours();
  if (h >= 48) return "約" + String(h / 24.0f, 1) + "日";
  return "約" + String((unsigned long)h) + "時間";
}

// 管理画面に出す「ためておける時間」の1行(1日より短いときは注意も出す)
String bleKeepHtml()
{
  String h = "<p>通信が途切れたときに本体にためておける記録: " + bleKeepText()
           + " (登録 " + String((int)bleSensCount()) + " 台・" + String(bleIntervalMin) + "分ごと。最大 " + String((int)BLE_MAX_SENSORS) + " 台まで登録できます)</p>";
  if (bleSensCount() > 0 && bleKeepHours() < 24)
    h += "<p style='color:#c62828'>⚠ 1日分もためておけません。保存間隔を長くするか、センサを2台の HPX-Core に分けてください。</p>";
  return h;
}

// ---- 記録のタイミング ----

// 記録の保存時刻になっているか
bool bleDue()
{
  if (!timeValid()) return true;

  if (BLE_ALIGN_TO_CLOCK)
  {
    const int64_t now = (int64_t)time(nullptr);
    const int64_t p = (int64_t)bleIntervalMin * 60;
    const int64_t e = (int64_t)alignEarlyS((uint32_t)p);
    if (rtcLastBle <= 0)
    {
      if (BLE_SAVE_ON_BOOT) return true;
      rtcLastBle = now;   // 起動直後は保存せず、次の区切りから記録する
      return false;
    }
    if (now < rtcLastBle) return true;   // 時計が戻った
    // 前回の記録と、今が、別の区切りに入っていれば保存する
    return ((now + e) / p) > ((rtcLastBle + e) / p);
  }

  if (rtcLastBle <= 0) return true;
  int64_t el = (int64_t)time(nullptr) - rtcLastBle;
  return el < 0 || el >= (int64_t)bleIntervalMin * 60 - (int64_t)BLE_DUE_SLACK_S;
}

// 記録に付ける時刻。区切りの近く(区切りの少し前〜BLE_SNAP_LATE_S秒後)に取れたときは、区切りの時刻にそろえる。
uint32_t bleRecordTs()
{
  if (!timeValid()) return 0;
  const int64_t now = (int64_t)time(nullptr);
  if (!BLE_ALIGN_TO_CLOCK) return (uint32_t)now;
  const int64_t p = (int64_t)bleIntervalMin * 60;
  const int64_t e = (int64_t)alignEarlyS((uint32_t)p);
  const int64_t slotStart = ((now + e) / p) * p;
  if (now - slotStart <= (int64_t)BLE_SNAP_LATE_S) return (uint32_t)slotStart;
  return (uint32_t)now;
}

// 保存時刻なら、登録済みの温湿度計をまとめて受信してフラッシュに保存する。force=true なら時刻に関係なく実行。
// 全台が同じ時刻(区切り)の記録になる。
bool bleCollectIfDue(bool force)
{
  const BleMask want = bleWantMaskAll();
  if (want == 0)
  {
    bleStatusText = "センサが未登録です(「センサの登録」から追加してください)";
    return false;
  }
  if (!force && !bleDue())
  {
    bleStatusText = "保存間隔待ち(" + String(bleIntervalMin) + "分ごと)";
    return true;
  }

  esp_task_wdt_reset();
  bool any = bleScanMulti(want, BLE_SCAN_MS);
  esp_task_wdt_reset();

  if (!any)
  {
    bleStatusText = "センサが見つかりません(" + nowText() + ")";
    Serial.println("BLE: no sensor found.");
    return false;
  }

  const uint32_t ts = bleRecordTs();
  uint32_t seq = bleNextSeq();
  String okText, missText;
  uint8_t saved = 0;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (!(want & (1u << i))) continue;
    if (!(bleFoundMask & (1u << i)))
    {
      if (missText.length() > 0) missText += "、";
      missText += String(bleSens[i].name);
      continue;
    }
    const BleSample& s = bleHits[i];
    BleRec r;
    memset(&r, 0, sizeof(r));
    r.seq = seq;
    r.ts = ts;
    r.t100 = s.t100;
    r.h100 = s.h100;
    r.rssi = (int8_t)s.rssi;
    r.bat = s.bat;
    r.flags = s.flags;
    r.sid = bleSens[i].sid;
    r.raw = s.raw;
    if (bleLogAppendRec(r))
    {
      seq++;
      saved++;
      if (okText.length() > 0) okText += " / ";
      if ((s.flags & BLE_F_WGT) && (s.flags & BLE_F_BM))
      {
        okText += String(bleSens[i].name) + " " + String(s.raw / 100.0f, 2) + "kg";
      }
      else if (s.flags & BLE_F_WGT)
      {
        okText += String(bleSens[i].name) + " 生" + String((long)s.raw);
      }
      else if (s.flags & BLE_F_ALR)
      {
        okText += String(bleSens[i].name) + " " + bleAlrText(bleAlrState(s.raw));
      }
      else if (s.flags & BLE_F_THX)
      {
        okText += String(bleSens[i].name) + " " + (s.t100 != BLE_NO_TEMP ? String(String(s.t100 / 100.0f, 1) + "℃") : String("温湿度-"));
        if (s.flags & BLE_F_HUM) okText += " " + String(s.h100 / 100.0f, 0) + "%";
        if (s.raw != BLE_NO_TEMP) okText += " サーミスター" + String(s.raw / 100.0f, 1) + "℃";
      }
      else
      {
        okText += String(bleSens[i].name) + " " + String(s.t100 / 100.0f, 1) + "℃";
        if (s.flags & BLE_F_HUM) okText += " " + String(s.h100 / 100.0f, 0) + "%";
      }
    }
  }
  bleLogMaintain(timeValid() ? (uint32_t)time(nullptr) : 0);
  if (saved > 0 && ts != 0) rtcLastBle = (int64_t)ts;
  Serial.printf("BLE: saved %u record(s), total %lu\n", (unsigned)saved, (unsigned long)bleLogCount());

  bleStatusText = String((int)saved) + "/" + String((int)bleSensCount()) + "台 保存: " + okText;
  if (missText.length() > 0) bleStatusText += " (未検出: " + missText + ")";
  bleStatusText += " (" + nowText() + ")";
  return saved > 0;
}

// ---- サーバーへの送信(未送信の記録を BLE_UPLOAD_CHUNK 件ずつ) ----
static uint32_t blePendingMaxSeq = 0;   // 今回のレポートに載せた(読み飛ばしを含む)最大の通し番号
static bool blePendingMore = false;     // まだ送っていない記録が残っているか

void bleMarkSent()
{
  if (blePendingMaxSeq == 0) return;
  bleNvsPut("sent", blePendingMaxSeq);
  Serial.printf("BLE: marked sent up to #%lu\n", (unsigned long)blePendingMaxSeq);
  blePendingMaxSeq = 0;
}

// 登録しているセンサの一覧 [{"s":番号,"mac":"..","name":".."},..]。
// v1.27: 記録の有無にかかわらず毎回送る。サーバーはこの一覧に無いセンサを「削除した」として画面に出さない
String bleRegListJson()
{
  String j = "[";
  bool first = true;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid == 0) continue;
    if (!first) j += ",";
    first = false;
    j += "{\"s\":" + String((int)bleSens[i].sid) + ",\"mac\":\"" + String(bleSens[i].mac) + "\",\"name\":\"" + String(bleSens[i].name) + "\"}";
  }
  j += "]";
  return j;
}

String bleSensorsJson()
{
  blePendingMaxSeq = 0;
  blePendingMore = false;
  const String regOnly = "{\"ble_sensors\":" + bleRegListJson() + "}";   // 送る記録が無いとき
  if (!bleFsBegin()) return regOnly;

  const uint32_t sent = bleNvsGet("sent");
  if (!bleRdBegin(sent)) return regOnly;

  String a;
  a.reserve((size_t)BLE_UPLOAD_CHUNK * 110 + 64);
  uint16_t cnt = 0;
  BleRec r;
  while (bleRdNext(r))
  {
    if (r.seq <= sent) continue;
    if (cnt >= BLE_UPLOAD_CHUNK)
    {
      blePendingMore = true;
      break;
    }
    blePendingMaxSeq = r.seq;
    if (bleSensIndexBySid(r.sid) < 0) continue;   // 削除済みの温湿度計の記録は送らずに捨てる
    if (cnt > 0) a += ",";
    a += "{\"seq\":" + String((unsigned long)r.seq);
    a += ",\"ts\":" + String((unsigned long)r.ts);
    a += ",\"s\":" + String((int)r.sid);
    if (!((r.flags & BLE_F_THX) && r.t100 == BLE_NO_TEMP)) a += ",\"t\":" + String(r.t100 / 100.0f, 2);   // HPX-TH の SHT40 が測れなかったときは送らない
    if ((r.flags & BLE_F_WGT) && (r.flags & BLE_F_BM))
    {
      // BroodMinder の重量計: raw は 0.01kg 単位の重さ(サーバーが機種 "bm" を見て kg にする)。電池は %
      a += ",\"raw\":" + String((long)r.raw);
      if (r.flags & BLE_F_BAT) a += ",\"bat\":" + String((int)r.bat);
      if (r.h100 != 0) a += ",\"bmm\":" + String((unsigned)r.h100);   // 機種番号(49=W3/W4 は巣箱全体を量る)
      a += ",\"m\":\"bm\"";
    }
    else if (r.flags & BLE_F_WGT)
    {
      a += ",\"raw\":" + String((long)r.raw);
      a += ",\"sp\":" + String((unsigned)r.h100);
      if (r.flags & BLE_F_BAT) a += ",\"bv\":" + String(2.0f + r.bat * 0.01f, 2);
    }
    else if (r.flags & BLE_F_ALR)
    {
      a += ",\"al\":" + String((int)bleAlrState(r.raw));
      a += ",\"ev\":" + String((unsigned)bleAlrEvents(r.raw));
      a += ",\"bl\":" + String((unsigned)bleAlrBlinks(r.raw));
      if (r.h100 != 0xFFFF) a += ",\"ago\":" + String((unsigned)r.h100);
      if (r.flags & BLE_F_BAT) a += ",\"bv\":" + String(2.0f + r.bat * 0.01f, 2);
    }
    else if (r.flags & BLE_F_THX)
    {
      if (r.flags & BLE_F_HUM) a += ",\"h\":" + String(r.h100 / 100.0f, 2);
      if (r.raw != BLE_NO_TEMP) a += ",\"t2\":" + String(r.raw / 100.0f, 2);
      if (r.flags & BLE_F_BAT) a += ",\"bv\":" + String(2.0f + r.bat * 0.01f, 2);
    }
    else
    {
      if (r.flags & BLE_F_HUM) a += ",\"h\":" + String(r.h100 / 100.0f, 2);
      if (r.flags & BLE_F_BAT) a += ",\"bat\":" + String((int)r.bat);
      a += (r.flags & BLE_F_BM) ? ",\"m\":\"bm\"" : (r.flags & BLE_F_SBW) ? ",\"m\":\"sbw\"" : (r.flags & BLE_F_SB) ? ",\"m\":\"sb\"" : ",\"m\":\"ink\"";   // 機種(サーバーが機種ごとに温度・湿度を補正する)
    }
    a += ",\"rssi\":" + String((int)r.rssi) + "}";
    cnt++;
  }
  bleRdEnd();

  if (cnt == 0)
  {
    if (blePendingMaxSeq != 0) bleMarkSent();   // 読み飛ばした分だけなら、送らずに済みにする
    return regOnly;
  }

  return "{\"ble\":[" + a + "],\"ble_sensors\":" + bleRegListJson() + "}";
}

// ---- 重量センサの較正(本体に保存し、サーバーへ送る) ----

bool wcalSendSoon = false;   // 較正を保存した直後・センサを登録/削除した直後に1回送信する(loop で行う)

static String wcalKey(const String& mac)
{
  String k = "m";
  for (unsigned int i = 0; i < mac.length(); i++) if (mac[i] != ':') k += mac[i];
  return k;   // "m" + 12桁(NVS のキーは15文字まで)
}

bool wcalGet(const String& mac, WCal& c)
{
  memset(&c, 0, sizeof(c));
  Preferences p;
  if (!p.begin("hpxwcal", true)) return false;
  const bool ok = p.getBytes(wcalKey(mac).c_str(), &c, sizeof(c)) == sizeof(c);
  p.end();
  if (!ok) memset(&c, 0, sizeof(c));
  return ok;
}

void wcalPut(const String& mac, const WCal& c)
{
  Preferences p;
  if (!p.begin("hpxwcal", false)) return;
  p.putBytes(wcalKey(mac).c_str(), &c, sizeof(c));
  p.end();
}

// 全台共通の「1kgあたりの値」(0 = 未設定)
float wcalCommon()
{
  Preferences p;
  if (!p.begin("hpxwcal", true)) return 0;
  const float v = p.getFloat("common", 0);
  p.end();
  return v;
}

void wcalSetCommon(float v)
{
  Preferences p;
  if (!p.begin("hpxwcal", false)) return;
  p.putFloat("common", v);
  p.end();
}

// 登録済みセンサの種類を記録から調べる(0=温湿度計 1=重量センサ 2=電柵アラート 3=BroodMinder 重量計(較正は要らない) 0xFF=まだ記録がない)
void bleKindsFromLog(uint8_t kinds[BLE_MAX_SENSORS])
{
  memset(kinds, 0xFF, BLE_MAX_SENSORS);
  if (!bleRdBegin(0)) return;
  BleRec r;
  while (bleRdNext(r))
  {
    const int i = bleSensIndexBySid(r.sid);
    if (i < 0) continue;
    kinds[i] = ((r.flags & BLE_F_WGT) && (r.flags & BLE_F_BM)) ? 3 : (r.flags & BLE_F_WGT) ? 1 : (r.flags & BLE_F_ALR) ? 2 : 0;
  }
  bleRdEnd();
}

// サーバーへまだ送っていない較正を JSON の配列にする(無ければ空文字)。送った分は wcalMarkSent() で済みにする
static uint32_t wcalSentTs[BLE_MAX_SENSORS];
static bool wcalSentHas[BLE_MAX_SENSORS];

String wcalJson()
{
  String a;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    wcalSentHas[i] = false;
    if (bleSens[i].sid == 0) continue;
    WCal c;
    if (!wcalGet(String(bleSens[i].mac), c)) continue;
    if (!(c.flags & WCAL_F_PENDING) || !(c.flags & WCAL_F_ZERO) || !(c.flags & WCAL_F_SPAN) || c.perKg == 0) continue;
    if (a.length() > 0) a += ",";
    a += "{\"mac\":\"" + String(bleSens[i].mac) + "\"";
    a += ",\"zero\":" + String((long)c.zero);
    a += ",\"per_kg\":" + String(c.perKg, 3);
    if (!(c.flags & WCAL_F_COMMON))
    {
      a += ",\"cal_raw\":" + String((long)c.calRaw);
      a += ",\"cal_g\":" + String((unsigned long)c.calG);
    }
    a += ",\"common\":" + String((c.flags & WCAL_F_COMMON) ? 1 : 0);
    a += ",\"ts\":" + String((unsigned long)c.ts) + "}";
    wcalSentTs[i] = c.ts;
    wcalSentHas[i] = true;
  }
  return a;
}

// 送れた較正を「送信済み」にする(送った後に較正し直したものは、次の送信でまた送る)
void wcalMarkSent()
{
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (!wcalSentHas[i] || bleSens[i].sid == 0) continue;
    wcalSentHas[i] = false;
    WCal c;
    if (!wcalGet(String(bleSens[i].mac), c)) continue;
    if (c.ts != wcalSentTs[i] || !(c.flags & WCAL_F_PENDING)) continue;
    c.flags &= (uint8_t)~WCAL_F_PENDING;
    wcalPut(String(bleSens[i].mac), c);
  }
}

// ====================================================================
// 6. ネット接続(Wi-Fi・有線LAN)・時刻
// ====================================================================

bool useLan()
{
  return netType == NET_LAN;
}

bool useLte()
{
  return netType == NET_LTE;
}

// 画面から送られた接続方法の番号を読む
uint8_t netFromArg(const String& a)
{
  const int v = a.toInt();
  return (v == NET_LAN || v == NET_LTE) ? (uint8_t)v : NET_WIFI;
}

bool lteConnect(uint32_t ms);
void ltePowerOff();
bool lteSyncTime();
extern bool lteUp;
extern String lteIp;

// 接続の設定が済んでいるか(有線LANは設定不要。Wi-Fi は SSID が要る)
bool netConfigured()
{
  return useLan() || useLte() || cfgSsid.length() > 0;
}

bool netConnected()
{
  if (useLan()) return ethStarted && ETH.hasIP();
  if (useLte()) return lteUp;
  return WiFi.status() == WL_CONNECTED;
}

IPAddress netLocalIP()
{
  if (useLte())
  {
    IPAddress a;
    a.fromString(lteIp);
    return a;
  }
  return useLan() ? ETH.localIP() : WiFi.localIP();
}

String netName()
{
  return useLan() ? "有線LAN" : (useLte() ? "LTE-M" : "Wi-Fi");
}

// W5500 を動かす(IPアドレスは DHCP で LTE ルーターからもらう)
bool startEth()
{
  if (ethStarted) return true;
  Network.setHostname(deviceID.c_str());
  SPI.begin(ETH_SCK_PIN, ETH_MISO_PIN, ETH_MOSI_PIN);
  ethStarted = ETH.begin(ETH_PHY_W5500, 1, ETH_CS_PIN, ETH_INT_PIN, ETH_RST_PIN, SPI, ETH_SPI_MHZ);
  if (!ethStarted) Serial.println("LAN: W5500 start failed (配線を確認)");
  return ethStarted;
}

bool connectLan(uint32_t ms)
{
  if (!startEth()) return false;
  uint32_t t0 = millis();
  while (!ETH.hasIP() && millis() - t0 < ms)
  {
    delay(100);
    esp_task_wdt_reset();
  }
  if (!ETH.hasIP())
  {
    Serial.println(ETH.linkUp() ? "LAN: no IP address (DHCP)" : "LAN: cable not connected");
    return false;
  }
  Serial.printf("LAN: %u Mbps %s\n", (unsigned)ETH.linkSpeed(), ETH.fullDuplex() ? "full" : "half");
  return true;
}

// 選んだ方法でつなぐ
bool connectNet(uint32_t wifiMs)
{
  if (useLan()) return connectLan(LAN_CONNECT_TIMEOUT_MS);
  if (useLte()) return lteConnect(LTE_CONNECT_TIMEOUT_MS);
  return connectWifi(wifiMs);
}

// 通信を止める(眠る前など)
void netOff()
{
  ltePowerOff();
  if (ethStarted)
  {
    ETH.end();
    ethStarted = false;
  }
  if (WiFi.getMode() != WIFI_OFF)
  {
    WiFi.disconnect(true, false);
    WiFi.mode(WIFI_OFF);
  }
}

// 有線LANのとき、管理画面を開くための Wi-Fi(設定用と同じ名前・パスワード)を出す
// force=true: つながらなかったとき。動作設定で止めていても出す(出さないと管理画面に入る道がなくなる)
void startLanAp(bool force)
{
  if (netType == NET_WIFI || (!lanApOn && !force) || lanApStarted) return;   // 有線LAN・LTE-M のとき
  // v1.36: 動いている初回設定の Wi-Fi(startConfigAP)と同じ手順で出す
  WiFi.disconnect(true);
  delay(100);
  WiFi.mode(WIFI_AP);
  delay(100);
  ensureApPass();
  String apSsid = "HPX-Setup-" + deviceUid.substring(8);
  lanApStarted = WiFi.softAP(apSsid.c_str(), apPass.c_str());
  Serial.println(lanApStarted ? ("admin AP " + apSsid + " / http://" + WiFi.softAPIP().toString() + "/")
                              : String("LAN: admin AP start failed"));
  // v1.36: 初回設定と同じく、名前の問い合わせ(DNS)にすべて 192.168.4.1 と答える。
  // iPhone は DNS の答えが無いと、つないでも 192.168.4.1 の画面が開かなかった(TARO 2026-11-23)。
  // 答えると、つないだときに管理画面のログインが自動で出る(キャプティブポータル)
  if (lanApStarted) dnsServer.start(53, "*", WiFi.softAPIP());
}

bool waitConnected(uint32_t ms)
{
  uint32_t t0 = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - t0 < ms)
  {
    delay(100);
    esp_task_wdt_reset();
  }
  return WiFi.status() == WL_CONNECTED;
}

void rememberAp()
{
  rtcChannel = (uint8_t)WiFi.channel();
  memcpy(rtcBssid, WiFi.BSSID(), 6);
  rtcChanValid = true;
}

// 保存済みSSIDへ接続。前回のチャンネル/BSSIDがあれば先にそれで高速接続を試す。
bool connectWifi(uint32_t totalMs)
{
  WiFi.setHostname(deviceID.c_str());
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);

  uint32_t t0 = millis();
  if (rtcChanValid)
  {
    WiFi.begin(cfgSsid.c_str(), cfgPass.c_str(), rtcChannel, rtcBssid, true);
    uint32_t fast = (totalMs < WIFI_FAST_TIMEOUT_MS) ? totalMs : WIFI_FAST_TIMEOUT_MS;
    if (waitConnected(fast))
    {
      rememberAp();
      return true;
    }
    WiFi.disconnect();
    rtcChanValid = false;
    delay(100);
  }

  uint32_t used = millis() - t0;
  uint32_t left = (used < totalMs) ? (totalMs - used) : 3000;
  WiFi.begin(cfgSsid.c_str(), cfgPass.c_str());
  if (waitConnected(left))
  {
    rememberAp();
    return true;
  }
  return false;
}

volatile bool ntpSynced = false;

void onNtpSync(struct timeval* tv)
{
  (void)tv;
  ntpSynced = true;
}

void syncNtp(bool force)
{
  time_t now = time(nullptr);
  bool need = force || !timeValid() || rtcLastNtp == 0 ||
              (now - (time_t)rtcLastNtp) >= (time_t)NTP_RESYNC_S;
  if (!need) return;
  // NTPが通らない回線でも毎回待たないよう、失敗が続いたら8回に1回だけ試す
  // v1.39: 常時稼働では rtcBootCount が増えないので、ここで止めると二度と合わせなくなる。常時稼働は毎回試す
  if (!force && rtcNtpFail > 0 && powerMode == MODE_DEEPSLEEP && (rtcBootCount % 8) != 0) return;

  ntpSynced = false;
  if (useLte())
  {
    ntpSynced = lteSyncTime();   // LTE-M は CatM の NTP で合わせる(ESP32 には IP の通り道が無いため)
  }
  else
  {
    sntp_set_time_sync_notification_cb(onNtpSync);
    configTzTime("JST-9", "ntp.nict.jp", "pool.ntp.org");
    uint32_t t0 = millis();
    while (!ntpSynced && millis() - t0 < NTP_WAIT_MS)
    {
      delay(100);
      esp_task_wdt_reset();
    }
  }

  if (ntpSynced)
  {
    rtcLastNtp = (int64_t)time(nullptr);
    rtcNtpFail = 0;
    Serial.println("NTP: synced");
  }
  else
  {
    if (rtcNtpFail < 200) rtcNtpFail++;
    Serial.println("NTP: timeout");
  }
}

// ====================================================================
// 6b. LTE-M(M5Stamp CatM = SIMCom SIM7080G。UART の AT コマンドで話す) v1.24
// ====================================================================
// ★実機では確かめていない。返事の形は SIM7080G の資料(AT Command Manual)から書いた。

// HTTP の本文を受け取る関数(false を返すと止める)。total は Content-Length(分からなければ -1)
// (LteSink の型は Arduino IDE の自動プロトタイプより前に要るため、ファイルの前の方 (BleBuf の後) で定義している)

HardwareSerial lteSer(2);
bool lteOn = false;        // CatM の電源を入れて AT が通じた
bool lteUp = false;        // 回線につながって IP アドレスをもらえた
uint32_t lteBaudNow = 0;   // 今の線の速さ
String lteIp;              // 回線からもらった IP アドレス(携帯の回線の中のもの)
int lteRssi = 0;           // 電波の強さ dBm(0 = 分からない)

static void lteFlushIn()
{
  while (lteSer.available()) lteSer.read();
}

// 1行読む(\r\n で区切る。空の行は飛ばす)。時間切れなら false
static bool lteReadLine(String& line, uint32_t ms)
{
  line = "";
  const uint32_t t0 = millis();
  while (millis() - t0 < ms)
  {
    while (lteSer.available())
    {
      const char c = (char)lteSer.read();
      if (c == '\n')
      {
        line.trim();
        if (line.length() > 0) return true;
        line = "";
      }
      else if (c != '\r' && line.length() < 300)
      {
        line += c;
      }
    }
    delay(1);
    esp_task_wdt_reset();
  }
  line.trim();
  return line.length() > 0;
}

// 決まった文字が来るまで待つ(1文字ずつ見る。'>' の待ちにも使う)
static bool lteWaitFor(const char* tok, uint32_t ms)
{
  const size_t n = strlen(tok);
  size_t hit = 0;
  const uint32_t t0 = millis();
  while (millis() - t0 < ms)
  {
    while (lteSer.available())
    {
      const char c = (char)lteSer.read();
      hit = (c == tok[hit]) ? hit + 1 : (c == tok[0] ? 1 : 0);
      if (hit == n) return true;
    }
    delay(1);
    esp_task_wdt_reset();
  }
  return false;
}

// AT コマンドを送って OK を待つ。expect を渡したときは、その文字で始まる行も来るまで待ち(OK の前でも後でもよい)、
// その行を out に入れる。ERROR が来たら false
bool lteAt(const String& cmd, uint32_t ms, const char* expect, String* out)
{
  lteFlushIn();
  lteSer.print(cmd);
  lteSer.print('\r');
  bool ok = false, got = (expect == nullptr);
  const uint32_t t0 = millis();
  String line;
  while (millis() - t0 < ms)
  {
    if (!lteReadLine(line, ms - (millis() - t0))) break;
    if (!got && line.startsWith(expect))
    {
      got = true;
      if (out) *out = line;
    }
    else if (line == "OK") ok = true;
    else if (line.startsWith("ERROR") || line.startsWith("+CME ERROR")) return false;
    if (ok && got) return true;
  }
  return false;
}

// 線の速さを変えて開き直す(受け取りの箱は 921600bps でもあふれないよう大きめに)
static void lteOpenUart(uint32_t baud)
{
  lteSer.end();
  lteSer.setRxBufferSize(4096);
  lteSer.begin(baud, SERIAL_8N1, LTE_RX_PIN, LTE_TX_PIN);
  lteBaudNow = baud;
}

// DFR0559 の 5V を入れて、CatM と話せるようにする
bool ltePowerOn()
{
  if (lteOn) return true;
  pinMode(LTE_PWR_PIN, OUTPUT);
  digitalWrite(LTE_PWR_PIN, LTE_PWR_ON_LEVEL);
  delay(LTE_POWER_SETTLE_MS);

  // 前に速くした設定が残っていることもあるので、両方の速さで試す
  const uint32_t t0 = millis();
  bool alive = false;
  while (!alive && millis() - t0 < LTE_BOOT_MS)
  {
    if (LTE_BAUD_FAST != 0)
    {
      lteOpenUart(LTE_BAUD_FAST);
      alive = lteAt("AT", 300, nullptr, nullptr);
    }
    if (!alive)
    {
      lteOpenUart(LTE_BAUD_DEFAULT);
      alive = lteAt("AT", 300, nullptr, nullptr);
    }
    if (!alive)
    {
      // 前の版で速さが変わったまま覚えている CatM を 115200bps に戻す(返事は待たない)
      for (uint32_t b : LTE_BAUD_RESCUE)
      {
        if (b == LTE_BAUD_FAST) continue;
        lteOpenUart(b);
        lteSer.print("AT\r");
        delay(50);
        lteSer.print("AT+IPR=" + String(LTE_BAUD_DEFAULT) + "\r");
        lteSer.flush();
        delay(100);
      }
      lteOpenUart(LTE_BAUD_DEFAULT);
      while (lteSer.available()) lteSer.read();
      alive = lteAt("AT", 300, nullptr, nullptr);
      if (alive) Serial.println("LTE: CatM の速さを 115200bps に戻した");
    }
  }
  if (!alive)
  {
    Serial.println("LTE: no answer from M5Stamp CatM (配線・5V・EN の向きを確認)");
    lteOn = true;   // ltePowerOff() で 5V を切るため
    ltePowerOff();
    return false;
  }
  lteAt("ATE0", 500, nullptr, nullptr);   // 送った文字を返さない

  // 線を速くする(v1.24)。OK は今の速さで返ってくる。速くしたら通じるか確かめ、だめなら元に戻す
  if (LTE_BAUD_FAST != 0 && lteBaudNow != LTE_BAUD_FAST)
  {
    if (lteAt("AT+IPR=" + String(LTE_BAUD_FAST), 1000, nullptr, nullptr))
    {
      lteSer.flush();
      delay(50);
      lteOpenUart(LTE_BAUD_FAST);
      if (!lteAt("AT", 500, nullptr, nullptr))
      {
        // 戻す命令は CatM が今いる速い速さで送る(v1.50 までは 115200bps で送っていて届かなかった)
        lteSer.print("AT+IPR=" + String(LTE_BAUD_DEFAULT) + "\r");
        lteSer.flush();
        delay(100);
        lteOpenUart(LTE_BAUD_DEFAULT);
        Serial.println("LTE: fast baud failed, using 115200bps");
      }
    }
  }
  Serial.printf("LTE: module ready (%lu bps)\n", (unsigned long)lteBaudNow);
  lteOn = true;
  return true;
}

// CatM を止めて 5V を切る
void ltePowerOff()
{
  if (!lteOn) return;
  lteFlushIn();
  lteSer.print("AT+CPOWD=1\r");             // 回線から正しく抜けてから止める
  lteWaitFor("NORMAL POWER DOWN", 5000);
  delay(200);
  digitalWrite(LTE_PWR_PIN, LTE_PWR_ON_LEVEL == HIGH ? LOW : HIGH);
  lteSer.end();
  lteOn = false;
  lteUp = false;
}

// 回線につなぐ(SIM の確認 → LTE-M だけ使う → APN → 登録を待つ → IP アドレスをもらう)
bool lteConnect(uint32_t ms)
{
  const uint32_t t0 = millis();
  if (!ltePowerOn()) return false;
  String r;
  bool sim = false;
  while (!sim && millis() - t0 < 15000)
  {
    sim = lteAt("AT+CPIN?", 2000, "+CPIN: READY", &r);
    if (!sim) delay(500);
  }
  if (!sim)
  {
    Serial.println("LTE: SIM not ready (SIM を差したか確認)");
    return false;
  }
  lteAt("AT+CNMP=38", 2000, nullptr, nullptr);   // LTE だけ使う
  lteAt("AT+CMNB=1", 2000, nullptr, nullptr);    // LTE-M(Cat-M1)を使う
  lteAt("AT+CGDCONT=1,\"IP\",\"" + lteApn + "\"", 2000, nullptr, nullptr);
  lteAt("AT+CNCFG=0,1,\"" + lteApn + "\",\"" + lteUser + "\",\"" + ltePassw + "\"," + (lteUser.length() ? "3" : "0"),
        2000, nullptr, nullptr);

  bool reg = false;
  while (!reg && millis() - t0 < ms)
  {
    if (lteAt("AT+CEREG?", 2000, "+CEREG:", &r))
    {
      const int st = r.substring(r.indexOf(',') + 1).toInt();   // 1 = 登録済み、5 = ローミングで登録済み
      reg = (st == 1 || st == 5);
    }
    if (!reg) delay(1000);
  }
  if (!reg)
  {
    Serial.println("LTE: not registered (電波・エリア・SIM の契約を確認)");
    return false;
  }
  if (lteAt("AT+CSQ", 2000, "+CSQ:", &r))
  {
    const int n = r.substring(5).toInt();
    lteRssi = (n >= 0 && n <= 31) ? -113 + 2 * n : 0;
  }

  lteAt("AT+CNACT=0,1", 10000, nullptr, nullptr);   // すでにつながっているときは ERROR が返るが、そのまま確かめる
  while (millis() - t0 < ms)
  {
    if (lteAt("AT+CNACT?", 2000, "+CNACT: 0,1", &r))
    {
      const int q1 = r.indexOf('"'), q2 = r.lastIndexOf('"');
      lteIp = (q1 >= 0 && q2 > q1) ? r.substring(q1 + 1, q2) : String("");
      lteUp = true;
      Serial.printf("LTE: connected %s (%d dBm)\n", lteIp.c_str(), lteRssi);
      return true;
    }
    delay(500);
  }
  Serial.println("LTE: no IP address (APN を確認)");
  return false;
}

// v1.53: 年月日・時分秒(UTC)を UNIX 秒に(TZ に左右されない)
int64_t utcEpoch(int year, int m, int day, int hh, int mm, int ss)
{
  // 1970-01-01 からの日数(グレゴリオ暦)
  const int y = year - (m <= 2 ? 1 : 0);
  const int era = y / 400;
  const int yoe = y - era * 400;
  const int doy = (153 * (m + (m > 2 ? -3 : 9)) + 2) / 5 + day - 1;
  const int doe = yoe * 365 + yoe / 4 - yoe / 100 + doy;
  const int64_t days = (int64_t)era * 146097 + doe - 719468;
  return days * 86400 + hh * 3600 + mm * 60 + ss;
}

// 時刻を CatM の NTP で合わせる。返事: +CNTP: 1,"yyyy/MM/dd,hh:mm:ss"
// v1.53: 時差 +9時間 (36) を頼んでも UTC で返ってきて9時間遅れた(TARO の実機)。時差 0 で頼み、UTC として読む
bool lteSyncTime()
{
  if (!lteUp) return false;
  String r;
  lteAt("AT+CNTP=\"ntp.nict.jp\",0,0,2", 2000, nullptr, nullptr);   // 0 = 時差なし(UTC)、2 = 時刻を返す
  if (!lteAt("AT+CNTP", 20000, "+CNTP:", &r)) return false;
  const int q = r.indexOf('"');
  if (r.substring(7).toInt() != 1 || q < 0) return false;
  int yy, mo, dd, hh, mi, ss;
  if (sscanf(r.c_str() + q + 1, "%d/%d/%d,%d:%d:%d", &yy, &mo, &dd, &hh, &mi, &ss) != 6) return false;
  if (yy < 100) yy += 2000;   // 2桁の年で返す版もある
  if (mo < 1 || mo > 12) return false;
  const time_t t = (time_t)utcEpoch(yy, mo, dd, hh, mi, ss);   // v1.53: UTC として読む(mktime は使わない)
  if (t < 1700000000) return false;
  struct timeval tv = {t, 0};
  settimeofday(&tv, nullptr);
  return true;
}

// URL を分ける(https://host:port/path)
static bool lteParseUrl(const String& url, bool& tls, String& host, uint16_t& port, String& path)
{
  int p;
  if (url.startsWith("https://")) { tls = true; p = 8; port = 443; }
  else if (url.startsWith("http://")) { tls = false; p = 7; port = 80; }
  else return false;
  int slash = url.indexOf('/', p);
  String hp = slash < 0 ? url.substring(p) : url.substring(p, slash);
  path = slash < 0 ? String("/") : url.substring(slash);
  const int c = hp.indexOf(':');
  if (c >= 0)
  {
    port = (uint16_t)hp.substring(c + 1).toInt();
    hp = hp.substring(0, c);
  }
  host = hp;
  return host.length() > 0 && port > 0;
}

// つないだ相手へ送る(CASEND は 1回 1460 バイトまで)
static bool lteSend(const uint8_t* d, size_t n)
{
  while (n > 0)
  {
    const size_t k = n > LTE_CHUNK ? LTE_CHUNK : n;
    lteFlushIn();
    lteSer.print("AT+CASEND=0," + String((unsigned)k) + "\r");
    if (!lteWaitFor(">", 5000)) return false;
    lteSer.write(d, k);
    if (!lteWaitFor("OK", 15000)) return false;
    d += k;
    n -= k;
  }
  return true;
}

// 届いた分を受け取る。返事: +CARECV: <長さ>,<中身> → OK。戻り値: 受け取ったバイト数(0 = まだ無い、-1 = 切れた・エラー)
static int lteRecv(uint8_t* buf, size_t max)
{
  lteFlushIn();
  lteSer.print("AT+CARECV=0," + String((unsigned)max) + "\r");
  const uint32_t t0 = millis();
  String head;
  bool inHead = false;
  while (millis() - t0 < 5000)
  {
    if (!lteSer.available())
    {
      delay(1);
      continue;
    }
    const char c = (char)lteSer.read();
    if (!inHead)
    {
      head += c;
      if (head.endsWith("ERROR")) return -1;
      if (head.endsWith("+CARECV: ")) { inHead = true; head = ""; }
      if (head.length() > 64) head.remove(0, 32);
      continue;
    }
    if (c >= '0' && c <= '9') { head += c; continue; }
    const int len = head.toInt();
    if (c != ',' || len <= 0)   // 「+CARECV: 0」= まだ届いていない
    {
      lteWaitFor("OK", 1000);
      return 0;
    }
    size_t got = 0;
    const size_t want = (size_t)len > max ? max : (size_t)len;
    while (got < want && millis() - t0 < 10000)
    {
      const int a = lteSer.available();
      if (a <= 0) { delay(1); continue; }
      got += lteSer.readBytes(buf + got, (size_t)a < want - got ? (size_t)a : want - got);
    }
    lteWaitFor("OK", 1000);
    return (int)got;
  }
  return -1;
}

// v1.49: LTE-M の HTTP(S) を「始める(頭を送る)」「本文を送る」「返事を受け取る」に分けた(HPX-CAM の中継で、
// 写真を HPX-Core にためずに、受け取りながらそのまま送るため)
// 始める: つないで、リクエストの頭(と Content-Length)を送る。戻り値: 0 = OK、負 = 通信のエラー
int lteHttpBegin(const char* method, const String& url, const String& hdr, int32_t bodyLen)
{
  if (!lteUp) return -1;
  bool tls;
  String host, path;
  uint16_t port;
  if (!lteParseUrl(url, tls, host, port, path)) return -2;

  String r;
  if (tls)   // CatM の中の TLS を使う(証明書は確かめない。WiFiClientSecure の setInsecure と同じ)
  {
    lteAt("AT+CSSLCFG=\"sslversion\",0,3", 2000, nullptr, nullptr);
    lteAt("AT+CSSLCFG=\"sni\",0,\"" + host + "\"", 2000, nullptr, nullptr);
    lteAt("AT+CASSLCFG=0,\"crindex\",0", 2000, nullptr, nullptr);
  }
  lteAt(String("AT+CASSLCFG=0,\"ssl\",") + (tls ? "1" : "0"), 2000, nullptr, nullptr);
  if (!lteAt("AT+CAOPEN=0,0,\"TCP\",\"" + host + "\"," + String(port), 30000, "+CAOPEN: 0,", &r) || r != "+CAOPEN: 0,0")
  {
    Serial.println("LTE: open failed " + r);
    lteAt("AT+CACLOSE=0", 3000, nullptr, nullptr);
    return -3;
  }

  String req = String(method) + " " + path + " HTTP/1.1\r\nHost: " + host + "\r\nConnection: close\r\nUser-Agent: HPX-Core/" +
               String(FW_BUILD) + "\r\n" + hdr;
  if (bodyLen >= 0) req += "Content-Length: " + String((long)bodyLen) + "\r\n";
  req += "\r\n";
  if (!lteSend((const uint8_t*)req.c_str(), req.length()))
  {
    lteAt("AT+CACLOSE=0", 5000, nullptr, nullptr);
    return -4;
  }
  return 0;
}

// 本文の一部を送る(lteHttpBegin のあと。何回に分けてもよい)
bool lteHttpBody(const uint8_t* d, size_t n)
{
  return n == 0 || lteSend(d, n);
}

// 返事を受け取って閉じる。sink が nullptr なら本文は捨てる。dateOut があれば返事の Date を入れる。
// 戻り値: HTTP の状態コード(負 = 通信のエラー)。sinkAll = true なら 200 以外の返事の本文も sink へ渡す
int lteHttpEnd(LteSink sink, void* ctx, bool sinkAll, String* dateOut)
{
  int code = -4;
  std::unique_ptr<uint8_t[]> buf(new (std::nothrow) uint8_t[LTE_CHUNK]);
  if (!buf)
  {
    lteAt("AT+CACLOSE=0", 5000, nullptr, nullptr);
    return -5;
  }
  String head;              // 返事の頭(状態の行とヘッダー)
  bool inBody = false;
  int32_t total = -1;       // Content-Length(分からなければ -1)
  int32_t done = 0;
  uint32_t lastData = millis();
  while (millis() - lastData < LTE_HTTP_IDLE_MS)
  {
    esp_task_wdt_reset();
    const int n = lteRecv(buf.get(), LTE_CHUNK);
    if (n < 0)              // 切れたか、まだ届いていないだけか(ERROR を返す版もあるので)をつながりの状態で確かめる
    {
      String st;
      if (!lteAt("AT+CASTATE?", 2000, "+CASTATE: 0,1", &st)) break;   // 相手が切った
      delay(200);
      continue;
    }
    if (n == 0)
    {
      if (inBody && total >= 0 && done >= total) break;
      delay(100);
      continue;
    }
    lastData = millis();
    size_t off = 0;
    if (!inBody)
    {
      for (; off < (size_t)n && !inBody; off++)
      {
        head += (char)buf[off];
        if (head.endsWith("\r\n\r\n")) inBody = true;
        if (head.length() > 2048) break;
      }
      if (!inBody) continue;
      code = head.substring(head.indexOf(' ') + 1).toInt();
      String low = head;
      low.toLowerCase();
      const int cl = low.indexOf("\r\ncontent-length:");
      if (cl >= 0) total = low.substring(cl + 17).toInt();
      if (dateOut != nullptr)
      {
        const int dp = low.indexOf("\r\ndate:");
        if (dp >= 0)
        {
          const int de = head.indexOf("\r\n", dp + 2);
          *dateOut = head.substring(dp + 7, de);
          dateOut->trim();
        }
      }
    }
    const size_t rest = (size_t)n - off;
    if (rest > 0 && (code == 200 || sinkAll) && sink != nullptr && !sink(buf.get() + off, rest, total, ctx))
    {
      code = -6;            // 受け取る側で止めた(書き込みの失敗など)
      break;
    }
    done += (int32_t)rest;
    if (total >= 0 && done >= total) break;
  }
  lteAt("AT+CACLOSE=0", 5000, nullptr, nullptr);
  return code;
}

// LTE-M で HTTP(S) のやりとりを1回する。sink が nullptr なら本文は捨てる。戻り値: HTTP の状態コード(負 = 通信のエラー)
// HTTP/1.1・Connection: close。リダイレクト(301/302)と chunked には対応していない
int lteHttp(const char* method, const String& url, const String& hdr, const uint8_t* body, size_t bodyLen,
            LteSink sink, void* ctx)
{
  const int b = lteHttpBegin(method, url, hdr, body != nullptr ? (int32_t)bodyLen : -1);
  if (b < 0) return b;
  if (bodyLen > 0 && body != nullptr && !lteHttpBody(body, bodyLen))
  {
    lteAt("AT+CACLOSE=0", 5000, nullptr, nullptr);
    return -4;
  }
  return lteHttpEnd(sink, ctx, false, nullptr);
}

// ====================================================================
// 7. データ送信・遠隔OTA
// ====================================================================

int lteHttp(const char* method, const String& url, const String& hdr, const uint8_t* body, size_t bodyLen,
            LteSink sink, void* ctx);

// v1.48: 送れなかった理由を覚える(次に送るときサーバーへ知らせる)
void noteFail(const String& why)
{
  strlcpy(rtcLastFail, why.c_str(), sizeof(rtcLastFail));
  rtcLastFailBoot = rtcBootCount;
  if (rtcNumFail < 65000) rtcNumFail++;
}

// v1.48: HTTP の Date ("Tue, 08 Dec 2026 01:45:48 GMT") を UNIX 秒に。読めなければ 0
int64_t parseHttpDate(const String& d)
{
  static const char* const mons = "JanFebMarAprMayJunJulAugSepOctNovDec";
  int day, year, hh, mm, ss;
  char mon[4] = {0};
  const int c = d.indexOf(',');
  if (c < 0 || sscanf(d.c_str() + c + 1, " %d %3s %d %d:%d:%d", &day, mon, &year, &hh, &mm, &ss) != 6) return 0;
  const char* mp = strstr(mons, mon);
  if (mp == nullptr || year < 2023) return 0;
  const int m = (int)(mp - mons) / 3 + 1;
  return utcEpoch(year, m, day, hh, mm, ss);
}

// v1.48: NTP で合わせられていないときは、サーバーの返事の時刻で時計を合わせる(1秒単位。2秒以上ずれていれば直す)
// v1.53: NTP が効いていることになっていても、サーバーの時刻と2分以上ちがえば合わせ直す(LTE-M で9時間ずれた件)
void setClockFromHttpDate(const String& d)
{
  if (d.length() == 0) return;
  const int64_t t = parseHttpDate(d);
  if (t == 0) return;
  const int64_t now = (int64_t)time(nullptr);
  const bool ntpOk = timeValid() && rtcNtpFail == 0 && rtcLastNtp != 0;
  if (ntpOk && llabs(now - t) < 120) return;   // NTP が効いていて、サーバーとも合っている
  if (timeValid() && llabs(now - t) < 2) return;
  struct timeval tv = {(time_t)t, 0};
  settimeofday(&tv, nullptr);
  Serial.printf("Clock set from server Date (was %lld s off)\n", (long long)(now - t));
}

int postJson(const String& url, const String& body)
{
  if (useLte())   // v1.24: CatM の中の TLS で送る
  {
    String hdr = "Content-Type: application/json\r\n";
    if (serverToken.length() > 0) hdr += "Authorization: Bearer " + serverToken + "\r\n";
    // v1.53: 返事の Date も読んで時計を確かめる(lteHttp の中身と同じ流れ)
    const int b = lteHttpBegin("POST", url, hdr, (int32_t)body.length());
    if (b < 0) return b;
    if (body.length() > 0 && !lteHttpBody((const uint8_t*)body.c_str(), body.length()))
    {
      lteAt("AT+CACLOSE=0", 5000, nullptr, nullptr);
      return -4;
    }
    String date;
    const int code = lteHttpEnd(nullptr, nullptr, false, &date);
    if (code > 0) setClockFromHttpDate(date);
    return code;
  }

  // http と https で違うのは使う Client だけ(v1.24 で1つにまとめた)
  const bool tls = url.startsWith("https://");
  WiFiClientSecure sclient;
  WiFiClient pclient;
  if (tls)
  {
    if (kServerCa != nullptr) sclient.setCACert(kServerCa);
    else sclient.setInsecure();
    sclient.setHandshakeTimeout(TLS_HANDSHAKE_S);   // v1.26: 初期値 120秒はウォッチドッグ(60秒)より長い
  }
  HTTPClient http;
  http.setConnectTimeout(8000);
  http.setTimeout(8000);
  int code = -1;
  if (tls ? http.begin(sclient, url) : http.begin(pclient, url))
  {
    http.addHeader("Content-Type", "application/json");
    if (serverToken.length() > 0) http.addHeader("Authorization", "Bearer " + serverToken);
    const char* hk[] = {"Date"};
    http.collectHeaders(hk, 1);
    code = http.POST(body);
    if (code > 0) setClockFromHttpDate(http.header("Date"));   // v1.48
    http.end();
  }
  return code;
}

extern int lteRssi;

bool sendReport(float vbat, const String& sensorsJson)
{
  String j;
  j.reserve(360);
  j += "{\"id\":\"" + deviceUid + "\"";
  j += ",\"name\":\"" + deviceID + "\"";
  j += ",\"fw\":\"" + String(FW_VERSION) + "\"";
  j += ",\"build\":" + String(FW_BUILD);
  j += ",\"boot\":" + String((unsigned long)rtcBootCount);
  j += ",\"wake\":\"" + String(timerWake ? "timer" : resetReasonStr()) + "\"";
  if (useLan()) j += ",\"net\":\"lan\"";
  else if (useLte()) j += ",\"net\":\"lte\",\"rssi\":" + String(lteRssi);
  if (useLte() && camRelayOn) j += ",\"crly\":" + String((unsigned)rtcRelayOk) + ",\"crlyng\":" + String((unsigned)rtcRelayNg);   // v1.49: 中継の枚数
  else j += ",\"net\":\"wifi\",\"rssi\":" + String((int)WiFi.RSSI());
  // 管理画面の場所(v1.21)。HPX-note のセンサページに「管理画面を開く」ボタンを出すため
  // (LTE-M の IP アドレスは携帯の回線の中のものなので、管理画面には使えない。送らない)
  if (!useLte()) j += ",\"ip\":\"" + netLocalIP().toString() + "\"";
  j += ",\"host\":\"" + mdnsHost + "\"";
  j += ",\"pm\":\"" + String(powerMode == MODE_ALWAYS_ON ? "always" : "sleep") + "\"";
  if (lanApStarted) j += ",\"lanap\":\"HPX-Setup-" + deviceUid.substring(8) + "\"";
  if (!isnan(vbat)) j += ",\"vbat\":" + String(vbat, 2);
  if (vsolOn) { if (!isnan(vbat)) j += ",\"vpv\":" + String(vchkReadRaw(SOLAR_PV_PIN, SOLAR_PV_RATIO), 2); }   // v1.24: HPX-Solar のパネル
  else if (vchkOn)   // v1.22: 12V バッテリー・パネルの電圧
  {
    // v1.37: 上限に張りついたときは送らない(でたらめな値でメールが出ないように)。代わりに vb_over / vpv_over
    const float vb = vchkBattV();
    if (vchkBattOver) j += ",\"vb_over\":1"; else j += ",\"vb\":" + String(vb, 2);
    const float vp = vchkPvV();
    if (vchkPvOver) j += ",\"vpv_over\":1"; else j += ",\"vpv\":" + String(vp, 2);
  }
  j += ",\"awake_ms\":" + String((unsigned long)millis());
  if (rtcLastFail[0]) j += ",\"lf\":\"" + String(rtcLastFail) + "\",\"lfb\":" + String((unsigned long)rtcLastFailBoot);   // v1.48
  j += ",\"nf\":" + String((unsigned)rtcNumFail) + ",\"nr\":" + String((unsigned)rtcNumRetryOk) + ",\"ntpf\":" + String((unsigned)rtcNtpFail);
  j += ",\"keep_h\":" + String((unsigned long)bleKeepHours()) + ",\"ble_max\":" + String((int)BLE_MAX_SENSORS);   // v1.50: 通信が途切れたときにためておける時間・登録できる台数
  j += ",\"ts\":" + String((unsigned long)(timeValid() ? time(nullptr) : 0));
  j += ",\"sensors\":" + sensorsJson;
  const String wc = wcalJson();
  if (wc.length() > 0) j += ",\"wcal\":[" + wc + "]";
  j += "}";

  if (serverUrl.length() == 0)
  {
    Serial.println("REPORT (no server): " + j);
    lastReportText = "送信先未設定";
    return true;
  }

  int code = postJson(postUrlFrom(serverUrl), j);   // v1.42: フォルダまでの入力なら receive.php を補う
  bool ok = (code >= 200 && code < 300);
  lastPostCode = code;   // v1.48
  lastReportText = ok ? ("成功 (HTTP " + String(code) + ")") : ("失敗 (" + String(code) + ")");
  Serial.println("REPORT -> " + lastReportText);
  return ok;
}

// マニフェスト(1行目:ビルド番号 2行目:binのURL)を取得
static bool lteSinkString(const uint8_t* d, size_t n, int32_t total, void* ctx)
{
  (void)total;
  String* s = (String*)ctx;
  if (s->length() + n > 1024) return false;   // マニフェストは短いはず
  s->concat((const char*)d, n);
  return true;
}

bool parseManifest(const String& body, int& build, String& binUrl);

bool fetchManifest(int& build, String& binUrl)
{
  String body;
  if (useLte())
  {
    int code = lteHttp("GET", otaUrl, "", nullptr, 0, lteSinkString, &body);
    if (code != 200)
    {
      Serial.printf("OTA: manifest GET failed (%d)\n", code);
      return false;
    }
    return parseManifest(body, build, binUrl);
  }
  WiFiClientSecure client;
  if (kOtaCa != nullptr) client.setCACert(kOtaCa);
  else client.setInsecure();
  client.setHandshakeTimeout(TLS_HANDSHAKE_S);   // v1.26

  HTTPClient http;
  http.setConnectTimeout(8000);
  http.setTimeout(10000);
  http.setFollowRedirects(HTTPC_STRICT_FOLLOW_REDIRECTS);
  if (!http.begin(client, otaUrl)) return false;

  int code = http.GET();
  if (code != HTTP_CODE_OK)
  {
    Serial.printf("OTA: manifest GET failed (%d)\n", code);
    http.end();
    return false;
  }
  body = http.getString();
  http.end();
  return parseManifest(body, build, binUrl);
}

// マニフェストの中身(1行目:ビルド番号 2行目:binのURL)を読む
bool parseManifest(const String& body, int& build, String& binUrl)
{
  int nl = body.indexOf('\n');
  if (nl < 0) return false;
  String l1 = body.substring(0, nl);
  String l2 = body.substring(nl + 1);
  int nl2 = l2.indexOf('\n');
  if (nl2 >= 0) l2 = l2.substring(0, nl2);
  l1.trim();
  l2.trim();

  build = l1.toInt();
  binUrl = l2;
  if (build <= 0 || !binUrl.startsWith("https://"))
  {
    Serial.println("OTA: manifest format invalid");
    return false;
  }
  return true;
}

// LTE-M のファーム更新: 受け取った分から書き込む
static bool lteSinkUpdate(const uint8_t* d, size_t n, int32_t total, void* ctx)
{
  (void)ctx;
  if (!Update.isRunning() && !Update.begin(total > 0 ? (size_t)total : UPDATE_SIZE_UNKNOWN)) return false;
  return Update.write((uint8_t*)d, n) == n;
}

// マニフェストを確認できたら true(更新が始まって成功した場合は再起動するので戻らない)
bool checkHttpsOta()
{
  int build = 0;
  String binUrl;
  if (!fetchManifest(build, binUrl))
  {
    otaCheckText = nowText() + " マニフェストを読めませんでした";
    return false;
  }
  Serial.printf("OTA: manifest build=%d, running=%d\n", build, FW_BUILD);
  if (build <= FW_BUILD)
  {
    otaCheckText = nowText() + " 最新です(サーバー " + String(build) + " / この機器 " + String(FW_BUILD) + ")";
    return true;
  }
  otaCheckText = nowText() + " " + String(build) + " に更新しようとしました(失敗したときは手で入れてください)";

  Serial.println("OTA: downloading " + binUrl);
  otaBusy = true;
  esp_task_wdt_delete(NULL);  // ダウンロード中はWDT対象から外す

  if (useLte())   // v1.24: CatM で受け取りながら書き込む(約1.6MB。LTE-M では数分かかり、SIM の通信量も使う)
  {
    const int code = lteHttp("GET", binUrl, "", nullptr, 0, lteSinkUpdate, nullptr);
    if (code == 200 && Update.isRunning() && Update.end(true))
    {
      Serial.println("OTA: done. Restarting.");
      netOff();
      delay(300);
      ESP.restart();
    }
    if (Update.isRunning()) Update.abort();
    Serial.printf("OTA: LTE download failed (%d) %s\n", code, Update.errorString());
    esp_task_wdt_add(NULL);
    otaBusy = false;
    return true;
  }

  WiFiClientSecure client;
  if (kOtaCa != nullptr) client.setCACert(kOtaCa);
  else client.setInsecure();
  client.setHandshakeTimeout(TLS_HANDSHAKE_S);   // v1.26
  httpUpdate.rebootOnUpdate(true);
  httpUpdate.setFollowRedirects(HTTPC_STRICT_FOLLOW_REDIRECTS);
  t_httpUpdate_return ret = httpUpdate.update(client, binUrl);

  // 成功すると再起動するので、ここに来るのは失敗のとき
  Serial.printf("OTA: result=%d (%s)\n", (int)ret, httpUpdate.getLastErrorString().c_str());
  esp_task_wdt_add(NULL);
  otaBusy = false;
  return true;
}

void maybeCheckOta(float vbat)
{
  if (otaUrl.length() == 0) return;
  if (!timeValid()) return;
  if (!isnan(vbat) && vbat < BATT_OTA_MIN_NOW) return;

  time_t now = time(nullptr);
  uint32_t intervalS = (powerMode == MODE_DEEPSLEEP) ? OTA_INTERVAL_BATT_S : OTA_INTERVAL_MAINS_S;
  if (rtcLastOta != 0 && (now - (time_t)rtcLastOta) < (time_t)intervalS) return;

  rtcLastOta = (int64_t)now;
  if (!checkHttpsOta())
  {
    // 取得に失敗したら1時間後に再試行
    rtcLastOta = (int64_t)now - (int64_t)intervalS + 3600;
  }
}

bool allowOtaNow()
{
  return !(maintenanceBoot && millis() < OTA_MIN_UPTIME_MS);
}

// 計測→送信→(必要なら)OTA確認 を1回行う。ネット接続済みであること。
bool runCycle(bool allowOta)
{
  if (!netConnected())
  {
    lastReportText = netName() + "未接続";
    bleCollectIfDue(false);   // つながらなくても温湿度計の記録は取って溜めておく
    return false;
  }
  // 区切りに合わせて記録するときは、スリープ中の時計のずれを直すため、起きるたびにNTPで合わせる
  // (NTPが通らない回線では、これまで通り間引く)
  stage(6);
  syncNtp(BLE_ALIGN_TO_CLOCK && powerMode == MODE_DEEPSLEEP && rtcNtpFail == 0);
  float vbat = readBatteryV();
  stage(7);
  bleCollectIfDue(false);   // BLEセンサ(保存間隔に達していれば)。送信より前に行い、最新の記録も一緒に送る
  // 溜まった記録は BLE_UPLOAD_CHUNK 件ずつ分けて送り、送れた分から「送信済み」にする。
  // 失敗したらそこで止め、残りは次の起床で送る。
  bool ok = false;
  const uint32_t upT0 = millis();
  for (;;)
  {
    String sensors = collectSensorsJson();
    stage(8);
    ok = sendReport(vbat, sensors);
    esp_task_wdt_reset();
    // v1.48: 送れなかったら(返事がない・サーバーの不調)、2秒待って1回だけやり直す。4xx(トークン違いなど)はやり直さない
    if (!ok && serverUrl.length() > 0 && (lastPostCode < 0 || lastPostCode >= 500))
    {
      delay(2000);
      esp_task_wdt_reset();
      if (netConnected() || (!useLan() && !useLte() && connectWifi(10000)))
      {
        ok = sendReport(vbat, sensors);
        if (ok && rtcNumRetryOk < 65000) rtcNumRetryOk++;
        esp_task_wdt_reset();
      }
      if (!ok) noteFail(netConnected() ? ("http:" + String(lastPostCode)) : String("wifi"));
    }
    else if (!ok && serverUrl.length() > 0) noteFail("http:" + String(lastPostCode));
    if (!ok || serverUrl.length() == 0) break;
    wcalMarkSent();
    bleMarkSent();
    if (!blePendingMore) break;
    if (millis() - upT0 > BLE_UPLOAD_MAX_MS) break;
  }
  stage(9);
  if (allowOta) maybeCheckOta(vbat);
  stage(10);
  return ok;
}

// ====================================================================
// 7b. HPX-CAM の写真の中継(v1.49、LTE-M のときだけ)
// ====================================================================
// HPX-CAM は管理用 Wi-Fi「HPX-Setup-xxxx」につないで、http://192.168.4.1/cam_upload.php へ写真を送る
// (送り方はサーバーへ直接送るときと同じ)。HPX-Core は写真をためずに、受け取りながら CatM でサーバーの
// cam_upload.php へそのまま流し(&core=<この Core の固有ID> を付ける)、サーバーの返事をそのまま HPX-CAM へ返す。
// 返事のヘッダー X-HPX-Relay で、HPX-Core の起きる間隔(分)と、起きてから中継を始めるまでの秒数を HPX-CAM へ伝える。

constexpr uint32_t RELAY_WAIT_MS = 45000;     // 中継を始めてから、だれもつないでこなければやめる
constexpr uint32_t RELAY_QUIET_MS = 12000;    // 1枚でも受けたあと、つないでいる HPX-CAM がいなくなってからやめるまで
constexpr uint32_t RELAY_MAX_MS = 180000;     // 中継する時間の上限(電池を守る)

bool relayWindowOpen = false;                 // 眠りの合間の中継の受付中
uint32_t relayLastReqMs = 0;
uint16_t relayCount = 0;                      // この受付で受けた数

// 中継の状態(raw の受け取り中に使う)
struct RelayState
{
  int begin = -100;     // lteHttpBegin の結果(0 = OK)
  bool bodyOk = true;
  int code = 0;         // サーバーの返事
  String reply;         // サーバーの返事の本文(HPX-CAM へそのまま返す)
  String date;
};
RelayState relaySt;

// 写真の送り先(送信先URLと同じフォルダの cam_upload.php)
String camUploadUrl()
{
  String u = postUrlFrom(serverUrl);
  const int q = u.indexOf('?');
  if (q >= 0) u = u.substring(0, q);
  if (u.length() == 0) return "";
  return u.substring(0, u.lastIndexOf('/') + 1) + "cam_upload.php";
}

static bool relaySinkString(const uint8_t* d, size_t n, int32_t total, void* ctx)
{
  (void)total;
  String* s = (String*)ctx;
  if (s->length() + n > 1024) return true;   // 返事は短いはず(長すぎる分は捨てる)
  s->concat((const char*)d, n);
  return true;
}

// 返事の JSON から数を1つ取り出す(見つからなければ false)
bool relayJsonInt(const String& j, const char* key, long& out)
{
  const String k = String("\"") + key + "\":";
  const int p = j.indexOf(k);
  if (p < 0) return false;
  out = j.substring(p + k.length()).toInt();
  return true;
}

// HPX-CAM の撮影の時間帯の中か(分からないときは中とみなす)。始めの区切りも含めるため 1時間前から
bool camHoursNow()
{
  if (rtcCamH0 < 0 || rtcCamH1 < 0 || rtcCamH1 <= rtcCamH0 || !timeValid()) return true;
  const time_t t = time(nullptr);
  struct tm tmv;
  localtime_r(&t, &tmv);
  return tmv.tm_hour >= rtcCamH0 && tmv.tm_hour <= rtcCamH1;
}

String relayInfoHeader()
{
  return "ci=" + String((unsigned)bleIntervalMin) + ",rd=" + String((unsigned)rtcRelayReadyS) + ",core=" + deviceUid;
}

// 受け取りながら送る(WebServer の raw)
void handleCamRelayRaw()
{
  HTTPRaw& raw = server.raw();
  esp_task_wdt_reset();
  relayLastReqMs = millis();
  if (raw.status == RAW_START)
  {
    relaySt = RelayState();
    if (!useLte() || !camRelayOn) { relaySt.begin = -20; return; }
    if (!lteUp) { relaySt.begin = -21; return; }
    const String base = camUploadUrl();
    if (base.length() == 0) { relaySt.begin = -22; return; }
    // HPX-CAM が付けてきた ?id=…&t=… をそのまま付け、中継した Core の固有ID を足す
    String q;
    for (int i = 0; i < server.args(); i++)
    {
      const String n = server.argName(i);
      if (n == "plain" || n == "core") continue;
      q += (q.length() ? "&" : "?") + n + "=" + urlEncodeArg(server.arg(i));
    }
    q += (q.length() ? "&" : "?") + String("core=") + deviceUid;
    String hdr = "Content-Type: " + (server.hasHeader("Content-Type") ? server.header("Content-Type") : String("image/jpeg")) + "\r\n";
    String auth = server.header("Authorization");
    if (auth.length() == 0 && serverToken.length() > 0) auth = "Bearer " + serverToken;   // HPX-CAM が付けてこなければ Core のトークン
    if (auth.length() > 0) hdr += "Authorization: " + auth + "\r\n";
    const int len = server.clientContentLength();
    Serial.printf("CAM relay: %d B -> %s\n", len, (base + q).c_str());
    relaySt.begin = lteHttpBegin("POST", base + q, hdr, len > 0 ? len : 0);
  }
  else if (raw.status == RAW_WRITE)
  {
    if (relaySt.begin == 0 && relaySt.bodyOk) relaySt.bodyOk = lteHttpBody(raw.buf, raw.currentSize);
  }
  else if (raw.status == RAW_END)
  {
    if (relaySt.begin != 0) return;
    if (!relaySt.bodyOk)
    {
      lteAt("AT+CACLOSE=0", 5000, nullptr, nullptr);
      relaySt.code = -4;
      return;
    }
    relaySt.code = lteHttpEnd(relaySinkString, &relaySt.reply, true, &relaySt.date);
  }
  else if (raw.status == RAW_ABORTED)
  {
    if (relaySt.begin == 0) lteAt("AT+CACLOSE=0", 5000, nullptr, nullptr);
    relaySt.begin = -23;
  }
}

// 受け取り終わったら、サーバーの返事を HPX-CAM へ返す
void handleCamRelayDone()
{
  relayLastReqMs = millis();
  relayCount++;
  server.sendHeader("X-HPX-Relay", relayInfoHeader());
  if (relaySt.begin != 0)
  {
    const char* why = relaySt.begin == -20 ? "relay off" : relaySt.begin == -21 ? "lte not connected" :
                      relaySt.begin == -22 ? "no server url" : relaySt.begin == -23 ? "aborted" : "lte open failed";
    if (relaySt.begin != -20) rtcRelayNg++;
    rtcRelayLastCode = (int16_t)relaySt.begin;
    server.send(relaySt.begin == -20 ? 404 : 503, "text/plain", String("HPX-Core relay: ") + why);
    return;
  }
  rtcRelayLastCode = (int16_t)relaySt.code;
  if (relaySt.code <= 0)
  {
    rtcRelayNg++;
    server.send(504, "text/plain", "HPX-Core relay: no answer from server (" + String(relaySt.code) + ")");
    return;
  }
  if (relaySt.code == 200)
  {
    rtcRelayOk++;
    if (timeValid()) rtcRelayLastT = (int64_t)time(nullptr);
    long h0, h1;
    if (relayJsonInt(relaySt.reply, "h0", h0) && relayJsonInt(relaySt.reply, "h1", h1) && h0 >= 0 && h0 <= 23 && h1 >= 1 && h1 <= 24)
    {
      rtcCamH0 = (int8_t)h0;
      rtcCamH1 = (int8_t)h1;
    }
  }
  else rtcRelayNg++;
  if (relaySt.date.length()) server.sendHeader("Date", relaySt.date);
  server.send(relaySt.code, relaySt.code == 200 ? "application/json" : "text/plain", relaySt.reply);
}

// HPX-CAM の時計合わせ用: この Core の時刻(UNIX 秒)を返す
void handleCamTime()
{
  relayLastReqMs = millis();
  server.sendHeader("X-HPX-Relay", relayInfoHeader());
  server.sendHeader("Cache-Control", "no-store");
  server.send(timeValid() ? 200 : 503, "text/plain", String((unsigned long)(timeValid() ? time(nullptr) : 0)));
}

String urlEncodeArg(const String& s)
{
  static const char* hex = "0123456789ABCDEF";
  String o;
  for (size_t i = 0; i < s.length(); i++)
  {
    const uint8_t c = (uint8_t)s[i];
    if (isalnum(c) || c == '-' || c == '_' || c == '.' || c == '~') o += (char)c;
    else { o += '%'; o += hex[c >> 4]; o += hex[c & 15]; }
  }
  return o;
}

void addCamRelayRoutes()
{
  server.on("/cam_upload.php", HTTP_POST, handleCamRelayDone, handleCamRelayRaw);
  server.on("/hpxtime", HTTP_GET, handleCamTime);
}

// 眠りの合間(LTE-M でサーバーへ送ったあと)に、少しのあいだ HPX-CAM の写真を受け付ける
void camRelayWindow()
{
  if (!useLte() || !camRelayOn || !lteUp) return;
  if (!camHoursNow())
  {
    Serial.println("CAM relay: outside camera hours");
    return;
  }
  esp_task_wdt_reset();
  startLanAp(true);   // 管理用 Wi-Fi と同じ名前・パスワード(HPX-CAM はこれにつなぐ)
  if (!lanApStarted) return;
  rtcRelayReadyS = (uint16_t)(millis() / 1000);
  static const char* hdrKeys[] = {"Content-Type"};
  server.collectHeaders(hdrKeys, 1);
  addCamRelayRoutes();
  server.onNotFound([]() { server.send(404, "text/plain", "Not Found"); });
  server.begin();
  relayWindowOpen = true;
  relayCount = 0;
  const uint32_t t0 = millis();
  relayLastReqMs = t0;
  uint32_t lastStaMs = t0;
  Serial.printf("CAM relay: open (%lu s after wake)\n", (unsigned long)rtcRelayReadyS);
  for (;;)
  {
    esp_task_wdt_reset();
    dnsServer.processNextRequest();
    server.handleClient();
    const uint32_t now = millis();
    if (WiFi.softAPgetStationNum() > 0) lastStaMs = now;
    if (now - t0 > RELAY_MAX_MS) break;
    if (relayCount == 0 && WiFi.softAPgetStationNum() == 0 && now - t0 > RELAY_WAIT_MS) break;
    if (relayCount > 0 && now - lastStaMs > RELAY_QUIET_MS && now - relayLastReqMs > RELAY_QUIET_MS) break;
    delay(2);
  }
  relayWindowOpen = false;
  Serial.printf("CAM relay: close (%u requests, %lu s)\n", (unsigned)relayCount, (unsigned long)((millis() - t0) / 1000));
  server.stop();
  dnsServer.stop();
  WiFi.softAPdisconnect(true);
  lanApStarted = false;
}

// ====================================================================
// 8. スリープ
// ====================================================================

// 次の計測時刻までのスリープ秒数(起きていた時間を差し引く)
uint32_t normalSleepSec()
{
  uint32_t full = cycleSec();
  uint32_t awake = millis() / 1000 + 1;
  uint32_t s = (full > awake + 10) ? (full - awake) : 10;
  if (bleAlignedNow()) s = secToNextBoundary();   // 次の時計の区切り(毎時00分・30分など)まで眠る
  return s;
}

void goToSleep(uint32_t sec)
{
  if (sec < 10) sec = 10;
  Serial.printf("SLEEP %lu s (awake %lu ms)\n", (unsigned long)sec, (unsigned long)millis());
  Serial.flush();
  netOff();
  if (useLte())   // 眠っている間も CatM の 5V を切ったままにする
  {
    gpio_hold_en((gpio_num_t)LTE_PWR_PIN);
    gpio_deep_sleep_hold_en();
  }
  esp_sleep_enable_timer_wakeup((uint64_t)sec * 1000000ULL);
  esp_deep_sleep_start();
}

// スリープ復帰時の動作: 計測して送信し、すぐ眠る(管理画面は出さない)
void measureOnlyBoot()
{
  float vbat = readBatteryV();
  if (!isnan(vbat) && vbat < BATT_CRIT_V)
  {
    Serial.println("Battery critical. Skipping.");
    goToSleep(BATT_CRIT_SLEEP_S);
  }

  // 通信できない状態が続いているときは、BLEの記録だけ毎回取り、ネットへの接続は4回に1回に間引く(電池節約)
  const bool skipWifi = rtcFailStreak >= 6 && (rtcBootCount % 4) != 0;
  // LTE-M は、CatM の電源を入れる前に BLE センサを受け取っておく(CatM を動かす時間を短くして電池を節約)
  if (useLte()) bleCollectIfDue(false);
  bool ok = skipWifi ? false : connectNet(WIFI_MEASURE_TIMEOUT_MS);
  // v1.48: Wi-Fi につながらなかったら、いったん切って、親機の指定なしでもう1回だけつなぐ
  if (!ok && !skipWifi && netType == NET_WIFI)
  {
    WiFi.disconnect(true);
    WiFi.mode(WIFI_OFF);
    rtcChanValid = false;
    delay(1000);
    esp_task_wdt_reset();
    ok = connectWifi(10000);
    if (ok && rtcNumRetryOk < 65000) rtcNumRetryOk++;
  }
  if (!ok && !skipWifi) noteFail(netType == NET_WIFI ? "wifi" : (useLan() ? "lan" : "lte"));
  if (ok)
  {
    ok = runCycle(allowOtaNow());
    markValid();  // ネットに繋がったので新ファームは正常とみなす
    if (useLte()) camRelayWindow();   // v1.49: HPX-CAM の写真を中継する(動作設定でオンのとき)
  }
  else
  {
    lastReportText = skipWifi ? (netName() + "接続を間引き中(通信できない状態が続いています)") : (netName() + "接続失敗");
    Serial.println(skipWifi ? "Network skipped (offline streak)." : "Network connect failed.");
    netOff();
    bleCollectIfDue(false);   // つながらなくても温湿度計の記録は取って溜めておく(次につながったときにまとめて送る)
  }

  if (ok)
  {
    rtcFailStreak = 0;
  }
  else if (rtcFailStreak < 250)
  {
    rtcFailStreak++;
  }
  rtcCrashCount = 0;
  goToSleep(normalSleepSec());
}

// ====================================================================
// 9. 設定用AP(キャプティブポータル)
// ====================================================================

// fallback=true: Wi-Fi設定はあるが接続できなかったとき
void startConfigAP(bool fallback)
{
  Serial.println(fallback ? "Network connection failed. Starting fallback SoftAP..."
                          : "No saved network. Starting configuration SoftAP...");

  apMode = true;
  apFallback = fallback;
  apLastBusyMs = millis();

  if (mdnsStarted)
  {
    MDNS.end();
    mdnsStarted = false;
  }

  WiFi.disconnect(true);
  delay(100);
  WiFi.mode(WIFI_AP);
  delay(100);
  ensureApPass();

  String apSsid = "HPX-Setup-" + deviceUid.substring(8);
  bool apStarted = WiFi.softAP(apSsid.c_str(), apPass.c_str());

  if (apStarted)
  {
    Serial.println("Config AP started");
    Serial.println("AP SSID     = " + apSsid);
    Serial.println("AP PASSWORD = " + apPass);
    Serial.print("AP IP       = ");
    Serial.println(WiFi.softAPIP());
  }
  else
  {
    Serial.println("Config AP start failed");
  }

  dnsServer.start(53, "*", WiFi.softAPIP());

  server.on("/", HTTP_GET, handleSetupPage);
  server.on("/save", HTTP_POST, handleSetupSave);
  server.on("/result", HTTP_GET, handleTrialResult);
  server.on("/finish", HTTP_POST, handleTrialFinish);
  server.on("/cfg", HTTP_GET, handleCfgPage);   // v1.43: 設定ファイルの読み込み(引っ越し)
  server.on("/cfgimport", HTTP_POST, handleCfgImport, handleCfgUpload);
  server.onNotFound(handleCaptive);
  server.begin();
  Serial.println("WebServer started (setup)");
}

void apLoop()
{
  dnsServer.processNextRequest();
  server.handleClient();
  const uint32_t now = millis();  // handleClient() の後に取得する

  if (WiFi.softAPgetStationNum() > 0) apLastBusyMs = now;
  trialLoop(now);

  uint32_t timeout = apFallback ? AP_FALLBACK_TIMEOUT_MS : AP_SETUP_TIMEOUT_MS;
  if (now - apLastBusyMs > timeout)
  {
    if (powerMode == MODE_DEEPSLEEP)
    {
      goToSleep(apFallback ? normalSleepSec() : AP_SETUP_SLEEP_S);
    }
    else if (apFallback || trialState == TRIAL_OK)
    {
      ESP.restart();  // 保存済みの Wi-Fi へ(もう一度)つなぎに行く
    }
    else
    {
      apLastBusyMs = now;  // 未設定の常時稼働機は待ち続ける
    }
  }
}

// ====================================================================
// 10. Webページ共通
// ====================================================================

// v1.28: 管理画面の見た目(スマートフォンで押しやすく・読みやすく)。
// 文字列は flash に置かれるので IRAM は使わない。
// .go = 決定ボタン(保存など)。input type=submit も同じ見た目にする
static const char PAGE_CSS[] =
  "<style>"
  "body{font-size:18px;line-height:1.6;margin:12px;"
  "font-family:'Hiragino Kaku Gothic ProN',Meiryo,'Yu Gothic',sans-serif}"
  "h1{font-size:1.5em}"
  "input,select,button{font-size:1em;max-width:100%;box-sizing:border-box}"
  "input[type=text],input[type=password],input[type=number],select{padding:8px;min-height:44px}"
  "button{padding:10px 16px;min-height:44px;margin:4px 0;border-radius:8px}"
  "input[type=submit],.go{display:block;width:100%;max-width:26em;padding:16px;margin:12px 0;"
  "font-size:1.25em;font-weight:bold;color:#fff;background:#2e7d32;border:0;border-radius:10px}"
  "input[type=radio],input[type=checkbox]{width:1.4em;height:1.4em;vertical-align:middle}"
  "a{display:inline-block;padding:6px 0}"
  "label{display:inline-block}td{vertical-align:middle}"
  "</style>";

String pageHead(const String& title)
{
  String h;
  h += "<!DOCTYPE html><html lang='ja'><head>";
  h += "<meta charset='UTF-8'>";
  h += "<meta name='viewport' content='width=device-width, initial-scale=1.0'>";
  h += PAGE_CSS;
  h += "<title>" + title + "</title></head><body>";
  return h;
}

void sendHtml(const String& body)
{
  const uint32_t t0 = millis();
  server.send(200, "text/html; charset=utf-8", body);
  if (lanApStarted)   // v1.36 診断: 画面を送り終えるまでの時間
    Serial.printf("HTTP sent %u bytes in %lu ms\n", (unsigned)body.length(), (unsigned long)(millis() - t0));
}

void sendText(int code, const String& msg)
{
  server.send(code, "text/plain; charset=utf-8", msg);
}

void redirectTo(const char* path)
{
  server.sendHeader("Location", path, true);
  server.send(303, "text/plain", "");
}

// v1.36: 画面のログイン(クッキー)。iPhone は管理用 Wi-Fi「HPX-Setup-xxxx」から開くと、
// ブラウザのパスワードの窓(BASIC 認証)を出さず、画面が真っ白・読み込み中のままになった(TARO 2026-11-23 実機)。
// そこで、管理用 Wi-Fi から来たときは、ふつうの入力欄のログイン画面を出す。合言葉は再起動で消える
String loginToken;

bool viaAdminAp()
{
  return lanApStarted && server.client().localIP() == WiFi.softAPIP();
}

bool loginCookieOk()
{
  if (loginToken.length() == 0 || !server.hasHeader("Cookie")) return false;
  return server.header("Cookie").indexOf("hpxs=" + loginToken) >= 0;
}

// ログインのあと戻る先(このサイトの中の / で始まる道だけ)
String loginNextPath()
{
  String n = server.arg("next");
  if (!n.startsWith("/") || n.startsWith("//") || n.indexOf('\'') >= 0 || n.indexOf('<') >= 0 || n.indexOf('"') >= 0) n = "/";
  return n;
}

void handleLoginPage()
{
  touch();
  const bool bad = server.hasArg("bad");
  String h = pageHead("ログイン");
  h += "<h1>HPX-Core 管理画面</h1>";
  if (bad) h += "<p style='color:#c00'><b>パスワードがちがいます。</b></p>";
  h += "<p>機器ID: <b>" + htmlEscape(deviceID) + "</b></p>";
  h += "<form action='/login' method='POST'>";
  h += "<input type='hidden' name='next' value='" + htmlEscape(loginNextPath()) + "'>";
  h += "<label for='pw'>管理画面のパスワード</label><br>";
  h += "<input type='password' id='pw' name='pw' maxlength='32' autofocus required><br>";
  h += "<input type='submit' value='ログイン'></form></body></html>";
  sendHtml(h);
}

void handleLoginPost()
{
  touch();
  const String next = loginNextPath();
  if (adminPass.length() > 0 && server.arg("pw") != adminPass)
  {
    Serial.println("HTTP login failed");
    delay(1000);   // 総当たりを遅くする
    server.sendHeader("Location", "/login?bad=1&next=" + next, true);
    server.send(303, "text/plain", "");
    return;
  }
  if (loginToken.length() == 0)
  {
    char buf[33];
    snprintf(buf, sizeof(buf), "%08lx%08lx%08lx%08lx", (unsigned long)esp_random(), (unsigned long)esp_random(),
             (unsigned long)esp_random(), (unsigned long)esp_random());
    loginToken = buf;
  }
  Serial.println("HTTP login ok");
  server.sendHeader("Set-Cookie", "hpxs=" + loginToken + "; Path=/; HttpOnly; SameSite=Lax");
  server.sendHeader("Location", next, true);
  server.send(303, "text/plain", "");
}

// 管理画面の認証。管理パスワード未設定(v1.01からの移行直後)は通す。
bool requireAuth()
{
  touch();
  if (adminPass.length() == 0) return true;
  if (loginCookieOk()) return true;
  if (server.authenticate("admin", adminPass.c_str())) return true;
  if (viaAdminAp())   // v1.36: 管理用 Wi-Fi からは入力欄のログイン画面へ
  {
    String next = server.uri();
    if (server.method() != HTTP_GET) next = "/";
    server.sendHeader("Location", "/login?next=" + next, true);
    server.send(303, "text/plain", "");
    return false;
  }
  server.requestAuthentication(BASIC_AUTH, "HPX");
  return false;
}

String modeSelectHtml(uint8_t current)
{
  String h;
  h += "<select name='mode'>";
  h += "<option value='1'";
  if (current == MODE_DEEPSLEEP) h += " selected";
  h += ">ディープスリープ(バッテリー)</option>";
  h += "<option value='0'";
  if (current == MODE_ALWAYS_ON) h += " selected";
  h += ">常時稼働(商用電源)</option>";
  h += "</select>";
  return h;
}

// ====================================================================
// 11. 初回Wi-Fi設定(設定用AP)
// ====================================================================

String netSelectHtml(uint8_t current)
{
  String h;
  h += "<label><input type='radio' name='net' value='0'";
  if (current == NET_WIFI) h += " checked";
  h += "> Wi-Fi</label> &nbsp; ";
  h += "<label><input type='radio' name='net' value='1'";
  if (current == NET_LAN) h += " checked";
  h += "> 有線LAN(W5500)</label> &nbsp; ";
  h += "<label><input type='radio' name='net' value='2'";
  if (current == NET_LTE) h += " checked";
  h += "> LTE-M(M5Stamp CatM)</label>";
  return h;
}

void handleSetupPage()
{
  touch();
  // 試しの接続中・接続できたあとは、結果の画面を出す(スマートフォンがつなぎ直して 192.168.4.1 を開いたとき用)
  if ((trialState == TRIAL_CONNECTING || trialState == TRIAL_OK) && !server.hasArg("edit"))
  {
    handleTrialResult();
    return;
  }
  String h = pageHead("ネットワーク設定");
  h += "<h1>ネットワーク設定</h1>";
  if (trialState == TRIAL_FAIL)
  {
    h += "<p style='color:#c00'><b>Wi-Fi「" + htmlEscape(trialSsid) + "」につながりませんでした。</b><br>";
    h += "SSID(Wi-Fiの名前)とWi-Fiパスワードを確かめて、もう一度保存してください。";
    h += "ルーターが近くにあるか、2.4GHz の Wi-Fi か(ESP32 は 5GHz につなげません)も確かめてください。</p>";
  }
  h += "<p>機器ID: <b>" + htmlEscape(deviceID) + "</b></p>";
  h += "<form action='/save' method='POST'>";
  h += "<label>接続方法</label><br>" + netSelectHtml(netType) + "<br>";
  h += "<small>有線LAN・LTE-M を選んだときは、SSID と Wi-Fiパスワードは空欄でかまいません。";
  h += "LTE-M の APN は、初めは SORACOM になっています(ほかの SIM のときは、あとで動作設定で変えます)。</small><br><br>";
  h += "<label for='ssid'>SSID (LTEルーターなど)</label><br>";
  h += "<input type='text' id='ssid' name='ssid' maxlength='32' value='" + htmlEscape(cfgSsid) + "'><br><br>";
  h += "<label for='password'>Wi-Fiパスワード</label><br>";
  h += "<input type='password' id='password' name='password' maxlength='63'><br><br>";
  h += "<label for='adminpw'>管理画面のパスワード(6〜32文字。ユーザー名は admin)</label><br>";
  h += "<input type='password' id='adminpw' name='adminpw' maxlength='32'";
  if (adminPass.length() == 0) h += " required";
  h += "><br>";
  if (adminPass.length() > 0) h += "<small>変更しない場合は空欄のまま</small><br>";
  h += "<br><label>動作モード</label><br>" + modeSelectHtml(powerMode) + "<br><br>";
  h += "<input type='submit' value='保存'>";
  h += "</form>";
  if (adminPass.length() == 0)   // v1.43: まだ何も設定していない機器は、古い HPX-Core の設定ファイルを読み込める
    h += "<p><a href='/cfg'>古い HPX-Core から引っ越すときは、設定ファイルを読み込む</a></p>";
  h += "</body></html>";
  sendHtml(h);
}

void handleSetupSave()
{
  touch();
  Serial.println("SAVE WIFI CALLED");

  String ssid = server.arg("ssid");
  String pass = server.arg("password");
  String apw = server.arg("adminpw");
  ssid.trim();
  const uint8_t net = netFromArg(server.arg("net"));

  if (ssid.length() > 32 || (net == NET_WIFI && ssid.length() == 0))
  {
    sendText(400, "SSIDは1〜32文字で入力してください。");
    return;
  }
  if (pass.length() != 0 && (pass.length() < 8 || pass.length() > 63))
  {
    sendText(400, "Wi-Fiパスワードは8〜63文字(または空欄)にしてください。");
    return;
  }
  if (adminPass.length() == 0 && apw.length() == 0)
  {
    sendText(400, "管理画面のパスワードを入力してください。");
    return;
  }
  if (apw.length() != 0 && (apw.length() < 6 || apw.length() > 32))
  {
    sendText(400, "管理画面のパスワードは6〜32文字にしてください。");
    return;
  }

  uint8_t mode = (server.arg("mode").toInt() == MODE_ALWAYS_ON) ? MODE_ALWAYS_ON : MODE_DEEPSLEEP;

  Serial.print("SSID = ");
  Serial.println(ssid);
  Serial.print("Password length = ");
  Serial.println(pass.length());

  preferences.begin("wifi-config", false);
  preferences.putUChar("net", net);
  if (ssid.length() > 0)   // 有線LANで SSID が空欄なら、前の Wi-Fi の設定は残す
  {
    preferences.putString("ssid", ssid);
    preferences.putString("password", pass);
  }
  if (apw.length() > 0) preferences.putString("adminpw", apw);
  preferences.putUChar("mode", mode);
  preferences.end();

  // 画面の入力欄に今の値を出すため、メモリ上の値も更新する
  netType = net;
  if (ssid.length() > 0) { cfgSsid = ssid; cfgPass = pass; }
  if (apw.length() > 0) adminPass = apw;
  powerMode = mode;

  if (net == NET_LAN || net == NET_LTE)
  {
    String h = pageHead("ネットワーク設定保存");
    h += "<h1>設定を保存しました</h1>";
    h += "<p>HPX機器を再起動します。</p>";
    if (net == NET_LAN)
    {
      h += "<p>接続方法：有線LAN</p>";
      h += "<p>LANケーブルで LTE ルーターにつないでおいてください。</p>";
    }
    else
    {
      h += "<p>接続方法：LTE-M</p>";
      h += "<p>M5Stamp CatM に SIM を差し、アンテナをつないでおいてください。</p>";
    }
    h += "<p>再起動後も、この Wi-Fi「HPX-Setup-" + deviceUid.substring(8) + "」は管理画面用に出たままです。";
    h += "約30秒後に、もう一度この Wi-Fi につなぎ、<a href='http://192.168.4.1/'>http://192.168.4.1/</a> を開いてください。</p>";
    h += "</body></html>";
    sendHtml(h);
    delay(1500);
    ESP.restart();
    return;
  }

  // Wi-Fi: すぐには切り替えず、設定用Wi-Fiを出したまま試しにつなぐ(v1.21)
  startTrial(ssid, pass);
  server.sendHeader("Location", "/result", true);
  server.send(303, "text/plain", "");
}

// 設定用Wi-Fiを出したまま、保存した Wi-Fi に試しにつなぐ
void startTrial(const String& ssid, const String& pass)
{
  Serial.println("Trial connect: " + ssid);
  trialSsid = ssid;
  trialIp = "";
  trialState = TRIAL_CONNECTING;
  trialStartMs = millis();
  WiFi.disconnect(false);   // 前の試しを止める(設定用Wi-Fiは止めない)
  WiFi.setHostname(deviceID.c_str());
  WiFi.mode(WIFI_AP_STA);
  WiFi.begin(ssid.c_str(), pass.c_str());
}

// apLoop から呼ぶ。試しの接続の結果を見る
void trialLoop(uint32_t now)
{
  if (trialState != TRIAL_CONNECTING) return;
  if (WiFi.status() == WL_CONNECTED)
  {
    trialIp = WiFi.localIP().toString();
    trialState = TRIAL_OK;
    Serial.println("Trial OK. IP = " + trialIp + " / http://" + mdnsHost + ".local/");
  }
  else if (now - trialStartMs > TRIAL_TIMEOUT_MS)
  {
    trialState = TRIAL_FAIL;
    Serial.println("Trial failed.");
    WiFi.disconnect(false);
    WiFi.mode(WIFI_AP);   // つなぎに行くのをやめる(設定用Wi-Fiが安定するように)
  }
}

// 試しの接続の結果。つながったら、切り替えたあとの管理画面のURLを出し、OKを押したら切り替える
void handleTrialResult()
{
  touch();
  if (trialState == TRIAL_NONE || trialState == TRIAL_FAIL)
  {
    redirectTo("/");
    return;
  }
  const String apName = "HPX-Setup-" + deviceUid.substring(8);
  String h;
  if (trialState == TRIAL_CONNECTING)
  {
    h += "<!DOCTYPE html><html lang='ja'><head><meta charset='UTF-8'>";
    h += "<meta name='viewport' content='width=device-width, initial-scale=1.0'>";
    h += "<meta http-equiv='refresh' content='3;url=/result'>";
    h += PAGE_CSS;
    h += "<title>接続を確かめています</title></head><body>";
    h += "<h1>Wi-Fi「" + htmlEscape(trialSsid) + "」につないでいます…</h1>";
    h += "<p>まだ切り替えていません。つながるか確かめているところです(最大" + String(TRIAL_TIMEOUT_MS / 1000) + "秒)。この画面は自動で変わります。</p>";
    h += "<p><small>途中でスマートフォンの Wi-Fi が切れたときは、もう一度「" + apName + "」につなぎ、";
    h += "<a href='http://192.168.4.1/'>http://192.168.4.1/</a> を開いてください。</small></p>";
    h += "</body></html>";
    sendHtml(h);
    return;
  }

  // TRIAL_OK
  const String ipUrl = "http://" + trialIp + "/";
  const String nameUrl = "http://" + mdnsHost + ".local/";
  h = pageHead("管理画面のURL");
  h += "<h1>Wi-Fi「" + htmlEscape(trialSsid) + "」につながりました</h1>";
  h += "<p><b>まだ切り替えていません。</b>切り替えたあとは、HPX-Core の管理画面を次のURLで開きます。";
  h += "<b>スクリーンショットを撮るか、メモしてください。</b></p>";
  h += "<p style='font-size:1.4em;border:2px solid #333;padding:8px'><b>" + htmlEscape(ipUrl) + "</b></p>";
  h += "<p>名前でも開けます: <b>" + htmlEscape(nameUrl) + "</b><br>";
  h += "<small>(iPhone・Mac・Windows 向け。Android では開けないことがあります)</small></p>";
  h += "<p>開くときは、スマートフォンやPCを <b>HPX-Core と同じ Wi-Fi「" + htmlEscape(trialSsid) + "」</b>につないでください。";
  h += "ユーザー名は admin、パスワードはさきほど決めた管理画面のパスワードです。</p>";
  h += "<p><small>IPアドレスはルーターの都合で変わることがあります。開けなくなったら、ルーターの接続機器一覧で「";
  h += htmlEscape(deviceID) + "」を探してください。HPX-note に登録したあとは、センサページの「管理画面を開く」ボタンからも開けます。</small></p>";
  h += "<form action='/finish' method='POST'>";
  h += "<p><label><input type='checkbox' name='noted' value='1' required> 管理画面のURLを控えました</label></p>";
  h += "<button type='submit' class='go'>OK(Wi-Fiを切り替える)</button></form>";
  h += "<p><a href='/?edit=1'>設定をやり直す</a></p>";
  h += "</body></html>";
  sendHtml(h);
}

// 「OK」を押したら再起動して、保存した Wi-Fi で動き始める
void handleTrialFinish()
{
  touch();
  if (trialState != TRIAL_OK || !server.hasArg("noted"))
  {
    redirectTo("/");
    return;
  }
  String h = pageHead("切り替えます");
  h += "<h1>切り替えます</h1>";
  h += "<p>HPX-Core を再起動して、Wi-Fi「" + htmlEscape(trialSsid) + "」で動き始めます。</p>";
  h += "<p>スマートフォンやPCを「" + htmlEscape(trialSsid) + "」に戻し、約30秒後に ";
  h += "<a href='http://" + htmlEscape(trialIp) + "/'>http://" + htmlEscape(trialIp) + "/</a> を開いてください。</p>";
  h += "</body></html>";
  sendHtml(h);
  delay(1500);
  ESP.restart();
}

// 設定画面以外のURL(OSの接続確認など)は設定画面へ誘導する
void handleCaptive()
{
  touch();
  server.sendHeader("Location", "http://" + WiFi.softAPIP().toString() + "/", true);
  server.send(302, "text/plain", "");
}

// ====================================================================
// 12. メイン管理画面
// ====================================================================

extern int lteRssi;

void handleMainPage()
{
  if (!requireAuth()) return;

  String h = pageHead("HPX管理画面");
  h += "<h1>HPX管理画面</h1>";

  if (adminPass.length() == 0)
  {
    h += "<p style='color:red;'><b>管理パスワードが未設定です。";
    h += "<a href='/settings'>設定</a>から必ず設定してください。</b></p>";
  }

  h += netTroubleHtml();   // v1.36: 有線LAN・LTE-M でつながっていないときの理由
  h += "<p><b>機器ID : " + htmlEscape(deviceID) + "</b></p>";
  h += "<p>固有ID(MAC) : " + deviceUid + "</p>";
  h += "<p><b>Firmware Version: " + String(FW_VERSION) + "</b></p>";
  h += "<p>前回の起動のきっかけ: " + String(timerWake ? "timer" : resetReasonStr()) + "<br><small>poweron=電源オン・RST(EN)ボタン、brownout=電圧が下がって再起動(電源が弱い)、panic=止まって再起動(電圧のゆれなど)、task_wdt=どこかで60秒以上止まって再起動、sw=ソフトの再起動</small></p>";
  if (lastStage != 0) h += "<p>前回の起動で最後にしていたこと: " + String(stageText(lastStage)) + "</p>";   // 電源オン・RST のあとは記録が消えるので出ない(止まって再起動したときだけ出る)
  if (useLte())
  {
    h += "<p>LTE-M: " + String(lteUp ? "つながっています" : "つながっていません");
    if (lteRssi != 0) h += "、電波の強さ " + String(lteRssi) + " dBm";
    h += "</p>";
    if (camRelayOn)   // v1.49
    {
      h += "<p>HPX-CAM の中継: オン (Wi-Fi「HPX-Setup-" + deviceUid.substring(8) + "」、送り先 " + htmlEscape(camUploadUrl()) + ")<br>";
      h += "中継できた写真 " + String((unsigned)rtcRelayOk) + " 枚、できなかった " + String((unsigned)rtcRelayNg) + " 枚 (電源を入れてから)";
      if (rtcRelayLastT > 0)
      {
        char tb[24];
        const time_t lt = (time_t)rtcRelayLastT;
        struct tm tmv;
        localtime_r(&lt, &tmv);
        snprintf(tb, sizeof(tb), "%02d/%02d %02d:%02d", tmv.tm_mon + 1, tmv.tm_mday, tmv.tm_hour, tmv.tm_min);   // strftime は IRAM を使うので使わない
        h += "、最後に中継できた時刻 " + String(tb);
      }
      if (rtcRelayLastCode != 0) h += "、最後の結果 " + String((int)rtcRelayLastCode);
      if (rtcCamH0 >= 0) h += "<br>HPX-CAM の撮影の時間帯 " + String((int)rtcCamH0) + "時〜" + String((int)rtcCamH1) + "時 (この外では中継しません)";
      h += "</p>";
    }
  }

  if (powerMode == MODE_DEEPSLEEP)
  {
    h += "<p>動作モード: ディープスリープ(バッテリー)、" + String(bleIntervalMin) + "分ごとに記録・送信</p>";
  }
  else
  {
    h += "<p>動作モード: 常時稼働(商用電源)、" + String(bleIntervalMin) + "分ごとに記録・送信</p>";
  }

  h += "<p>現在時刻: " + nowText() + "</p>";
  if (useLan())
  {
    h += "<p>接続方法: 有線LAN ";
    if (netConnected()) h += "(接続中、" + String((unsigned)ETH.linkSpeed()) + " Mbps)</p>";
    else if (ethStarted && ETH.linkUp()) h += "(ケーブルはつながっていますが、IPアドレスをもらえていません)</p>";
    else h += "(<span style='color:red'>LANケーブルがつながっていません</span>)</p>";
    h += "<p>IP: " + ETH.localIP().toString() + "</p>";
    if (lanApStarted) h += "<p>管理用Wi-Fi: 出しています(このWi-Fiにつないで http://" + WiFi.softAPIP().toString() + "/ を開く)</p>";
    if (lanApStarted) h += "<details><summary>管理用Wi-Fiの診断</summary><pre style='font-size:14px;white-space:pre-wrap'>" + htmlEscape(netifDiagText()) + "</pre></details>";
  }
  else
  {
    h += "<p>接続方法: Wi-Fi</p>";
    h += "<p>信号受信強度: " + String((int)WiFi.RSSI());
    h += " dBm（不安定 -75以下、実用レベル -75～-66、良好 -65以上）</p>";
    h += "<p>SSID: " + htmlEscape(WiFi.SSID()) + "</p>";
    h += "<p>IP: " + WiFi.localIP().toString() + "</p>";
  }

  float v = readBatteryV();
  if (vsolOn)
  {
    if (isnan(v)) h += "<p>HPX-Solar: つながっていません（USB-C の線を確かめてください）</p>";
    else h += "<p>HPX-Solar: 電池 " + String(v, 2) + " V ／ パネル " + String(vchkReadRaw(SOLAR_PV_PIN, SOLAR_PV_RATIO), 2) + " V</p>";
  }
  else if (batAaBoard)   // v1.47: 電池版
  {
    if (isnan(v)) h += "<p>電池電圧: 測れていません(" + String(batAaBoard == 1 ? "FireBeetle を選んでいます" : "Olimex を選んでいます。基板の裏の PWR_SENS_E1 をはんだでつないでください") + ")</p>";
    else if (batAaBoard == 2 && vchkLastOver) h += "<p>電池電圧: 4.5 V 以上</p>";
    else h += "<p>電池電圧: " + String(v, 2) + " V</p>";
  }
  else if (!isnan(v)) h += "<p>電池電圧: " + String(v, 2) + " V</p>";
  if (vchkOn)
  {
    const float vb = vchkBattV(), vp = vchkPvV();
    h += "<p>バッテリー電圧: " + vchkText(vb, vchkBattOver) + " ／ パネル電圧: " + vchkText(vp, vchkPvOver);
    h += " <small>(<a href='/settings'>動作設定</a>でテスターの値に合わせられます)</small></p>";
  }

  h += "<p>最後の送信: " + htmlEscape(lastReportText) + "</p>";
  h += "<p>BLEセンサ: " + htmlEscape(bleStatusText) + "</p>";
  h += bleKeepHtml();
  {
    String ot;
    if (otaUrl.length() == 0) ot = otaOffReason();
    else if (!timeValid()) ot = "<span style='color:red'>時刻が合っていないので確認できません(時刻合わせ NTP を待っています)</span>";
    else
    {
      ot = htmlEscape(otaCheckText);
      if (rtcLastOta != 0)
      {
        const uint32_t iv = (powerMode == MODE_DEEPSLEEP) ? OTA_INTERVAL_BATT_S : OTA_INTERVAL_MAINS_S;
        const long left = (long)((time_t)rtcLastOta + (time_t)iv - time(nullptr));
        if (left > 0) ot += "、次の自動確認は約 " + String((left + 59) / 60) + " 分後";
      }
    }
    h += "<p>自動更新の確認: " + ot + "</p>";
  }

  h += "<p>管理画面: ";
  if (mdnsStarted)
  {
    String mdnsUrl = "http://" + mdnsHost + ".local/";
    h += "<a href='" + mdnsUrl + "'>" + mdnsUrl + "</a>";
  }
  else
  {
    h += "mDNS起動失敗";
  }
  h += "</p>";

  if (apPass.length() >= 8)
  {
    h += "<p>設定用Wi-Fi: HPX-Setup-" + deviceUid.substring(8) + " / パスワード " + htmlEscape(apPass) + "</p>";
  }

  h += "<form action='/runnow' method='POST' style='display:inline'>";
  h += "<button type='submit'>今すぐ計測してサーバーへ送信</button></form> ";
  h += "<form action='/otanow' method='POST' style='display:inline'>";
  h += "<button type='submit'>今すぐ更新を確認</button></form> ";
  if (powerMode == MODE_DEEPSLEEP)
  {
    h += "<form action='/sleepnow' method='POST' style='display:inline'>";
    h += "<button type='submit'>保守を終了してスリープ</button></form>";
    h += "<p><small>操作がなければ約10分で自動的にスリープに戻ります。</small></p>";
  }

  h += "<p><a href='/settings'>動作設定(モード・保存間隔・送信先・パスワード)</a></p>";
  h += "<p><a href='/blesensors'>センサの登録</a> / <a href='/blelog'>BLEセンサの記録</a> / <a href='/wcal'>重量センサの較正</a></p>";
  h += "<p><a href='/deviceid'>機器ID変更</a></p>";
  h += "<p><a href='/cfg'>設定の書き出し・読み込み(HPX-Core の引っ越し・控え)</a></p>";
  h += "<p><a href='/update'>ファームウェア更新</a></p>";
  h += "<p><a href='/wifi-reset'>ネットワーク再設定(Wi-Fi・有線LAN)</a></p>";
  h += "<p><a href='/factory-reset-page'>工場出荷状態へ戻す</a></p>";
  h += "</body></html>";
  sendHtml(h);
}

void handleRunNow()
{
  if (!requireAuth()) return;
  // 保存間隔の区切りを待たずに、今すぐセンサを受信して記録してから送る(runCycle の中の受信は区切り待ちになるのでここで先に取る)
  bleCollectIfDue(true);
  runCycle(false);
  redirectTo("/");
}

// v1.38: 今すぐ更新を確認(マニフェストを読み、新しい版があれば画面を返してから loop で更新する)
void handleOtaCheckNow()
{
  if (!requireAuth()) return;
  touch();
  String h = pageHead("更新の確認");
  h += "<h1>今すぐ更新を確認</h1>";
  int build = 0;
  String binUrl;
  const float vbat = readBatteryV();
  if (otaUrl.length() == 0)
  {
    h += "<p>確認できません: " + otaOffReason() + "</p>";
    h += "<p><a href='/settings'>動作設定へ</a></p>";
  }
  else if (otaBusy || otaNowPending)
  {
    h += "<p>いま更新しています。終わると自動で再起動します。</p>";
  }
  else if (!netConnected())
  {
    h += "<p>ネットにつながっていないので、確認できません。</p>";
  }
  else if (!isnan(vbat) && vbat < BATT_OTA_MIN_NOW)
  {
    h += "<p>電池が少ない(" + String(vbat, 2) + " V)ので、更新しません。</p>";
  }
  else if (!fetchManifest(build, binUrl))
  {
    otaCheckText = nowText() + " マニフェストを読めませんでした";
    h += "<p style='color:red'>マニフェストを読めませんでした。</p>";
    h += "<p>URL: " + htmlEscape(otaUrl) + "</p>";
    h += "<p>URL が正しいか、ファイルの1行目がビルド番号(例: 138)、2行目が https:// で始まる .bin の URL になっているかを確かめてください。</p>";
  }
  else if (build <= FW_BUILD)
  {
    otaCheckText = nowText() + " 最新です(サーバー " + String(build) + " / この機器 " + String(FW_BUILD) + ")";
    h += "<p>最新です。更新はありません。</p>";
    h += "<p>サーバーの版: " + String(build) + " ／ この機器: " + String(FW_BUILD) + " (" + String(FW_VERSION) + ")</p>";
  }
  else
  {
    h += "<p>新しい版 " + String(build) + " があります(この機器は " + String(FW_BUILD) + ")。</p>";
    h += "<p><b>いまからダウンロードして書き込み、自動で再起動します。</b>1〜2分かかります(LTE-M は数分)。";
    h += "そのあいだ電源を切らないでください。</p>";
    h += "<p>しばらくしてから管理画面を開き直して、バージョンを確かめてください。</p>";
    otaNowPending = true;
  }
  h += "<p><a href='/'>管理画面へ戻る</a></p></body></html>";
  sendHtml(h);
}

void handleSleepNow()
{
  if (!requireAuth()) return;
  if (powerMode != MODE_DEEPSLEEP)
  {
    redirectTo("/");
    return;
  }
  String h = pageHead("スリープ");
  h += "<h1>スリープに入ります</h1>";
  h += "<p>" + String(bleIntervalMin) + "分ごとに自動で記録・送信します。</p>";
  h += "<p>もう一度保守するには、機器のRESETボタンを押してください。</p>";
  h += "</body></html>";
  sendHtml(h);
  sleepRequested = true;
}

// v1.36 診断: lwIP の通り道(ネットワークの口)の一覧。st=Wi-Fi子機 ap=管理用Wi-Fi en=有線LAN lo=内部
String netifDiagText()
{
  String t;
  for (struct netif* n = netif_list; n != nullptr; n = n->next)
  {
    char ip[16];
    ip4addr_ntoa_r(netif_ip4_addr(n), ip, sizeof(ip));
    t += String(n->name[0]) + String(n->name[1]) + String(n->num) + " " + ip +
         " up=" + String(netif_is_up(n) ? 1 : 0) + " link=" + String(netif_is_link_up(n) ? 1 : 0) +
         (n == netif_default ? " default" : "") + "\n";
  }
  t += "AP: " + WiFi.softAPIP().toString() + " 接続中 " + String(WiFi.softAPgetStationNum()) + " 台 / Wi-Fi mode " + String((int)WiFi.getMode());
  return t;
}

// v1.36: 有線LAN・LTE-M でつながっていないとき、管理画面のいちばん上に出す理由と直し方(つながっていれば空)
String netTroubleHtml()
{
  if (netType == NET_WIFI || netConnected()) return "";
  String h = "<div style='border:3px solid #c00;padding:8px 12px;margin:8px 0'>";
  h += "<p style='color:#c00;margin:4px 0'><b>" + netName() + "でサーバーにつながっていません</b></p><p style='margin:4px 0'>";
  if (useLan())
  {
    if (!ethStarted)
    {
      h += "<b>W5500(有線LANの部品)が見つかりません。</b>W5500 の配線を確かめてください。";
      h += "このファームのピン: SCK=IO" + String(ETH_SCK_PIN) + "、MISO=IO" + String(ETH_MISO_PIN) +
           "、MOSI=IO" + String(ETH_MOSI_PIN) + "、CS=IO" + String(ETH_CS_PIN) +
           "、INT=IO" + String(ETH_INT_PIN) + "、RST=IO" + String(ETH_RST_PIN) + "、3.3V、GND";
      h += "<br><small>直したら、機器のRSTボタンで再起動してください。</small>";
    }
    else if (!ETH.linkUp())
    {
      h += "<b>LANケーブルがつながっていません。</b>W5500 とルーターの LAN 口をケーブルでつないでください。";
      h += "<br><small>つなげば自動でつなぎ直します(再起動は要りません)。</small>";
    }
    else
    {
      h += "<b>ケーブルはつながっていますが、ルーターから IPアドレスをもらえません。</b>";
      h += "ルーターの電源が入っているか、ルーターの LAN 口(WAN 口ではない)にさしているか、ルーターの DHCP がオンかを確かめてください。";
      h += "<br><small>もらえれば自動でつなぎ直します。</small>";
    }
  }
  else
  {
    h += "<b>LTE-M がつながりません。</b>SIM・アンテナ・APN(動作設定)・電源を確かめて、機器のRSTボタンで再起動してください。";
  }
  h += "</p><p style='margin:4px 0'><small>センサの記録はつながらなくても続けます(つながったら、たまった分を送ります)。";
  h += "Wi-Fi に戻すときは <a href='/settings'>動作設定</a> の「接続方法」を Wi-Fi にしてください。</small></p></div>";
  return h;
}

// ====================================================================
// 13. 動作設定
// ====================================================================

void handleSettingsPage()
{
  if (!requireAuth()) return;

  String h = pageHead("動作設定");
  h += "<h1>動作設定</h1>";
  h += "<form action='/savesettings' method='POST'>";
  h += "<label>動作モード</label><br>" + modeSelectHtml(powerMode) + "<br><br>";
  h += "<label>接続方法</label><br>" + netSelectHtml(netType) + "<br>";
  h += "<label><input type='checkbox' name='lanap' value='1'";
  if (lanApOn) h += " checked";
  h += "> 有線LAN・LTE-M のとき、管理画面用の Wi-Fi「HPX-Setup-" + deviceUid.substring(8) + "」を出す</label><br>";
  h += "<small>有線LANは常時稼働(USB電源)で使ってください。Wi-Fi に切り替えて SSID が未設定なら、再起動後に設定用の Wi-Fi が出ます。";
  h += "管理画面用の Wi-Fi を止めると、LTE ルーターに Wi-Fi が無い場合は、ルーターの LAN にパソコンをつながないと管理画面を開けなくなります。</small><br><br>";
  h += "<label>LTE-M の APN・ユーザー名・パスワード(LTE-M のときだけ使う。SIM の説明書のとおりに)</label><br>";
  h += "<input type='text' id='apn' name='apn' maxlength='63' size='20' value='" + htmlEscape(lteApn) + "'> ";
  h += "<input type='text' id='apnu' name='apnu' maxlength='31' size='10' value='" + htmlEscape(lteUser) + "'> ";
  h += "<input type='text' id='apnp' name='apnp' maxlength='31' size='10' value='" + htmlEscape(ltePassw) + "'><br>";
  // v1.52: よく使う SIM の値をボタンで入れる(保存は下の「保存して再起動」)
  h += "<script>function setApn(a,u,p){document.getElementById('apn').value=a;document.getElementById('apnu').value=u;document.getElementById('apnp').value=p;}</script>";
  h += "<button type='button' onclick=\"setApn('soracom.io','sora','sora')\">SORACOM を入れる</button> ";
  h += "<button type='button' onclick=\"setApn('iijmio.jp','mio@iij','iij')\">IIJmio を入れる</button><br>";
  h += "<small>SORACOM は soracom.io / sora / sora。IIJmio は iijmio.jp / mio@iij / iij(ドコモ回線のタイプD で確認)。";
  h += "ボタンを押したあと、下の「保存して再起動」を押してください。";
  h += "LTE-M は電池とソーラーで動かすので、動作モードはディープスリープにしてください。</small><br><br>";
  // v1.49: HPX-CAM の写真の中継
  h += "<label><input type='checkbox' name='camrly' value='1'" + String(camRelayOn ? " checked" : "") + "> LTE-M のとき、HPX-CAM の写真を中継する</label><br>";
  h += "<small>起きてサーバーへ送ったあと、少しのあいだ (最長3分、HPX-CAM が来なければ約45秒) Wi-Fi「HPX-Setup-" + deviceUid.substring(8) +
       "」を出して、HPX-CAM の写真を受け取りながらサーバーへ送ります。HPX-CAM の「ネットワーク設定」で接続方法を「HPX-Core 中継」にし、"
       "この Wi-Fi の名前とパスワード (設定用 Wi-Fi と同じ) を入れてください。HPX-CAM の撮影の時間帯の外では出しません。"
       "通信量が増えるので、HPX-note のカメラのページで写真の大きさは SVGA にしてください。</small><br><br>";
  h += "<label for='surl'>データ送信先URL (http:// または https://、空欄なら送信しない)</label><br>";
  h += "<input type='text' id='surl' name='surl' maxlength='200' size='50' value='" + htmlEscape(serverUrl) + "' placeholder='https://example.com/hpx/'><br>";
  h += "<small>HPX-note の入口のフォルダ(例 https://hiveplusx.com/hpx/)まで入れれば、receive.php は自動で補います。";
  if (serverUrl.length()) h += "今の送り先: " + htmlEscape(postUrlFrom(serverUrl));
  h += "</small><br><br>";
  h += "<label for='stoken'>送信先のトークン(Bearer、不要なら空欄)</label><br>";
  h += "<input type='text' id='stoken' name='stoken' maxlength='200' size='50' value='" + htmlEscape(serverToken) + "'><br><br>";
  h += "<label><input type='checkbox' name='ota' value='1'" + String(autoOta ? " checked" : "") + "> ファームウェアを自動更新する</label><br>";
  h += "<small>データ送信先と同じサーバーの firmware/manifest.txt を見て、新しい版があれば自分で更新します(電池なら1日1回、常時稼働なら6時間ごと)。";
  h += "送信先URLが https:// のときだけ使えます。";
  {
    const String ou = otaUrlFromServer(serverUrl);
    if (ou.length()) h += "今の確認先: " + htmlEscape(ou);
  }
  h += "</small><br><br>";
  h += "<hr><h3>BLEセンサ (温湿度：HPX-TH・Inkbird IBS-TH2 / TH2 PLUS・SwitchBot 温湿度計 / 防水温湿度計、重量：HPX-W、電柵アラート：HPX-F)</h3>";
  h += "<label for='bleiv'>保存間隔(この間隔で記録し、サーバーへ送信します)</label><br><select id='bleiv' name='bleiv'>";
  const uint16_t ivs[3] = {15, 30, 60};
  const char* ivn[3] = {"15分", "30分", "1時間"};
  for (int i = 0; i < 3; i++)
  {
    h += "<option value='" + String(ivs[i]) + "'" + String(bleIntervalMin == ivs[i] ? " selected" : "") + ">" + ivn[i] + "</option>";
  }
  h += "</select><br><br>";
  h += "<p>登録済みのセンサ: " + String((int)bleSensCount()) + " / " + String((int)BLE_MAX_SENSORS) + " 台 ";
  h += "<a href='/blesensors'>センサの登録・名前の変更</a></p>";
  h += "<small>記録は時計の区切り(15分なら毎時00・15・30・45分、30分なら毎時00分・30分)に取り、そのつどサーバーへ送ります。送れなかった記録は溜めておき、次に送ります。電柵アラート(HPX-F)の電圧低下も、この間隔でサーバーに届きます。</small><br><br>";
  h += "<hr><h3>電圧の測り方</h3>";
  h += "<label><input type='radio' name='vmode' value='0'" + String(!vchkOn && !vsolOn && !batAaBoard ? " checked" : "") + "> 測らない</label><br>";
  h += "<label><input type='radio' name='vmode' value='1'" + String(vchkOn ? " checked" : "") + "> ソーラーシステム版（12V鉛バッテリー・ソーラーパネル）</label><br>";
  h += "<label><input type='radio' name='vmode' value='2'" + String(vsolOn ? " checked" : "") + "> LTE-M版（内蔵充電池・ソーラーパネル）</label><br>";
  h += "<label><input type='radio' name='vmode' value='3'" + String(batAaBoard == 1 ? " checked" : "") + "> 電池版（FireBeetle）</label><br>";
  h += "<label><input type='radio' name='vmode' value='4'" + String(batAaBoard == 2 ? " checked" : "") + "> 電池版（Olimex）</label><br>";
  h += "<small>電圧を測る線をつないだときだけ選んでください。つないでいないと 0V や でたらめな値になります。LTE-M版で、ソーラーパネルの代わりに USB 充電器などをつなぐときは「測らない」にします。電池版（Olimex）は、基板の裏の PWR_SENS_E1 をはんだでつないだときだけ選びます（約4.5V より上は「4.5V 以上」と出ます）。</small><br>";
  if (vchkOn)
  {
    const float vb = vchkBattV(), vp = vchkPvV();
    h += "<p>今の値: バッテリー " + vchkText(vb, vchkBattOver) + " ／ パネル " + vchkText(vp, vchkPvOver) + "</p>";
    h += "<label for='vtb'>テスターで測ったバッテリー電圧 (V、合わせるときだけ入れる)</label><br>";
    h += "<input type='number' id='vtb' name='vtb' step='0.01' min='0' max='40'><br>";
    h += "<label for='vtp'>テスターで測ったパネル電圧 (V、合わせるときだけ入れる)</label><br>";
    h += "<input type='number' id='vtp' name='vtp' step='0.01' min='0' max='40'><br>";
    h += "<label><input type='checkbox' name='vcreset' value='1'> 合わせた倍率を元に戻す</label><br>";
    h += "<small>今の倍率: バッテリー " + String(vchkCalB, 3) + " ／ パネル " + String(vchkCalP, 3) + "。テスターで測ったのと同じときに入れて保存してください。パネルは日が当たっていて電圧が安定しているときに。</small><br>";
  }
  h += "<br><hr>";
  h += "<label for='adminpw'>管理画面のパスワード(6〜32文字。変更しない場合は空欄)</label><br>";
  h += "<input type='password' id='adminpw' name='adminpw' maxlength='32'><br><br>";
  h += "<input type='submit' value='保存して再起動'></form><br>";
  h += "<a href='/'>管理画面へ戻る</a>";
  h += "</body></html>";
  sendHtml(h);
}

void handleSettingsSave()
{
  if (!requireAuth()) return;
  Serial.println("SAVE SETTINGS CALLED");

  uint8_t mode = (server.arg("mode").toInt() == MODE_ALWAYS_ON) ? MODE_ALWAYS_ON : MODE_DEEPSLEEP;

  String surl = server.arg("surl");
  String stoken = server.arg("stoken");
  const bool ota = server.hasArg("ota");   // v1.41: URL の入力欄の代わり
  String apw = server.arg("adminpw");
  surl.trim();
  stoken.trim();

  if (!validUrl(surl, false))
  {
    sendText(400, "送信先URLは http:// か https:// で始まる200文字以内にしてください。");
    return;
  }
  if (stoken.length() > 200)
  {
    sendText(400, "トークンは200文字以内にしてください。");
    return;
  }
  if (apw.length() != 0 && (apw.length() < 6 || apw.length() > 32))
  {
    sendText(400, "管理画面のパスワードは6〜32文字にしてください。");
    return;
  }

  int bleIv = server.arg("bleiv").toInt();
  if (bleIv != 15 && bleIv != 30 && bleIv != 60) bleIv = BLE_DEFAULT_INTERVAL_MIN;
  const uint8_t net = netFromArg(server.arg("net"));
  String apn = server.arg("apn"), apnu = server.arg("apnu"), apnp = server.arg("apnp");
  apn.trim();
  apnu.trim();
  apnp.trim();
  if (apn.length() > 63 || apnu.length() > 31 || apnp.length() > 31 || apn.indexOf('"') >= 0 ||
      apnu.indexOf('"') >= 0 || apnp.indexOf('"') >= 0)
  {
    sendText(400, "APN は63文字、ユーザー名とパスワードは31文字までにしてください(\" は使えません)。");
    return;
  }
  const bool lanap = server.hasArg("lanap");
  const bool camrly = server.hasArg("camrly");   // v1.49
  const int vmode = server.arg("vmode").toInt();   // v1.24: 0=測らない、1=12V バッテリー、2=HPX-Solar、v1.47: 3=電池版 FireBeetle、4=電池版 Olimex
  const uint8_t vbb = (vmode == 3) ? 1 : (vmode == 4) ? 2 : 0;
  const bool vchk = (vmode == 1);
  const bool vsol = (vmode == 2);
  // テスターの値から補正の倍率を出す(今の補正なしの値で割る)。0.5〜2倍の範囲のときだけ使う
  float calB = vchkCalB, calP = vchkCalP;
  if (server.hasArg("vcreset")) { calB = 1.0f; calP = 1.0f; }
  if (vchkOn && vchk)
  {
    const float tb = server.arg("vtb").toFloat(), tp = server.arg("vtp").toFloat();
    if (tb > 1.0f)
    {
      const float raw = vchkReadRaw(VCHK_BATT_PIN, VCHK_BATT_RATIO);
      if (vchkLastOver) { sendText(400, "バッテリー電圧が測れる上限を超えているので合わせられません。IO35 の 15kΩ がマイナス(GND)につながっているか、抵抗の値を確かめてください。"); return; }
      const float c = raw > 0.3f ? tb / raw : 0.0f;
      if (!(c > 0.5f && c < 2.0f)) { sendText(400, "バッテリー電圧が合わせられません(測った値と大きく違います)。配線を確かめてください。"); return; }
      calB = c;
    }
    if (tp > 1.0f)
    {
      const float raw = vchkReadRaw(VCHK_PV_PIN, VCHK_PV_RATIO);
      if (vchkLastOver) { sendText(400, "パネル電圧が測れる上限を超えているので合わせられません。IO39 の 8.2kΩ がマイナス(GND)につながっているか、抵抗の値を確かめてください。"); return; }
      const float c = raw > 0.3f ? tp / raw : 0.0f;
      if (!(c > 0.5f && c < 2.0f)) { sendText(400, "パネル電圧が合わせられません(測った値と大きく違います)。配線と日の当たり方を確かめてください。"); return; }
      calP = c;
    }
  }

  preferences.begin("wifi-config", false);
  preferences.putUChar("mode", mode);
  preferences.putUChar("net", net);
  preferences.putBool("lanap", lanap);
  preferences.putBool("camrly", camrly);   // v1.49
  preferences.putString("apn", apn.length() ? apn : String("soracom.io"));
  preferences.putString("apnu", apnu);
  preferences.putString("apnp", apnp);
  preferences.putBool("vchk", vchk);
  preferences.putBool("vsol", vsol);
  preferences.putUChar("vbb", vbb);
  preferences.putFloat("vcalb", calB);
  preferences.putFloat("vcalp", calP);
  if (preferences.isKey("bleon")) preferences.remove("bleon");   // v1.16 までの設定(使わない)
  preferences.putUShort("bleiv", (uint16_t)bleIv);
  if (preferences.isKey("intv")) preferences.remove("intv");     // v1.16 までの設定(使わない)
  preferences.putString("surl", surl);
  preferences.putString("stoken", stoken);
  preferences.putBool("ota", ota);
  if (preferences.isKey("murl")) preferences.remove("murl");   // v1.40 までの URL(使わない)
  if (apw.length() > 0) preferences.putString("adminpw", apw);
  preferences.end();

  String h = pageHead("設定保存");
  h += "<h1>設定を保存しました</h1>";
  h += "<p>HPX機器は約2秒後に再起動します。</p>";
  if (apw.length() > 0) h += "<p>管理パスワードを変更したので、再起動後は新しいパスワードで入ってください。</p>";
  h += "<p><a href='/'>管理画面へ</a></p>";
  h += "</body></html>";
  sendHtml(h);
  delay(1500);
  ESP.restart();
}


// ====================================================================
// 13b. BLEセンサの登録と記録
// ====================================================================

// HPX-TH の温度の表示「サーミスター 〇〇℃<br>本体 〇〇℃」(本体=SHT40。測れなかった方は -)
String bleThTempText(int32_t thermo100, int16_t sht100, unsigned int digits)
{
  String t = "サーミスター ";
  if (thermo100 != BLE_NO_TEMP) { t += String(thermo100 / 100.0f, digits); t += "℃"; }
  else t += "-";
  t += "<br>本体 ";
  if (sht100 != BLE_NO_TEMP) { t += String(sht100 / 100.0f, digits); t += "℃"; }
  else t += "-";
  return t;
}

String bleTsText(uint32_t ts)
{
  if (ts < 100000) return "時刻不明";
  time_t t = (time_t)ts;
  struct tm tmv;
  localtime_r(&t, &tmv);
  char buf[24];
  snprintf(buf, sizeof(buf), "%04d-%02d-%02d %02d:%02d", tmv.tm_year + 1900, tmv.tm_mon + 1, tmv.tm_mday,
           tmv.tm_hour, tmv.tm_min);   // strftime は使わない(nowText() の説明)
  return String(buf);
}

// 登録画面(登録済み一覧と、周辺検索ボタン)
void handleBleSensors()
{
  if (!requireAuth()) return;

  String h = pageHead("センサの登録");
  h += "<h1>センサの登録</h1>";
  h += "<p>登録済み: " + String((int)bleSensCount()) + " / " + String((int)BLE_MAX_SENSORS) + " 台";
  h += "(名前は全角" + String((int)(BLE_NAME_MAX / 3)) + "文字まで)</p>";

  h += "<table border='1' cellpadding='4' style='border-collapse:collapse'>";
  h += "<tr><th>名前</th><th>Bluetoothアドレス</th><th>操作</th></tr>";
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid == 0) continue;
    String mac = String(bleSens[i].mac);
    h += "<tr><td><form action='/bleadd' method='POST' style='margin:0'>";
    h += "<input type='hidden' name='mac' value='" + mac + "'>";
    h += "<input type='text' name='name' maxlength='" + String((int)(BLE_NAME_MAX / 3)) + "' size='16' value='" + htmlEscape(String(bleSens[i].name)) + "'> ";
    h += "<button type='submit'>名前を変更</button></form></td>";
    h += "<td>" + mac + "</td>";
    h += "<td><form action='/bledel' method='POST' style='margin:0' onsubmit=\"return confirm('このセンサの登録を外しますか?(保存済みの記録は残りますが、サーバーへは送られなくなります)');\">";
    h += "<input type='hidden' name='mac' value='" + mac + "'><button type='submit'>登録を外す</button></form></td></tr>";
  }
  if (bleSensCount() == 0) h += "<tr><td colspan='3'>(まだ登録がありません)</td></tr>";
  h += "</table><br>";

  h += "<form action='/blescan' method='POST'><button type='submit'>周辺のセンサを探す(約" + String((int)(BLE_DISC_MS / 1000)) + "秒)</button></form>";
  h += "<p><small>探す間は管理画面が止まります。センサを機器の近くに置いて実行してください。";
  h += "一覧に出たセンサに名前を付けて登録します。複数あるときは、温度の値と電波の強さ(RSSI)で見分けてください。";
  h += "手で温めると、そのセンサの温度が上がります。</small></p>";
  h += "<p><a href='/blelog'>各種BLEセンサの記録</a></p>";
  h += "<p><a href='/'>管理画面へ戻る</a></p>";
  h += "</body></html>";
  sendHtml(h);
}

// 周辺検索の実行と結果表示
void handleBleScan()
{
  if (!requireAuth()) return;

  uint8_t n = bleDiscover(BLE_DISC_MS);

  String h = pageHead("周辺のセンサ");
  h += "<h1>周辺のセンサ</h1>";
  if (n == 0)
  {
    h += "<p>センサが見つかりませんでした。電源・電池と、機器との距離を確認してください。</p>";
    h += "<p><small>受信の診断: " + htmlEscape(bleDiagText) + "</small></p>";
  }
  else
  {
    h += "<table border='1' cellpadding='4' style='border-collapse:collapse'>";
    h += "<tr><th>Bluetoothアドレス</th><th>温度(℃)</th><th>湿度(%)</th><th>RSSI(dBm)</th><th>登録</th></tr>";
    for (int i = 0; i < (int)n; i++)
    {
      String mac = String(bleDisc[i].mac);
      const uint8_t kd = bleDisc[i].kind;
      h += "<tr><td>" + mac + (kd == 1 ? String(" <b>[重量センサ]</b>") : kd == 2 ? String(" <b>[電柵アラート]</b>") : kd == 3 ? String(" <b>[SwitchBot 温湿度計]</b>") : kd == 4 ? String(" <b>[SwitchBot 防水温湿度計]</b>") : kd == 5 ? String(" <b>[温湿度センサ HPX-TH]</b>") : kd == 6 ? String(" <b>[BroodMinder 温湿度計]</b>") : kd == 7 ? String(" <b>[BroodMinder 重量計]</b>") : String("")) + "</td><td>"
           + (kd == 5 ? bleThTempText(bleDisc[i].raw, bleDisc[i].t100, 1) : String(bleDisc[i].t100 / 100.0f, 1)) + "</td>";
      if (kd == 1) h += "<td>生の値 " + String((long)bleDisc[i].raw) + "</td>";
      else if (kd == 7) h += "<td>重さ " + String(bleDisc[i].raw / 100.0f, 2) + " kg</td>";
      else if (kd == 2) h += "<td>" + String(bleAlrText(bleAlrState(bleDisc[i].raw))) + "</td>";
      else h += "<td>" + String((bleDisc[i].flags & BLE_F_HUM) ? String(bleDisc[i].h100 / 100.0f, 1) : String("-")) + "</td>";
      h += "<td>" + String((int)bleDisc[i].rssi) + "</td><td>";
      int idx = bleSensIndexByMac(mac.c_str());
      if (idx >= 0)
      {
        h += "登録済み: " + htmlEscape(String(bleSens[idx].name));
      }
      else
      {
        h += "<form action='/bleadd' method='POST' style='margin:0'>";
        h += "<input type='hidden' name='mac' value='" + mac + "'>";
        h += "<input type='text' name='name' maxlength='" + String((int)(BLE_NAME_MAX / 3)) + "' size='14' placeholder='名前'> ";
        h += "<button type='submit'>登録</button></form>";
      }
      h += "</td></tr>";
    }
    h += "</table>";
    h += "<p><small>RSSIは0に近いほど(例 -50 は -80 より)近くにあります。</small></p>";
    h += "<p><small>受信の診断: " + htmlEscape(bleDiagText) + "</small></p>";
  }
  h += "<form action='/blescan' method='POST'><button type='submit'>もう一度探す</button></form>";
  h += "<p><a href='/blesensors'>登録画面へ戻る</a></p>";
  h += "</body></html>";
  sendHtml(h);
}

void handleBleAdd()
{
  if (!requireAuth()) return;
  String err;
  if (!bleSensAdd(server.arg("mac"), server.arg("name"), err))
  {
    sendText(400, err);
    return;
  }
  wcalSendSoon = true;   // v1.27: 登録したことを、次の区切りを待たずにサーバーへ知らせる
  redirectTo("/blesensors");
}

void handleBleDel()
{
  if (!requireAuth()) return;
  String mac = server.arg("mac");
  bleNormalizeMac(mac);
  if (bleSensDel(mac)) wcalSendSoon = true;   // v1.27: 削除したことを、すぐサーバーへ知らせる(HPX-note の画面から消える)
  redirectTo("/blesensors");
}

void handleBleLog()
{
  if (!requireAuth()) return;

  BleBuf recsp = bleAlloc(BLE_VIEW_MAX);
  if (!recsp)
  {
    sendText(500, "メモリ不足です。しばらくしてからもう一度開いてください。");
    return;
  }
  const BleRec* recs = recsp.get();
  uint32_t n = bleLogTail(recsp.get(), BLE_VIEW_MAX);
  uint32_t total = bleLogCount();

  String h = pageHead("BLEセンサの記録");
  h.reserve(2048 + (size_t)n * 190);   // 行数分をあらかじめ確保(再確保の繰り返しを避ける)
  h += "<h1>各種BLEセンサの記録</h1>";
  h += "<p>状態: " + htmlEscape(bleStatusText) + "</p>";
  if (bleDiagText.length() > 0) h += "<p><small>最後の受信の診断: " + htmlEscape(bleDiagText) + "</small></p>";
  h += "<p>保存間隔: " + String(bleIntervalMin) + "分 / ";
  h += "登録 " + String((int)bleSensCount()) + " 台 / ";
  h += "保存件数: " + String((unsigned long)total) + " (" + String((int)BLE_KEEP_DAYS) + "日分まで保存。古いものは自動で整理)</p>";
  h += bleKeepHtml();
  if (total > n) h += "<p>新しい " + String((unsigned long)n) + " 件を表示しています。全件は「CSVで表示」で取得できます。</p>";
  h += "<p><a href='/blelog.csv'>CSVで表示</a></p>";
  h += "<p><a href='/blesensors'>センサの登録</a></p>";
  h += "<p><a href='/'>管理画面へ戻る</a></p>";

  h += "<table border='1' cellpadding='4' style='border-collapse:collapse'>";
  h += "<tr><th>#</th><th>時刻</th><th>センサ</th><th>温度(℃)</th><th>湿度(%) / 重量の生の値 / 電柵</th><th>電池(% / V)</th><th>RSSI</th></tr>";
  for (int i = (int)n - 1; i >= 0; i--)   // 新しいものから
  {
    const BleRec& r = recs[i];
    const char* nm = bleSensNameBySid(r.sid);
    h += "<tr><td>" + String((unsigned long)r.seq) + "</td><td>" + bleTsText(r.ts) + "</td>";
    h += "<td>" + (nm ? htmlEscape(String(nm)) : String("(登録なし)")) + "</td>";
    if (r.flags & BLE_F_THX)
    {
      // サーミスター(巣箱の中の温度)を先に、SHT40 は「本体」として出す
      h += "<td>" + bleThTempText(r.raw, r.t100, 2) + "</td>";
    }
    else
    {
      h += "<td>" + String(r.t100 / 100.0f, 2) + "</td>";
    }
    if ((r.flags & BLE_F_WGT) && (r.flags & BLE_F_BM))
    {
      h += "<td>BroodMinder " + String(r.raw / 100.0f, 2) + " kg</td>";
      h += "<td>" + String((r.flags & BLE_F_BAT) ? String((int)r.bat) : String("-")) + "</td>";
    }
    else if (r.flags & BLE_F_WGT)
    {
      if (r.h100 == 0xFFFF) h += String("<td>測定停止(") + (r.raw == 1 ? "電池低下" : "読み取り失敗") + ")</td>";
      else h += "<td>生 " + String((long)r.raw) + " (ばらつき " + String((unsigned)r.h100) + ")</td>";
      h += "<td>" + String((r.flags & BLE_F_BAT) ? (String(2.0f + r.bat * 0.01f, 2) + "V") : String("-")) + "</td>";
    }
    else if (r.flags & BLE_F_ALR)
    {
      const uint8_t st = bleAlrState(r.raw);
      h += String("<td") + (st != 0 ? " style='color:red'" : "") + ">電柵 " + bleAlrText(st);
      h += " (低下 " + String((unsigned)bleAlrEvents(r.raw)) + "回";
      if (r.h100 != 0xFFFF) h += "、最後の点滅 " + String((unsigned)(r.h100 / 60)) + "分前";
      h += ")</td>";
      h += "<td>" + String((r.flags & BLE_F_BAT) ? (String(2.0f + r.bat * 0.01f, 2) + "V") : String("-")) + "</td>";
    }
    else if (r.flags & BLE_F_THX)
    {
      h += "<td>" + String((r.flags & BLE_F_HUM) ? String(r.h100 / 100.0f, 2) : String("-")) + "</td>";
      h += "<td>" + String((r.flags & BLE_F_BAT) ? (String(2.0f + r.bat * 0.01f, 2) + "V") : String("-")) + "</td>";
    }
    else
    {
      h += "<td>" + String((r.flags & BLE_F_HUM) ? String(r.h100 / 100.0f, 2) : String("-")) + "</td>";
      h += "<td>" + String((r.flags & BLE_F_BAT) ? String((int)r.bat) : String("-")) + "</td>";
    }
    h += "<td>" + String((int)r.rssi) + "</td></tr>";
  }
  h += "</table><br>";

  h += "<form action='/bleclear' method='POST' style='display:inline' onsubmit=\"return confirm('保存した記録をすべて消しますか?(送信していない分も消えます)');\">";
  h += "<button type='submit'>記録を消去</button></form>";
  h += "</body></html>";
  sendHtml(h);
}

// CSVは件数が多くなるので、少しずつ送る
void handleBleCsv()
{
  if (!requireAuth()) return;
  if (!bleFsBegin())
  {
    sendText(500, "フラッシュ(LittleFS)を使えません。");
    return;
  }
  const bool f = bleRdBegin(0);

  server.setContentLength(CONTENT_LENGTH_UNKNOWN);
  server.send(200, "text/csv; charset=utf-8", "");
  server.sendContent("seq,time,sensor,temp_c,humidity_pct,battery_pct,rssi_dbm,raw,spread,fence_state,fence_events,fence_blink_ago_s,temp2_c\n");
  if (f)
  {
    String c;
    c.reserve(1400);
    BleRec r;
    while (bleRdNext(r))
    {
      const char* nm = bleSensNameBySid(r.sid);
      const bool w = (r.flags & BLE_F_WGT) != 0;
      const bool al = (r.flags & BLE_F_ALR) != 0;
      const bool th = (r.flags & BLE_F_THX) != 0;
      const bool volt = (w || al || th) && !(r.flags & BLE_F_BM);   // 電池を電圧(V)で持つノード(BroodMinder は %)
      c += String((unsigned long)r.seq) + "," + bleTsText(r.ts) + "," + String(nm ? nm : "(登録なし)") + ","
         + ((th && r.t100 == BLE_NO_TEMP) ? String("") : String(r.t100 / 100.0f, 2)) + ",";
      c += String(((!w && !al) && (r.flags & BLE_F_HUM)) ? String(r.h100 / 100.0f, 2) : String("")) + ",";
      c += String(volt ? ((r.flags & BLE_F_BAT) ? (String(2.0f + r.bat * 0.01f, 2) + "V") : String("")) : ((r.flags & BLE_F_BAT) ? String((int)r.bat) : String(""))) + ",";
      c += String((int)r.rssi) + ",";
      c += String(w ? ((r.flags & BLE_F_BM) ? String(r.raw / 100.0f, 2) + "kg" : String((long)r.raw)) : String("")) + "," + String((w && !(r.flags & BLE_F_BM)) ? String((unsigned)r.h100) : String("")) + ",";
      c += String(al ? String((int)bleAlrState(r.raw)) : String("")) + "," + String(al ? String((unsigned)bleAlrEvents(r.raw)) : String("")) + ",";
      c += String((al && r.h100 != 0xFFFF) ? String((unsigned)r.h100) : String("")) + ",";
      c += String((th && r.raw != BLE_NO_TEMP) ? String(r.raw / 100.0f, 2) : String("")) + "\n";
      if (c.length() > 1200)
      {
        server.sendContent(c);
        c = "";
        esp_task_wdt_reset();
      }
    }
    if (c.length() > 0) server.sendContent(c);
    bleRdEnd();
  }
  server.sendContent("");   // 終わり
}

void handleBleClear()
{
  if (!requireAuth()) return;
  bleLogClear();
  bleStatusText = "記録を消去しました";
  redirectTo("/blelog");
}

// ====================================================================
// 13b. 重量センサの較正
//   重量センサ(HPX-WeightNode v1.01 以降)は、電池を入れて(リセットして)から10分間だけ2秒ごとに測る。
//   その間に、何も載せずに「ゼロ点を取る」→ 重りを載せて「較正する」。押すと WCAL_COLLECT_MS の間、値を集めて平均する。
//   較正の結果は本体に保存し、サーバーへ送る(kg への換算はサーバーで行う)。
// ====================================================================

static const char* const WCAL_WAIT_JS =
  "<script>function wcalWait(f){var b=document.querySelectorAll('button');for(var i=0;i<b.length;i++)b[i].disabled=true;"
  "var m=document.getElementById('wait');if(m)m.style.display='block';return true;}</script>";

String wcalStatusText(const WCal& c)
{
  if (!(c.flags & WCAL_F_ZERO) && !(c.flags & WCAL_F_SPAN)) return "まだです";
  String t;
  t += (c.flags & WCAL_F_ZERO) ? "ゼロ点 " + String((long)c.zero) : String("ゼロ点 未");
  t += " / 1kgあたり ";
  t += (c.flags & WCAL_F_SPAN) ? String(c.perKg, 1) + ((c.flags & WCAL_F_COMMON) ? " (共通の値)" : " (" + String((unsigned long)c.calG) + "g で較正)") : String("未");
  return t;
}

// 較正済み(共通の値を使ったものを除く)の「1kgあたりの値」の平均。台数を n に入れる
float wcalAverage(int& n)
{
  n = 0;
  double sum = 0;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid == 0) continue;
    WCal c;
    if (!wcalGet(String(bleSens[i].mac), c)) continue;
    if (!(c.flags & WCAL_F_SPAN) || (c.flags & WCAL_F_COMMON) || c.perKg == 0) continue;
    sum += c.perKg;
    n++;
  }
  return n > 0 ? (float)(sum / n) : 0.0f;
}

// 一覧(重量センサと、全台共通の値)
void handleWcalList()
{
  if (!requireAuth()) return;
  uint8_t kinds[BLE_MAX_SENSORS];
  bleKindsFromLog(kinds);

  String h = pageHead("重量センサの較正");
  h += "<h1>重量センサの較正</h1>";
  h += "<table border='1' cellpadding='4' style='border-collapse:collapse'>";
  h += "<tr><th>名前</th><th>較正</th><th>サーバー</th><th></th></tr>";
  int shown = 0;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid == 0) continue;
    if (kinds[i] != 1 && kinds[i] != 0xFF) continue;   // 温湿度計・電柵アラート・BroodMinder(機器の中で較正済み)は出さない
    const String mac = String(bleSens[i].mac);
    WCal c;
    wcalGet(mac, c);
    h += "<tr><td>" + htmlEscape(String(bleSens[i].name)) + "<br><small>" + mac + (kinds[i] == 0xFF ? " (まだ記録がありません)" : "") + "</small></td>";
    h += "<td>" + wcalStatusText(c) + "</td>";
    h += "<td>" + String((c.flags & WCAL_F_PENDING) ? "送信待ち" : (c.flags & WCAL_F_SPAN) ? "送信済み" : "-") + "</td>";
    h += "<td><a href='/wcalsensor?mac=" + mac + "'>較正する</a></td></tr>";
    shown++;
  }
  if (shown == 0) h += "<tr><td colspan='4'>重量センサが登録されていません。<a href='/blesensors'>センサの登録</a>から登録してください。</td></tr>";
  h += "</table>";

  // 全台共通の値
  const float common = wcalCommon();
  int n = 0;
  const float avg = wcalAverage(n);
  h += "<h2>全台共通の「1kgあたりの値」</h2>";
  h += "<p>重りを使わずに、ゼロ点とこの値だけで較正できます。今の値: <b>" + (common > 0 ? String(common, 1) : String("未設定")) + "</b></p>";
  if (n > 0)
  {
    h += "<form action='/wcalcommon' method='POST'><input type='hidden' name='action' value='avg'>";
    h += "重りで較正した " + String(n) + " 台の平均: " + String(avg, 1) + " ";
    h += "<button type='submit'>平均を共通の値にする</button></form>";
  }
  h += "<form action='/wcalcommon' method='POST'><input type='hidden' name='action' value='set'>";
  h += "値を入れる: <input type='number' name='value' step='0.1' min='1' size='10'> <button type='submit' class='go'>保存</button></form>";
  if (common > 0) h += "<form action='/wcalcommon' method='POST'><input type='hidden' name='action' value='clear'><button type='submit'>共通の値を消す</button></form>";
  h += "<p><small>ロードセルの個体差があるので、共通の値では数%ずれることがあります。正確に測りたい巣箱は、重りで較正してください。</small></p>";
  h += "<p><a href='/'>管理画面へ戻る</a></p></body></html>";
  sendHtml(h);
}

void wcalSensorPage(const String& mac, const String& msgHtml)
{
  const int idx = bleSensIndexByMac(mac.c_str());
  if (idx < 0)
  {
    sendText(404, "登録されていないセンサです");
    return;
  }
  WCal c;
  wcalGet(mac, c);
  const float common = wcalCommon();

  String h = pageHead("重量センサの較正");
  h += WCAL_WAIT_JS;
  h += "<h1>重量センサの較正: " + htmlEscape(String(bleSens[idx].name)) + "</h1>";
  h += "<p><small>" + mac + "</small></p>";
  if (msgHtml.length() > 0) h += "<div style='border:1px solid #888;padding:6px 10px;margin:8px 0'>" + msgHtml + "</div>";
  h += "<p>今の較正: " + wcalStatusText(c) + (c.flags & WCAL_F_PENDING ? " (サーバーへ送信待ち)" : "") + "</p>";
  h += "<div id='wait' style='display:none;color:#c00;font-weight:bold;font-size:1.2em'>測定中です。10秒お待ちください…</div>";

  h += "<ol>";
  h += "<li>重量センサの電池を入れ直す(またはリセットボタンを押す)。そこから10分間、2秒ごとに測ります。</li>";
  h += "<li><form action='/wcalmeasure' method='POST' onsubmit='return wcalWait(this)'><input type='hidden' name='mac' value='" + mac + "'>";
  h += "<input type='hidden' name='step' value='zero'>何も載せずに <button type='submit'>ゼロ点を取る</button></form></li>";
  h += "<li><form action='/wcalmeasure' method='POST' onsubmit='return wcalWait(this)'><input type='hidden' name='mac' value='" + mac + "'>";
  h += "<input type='hidden' name='step' value='span'>重りを真ん中に載せ、揺れが止まってから、重さ ";
  h += "<input type='number' name='g' min='100' step='1' size='7' value='" + String(c.calG > 0 ? (unsigned long)c.calG : 2000UL) + "' required> g を入れて ";
  h += "<button type='submit' class='go'>較正する</button></form>";
  if (common > 0)
  {
    h += "<form action='/wcalmeasure' method='POST' onsubmit='return wcalWait(this)'><input type='hidden' name='mac' value='" + mac + "'>";
    h += "<input type='hidden' name='step' value='common'>重りが無ければ <button type='submit'>共通の値 (" + String(common, 1) + ") を使う</button></form>";
  }
  h += "</li>";
  h += "<li><form action='/wcalmeasure' method='POST' onsubmit='return wcalWait(this)'><input type='hidden' name='mac' value='" + mac + "'>";
  h += "<input type='hidden' name='step' value='check'>確かめる: <button type='submit'>今の重さを測る</button></form></li>";
  h += "</ol>";
  h += "<p><small>較正すると本体に保存し、すぐにサーバーへ送ります(ダッシュボードの kg に反映されます)。";
  h += "巣箱を載せたまま台を付け直したときは、ゼロ点を取り直さず、ダッシュボードの「ゼロ点だけ直す」を使ってください。</small></p>";
  h += "<p><a href='/wcal'>一覧へ戻る</a> / <a href='/'>管理画面へ戻る</a></p></body></html>";
  sendHtml(h);
}

void handleWcalSensor()
{
  if (!requireAuth()) return;
  String mac = server.arg("mac");
  bleNormalizeMac(mac);
  wcalSensorPage(mac, "");
}

// 測る(step=zero/span/check)か、共通の値を使う(step=common)
void handleWcalMeasure()
{
  if (!requireAuth()) return;
  String mac = server.arg("mac");
  bleNormalizeMac(mac);
  const String step = server.arg("step");
  if (bleSensIndexByMac(mac.c_str()) < 0)
  {
    sendText(404, "登録されていないセンサです");
    return;
  }
  WCal c;
  wcalGet(mac, c);
  const uint32_t ts = timeValid() ? (uint32_t)time(nullptr) : (uint32_t)(millis() / 1000 + 1);   // 送信済みの判定にも使う

  if (step == "common")
  {
    const float common = wcalCommon();
    if (!(c.flags & WCAL_F_ZERO)) { wcalSensorPage(mac, "<b style='color:#c00'>先に「ゼロ点を取る」をしてください。</b>"); return; }
    if (common <= 0) { wcalSensorPage(mac, "<b style='color:#c00'>共通の値が設定されていません。</b>"); return; }
    c.perKg = common;
    c.calRaw = 0;
    c.calG = 0;
    c.flags |= WCAL_F_SPAN | WCAL_F_COMMON | WCAL_F_PENDING;
    c.ts = ts;
    wcalPut(mac, c);
    wcalSendSoon = true;
    wcalSensorPage(mac, "共通の値で較正しました。サーバーへ送ります。");
    return;
  }
  if (step != "zero" && step != "span" && step != "check")
  {
    sendText(400, "不明な操作です");
    return;
  }
  int32_t g = 0;
  if (step == "span")
  {
    g = server.arg("g").toInt();
    if (!(c.flags & WCAL_F_ZERO)) { wcalSensorPage(mac, "<b style='color:#c00'>先に「ゼロ点を取る」をしてください。</b>"); return; }
    if (g < 100) { wcalSensorPage(mac, "<b style='color:#c00'>重りは 100g 以上にしてください(軽いと誤差が大きくなります)。</b>"); return; }
  }
  if (step == "check" && !((c.flags & WCAL_F_ZERO) && (c.flags & WCAL_F_SPAN)))
  {
    wcalSensorPage(mac, "<b style='color:#c00'>まだ較正が済んでいません。</b>");
    return;
  }

  // 値を集める(約10秒)
  const uint8_t n = bleCalCollect(mac, WCAL_COLLECT_MS);
  if (bleCalFail != 0 && n < WCAL_MIN_SAMPLES)
  {
    wcalSensorPage(mac, String("<b style='color:#c00'>") + (bleCalFail == 1 ? "重量センサの電池電圧が低いため、測定を止めています。電池を交換してください。"
                                                                        : "重量センサが HX711 を読めていません。配線を確かめてください。") + "</b>");
    return;
  }
  if (n < WCAL_MIN_SAMPLES)
  {
    String m = "<b style='color:#c00'>";
    if (!bleCalSeen) m += "重量センサの電波が見つかりませんでした。電池と、HPX-core との距離を確かめてください。";
    else m += "測定が " + String((int)n) + " 回しか取れませんでした。重量センサが較正モード(電池を入れてから10分間)ではないようです。"
              "電池を入れ直すか、リセットボタンを押してから、もう一度押してください。";
    wcalSensorPage(mac, m + "</b>");
    return;
  }

  // 並べて、4回以上なら最大と最小を除いて平均する
  int32_t v[WCAL_MAX_SAMPLES];
  for (int i = 0; i < n; i++) v[i] = bleCalRaw[i];
  for (int i = 1; i < n; i++)
  {
    int32_t t = v[i];
    int j = i - 1;
    while (j >= 0 && v[j] > t) { v[j + 1] = v[j]; j--; }
    v[j + 1] = t;
  }
  const int lo = n >= 4 ? 1 : 0;
  const int hi = n >= 4 ? n - 1 : n;
  int64_t sum = 0;
  for (int i = lo; i < hi; i++) sum += v[i];
  const int32_t avg = (int32_t)(sum / (hi - lo));
  const int32_t range = v[n - 1] - v[0];
  String info = "生の値 " + String((long)avg) + " (" + String((int)n) + "回の平均、揺れ " + String((long)range) + ")";
  if (bleCalMv > 0) info += "、電池 " + String(bleCalMv / 1000.0f, 2) + "V";
  String warn = range > WCAL_WARN_RANGE ? "<br><b style='color:#b26a00'>値が揺れています。風や手が触れていないか確かめて、もう一度押すと確実です。</b>" : "";

  if (step == "check")
  {
    const float kg = (avg - c.zero) / c.perKg;
    wcalSensorPage(mac, "今の重さ: <b>" + String(kg, 2) + " kg</b><br>" + info + warn
                        + "<br><small>サーバーで「差し引く重さ」を設定していれば、ダッシュボードの表示はその分だけ少なくなります。</small>");
    return;
  }
  if (step == "zero")
  {
    c.zero = avg;
    c.flags |= WCAL_F_ZERO;
    String m = "ゼロ点を保存しました。" + info + warn;
    if (c.flags & WCAL_F_SPAN)
    {
      c.flags |= WCAL_F_PENDING;
      c.ts = ts;
      wcalSendSoon = true;
      m += "<br>今までの「1kgあたりの値」と合わせて、サーバーへ送ります。";
    }
    else
    {
      m += "<br>次に、重りを載せて「較正する」を押してください。";
    }
    wcalPut(mac, c);
    wcalSensorPage(mac, m);
    return;
  }
  // step == "span"
  const int32_t diff = avg - c.zero;
  if (diff > -1000 && diff < 1000)
  {
    wcalSensorPage(mac, "<b style='color:#c00'>重りを載せた値がゼロ点とほとんど変わりません。重りが載っているか確かめてください。</b><br>" + info);
    return;
  }
  c.perKg = (float)diff / (g / 1000.0f);
  c.calRaw = avg;
  c.calG = (uint32_t)g;
  c.flags |= WCAL_F_SPAN | WCAL_F_PENDING;
  c.flags &= (uint8_t)~WCAL_F_COMMON;
  c.ts = ts;
  wcalPut(mac, c);
  wcalSendSoon = true;
  wcalSensorPage(mac, "較正しました。1kgあたり " + String(c.perKg, 1) + "。" + info + warn
                      + (c.perKg < 0 ? "<br><b style='color:#b26a00'>重さを載せると値が減っています(ロードセルの緑と白が逆)。このままでも kg は正しく出ます。</b>" : "")
                      + "<br>サーバーへ送ります。「今の重さを測る」で確かめられます。");
}

// 全台共通の値: action=avg(重りで較正した台の平均にする) / set(値を入れる) / clear(消す)
void handleWcalCommon()
{
  if (!requireAuth()) return;
  const String a = server.arg("action");
  if (a == "avg")
  {
    int n = 0;
    const float avg = wcalAverage(n);
    if (n > 0) wcalSetCommon(avg);
  }
  else if (a == "set")
  {
    const float v = server.arg("value").toFloat();
    if (v > 0) wcalSetCommon(v);
  }
  else if (a == "clear")
  {
    wcalSetCommon(0);
  }
  redirectTo("/wcal");
}

// ====================================================================
// 14. 機器ID設定
// ====================================================================

void handleDeviceIDPage()
{
  if (!requireAuth()) return;

  String h = pageHead("機器ID設定");
  h += "<h1>機器ID設定</h1>";
  h += "<p>現在の機器ID：<b>" + htmlEscape(deviceID) + "</b></p>";
  h += "<form action='/saveid' method='POST'>";
  h += "<label for='deviceid'>新しい機器ID</label><br>";
  h += "<input type='text' id='deviceid' name='deviceid' ";
  h += "pattern='[a-z0-9]+([a-z0-9-]*[a-z0-9])?' maxlength='32' ";
  h += "value='" + htmlEscape(deviceID) + "' required>";
  h += "<br><small>半角英小文字(a-z)、数字(0-9)、ハイフン(-)のみ";
  h += "（先頭・末尾のハイフンは使用不可）</small><br><br>";
  h += "<input type='submit' value='保存'></form><br>";
  h += "<a href='/'>管理画面へ戻る</a>";
  h += "</body></html>";
  sendHtml(h);
}

void handleSaveDeviceID()
{
  if (!requireAuth()) return;
  Serial.println("SAVE DEVICE ID CALLED");

  if (!server.hasArg("deviceid"))
  {
    sendText(400, "機器IDが送信されていません。");
    return;
  }

  String id = server.arg("deviceid");
  id.trim();

  if (id.length() == 0)
  {
    sendText(400, "機器IDを入力してください。");
    return;
  }
  if (id.length() > 32)
  {
    sendText(400, "機器IDは32文字以内にしてください。");
    return;
  }
  if (id.startsWith("-"))
  {
    sendText(400, "機器IDの先頭にハイフンは使用できません。");
    return;
  }
  if (id.endsWith("-"))
  {
    sendText(400, "機器IDの末尾にハイフンは使用できません。");
    return;
  }

  for (unsigned int i = 0; i < id.length(); i++)
  {
    char c = id.charAt(i);
    bool ok = (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || (c == '-');
    if (!ok)
    {
      sendText(400, "機器IDは半角英小文字・数字・ハイフンのみ使用できます。");
      return;
    }
  }

  preferences.begin("wifi-config", false);
  size_t savedLength = preferences.putString("deviceID", id);
  preferences.end();

  if (savedLength == 0)
  {
    sendText(500, "機器IDの保存に失敗しました。");
    return;
  }

  deviceID = id;
  String newMdnsUrl = "http://" + makeMdnsHost(deviceID) + ".local/";

  String h = pageHead("機器ID保存");
  h += "<h1>機器IDを保存しました</h1>";
  h += "<p><b>機器ID : " + htmlEscape(deviceID) + "</b></p>";
  h += "<p>HPX機器は約2秒後に自動再起動します。</p>";
  h += "<p><b>新しい管理画面</b><br>";
  h += "<a href='" + newMdnsUrl + "'>" + newMdnsUrl + "</a></p>";
  h += "</body></html>";
  sendHtml(h);
  delay(1500);
  ESP.restart();
}

// ====================================================================
// 15. OTAファームウェア更新(管理画面からのアップロード)
// ====================================================================

void handleUpdatePage()
{
  if (!requireAuth()) return;

  String h = pageHead("ファームウェア更新");
  h += "<h1>ファームウェア更新</h1>";
  h += "<p>現在のバージョン: " + String(FW_VERSION) + "</p>";
  h += "<form method='POST' action='/update' enctype='multipart/form-data'>";
  h += "<input type='file' name='update' accept='.bin' required><br>";
  h += "<small>※ *.ino.bin ファイルのみ選択できます(bootloader・merged・partitions は不可)</small><br><br>";
  h += "<input type='submit' value='更新'></form><br>";
  h += "<h2>自動更新サーバーから</h2>";
  h += "<p>自動更新の確認先: " + (otaUrl.length() == 0 ? otaOffReason() : htmlEscape(otaUrl)) + "</p>";
  h += "<form action='/otanow' method='POST'><button type='submit'>今すぐ更新を確認</button></form><br>";
  h += "<a href='/'>管理画面へ戻る</a>";
  h += "</body></html>";
  sendHtml(h);
}

// OTAファームウェア受信・書込み処理
void handleUpdateUpload()
{
  HTTPUpload& upload = server.upload();

  if (upload.status == UPLOAD_FILE_START)
  {
    touch();
    otaReady = false;
    otaSuccess = false;
    otaMessage = "";

    Serial.println();
    Serial.print("Update: ");
    Serial.println(upload.filename);

    if (adminPass.length() > 0 && !loginCookieOk() && !server.authenticate("admin", adminPass.c_str()))
    {
      otaMessage = "認証に失敗しました。";
      return;
    }
    if (!upload.filename.endsWith(".ino.bin"))
    {
      otaMessage = "ファイル名が *.ino.bin ではありません。";
      return;
    }

    otaReady = Update.begin(UPDATE_SIZE_UNKNOWN);
    if (!otaReady)
    {
      otaMessage = "OTAを開始できません。";
      Serial.println("OTA開始失敗");
      Update.printError(Serial);
      return;
    }
    otaBusy = true;
    Serial.println("OTA開始成功");
  }
  else if (upload.status == UPLOAD_FILE_WRITE)
  {
    esp_task_wdt_reset();
    touch();

    static unsigned int count = 0;
    count++;
    if (count % 50 == 0) Serial.print("#");

    if (!otaReady) return;

    size_t written = Update.write(upload.buf, upload.currentSize);
    if (written != upload.currentSize)
    {
      Serial.println("OTA書き込み失敗");
      Update.printError(Serial);
      otaMessage = "書き込みに失敗しました。";
      otaReady = false;
      otaSuccess = false;
      Update.abort();
      otaBusy = false;
    }
  }
  else if (upload.status == UPLOAD_FILE_END)
  {
    if (!otaReady)
    {
      otaSuccess = false;
      otaBusy = false;
      return;
    }

    otaSuccess = Update.end(true);
    if (otaSuccess)
    {
      Serial.print("OTA成功、サイズ=");
      Serial.println(upload.totalSize);
    }
    else
    {
      otaMessage = "更新の確定に失敗しました(ファイルが正しいか確認してください)。";
      Serial.println("OTA終了処理失敗");
      Update.printError(Serial);
      otaBusy = false;
    }
  }
  else if (upload.status == UPLOAD_FILE_ABORTED)
  {
    otaReady = false;
    otaSuccess = false;
    otaBusy = false;
    Update.abort();
    Serial.println("OTAが中断されました");
  }
}

// OTA更新完了判定と再起動処理
void handleUpdateFinish()
{
  if (!requireAuth()) return;

  if (otaSuccess && !Update.hasError())
  {
    String h;
    h += "<!DOCTYPE html><html lang='ja'><head>";
    h += "<meta charset='UTF-8'>";
    h += "<meta name='viewport' content='width=device-width, initial-scale=1.0'>";
    h += "<meta http-equiv='refresh' content='25;url=/'>";
    h += PAGE_CSS;
    h += "<title>OTA更新成功</title></head><body>";
    h += "<h1>ファームウェア更新成功</h1>";
    h += "<p>HPX機器を再起動します。25秒後に管理画面へ戻ります。</p>";
    h += "</body></html>";
    sendHtml(h);
    delay(1500);
    ESP.restart();
  }
  else
  {
    otaBusy = false;
    String m = (otaMessage.length() > 0) ? otaMessage : String("ファームウェア更新に失敗しました。");
    sendText(500, m + " 再起動しません。シリアルモニターを確認してください。");
    Serial.println("OTA failed. hpx will not restart.");
  }
}

// ====================================================================
// 15b. 設定の書き出し・読み込み (v1.43、Core の引っ越し・控え)
//   古い Core の管理画面で設定をファイル(.json)に書き出し、新しい Core で読み込むと、
//   センサの登録・重量センサの較正・ネットワーク・送信先などが一度に入る。
//   ファイルは書き出したときの形だけを読む(入れ子のない "キー":値 の並び)。
//   入れないもの: 設定用 Wi-Fi のパスワード(機器のラベルのもの)、電圧チェックの補正値(基板ごとのくせ)、記録
// ====================================================================

static const size_t CFG_FILE_MAX = 16384;
String cfgImportBuf;
bool cfgImportAuthOk = false;
bool cfgImportTooBig = false;

String cfgJsonEsc(const String& s)
{
  String o;
  o.reserve(s.length() + 8);
  for (unsigned int i = 0; i < s.length(); i++)
  {
    const char c = s.charAt(i);
    if (c == '"' || c == '\\') { o += '\\'; o += c; }
    else if (c == '\n') o += "\\n";
    else if (c == '\r') o += "\\r";
    else if (c == '\t') o += "\\t";
    else if ((uint8_t)c < 0x20)
    {
      char b[8];
      snprintf(b, sizeof(b), "\\u%04x", (unsigned)(uint8_t)c);
      o += b;
    }
    else o += c;
  }
  return o;
}

void cfgPutStr(String& j, const String& k, const String& v) { j += ",\n\"" + k + "\":\"" + cfgJsonEsc(v) + "\""; }
void cfgPutNum(String& j, const String& k, const String& v) { j += ",\n\"" + k + "\":" + v; }

String cfgHex(const uint8_t* p, size_t n)
{
  static const char* const X = "0123456789abcdef";
  String o;
  o.reserve(n * 2);
  for (size_t i = 0; i < n; i++) { o += X[p[i] >> 4]; o += X[p[i] & 15]; }
  return o;
}

int cfgHexDigit(char c)
{
  if (c >= '0' && c <= '9') return c - '0';
  if (c >= 'a' && c <= 'f') return c - 'a' + 10;
  if (c >= 'A' && c <= 'F') return c - 'A' + 10;
  return -1;
}

bool cfgUnhex(const String& h, uint8_t* p, size_t n)
{
  if (h.length() != n * 2) return false;
  for (size_t i = 0; i < n; i++)
  {
    const int a = cfgHexDigit(h.charAt(i * 2)), b = cfgHexDigit(h.charAt(i * 2 + 1));
    if (a < 0 || b < 0) return false;
    p[i] = (uint8_t)(a * 16 + b);
  }
  return true;
}

String cfgExportJson()
{
  String j;
  j.reserve(3000);
  j = "{\"hpx_core_settings\":1";
  cfgPutNum(j, "fw", String(FW_BUILD));
  cfgPutStr(j, "from_uid", deviceUid);
  cfgPutStr(j, "from_id", deviceID);
  cfgPutStr(j, "saved", nowText());
  cfgPutNum(j, "net", String((int)netType));
  cfgPutStr(j, "ssid", cfgSsid);
  cfgPutStr(j, "password", cfgPass);
  cfgPutStr(j, "adminpw", adminPass);
  // v1.45: 機器ID は移さない(同じ機器IDの HPX-Core が2台になると混乱するため。新しい機器は自分の機器IDのまま)
  cfgPutNum(j, "mode", String((int)powerMode));
  cfgPutNum(j, "bleiv", String((int)bleIntervalMin));
  cfgPutStr(j, "surl", serverUrl);
  cfgPutStr(j, "stoken", serverToken);
  cfgPutNum(j, "ota", autoOta ? "1" : "0");
  cfgPutNum(j, "lanap", lanApOn ? "1" : "0");
  cfgPutStr(j, "apn", lteApn);
  cfgPutStr(j, "apnu", lteUser);
  cfgPutStr(j, "apnp", ltePassw);
  cfgPutNum(j, "vchk", vchkOn ? "1" : "0");
  cfgPutNum(j, "vsol", vsolOn ? "1" : "0");
  cfgPutNum(j, "camrly", camRelayOn ? "1" : "0");   // v1.49
  cfgPutNum(j, "vbb", String((int)batAaBoard));
  cfgPutNum(j, "bnext", String((int)bleSensNext));
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    if (bleSens[i].sid == 0) continue;
    cfgPutNum(j, "s" + String(i), String((int)bleSens[i].sid));
    cfgPutStr(j, "m" + String(i), String(bleSens[i].mac));
    cfgPutStr(j, "n" + String(i), String(bleSens[i].name));
    WCal c;
    if (wcalGet(String(bleSens[i].mac), c)) cfgPutStr(j, "w" + String(i), cfgHex((const uint8_t*)&c, sizeof(c)));
  }
  const float wc = wcalCommon();
  if (wc != 0) cfgPutNum(j, "wcom", String(wc, 4));
  j += "\n}\n";
  return j;
}

// "キー": の直後(空白を飛ばした位置)を探す。文字列の中の " は必ず \" になっているので、値の中には当たらない
bool cfgFind(const String& j, const String& key, int& pos)
{
  const String pat = "\"" + key + "\":";
  const int p = j.indexOf(pat);
  if (p < 0) return false;
  pos = p + pat.length();
  while (pos < (int)j.length() && (j[pos] == ' ' || j[pos] == '\n' || j[pos] == '\r' || j[pos] == '\t')) pos++;
  return pos < (int)j.length();
}

bool cfgStr(const String& j, const String& key, String& out)
{
  int p;
  if (!cfgFind(j, key, p) || j[p] != '"') return false;
  String o;
  for (p++; p < (int)j.length(); p++)
  {
    char c = j[p];
    if (c == '"') { out = o; return true; }
    if (c != '\\') { o += c; continue; }
    if (++p >= (int)j.length()) return false;
    c = j[p];
    if (c == 'n') o += '\n';
    else if (c == 'r') o += '\r';
    else if (c == 't') o += '\t';
    else if (c == 'u')
    {
      if (p + 4 >= (int)j.length()) return false;
      unsigned v = 0;
      for (int k = 1; k <= 4; k++)
      {
        const int d = cfgHexDigit(j[p + k]);
        if (d < 0) return false;
        v = v * 16 + d;
      }
      p += 4;
      if (v < 0x80) o += (char)v;
      else if (v < 0x800) { o += (char)(0xC0 | (v >> 6)); o += (char)(0x80 | (v & 0x3F)); }
      else { o += (char)(0xE0 | (v >> 12)); o += (char)(0x80 | ((v >> 6) & 0x3F)); o += (char)(0x80 | (v & 0x3F)); }
    }
    else o += c;   // \" \\ \/
  }
  return false;
}

bool cfgNum(const String& j, const String& key, long& out)
{
  int p;
  if (!cfgFind(j, key, p)) return false;
  int e = p;
  while (e < (int)j.length() && ((j[e] >= '0' && j[e] <= '9') || j[e] == '-' || j[e] == '.')) e++;
  if (e == p) return false;
  out = j.substring(p, e).toInt();
  return true;
}

bool cfgFloat(const String& j, const String& key, float& out)
{
  int p;
  if (!cfgFind(j, key, p)) return false;
  int e = p;
  while (e < (int)j.length() && ((j[e] >= '0' && j[e] <= '9') || j[e] == '-' || j[e] == '.')) e++;
  if (e == p) return false;
  out = j.substring(p, e).toFloat();
  return true;
}

// 読み込んだファイルを本体に保存する。うまくいけば ""、だめならわけを返す
String cfgImportApply(const String& j)
{
  if (j.indexOf("\"hpx_core_settings\":1") < 0) return "HPX-Core の設定ファイルではありません(管理画面の「設定を書き出す」で作ったファイルを選んでください)。";
  String from;
  if (cfgStr(j, "from_uid", from) && from == deviceUid) return "この HPX-Core 自身が書き出したファイルです。新しい HPX-Core で読み込んでください。";

  // センサは先に全部確かめる(形の正しいものだけ入れる)
  BleSensor ns[BLE_MAX_SENSORS];
  WCal nw[BLE_MAX_SENSORS];
  bool hasW[BLE_MAX_SENSORS];
  memset(ns, 0, sizeof(ns));
  memset(hasW, 0, sizeof(hasW));
  int count = 0;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
  {
    long sid;
    String mac, name, wh;
    if (!cfgNum(j, "s" + String(i), sid) || sid < 1 || sid > 255) continue;
    if (!cfgStr(j, "m" + String(i), mac) || !bleNormalizeMac(mac)) continue;
    cfgStr(j, "n" + String(i), name);
    name = bleCleanName(name);
    ns[i].sid = (uint8_t)sid;
    strncpy(ns[i].mac, mac.c_str(), sizeof(ns[i].mac) - 1);
    strncpy(ns[i].name, name.c_str(), sizeof(ns[i].name) - 1);
    if (cfgStr(j, "w" + String(i), wh) && cfgUnhex(wh, (uint8_t*)&nw[i], sizeof(WCal))) hasW[i] = true;
    count++;
  }

  long n;
  String s;
  preferences.begin("wifi-config", false);
  if (cfgNum(j, "net", n) && (n == NET_WIFI || n == NET_LAN || n == NET_LTE)) preferences.putUChar("net", (uint8_t)n);
  if (cfgStr(j, "ssid", s) && s.length() <= 32)
  {
    String pw;
    cfgStr(j, "password", pw);
    preferences.putString("ssid", s);
    preferences.putString("password", pw);
  }
  if (cfgStr(j, "adminpw", s) && s.length() >= 6 && s.length() <= 32) preferences.putString("adminpw", s);
  // v1.45: 古い版のファイルに機器ID("deviceID")が入っていても使わない
  if (cfgNum(j, "mode", n) && (n == MODE_ALWAYS_ON || n == MODE_DEEPSLEEP)) preferences.putUChar("mode", (uint8_t)n);
  if (cfgNum(j, "bleiv", n) && (n == 15 || n == 30 || n == 60)) preferences.putUShort("bleiv", (uint16_t)n);
  if (cfgStr(j, "surl", s)) preferences.putString("surl", s);
  if (cfgStr(j, "stoken", s)) preferences.putString("stoken", s);
  if (cfgNum(j, "ota", n)) { preferences.putBool("ota", n != 0); preferences.remove("murl"); }
  if (cfgNum(j, "lanap", n)) preferences.putBool("lanap", n != 0);
  if (cfgStr(j, "apn", s)) preferences.putString("apn", s);
  if (cfgStr(j, "apnu", s)) preferences.putString("apnu", s);
  if (cfgStr(j, "apnp", s)) preferences.putString("apnp", s);
  if (cfgNum(j, "vchk", n)) preferences.putBool("vchk", n != 0);
  if (cfgNum(j, "vsol", n)) preferences.putBool("vsol", n != 0);
  if (cfgNum(j, "camrly", n)) preferences.putBool("camrly", n != 0);   // v1.49
  if (cfgNum(j, "vbb", n)) preferences.putUChar("vbb", (n >= 0 && n <= 2) ? (uint8_t)n : 0);
  // センサの登録は、ファイルのものにそっくり入れ替える
  memcpy(bleSens, ns, sizeof(bleSens));
  bleSensNext = (cfgNum(j, "bnext", n) && n >= 1 && n <= 255) ? (uint8_t)n : 1;
  for (int i = 0; i < BLE_MAX_SENSORS; i++)
    if (bleSens[i].sid >= bleSensNext && bleSensNext != 0) bleSensNext = (uint8_t)(bleSens[i].sid + 1);
  if (bleSensNext == 0) bleSensNext = 1;
  bleSensPersist(preferences);
  preferences.remove("blemac");
  preferences.end();

  // 重量センサの較正
  Preferences w;
  if (w.begin("hpxwcal", false))
  {
    w.clear();
    float wc;
    if (cfgFloat(j, "wcom", wc) && wc != 0) w.putFloat("common", wc);
    for (int i = 0; i < BLE_MAX_SENSORS; i++)
      if (bleSens[i].sid != 0 && hasW[i]) w.putBytes(wcalKey(String(bleSens[i].mac)).c_str(), &nw[i], sizeof(WCal));
    w.end();
  }
  // この機器にたまっていた記録は、センサの番号が変わるので消す
  bleLogClear();
  Serial.printf("CFG import: %d sensors\n", count);
  return "";
}

void handleCfgPage()
{
  // 設定用 Wi-Fi の画面(まだ何も設定していない機器)からも開ける。管理パスワードを設定済みの機器は管理画面から
  if (apMode && adminPass.length() > 0)
  {
    sendText(403, "管理画面のパスワードを設定済みの機器です。ネットにつないでから、管理画面の「設定の書き出し・読み込み」で読み込んでください。");
    return;
  }
  if (!requireAuth()) return;
  String h = pageHead("設定の書き出し・読み込み");
  h += "<h1>設定の書き出し・読み込み</h1>";
  h += "<p>HPX-Core を入れ替える(引っ越す)ときに使います。古い HPX-Core で「設定を書き出す」を押してファイルを保存し、";
  h += "新しい HPX-Core のこの画面で「設定を読み込む」からそのファイルを選びます。ふだんの控えにもなります。</p>";
  h += "<p>移すもの: センサの登録(名前も)、重量センサの較正、接続方法と Wi-Fi、管理画面のパスワード、動作モード、保存間隔、送信先とトークン、自動更新、LTE-M の APN、電圧の測り方。<br>";
  h += "移さないもの: 機器ID(新しい HPX-Core は自分の機器IDのまま)、設定用 Wi-Fi のパスワード(機器のラベルのもの)、電圧チェックの補正値(基板ごとのくせ)、まだ送っていない記録。</p>";
  if (!apMode)
  {
    h += "<h2>設定を書き出す</h2>";
    h += "<p style='color:#c00'>ファイルには Wi-Fi のパスワードとサーバーのトークンが入ります。人に渡したり、ネットに上げたりしないでください。</p>";
    h += "<p>引っ越しの前に、トップの「今すぐ計測してサーバーへ送信」で記録を送り切っておいてください。</p>";
    h += "<p><a href='/cfgexport'><button type='button'>設定を書き出す</button></a></p>";
  }
  h += "<h2>設定を読み込む</h2>";
  h += "<p>今の設定とセンサの登録は、ファイルの内容に入れ替わります。この機器にたまっていた記録は消えます。読み込んだら再起動します。</p>";
  h += "<p>同じセンサを2台の HPX-Core で受けないよう、古い HPX-Core の電源は切っておいてください。</p>";
  h += "<form method='POST' action='/cfgimport' enctype='multipart/form-data'>";
  h += "<input type='file' name='cfg' accept='.json,application/json' required><br><br>";
  h += "<input type='submit' value='読み込んで再起動'></form>";
  h += "<p><a href='/'>" + String(apMode ? "ネットワーク設定へ戻る" : "管理画面へ戻る") + "</a></p>";
  h += "</body></html>";
  sendHtml(h);
}

void handleCfgExport()
{
  if (!requireAuth()) return;
  String name = deviceID;
  for (unsigned int i = 0; i < name.length(); i++)
  {
    const char c = name.charAt(i);
    if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || c == '-' || c == '_')) name.setCharAt(i, '_');
  }
  String day = "";
  if (timeValid())
  {
    const String t = nowText();   // "YYYY-MM-DD HH:MM:SS"
    day = "_" + t.substring(0, 4) + t.substring(5, 7) + t.substring(8, 10);
  }
  server.sendHeader("Content-Disposition", "attachment; filename=\"hpx-core-settings_" + name + day + ".json\"");
  server.sendHeader("Cache-Control", "no-store");
  server.send(200, "application/json; charset=utf-8", cfgExportJson());
}

void handleCfgUpload()
{
  HTTPUpload& up = server.upload();
  if (up.status == UPLOAD_FILE_START)
  {
    touch();
    cfgImportBuf = "";
    cfgImportTooBig = false;
    cfgImportAuthOk = adminPass.length() == 0 || loginCookieOk() || server.authenticate("admin", adminPass.c_str());
  }
  else if (up.status == UPLOAD_FILE_WRITE)
  {
    if (!cfgImportAuthOk || cfgImportTooBig) return;
    if (cfgImportBuf.length() + up.currentSize > CFG_FILE_MAX) { cfgImportTooBig = true; cfgImportBuf = ""; return; }
    cfgImportBuf.concat((const char*)up.buf, up.currentSize);
  }
  else if (up.status == UPLOAD_FILE_ABORTED)
  {
    cfgImportBuf = "";
  }
}

void handleCfgImport()
{
  if (apMode && adminPass.length() > 0)
  {
    sendText(403, "管理画面のパスワードを設定済みの機器です。ネットにつないでから、管理画面の「設定の書き出し・読み込み」で読み込んでください。");
    return;
  }
  if (!requireAuth()) return;
  String err;
  if (!cfgImportAuthOk) err = "認証に失敗しました。";
  else if (cfgImportTooBig) err = "ファイルが大きすぎます。管理画面で書き出した設定ファイルを選んでください。";
  else if (cfgImportBuf.length() == 0) err = "ファイルが空です。";
  else err = cfgImportApply(cfgImportBuf);
  cfgImportBuf = "";
  if (err.length() > 0)
  {
    String h = pageHead("読み込めませんでした");
    h += "<h1>読み込めませんでした</h1><p>" + htmlEscape(err) + "</p><p>設定は変えていません。</p>";
    h += "<p><a href='/cfg'>もどる</a></p></body></html>";
    sendHtml(h);
    return;
  }
  loadConfig();   // 画面に出す名前などを新しい値に
  String h = pageHead("読み込みました");
  h += "<meta http-equiv='refresh' content='30;url=/'>";
  h += "<h1>設定を読み込みました</h1>";
  h += "<p>センサ " + String(bleSensCount()) + " 台を登録しました。HPX機器を再起動します。</p>";
  h += "<p>再起動したら、読み込んだ Wi-Fi(または有線LAN・LTE-M)でサーバーへ送り始めます。";
  h += "管理画面は <a href='http://" + mdnsHost + ".local/'>http://" + mdnsHost + ".local/</a> で開けます(管理画面のパスワードは古い HPX-Core と同じ)。</p>";
  h += "<p><b>次にすること:</b> HPX-note のセンサページで「HPX-Core の引っ越し」を開き、古い HPX-Core から新しい HPX-Core へ引き継いでください。";
  h += "蜂場・巣箱の紐づけと、これまでのグラフがそのまま続きます。</p>";
  h += "</body></html>";
  sendHtml(h);
  delay(2000);
  ESP.restart();
}

// ====================================================================
// 16. Wi-Fi再設定・工場出荷
// ====================================================================

void handleWiFiResetPage()
{
  if (!requireAuth()) return;

  String h = pageHead("ネットワーク再設定");
  h += "<h1>ネットワーク再設定</h1>";
  h += "<p>保存済みのSSIDとWi-Fiパスワード、接続方法(Wi-Fi・有線LAN)を削除します。</p>";
  h += "<p>ルーターの設定変更や交換をする前に行ってください。</p>";
  h += "<p>機器IDと管理パスワードは削除されません。</p>";
  h += "<p>削除後HPX機器は再起動し、設定用のWi-Fi「HPX-Setup-" + deviceUid.substring(8) + "」を起動します。";
  h += "パスワードは機器のラベルに記載のものです。</p>";
  h += "<form action='/resetwifi' method='POST'>";
  h += "<button type='submit' style='color:red' ";
  h += "onclick='return confirm(\"Wi-Fi設定を削除します。よろしいですか？\")'>";
  h += "Wi-Fi設定を削除して再起動</button></form><br>";
  h += "<a href='/'>削除せずに管理画面へ戻る</a>";
  h += "</body></html>";
  sendHtml(h);
}

void handleWiFiReset()
{
  if (!requireAuth()) return;
  Serial.println("RESET WIFI SETTINGS CALLED");

  preferences.begin("wifi-config", false);
  bool ssidRemoved = preferences.remove("ssid");
  bool passwordRemoved = preferences.remove("password");
  preferences.remove("net");
  preferences.end();

  Serial.print("SSID removed: ");
  Serial.println(ssidRemoved ? "yes" : "not found or failed");
  Serial.print("Password removed: ");
  Serial.println(passwordRemoved ? "yes" : "not found or failed");

  String h = pageHead("ネットワーク設定削除");
  h += "<h1>ネットワーク設定を削除しました</h1>";
  h += "<p>機器ID「" + htmlEscape(deviceID) + "」は保持されています。</p>";
  h += "<p>HPX機器は約2秒後に再起動します。</p>";
  h += "<p>再起動後、設定用Wi-Fi「HPX-Setup-" + deviceUid.substring(8) + "」(パスワードは機器のラベル)へ接続してください。</p>";
  h += "<p><a href='http://192.168.4.1/'>初期設定画面</a></p>";
  h += "</body></html>";
  sendHtml(h);
  delay(2000);
  ESP.restart();
}

void handleFactoryResetPage()
{
  if (!requireAuth()) return;

  String h = pageHead("工場出荷状態へ戻す");
  h += "<h1>工場出荷状態へ戻す</h1>";
  h += "<p>Wi-Fi設定、機器ID、管理パスワード、動作設定をすべて削除します。</p>";
  h += "<p>ファームウェアは現状のままです。</p>";
  h += "<p>再起動後は初回起動状態になります。</p>";
  h += "<form action='/factory-reset' method='POST'>";
  h += "<button type='submit' style='color:red' ";
  h += "onclick='return confirm(\"本当に工場出荷状態へ戻しますか？\")'>";
  h += "工場出荷状態へ戻す</button></form><br>";
  h += "<a href='/'>管理画面へ戻る</a>";
  h += "</body></html>";
  sendHtml(h);
}

void handleFactoryReset()
{
  if (!requireAuth()) return;
  Serial.println("FACTORY RESET CALLED");

  doFactoryReset();

  String h = pageHead("工場出荷状態");
  h += "<h1>工場出荷状態へ戻しました</h1>";
  h += "<p>HPX機器は約2秒後に再起動します。</p>";
  h += "<p>再起動後、設定用Wi-Fi「HPX-Setup-" + deviceUid.substring(8) + "」(パスワードは機器のラベル)へ接続してください。</p>";
  h += "<p><a href='http://192.168.4.1/'>初期設定画面</a></p>";
  h += "</body></html>";
  sendHtml(h);
  delay(2000);
  ESP.restart();
}

// ====================================================================
// 17. 通常時のWebサーバー
// ====================================================================

void startNormalServer()
{
  if (MDNS.begin(mdnsHost.c_str()))
  {
    mdnsStarted = true;
    MDNS.addService("http", "tcp", 80);
    Serial.print("mDNS started: http://");
    Serial.print(mdnsHost);
    Serial.println(".local/");
  }
  else
  {
    mdnsStarted = false;
    Serial.println("mDNS start failed.");
  }

  {
    static const char* hdrKeys[] = {"Cookie", "Content-Type"};   // v1.36: 画面のログイン(クッキー)を読む。v1.49: 中継で写真の種類を読む
    server.collectHeaders(hdrKeys, 2);
  }
  server.on("/login", HTTP_GET, handleLoginPage);
  server.on("/login", HTTP_POST, handleLoginPost);
  server.on("/", HTTP_GET, handleMainPage);
  server.on("/runnow", HTTP_POST, handleRunNow);
  server.on("/otanow", HTTP_POST, handleOtaCheckNow);   // v1.38
  server.on("/sleepnow", HTTP_POST, handleSleepNow);
  server.on("/settings", HTTP_GET, handleSettingsPage);
  server.on("/savesettings", HTTP_POST, handleSettingsSave);
  server.on("/blesensors", HTTP_GET, handleBleSensors);
  server.on("/blescan", HTTP_POST, handleBleScan);
  server.on("/bleadd", HTTP_POST, handleBleAdd);
  server.on("/bledel", HTTP_POST, handleBleDel);
  server.on("/blelog", HTTP_GET, handleBleLog);
  server.on("/blelog.csv", HTTP_GET, handleBleCsv);
  server.on("/bleclear", HTTP_POST, handleBleClear);
  server.on("/wcal", HTTP_GET, handleWcalList);
  server.on("/wcalsensor", HTTP_GET, handleWcalSensor);
  server.on("/wcalmeasure", HTTP_POST, handleWcalMeasure);
  server.on("/wcalcommon", HTTP_POST, handleWcalCommon);
  server.on("/deviceid", HTTP_GET, handleDeviceIDPage);
  server.on("/saveid", HTTP_POST, handleSaveDeviceID);
  server.on("/cfg", HTTP_GET, handleCfgPage);   // v1.43: 設定の書き出し・読み込み
  server.on("/cfgexport", HTTP_GET, handleCfgExport);
  server.on("/cfgimport", HTTP_POST, handleCfgImport, handleCfgUpload);
  server.on("/update", HTTP_GET, handleUpdatePage);
  server.on("/update", HTTP_POST, handleUpdateFinish, handleUpdateUpload);
  server.on("/wifi-reset", HTTP_GET, handleWiFiResetPage);
  server.on("/resetwifi", HTTP_POST, handleWiFiReset);
  server.on("/factory-reset-page", HTTP_GET, handleFactoryResetPage);
  server.on("/factory-reset", HTTP_POST, handleFactoryReset);
  addCamRelayRoutes();   // v1.49: HPX-CAM の写真の中継(管理画面を開いている間も。HPX-CAM の接続テスト用)
  server.onNotFound([]()
  {
    Serial.print("404 : ");
    Serial.println(server.uri());
    // v1.36: 管理用 Wi-Fi から来た知らない URL(iPhone などの接続確認)は管理画面へ案内する
    if (lanApStarted && server.client().localIP() == WiFi.softAPIP())
    {
      server.sendHeader("Location", "http://" + WiFi.softAPIP().toString() + "/", true);
      server.send(302, "text/plain", "");
      return;
    }
    server.send(404, "text/plain", "Not Found");
  });

  server.begin();
  Serial.println("WebServer started");
}

// ネットが切れたときの復旧(有線LANはケーブルが戻れば自動でIPアドレスをもらい直す)
void wifiWatch(uint32_t now)
{
  if (netConnected())
  {
    wifiDownSinceMs = 0;
    return;
  }

  if (wifiDownSinceMs == 0) wifiDownSinceMs = (now == 0) ? 1 : now;

  if (netType == NET_WIFI && now - lastReconnectMs >= 30000)
  {
    lastReconnectMs = now;
    WiFi.reconnect();
  }

  // v1.36: 有線LAN・LTE-M で管理用 Wi-Fi を出しているときは、管理画面を使えるように眠らない
  // (誰も操作しなければ loop() の MAINT_IDLE_MS で眠る)。スマートフォンがつながっている間は再起動もしない
  const bool adminAp = lanApStarted;
  const bool adminInUse = adminAp && WiFi.softAPgetStationNum() > 0;
  if (powerMode == MODE_DEEPSLEEP)
  {
    if (!adminAp && now - wifiDownSinceMs > 120000) goToSleep(normalSleepSec());  // 保守中でも繋がらなければ眠る
  }
  else if (!adminInUse && now - wifiDownSinceMs > WIFI_DOWN_RESTART_MS)
  {
    Serial.println("Network down too long. Restarting.");
    ESP.restart();
  }
}

// ====================================================================
// 18. システム処理
// ====================================================================

// v1.26: 前回の起動で最後に通った場所の名前
const char* stageText(uint32_t s)
{
  switch (s)
  {
    case 1: return "起動の始め";
    case 2: return "工場出荷リセットのボタン待ち";
    case 3: return "設定の読み込み";
    case 4: return "ネットへの接続";
    case 5: return "管理画面の開始";
    case 6: return "時刻合わせ(NTP)";
    case 7: return "BLEセンサの受信";
    case 8: return "サーバーへの送信";
    case 9: return "ファーム更新の確認";
    case 10: return "ふだんの動作(管理画面の待ち受け)";
    default: return "不明";
  }
}

void setup()
{
  Serial.begin(115200);
  lastStage = ((rtcStage & 0xFF000000UL) == 0x5A000000UL) ? (rtcStage & 0xFFUL) : 0;
  stage(1);

  esp_reset_reason_t reason = esp_reset_reason();
  timerWake = (esp_sleep_get_wakeup_cause() == ESP_SLEEP_WAKEUP_TIMER);
  powerOnBoot = (reason == ESP_RST_POWERON || reason == ESP_RST_EXT);
  maintenanceBoot = powerOnBoot || (reason == ESP_RST_SW);
  delay(timerWake ? 20 : 300);

  initRtc(powerOnBoot);
  rtcBootCount++;
  // v1.26: 電源を入れた直後のブラウンアウト・クラッシュ(panic・ウォッチドッグ)も電源オンとみなして保守モードにする。
  // 電源モジュールなどでは、電源を入れた直後や Wi-Fi を始めた瞬間に電圧がゆれて、1回目の起動が止まることがある
  // (TARO 2026-11-14: ELEGOO + 電源モジュールで「panic」を確認)。
  // 電池で長く動いていた機器(起動回数が多い)のときは電池切れ間際とみて、これまでどおり計測だけしてすぐ眠る
  if (!timerWake && rtcBootCount <= 3 &&
      (reason == ESP_RST_BROWNOUT || reason == ESP_RST_PANIC || reason == ESP_RST_INT_WDT ||
       reason == ESP_RST_TASK_WDT || reason == ESP_RST_WDT))
    maintenanceBoot = true;
  setenv("TZ", "JST-9", 1);
  tzset();
  WiFi.persistent(false);
  initDeviceUid();
  setupWdt();

  // RESET直後の3秒間だけ、BOOT長押しによる工場出荷リセットを受け付ける
  stage(2);
  if (powerOnBoot) checkBootFactoryReset();

  stage(3);
  loadConfig();
  if (useLte())   // 眠る前に固定した D4 を放す(5V は切ったまま)
  {
    pinMode(LTE_PWR_PIN, OUTPUT);
    digitalWrite(LTE_PWR_PIN, LTE_PWR_ON_LEVEL == HIGH ? LOW : HIGH);
    gpio_hold_dis((gpio_num_t)LTE_PWR_PIN);
  }

  Serial.println();
  Serial.printf("VERSION %s (build %d) / id %s / uid %s\n", FW_VERSION, FW_BUILD, deviceID.c_str(), deviceUid.c_str());
  Serial.printf("reset=%s timer_wake=%d mode=%d interval=%dmin boot#%lu\n",
                resetReasonStr(), (int)timerWake, (int)powerMode, (int)bleIntervalMin, (unsigned long)rtcBootCount);
  checkPendingVerify();

  // 連続クラッシュ(電池切れ間際のブラウンアウト等)で電池を使い切らないよう、3回続いたら1時間眠る
  bool crashed = (reason == ESP_RST_PANIC || reason == ESP_RST_INT_WDT || reason == ESP_RST_TASK_WDT ||
                  reason == ESP_RST_WDT || reason == ESP_RST_BROWNOUT);
  if (crashed) rtcCrashCount++;
  else if (!timerWake) rtcCrashCount = 0;
  if (rtcCrashCount >= 3 && powerMode == MODE_DEEPSLEEP)
  {
    Serial.println("Repeated crashes. Sleeping 1 hour.");
    rtcCrashCount = 0;
    goToSleep(3600);
  }

  // ネット未設定 → 設定用AP
  if (!netConfigured())
  {
    startConfigAP(false);
    return;
  }

  // スリープ機の通常復帰: 計測して送信し、すぐ眠る
  bool wantServer = (powerMode == MODE_ALWAYS_ON) || maintenanceBoot;
  if (!wantServer)
  {
    measureOnlyBoot();  // 戻らない
    return;
  }

  // 保守モード または 常時稼働
  // v1.36: 有線LAN・LTE-M の管理用 Wi-Fi は、ネットにつなぐ前に出す
  // (TARO 2026-11-23: 有線LANがつながったあとに出すと、iPhone は 192.168.4.2 をもらえるのに 192.168.4.1 の画面が開かなかった)
  startLanAp(false);
  Serial.println("Connecting (" + netName() + ")...");
  stage(4);
  if (!connectNet(WIFI_CONNECT_TIMEOUT_MS))
  {
    if (netType == NET_WIFI)
    {
      startConfigAP(true);
      return;
    }
    // v1.36: 有線LAN・LTE-M は、つながらなくても管理画面を開けるようにする(理由は管理画面に出す)
    Serial.println(netName() + ": not connected. Admin page stays open on the admin Wi-Fi.");
  }
  else
  {
    Serial.print("IP = ");
    Serial.println(netLocalIP());
  }
  startLanAp(!netConnected());   // 有線LAN・LTE-M のとき、管理画面用の Wi-Fi を出す(つながらないときは必ず)
  if (lanApStarted) Serial.println(netifDiagText());   // v1.36 診断
  stage(5);
  startNormalServer();
  lastActivityMs = millis();

  bool ok = runCycle(allowOtaNow());
  if (ok) rtcFailStreak = 0;
  nextCycleMs = millis() + secToNextCycle() * 1000UL;
  stage(10);
}

void loop()
{
  esp_task_wdt_reset();

  if (apMode)
  {
    apLoop();
    validateLoop();
    delay(2);
    return;
  }

  // handleClient() の中で lastActivityMs が更新されるため、現在時刻はその後に取得する。
  // (先に取ると now < lastActivityMs になり、符号なしの引き算が巨大な値になって
  //  最初のアクセス直後にスリープしてしまう)
  if (lanApStarted)
  {
    dnsServer.processNextRequest();
    static int lastSta = -1;   // v1.36 診断: 管理用 Wi-Fi につないでいる台数が変わったらシリアルに出す
    const int sta = WiFi.softAPgetStationNum();
    if (sta != lastSta)
    {
      lastSta = sta;
      Serial.printf("admin AP clients: %d\n", sta);
    }
  }
  server.handleClient();
  const uint32_t now = millis();
  wifiWatch(now);
  validateLoop();

  if (sleepRequested)
  {
    delay(300);
    goToSleep(normalSleepSec());
  }

  // v1.38: 「今すぐ更新を確認」で新しい版があったとき(画面を返したあとで更新する)
  if (otaNowPending && !otaBusy)
  {
    otaNowPending = false;
    delay(500);   // 画面がブラウザに届くのを待つ
    if (netConnected())
    {
      if (timeValid()) rtcLastOta = (int64_t)time(nullptr);
      checkHttpsOta();   // 成功すれば再起動して戻らない
    }
  }

  // 重量センサの較正を保存した直後・センサを登録/削除した直後は、次の区切りを待たずにサーバーへ送る
  if (wcalSendSoon && !otaBusy && netConnected())
  {
    wcalSendSoon = false;
    runCycle(false);
  }

  if (powerMode == MODE_ALWAYS_ON)
  {
    if ((int32_t)(now - nextCycleMs) >= 0)
    {
      runCycle(allowOtaNow());
      nextCycleMs = millis() + secToNextCycle() * 1000UL;
    }
  }
  else if (!otaBusy && (now - lastActivityMs) > MAINT_IDLE_MS)
  {
    goToSleep(normalSleepSec());
  }

  delay(2);
}
