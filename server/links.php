<?php
// 連携: 養蜂に関わる外部のサービス・ページへのリンク (歯車メニューの「連携」、2026-12-17 TARO)。
//   リンクは別のウィンドウで開く。HPX-note からデータは送らない。
//   日本養蜂協会の蜜蜂被害報告書へのリンクは、協会の担当者から了承を得ている (TARO)。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';

// [名前, URL, 説明]
const LK_LIST = [
    ['被害報告書を出す（日蜂協）', 'https://beekeeping.or.jp/higaihoukokusho/',
        '日本養蜂協会の「蜜蜂被害報告書」(ウェブ版) を開きます。ダニ・農薬・野生鳥獣・自然災害などで蜜蜂の被害があったときに報告します。'],
];

page_head('連携 - ' . S_TITLE, 'links.php');
echo flash_html();
echo '<h1>連携</h1><p class="muted">養蜂に関わるほかのサービスのページを開きます。別のウィンドウで開きます。</p>';
foreach (LK_LIST as [$name, $url, $desc]) {
    echo '<div class="card"><p style="margin:.2em 0"><a href="' . h($url) . '" target="_blank" rel="noopener"><b>' . h($name) . '</b> ↗</a></p>'
        . '<p class="muted" style="margin:.3em 0">' . h($desc) . '</p></div>';
}
echo '</body></html>';
