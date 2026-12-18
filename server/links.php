<?php
// 連携: 養蜂に関わる外部のサービスへのリンク (歯車メニューの「連携」、センサの上。2026-12-18 TARO)。
//   リンクは別のウィンドウで開く。HPX-note からデータは送らない。
//   日本養蜂協会の蜜蜂被害報告書へのリンクは、協会の担当者から了承を得ている (TARO)。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';

// [見出し, 運営, URL, 説明 (行ごと), ボタンの文字]
const LK_LIST = [
    ['クマ情報の投稿', 'くまっぷ', 'https://kumap-xenon.web.app/',
        ['クマを見たり、痕跡を見つけたり、被害を受けたら、ぜひ情報を共有してください。', 'マップをクリックすると「情報提供」できます。', '地図右上の📍を押すと現在地を表示します。'], 'くまっぷを開く'],
    ['ミツバチ被害報告', '日本養蜂協会', 'https://beekeeping.or.jp/higaihoukokusho/',
        ['ダニ、農薬、野生鳥獣、自然災害などの被害を受けたら、ぜひ報告してください。'], '被害報告書を開く'],
];

page_head('連携 - ' . S_TITLE, 'links.php');
echo '<style>.lk h3{margin:.1em 0 .4em}.lk p{margin:.2em 0}.lk a.lkb{display:inline-block;margin:.5em 0 .1em;padding:8px 16px;background:#2e7d32;color:#fff;border-radius:6px;text-decoration:none;font-weight:bold}.lk a.lkb:hover{background:#1b5e20}</style>';
echo flash_html();
echo '<h1>連携</h1><p class="muted">養蜂に関わるほかのサービスのページを、別のウィンドウで開きます。</p>';
foreach (LK_LIST as [$title, $by, $url, $lines, $btn]) {
    echo '<div class="card lk"><h3>' . h($title) . ' <span class="muted">－' . h($by) . '</span></h3>';
    foreach ($lines as $l) echo '<p>' . h($l) . '</p>';
    echo '<a class="lkb" href="' . h($url) . '" target="_blank" rel="noopener">' . h($btn) . ' ↗</a></div>';
}
echo '</body></html>';
