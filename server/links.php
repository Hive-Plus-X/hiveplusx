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
echo '<style>.lk h3{margin:.1em 0 .4em}.lk p{margin:.2em 0}.lk a.lkb,.lk button.lkb{display:inline-block;margin:.5em 0 .1em;padding:8px 16px;background:#2e7d32;color:#fff;border:0;border-radius:6px;text-decoration:none;font-weight:bold;font-size:1em;line-height:1.4;cursor:pointer}.lk a.lkb:hover,.lk button.lkb:hover{background:#1b5e20}</style>';
echo flash_html();
echo '<h1>連携</h1><p class="muted">養蜂に関わるほかのサービスのページを、別のウィンドウで開きます。</p>';
foreach (LK_LIST as [$title, $by, $url, $lines, $btn]) {
    echo '<div class="card lk"><h3>' . h($title) . ' <span class="muted">－' . h($by) . '</span></h3>';
    foreach ($lines as $l) echo '<p>' . h($l) . '</p>';
    echo '<a class="lkb" href="' . h($url) . '" target="_blank" rel="noopener">' . h($btn) . ' ↗</a></div>';
}

// 3. 最寄りの家畜保健衛生所 (2026-12-18 TARO): スマホの現在地から近い所を出す。
//   家保には管轄があるので、今いる都道府県の家保を近い順に3つ。それより近い他県の家保があれば、それも「他県」として出す (2つまで)。
//   今いる都道府県は国土地理院の逆ジオコーダー (市区町村コードの頭2けた) で調べ、だめなら一番近い家保の都道府県にする。
//   一覧は js/kaho_list.js (農林水産省の一覧をもとにしたもの)。位置はサーバーに送らない。
echo '<div class="card lk" id="kaho"><h3>最寄りの家畜保健衛生所 <span class="muted">－農林水産省の一覧から</span></h3>'
    . '<p>ミツバチの病気 (腐蛆病など) の届出や相談は、家畜保健衛生所が窓口です。今いる場所から近い所を探します。</p>'
    . '<button type="button" class="lkb" id="kahoGo">現在地から探す</button>'
    . '<p class="muted" id="kahoMsg" style="margin:.4em 0"></p><div id="kahoList"></div>'
    . '<div id="kahoMap" style="display:none;height:340px;margin:.6em 0;border:1px solid #ccd;border-radius:6px;position:relative;z-index:0"></div>'
    . '<p class="muted" style="font-size:.8em">家畜保健衛生所には担当の地域 (管轄) があります。同じ県でも担当でないことがあるので、電話で確かめてください。'
    . '出典: 農林水産省「<a href="https://www.maff.go.jp/j/syouan/douei/katiku_yobo/k_kaho/" target="_blank" rel="noopener">全国家畜保健衛生所所在地一覧</a>」(2026年4月1日現在)。地図の位置は住所から求めた目安です。現在地はこの端末の中だけで使い、サーバーには送りません。</p></div>';
