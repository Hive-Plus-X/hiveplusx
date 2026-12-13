# hardware

回路図・基板・ケースの図面を置く場所です (これから追加します)。
このフォルダの中身は [CERN-OHL-P v2](../LICENSES/CERN-OHL-P-2.0.txt) で公開します。

- [wiring/](wiring/) 各機器の部品表と配線図 (HPX-W・HPX-TH・HPX-F・HPX-Core)
- [pcb/](pcb/) JLCPCB などに注文するプリント基板 (KiCad・ガーバー・BOM・CPL)。HPX-Core_LTES = ＋LTE-M＆ソーラー
- [parts/](parts/) 機器ごとの部品表 (parts.csv、元の パーツ表.xlsx)。gen_device_pages.py でサイトの機器のページ (site/devices.html・device-*.html) を作る
