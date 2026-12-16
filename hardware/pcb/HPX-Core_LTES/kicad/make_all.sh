#!/bin/bash
# HPX-Core ＋LTE-M＆ソーラー の JLCPCB 用データを全部作り直す。
# 要るもの: KiCad 7（apt の kicad。kicad-cli と Python の pcbnew）、Java 17 以上、xvfb-run、
#           freerouting 1.9.0 の jar（https://github.com/freerouting/freerouting/releases）を FREEROUTING に
set -e
cd "$(dirname "$0")"
FREEROUTING=${FREEROUTING:-$HOME/tools/fr.jar}
python3 gen_board.py
xvfb-run -a java -jar "$FREEROUTING" -de work/unrouted.dsn -do work/routed.ses -mp 30 >work/freerouting.log 2>&1
python3 gen_board.py --import-ses
OUT=../jlcpcb
rm -rf work/gerber && mkdir -p work/gerber
kicad-cli pcb export gerbers --no-x2 --subtract-soldermask \
  --layers F.Cu,B.Cu,F.Paste,B.Paste,F.SilkS,B.SilkS,F.Mask,B.Mask,Edge.Cuts -o work/gerber/ HPX-Core_LTES.kicad_pcb
kicad-cli pcb export drill --format excellon --drill-origin absolute --excellon-units mm \
  --excellon-zeros-format decimal --excellon-oval-format alternate --generate-map --map-format gerberx2 \
  -o work/gerber/ HPX-Core_LTES.kicad_pcb
rm -f $OUT/HPX-Core_LTES_gerber.zip
(cd work/gerber && zip -q -r ../../$OUT/HPX-Core_LTES_gerber.zip .)
echo "done: $OUT"
ls -la $OUT