echo '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"><script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script><script src="js/kaho_list.js"></script>';
?>
<style>.kh{border-top:1px solid #eee;padding:.5em 0}.kh b{color:#1F2328}.kh .no{display:inline-block;width:1.5em;height:1.5em;line-height:1.5em;text-align:center;border-radius:50%;background:#2e7d32;color:#fff;font-size:.85em;margin-right:4px}.kh.oth .no{background:#888}.kh small{color:#666}.khh{margin:.6em 0 .1em;font-weight:bold;color:#555;font-size:.9em}</style>
<script>
(function(){
  var PREFS = ['北海道','青森県','岩手県','宮城県','秋田県','山形県','福島県','茨城県','栃木県','群馬県','埼玉県','千葉県','東京都','神奈川県','新潟県','富山県','石川県','福井県','山梨県','長野県','岐阜県','静岡県','愛知県','三重県','滋賀県','京都府','大阪府','兵庫県','奈良県','和歌山県','鳥取県','島根県','岡山県','広島県','山口県','徳島県','香川県','愛媛県','高知県','福岡県','佐賀県','長崎県','熊本県','大分県','宮崎県','鹿児島県','沖縄県'];
  var btn = document.getElementById('kahoGo'), msg = document.getElementById('kahoMsg'), list = document.getElementById('kahoList'), mapEl = document.getElementById('kahoMap'), map = null;
  function esc(t){ return String(t).replace(/[&<>"]/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function km(a, b, c, d){ var R = 6371, r = Math.PI / 180, x = Math.sin((c - a) * r / 2), y = Math.sin((d - b) * r / 2); return 2 * R * Math.asin(Math.sqrt(x * x + Math.cos(a * r) * Math.cos(c * r) * y * y)); }
  // 今いる都道府県 (国土地理院の逆ジオコーダー)。だめなら null
  function prefOf(lat, lng){
    return fetch('https://mreversegeocoder.gsi.go.jp/reverse-geocoder/LonLatToAddress?lat=' + lat + '&lon=' + lng).then(function(r){ return r.json(); })
      .then(function(j){ var c = parseInt(String((j && j.results && j.results.muniCd) || '').slice(0, 2), 10); return c >= 1 && c <= 47 ? PREFS[c - 1] : null; })
      .catch(function(){ return null; });
  }
  function show(lat, lng, pref){
    var all = (window.HPX_KAHO || []).map(function(k){ return {p: k[0], n: k[1], a: k[2], t: k[3], lat: k[4], lng: k[5], d: km(lat, lng, k[4], k[5])}; }).sort(function(a, b){ return a.d - b.d; });
    if (!all.length) { msg.textContent = '家畜保健衛生所の一覧を読み込めませんでした。'; return; }
    if (!pref) pref = all[0].p;
    var mine = all.filter(function(k){ return k.p === pref; }).slice(0, 3);
    var far = mine.length ? mine[mine.length - 1].d : Infinity;
    var oth = all.filter(function(k){ return k.p !== pref && k.d < far; }).slice(0, 2);
    msg.textContent = '今いる場所: ' + pref + ' (近い順。距離は直線距離)';
    var row = function(k, i, o){
      return '<div class="kh' + (o ? ' oth' : '') + '"><span class="no">' + (i + 1) + '</span><b>' + esc(k.n) + '</b> <small>' + esc(k.p) + '・約' + (k.d < 10 ? k.d.toFixed(1) : Math.round(k.d)) + 'km</small><br>'
        + '<small>' + esc(k.p + k.a) + '</small><br>'
        + (k.t ? '<a href="tel:' + esc(k.t.replace(/-/g, '')) + '">📞 ' + esc(k.t) + '</a>　' : '')
        + '<a href="https://www.google.com/maps/dir/?api=1&destination=' + k.lat + ',' + k.lng + '" target="_blank" rel="noopener">道順 (Google マップ) ↗</a></div>';
    };
    var h = mine.map(function(k, i){ return row(k, i, false); }).join('');
    if (oth.length) h += '<p class="khh">近くにある他県の家畜保健衛生所 (担当の地域でないことが多いです)</p>' + oth.map(function(k, i){ return row(k, mine.length + i, true); }).join('');
    list.innerHTML = h;
    if (!window.L) return;
    mapEl.style.display = 'block';
    if (!map) {
      map = L.map(mapEl);
      L.tileLayer('https://cyberjapandata.gsi.go.jp/xyz/std/{z}/{x}/{y}.png', {maxZoom: 18, attribution: '<a href="https://maps.gsi.go.jp/development/ichiran.html" target="_blank">地理院タイル</a>'}).addTo(map);
    } else map.eachLayer(function(l){ if (!(l instanceof L.TileLayer)) map.removeLayer(l); });
    var pts = [[lat, lng]];
    L.circleMarker([lat, lng], {radius: 8, color: '#fff', weight: 2, fillColor: '#1565c0', fillOpacity: 1}).addTo(map).bindTooltip('現在地');
    mine.concat(oth).forEach(function(k, i){
      var o = i >= mine.length;
      L.marker([k.lat, k.lng], {icon: L.divIcon({className: '', html: '<div style="width:24px;height:24px;line-height:24px;border-radius:50%;background:' + (o ? '#888' : '#2e7d32') + ';color:#fff;text-align:center;font-weight:bold;border:2px solid #fff;box-shadow:0 1px 3px rgba(0,0,0,.4)">' + (i + 1) + '</div>', iconSize: [28, 28], iconAnchor: [14, 14]})})
        .addTo(map).bindPopup('<b>' + esc(k.n) + '</b><br>' + esc(k.p + k.a) + (k.t ? '<br>' + esc(k.t) : ''));
      pts.push([k.lat, k.lng]);
    });
    map.fitBounds(pts, {padding: [30, 30], maxZoom: 13});
  }
  btn.addEventListener('click', function(){
    if (!navigator.geolocation) { msg.textContent = 'この端末では現在地を使えません。'; return; }
    msg.textContent = '現在地を調べています…';
    navigator.geolocation.getCurrentPosition(function(p){
      var lat = p.coords.latitude, lng = p.coords.longitude;
      prefOf(lat, lng).then(function(pref){ show(lat, lng, pref); });
    }, function(){ msg.textContent = '現在地を取得できませんでした。ブラウザの位置情報の許可を確かめてください。'; }, {enableHighAccuracy: true, timeout: 15000, maximumAge: 60000});
  });
})();
</script>
<?php
echo '</body></html>';
