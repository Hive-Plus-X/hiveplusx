#!/usr/bin/env python3
"""HPX-Core ＋LTE-M＆ソーラー の JLCPCB 向けプリント基板を作る（KiCad 7 の pcbnew を使う）。

回路は hardware/wiring/gen_pcb.py の「＋LTE-M＆ソーラー」（HPX-Core_LTES_pcb）と同じ。
FireBeetle 2 ESP32-E・M5Stamp CatM の位置は、手作りの 6×8cm 基板（穴 A〜V × 1〜27）と同じ所にした。
  1) python3 gen_board.py            → HPX-Core_LTES_unrouted.kicad_pcb と .dsn
  2) freerouting で .dsn → .ses        （make_all.sh を参照）
  3) python3 gen_board.py --import-ses → HPX-Core_LTES.kicad_pcb（配線・GND ベタ入り）
"""
import sys, os
import pcbnew

HERE = os.path.dirname(os.path.abspath(__file__))
FP = "/usr/share/kicad/footprints"
W, H = 60.0, 80.0          # 基板の大きさ（mm）= 今の 6×8cm 基板と同じ

def mm(v):
    return pcbnew.FromMM(v)

def g(h):
    """手作り基板の穴の名前（例 'K9'）→ 座標 mm。A1 は基板の左上から (3.33, 6.98)"""
    col = ord(h[0]) - 65
    row = int(h[1:])
    return 3.33 + col * 2.54, 6.98 + (row - 1) * 2.54

# ---------------------------------------------------------------- 部品
# (参照, ライブラリ, 名前, 値, 位置, 角度, {パッド: ネット}, LCSC 番号（JLCPCB が載せる部品だけ）)
FB18 = ["RST", "3V3", "NC", "GND", "EN", "IO18", "IO23", "IO19", "IO22", "IO21", "IO2", "IO13", "IO14", "IO0", "IO26", "IO25", "TX", "RX"]
FB14 = ["VCC", "3V3", "GND", "SCL", "SDA", "IO15", "IO35", "IO34", "IO39", "IO36", "IO12", "IO4", "IO16", "IO17"]
FB_NET = {"GND": "GND", "VCC": "+5V", "IO39": "IO39_BAT", "IO36": "IO36_PANEL", "IO4": "IO4_LTE_PWR",
          "IO16": "IO16_RX", "IO17": "IO17_TX"}

def fbnets(names):
    return {str(i + 1): FB_NET.get(n, "") for i, n in enumerate(names)}

PARTS = [
    ("J1", "Connector_PinSocket_2.54mm", "PinSocket_1x18_P2.54mm_Vertical", "FireBeetle-L", g("B5"), 0, fbnets(FB18), None),
    ("J2", "Connector_PinSocket_2.54mm", "PinSocket_1x14_P2.54mm_Vertical", "FireBeetle-R", g("K9"), 0, fbnets(FB14), None),
    # CatM 左の列 Rf・Tx・Rx、右の列 5V・3V3・GND（SIM7080G の面を上・ピンの端を上）
    ("J3", "Connector_PinSocket_2.54mm", "PinSocket_1x03_P2.54mm_Vertical", "CatM-L", g("O16"), 0,
     {"1": "", "2": "IO16_RX", "3": "IO17_TX"}, None),
    ("J4", "Connector_PinSocket_2.54mm", "PinSocket_1x03_P2.54mm_Vertical", "CatM-R", g("V16"), 0,
     {"1": "CATM_5V", "2": "", "3": "GND"}, None),
    # 外からの線は ねじ止めの端子台（5.0mm 間隔 3P、KF301-5.0-3P）。はんだ付けせずに線を差してねじで留める（TARO 2026-12-14）
    # J5: DFR0559 の 5V・GND・BAT IN＋（右の辺、線の入口は右向き。下から 5V・GND・BAT+）
    ("J5", "TerminalBlock_Phoenix", "TerminalBlock_Phoenix_MKDS-1,5-3_1x03_P5.00mm_Horizontal", "KF301-5.0-3P", (54.6, 22.0), 90,
     {"1": "+5V", "2": "GND", "3": "BAT_P"}, "C474882"),
    # J6: ケースの壁の USB-C キットの VBUS・CC1・CC2（下の辺、線の入口は下向き）
    ("J6", "TerminalBlock_Phoenix", "TerminalBlock_Phoenix_MKDS-1,5-3_1x03_P5.00mm_Horizontal", "KF301-5.0-3P", (9.5, 74.5), 0,
     {"1": "VBUS_PANEL", "2": "CC1", "3": "CC2"}, "C474882"),
    # CatM の 5V スイッチ
    ("Q1", "Package_TO_SOT_SMD", "SOT-23", "AO3401A", (51.0, 32.0), 0, {"1": "GATE", "2": "+5V", "3": "CATM_5V"}, "C15127"),
    ("Q2", "Package_TO_SOT_SMD", "SOT-23", "MMBT3904", (43.0, 36.0), 0, {"1": "BASE", "2": "GND", "3": "GATE"}, "C20526"),
    ("R1", "Resistor_SMD", "R_0805_2012Metric", "100k", (51.0, 28.0), 0, {"1": "+5V", "2": "GATE"}, "C149504"),
    ("R2", "Resistor_SMD", "R_0805_2012Metric", "10k", (36.0, 36.0), 90, {"1": "IO4_LTE_PWR", "2": "BASE"}, "C17414"),
    ("R3", "Resistor_SMD", "R_0805_2012Metric", "100k", (43.0, 40.5), 0, {"1": "BASE", "2": "GND"}, "C149504"),
    # 電池の電圧 1/2 → IO39
    ("R4", "Resistor_SMD", "R_0805_2012Metric", "100k", (33.5, 50.0), 270, {"1": "BAT_P", "2": "IO39_BAT"}, "C149504"),
    ("R5", "Resistor_SMD", "R_0805_2012Metric", "100k", (33.5, 55.0), 270, {"1": "IO39_BAT", "2": "GND"}, "C149504"),
    ("C1", "Capacitor_SMD", "C_0805_2012Metric", "100nF", (35.9, 55.0), 270, {"1": "IO39_BAT", "2": "GND"}, "C49678"),
    # パネルの電圧 1/6 → IO36
    ("R6", "Resistor_SMD", "R_0805_2012Metric", "100k", (27.0, 70.5), 0, {"1": "VBUS_PANEL", "2": "IO36_PANEL"}, "C149504"),
    ("R7", "Resistor_SMD", "R_0805_2012Metric", "20k", (31.5, 66.0), 90, {"1": "IO36_PANEL", "2": "GND"}, "C4328"),
    ("C2", "Capacitor_SMD", "C_0805_2012Metric", "100nF", (34.5, 66.0), 90, {"1": "IO36_PANEL", "2": "GND"}, "C49678"),
    # 入力 USB-C の CC1・CC2 → 5.1kΩ → GND（パネルに 5V を出してもらう）
    ("R8", "Resistor_SMD", "R_0805_2012Metric", "5.1k", (26.0, 73.5), 0, {"1": "CC1", "2": "GND"}, "C27834"),
    ("R9", "Resistor_SMD", "R_0805_2012Metric", "5.1k", (26.0, 77.0), 0, {"1": "CC2", "2": "GND"}, "C27834"),
]
ANT_KEEPOUT = [(7.5, 56.5), (27.0, 56.5), (27.0, 66.5), (7.5, 66.5)]
PREROUTE = [
    (pcbnew.B_Cu, [g("K18"), (30.4, 51.83), (30.4, 68.4)], 0.35),
    (pcbnew.F_Cu, [(30.4, 68.4), (31.5, 67.3), (31.5, 66.91)], 0.35),
]
POWER_NETS = ("+5V", "CATM_5V")
HOLES = [(3.0, 3.0), (57.0, 3.0), (3.0, 77.0), (57.0, 77.0)]   # M2.5 取付穴（AST2.5-5B）

def build(preroute=True):
    b = pcbnew.BOARD()
    ds = b.GetDesignSettings()
    ds.SetCopperLayerCount(2)
    b.SetCopperLayerCount(2)
    # JLCPCB の標準の能力より余裕を持たせる
    ds.m_TrackMinWidth = mm(0.2)
    ds.m_ViasMinSize = mm(0.6)
    ds.m_MinThroughDrill = mm(0.3)
    ds.m_CopperEdgeClearance = mm(0.4)
    nc = ds.m_NetSettings.m_DefaultNetClass
    nc.SetClearance(mm(0.25)); nc.SetTrackWidth(mm(0.35)); nc.SetViaDiameter(mm(0.7)); nc.SetViaDrill(mm(0.35))
    pwr = pcbnew.NETCLASS("Power")
    pwr.SetClearance(mm(0.3)); pwr.SetTrackWidth(mm(0.6)); pwr.SetViaDiameter(mm(0.9)); pwr.SetViaDrill(mm(0.45))
    ds.m_NetSettings.m_NetClasses["Power"] = pwr

    # 外形
    pts = [(0, 0), (W, 0), (W, H), (0, H)]
    for i in range(4):
        sg = pcbnew.PCB_SHAPE(b)
        sg.SetShape(pcbnew.SHAPE_T_SEGMENT)
        sg.SetStart(pcbnew.VECTOR2I(mm(pts[i][0]), mm(pts[i][1])))
        sg.SetEnd(pcbnew.VECTOR2I(mm(pts[(i + 1) % 4][0]), mm(pts[(i + 1) % 4][1])))
        sg.SetLayer(pcbnew.Edge_Cuts); sg.SetWidth(mm(0.1))
        b.Add(sg)

    nets = {}
    def net(name):
        if not name:
            return None
        if name not in nets:
            ni = pcbnew.NETINFO_ITEM(b, name)
            b.Add(ni)
            nets[name] = ni
            if name in POWER_NETS:
                ni.SetNetClass(pwr)
        return nets[name]

    for ref, lib, name, val, (x, y), rot, padnets, lcsc in PARTS:
        fp = pcbnew.FootprintLoad(os.path.join(FP, lib + ".pretty"), name)
        fp.SetReference(ref); fp.SetValue(val)
        fp.SetPosition(pcbnew.VECTOR2I(mm(x), mm(y)))
        fp.SetOrientationDegrees(rot)
        if lcsc:
            fp.SetProperty("LCSC", lcsc)
        for p in fp.Pads():
            n = net(padnets.get(p.GetNumber(), ""))
            if n:
                p.SetNet(n)
        # 参照の文字は小さく
        fp.Reference().SetTextSize(pcbnew.VECTOR2I(mm(0.9), mm(0.9)))
        fp.Reference().SetTextThickness(mm(0.15))
        fp.Value().SetVisible(False)
        if ref in ("J5", "J6"):            # 端子台は名前の文字を出さない（ピンの名前と重なるので）
            fp.Reference().SetVisible(False)
        b.Add(fp)
    for i, (x, y) in enumerate(HOLES):
        fp = pcbnew.FootprintLoad(os.path.join(FP, "MountingHole.pretty"), "MountingHole_2.7mm_M2.5")
        fp.SetReference(f"H{i+1}"); fp.Reference().SetVisible(False); fp.Value().SetVisible(False)
        fp.SetPosition(pcbnew.VECTOR2I(mm(x), mm(y)))
        b.Add(fp)

    # 先に引いておく線（自動配線で通れなかった IO36）。固定にして freerouting に動かさせない
    for layer, pts, w in (PREROUTE if preroute else []):
        for (x1, y1), (x2, y2) in zip(pts, pts[1:]):
            tr = pcbnew.PCB_TRACK(b)
            tr.SetStart(pcbnew.VECTOR2I(mm(x1), mm(y1))); tr.SetEnd(pcbnew.VECTOR2I(mm(x2), mm(y2)))
            tr.SetWidth(mm(w)); tr.SetLayer(layer); tr.SetNet(b.FindNet("IO36_PANEL")); tr.SetLocked(True)
            b.Add(tr)
    via = pcbnew.PCB_VIA(b) if preroute else None  # noqa
    if via:
      via.SetPosition(pcbnew.VECTOR2I(mm(30.4), mm(68.4))); via.SetWidth(mm(0.7)); via.SetDrill(mm(0.35))
      via.SetNet(b.FindNet("IO36_PANEL")); via.SetLocked(True)
      b.Add(via)
    # ESP32 のアンテナ（FireBeetle の下の端）の下には GND ベタを置かない（線は細いので通してよい）。BLE でセンサを受けるので電波を弱めないように
    for layer in (pcbnew.F_Cu, pcbnew.B_Cu):
        z = pcbnew.ZONE(b)
        z.SetIsRuleArea(True)
        z.SetDoNotAllowCopperPour(True); z.SetDoNotAllowTracks(False); z.SetDoNotAllowVias(False)
        z.SetDoNotAllowPads(False); z.SetDoNotAllowFootprints(False)
        z.SetLayer(layer)
        ol = z.Outline(); ol.NewOutline()
        for x, y in ANT_KEEPOUT:
            ol.Append(mm(x), mm(y))
        b.Add(z)
    silk(b)
    return b

def text(b, s, x, y, size=1.0, layer=None, bold=False, justify=None):
    t = pcbnew.PCB_TEXT(b)
    t.SetText(s)
    t.SetPosition(pcbnew.VECTOR2I(mm(x), mm(y)))
    t.SetLayer(layer if layer is not None else pcbnew.F_SilkS)
    t.SetTextSize(pcbnew.VECTOR2I(mm(size), mm(size)))
    t.SetTextThickness(mm(size * (0.2 if bold else 0.15)))
    if justify == "left":
        t.SetHorizJustify(pcbnew.GR_TEXT_H_ALIGN_LEFT)
    elif justify == "right":
        t.SetHorizJustify(pcbnew.GR_TEXT_H_ALIGN_RIGHT)
    b.Add(t)

def rect(b, x1, y1, x2, y2, layer=None, w=0.15):
    pts = [(x1, y1), (x2, y1), (x2, y2), (x1, y2)]
    for i in range(4):
        sg = pcbnew.PCB_SHAPE(b)
        sg.SetShape(pcbnew.SHAPE_T_SEGMENT)
        sg.SetStart(pcbnew.VECTOR2I(mm(pts[i][0]), mm(pts[i][1])))
        sg.SetEnd(pcbnew.VECTOR2I(mm(pts[(i + 1) % 4][0]), mm(pts[(i + 1) % 4][1])))
        sg.SetLayer(layer if layer is not None else pcbnew.F_SilkS); sg.SetWidth(mm(w))
        b.Add(sg)

def silk(b):
    # FireBeetle 2 と CatM の外形（差す向きがわかるように）
    rect(b, 4.6, 5.84, 30.0, 65.8)
    text(b, "FireBeetle 2 ESP32-E", 17.3, 14.8, 1.2, bold=True)
    text(b, "USB-C UP", 17.3, 8.6, 1.2, bold=True)
    text(b, "^ ^ ^", 17.3, 10.8, 1.2)
    text(b, "ANTENNA (no copper)", 17.3, 61.5, 1.0)
    rect(b, 37.72, 43.81, 57.84, 73.9)
    text(b, "M5Stamp CatM", 47.8, 58.0, 1.2, bold=True)
    text(b, "SIM7080G side UP", 47.8, 60.5, 0.9)
    text(b, "pins at TOP", 47.8, 62.5, 0.9)
    # ソケットのピン名
    for h, n in (("O16", "Rf"), ("O17", "Tx"), ("O18", "Rx")):
        x, y = g(h); text(b, n, x + 1.8, y, 0.9, justify="left")
    for h, n in (("V16", "5V"), ("V17", "3V3"), ("V18", "GND")):
        x, y = g(h); text(b, n, x - 1.8, y, 0.9, justify="right")
    for i, n in enumerate(FB18):
        x, y = g("B5"); text(b, n, x + 1.6, y + i * 2.54, 0.85, justify="left")
    for i, n in enumerate(FB14):
        x, y = g("K9"); text(b, n, x - 1.7, y + i * 2.54, 0.85, justify="right")
    # 外からの線
    for i, n in enumerate(["5V", "GND", "BAT+"]):
        text(b, n, 48.6, 22.0 - i * 5.0, 1.0, justify="right", bold=True)
    text(b, "DFR0559 ->", 48.6, 26.0, 0.9, justify="right")
    for i, n in enumerate(["VBUS", "CC1", "CC2"]):
        text(b, n, 9.5 + i * 5.0, 68.4, 0.9, bold=True)
    text(b, "USB-C", 1.5, 71.5, 0.9, justify="left")
    text(b, "HPX-Core LTE-M+Solar", 42.0, 3.2, 1.2, bold=True)
    text(b, "v1.1 2026-12 hiveplusx.com", 42.0, 5.4, 0.9)
    text(b, "CERN-OHL-P", 47.8, 76.3, 0.9)
    text(b, "JLCJLCJLCJLC", 47.8, 78.4, 0.9)   # JLCPCB の注文番号をここに印刷してもらう

def zones(b):
    gnd = b.FindNet("GND")
    for layer in (pcbnew.F_Cu, pcbnew.B_Cu):
        z = pcbnew.ZONE(b)
        z.SetLayer(layer)
        z.SetNet(gnd)
        z.SetLocalClearance(mm(0.3))
        z.SetMinThickness(mm(0.25))
        z.SetPadConnection(pcbnew.ZONE_CONNECTION_THERMAL)
        z.SetThermalReliefGap(mm(0.4))
        z.SetThermalReliefSpokeWidth(mm(0.5))
        ol = z.Outline()
        ol.NewOutline()
        for x, y in ((0.3, 0.3), (W - 0.3, 0.3), (W - 0.3, H - 0.3), (0.3, H - 0.3)):
            ol.Append(mm(x), mm(y))
        b.Add(z)
    pcbnew.ZONE_FILLER(b).Fill(b.Zones())

# JLCPCB の部品の向きは KiCad と違うことがある。SOT-23 は 180° 足すのが一般的（注文画面の絵で必ず確かめる）
JLC_ROT = {"SOT-23": 180}

def bom_cpl(b):
    """JLCPCB の書式の BOM.csv・CPL.csv（JLCPCB が載せる部品だけ）"""
    import csv
    outdir = os.path.join(os.path.dirname(HERE), "jlcpcb")
    os.makedirs(outdir, exist_ok=True)
    groups = {}
    rows = []
    for fp in sorted(b.GetFootprints(), key=lambda f: f.GetReference()):
        if not fp.HasProperty("LCSC"):
            continue
        name = fp.GetFPID().GetLibItemName().wx_str()
        lcsc = fp.GetProperty("LCSC")
        key = (fp.GetValue(), name, lcsc)
        groups.setdefault(key, []).append(fp.GetReference())
        pos = fp.GetPosition()
        rot = (fp.GetOrientationDegrees() + JLC_ROT.get(name, 0)) % 360
        rows.append([fp.GetReference(), f"{pcbnew.ToMM(pos.x):.3f}mm", f"{-pcbnew.ToMM(pos.y):.3f}mm", "Top", f"{rot:.0f}"])
    with open(os.path.join(outdir, "BOM.csv"), "w", newline="") as f:
        w = csv.writer(f)
        w.writerow(["Comment", "Designator", "Footprint", "LCSC Part #"])
        for (val, name, lcsc), refs in sorted(groups.items(), key=lambda kv: kv[1][0]):
            w.writerow([val, ",".join(sorted(refs, key=lambda r: (r[0], int(r[1:])))), name, lcsc])
    with open(os.path.join(outdir, "CPL.csv"), "w", newline="") as f:
        w = csv.writer(f)
        w.writerow(["Designator", "Mid X", "Mid Y", "Layer", "Rotation"])
        w.writerows(rows)
    print("BOM/CPL:", len(rows), "parts")

def import_ses(b, path):
    """freerouting の .ses（線と穴）を基板に入れる。KiCad 7 の Python からは ImportSpecctraSES が使えないので自前で読む"""
    import re
    t = open(path).read()
    res = float(re.search(r"\(resolution um (\d+)\)", t).group(1))
    k = 1000.0 * res                     # 値 / k = mm
    nt = nv = 0
    for nm, body in re.findall(r'\(net ("[^"]*"|\S+)\s*(.*?)\n      \)', t.split("network_out", 1)[1], re.S):
        net = b.FindNet(nm.strip('"'))
        for layer, width, coords in re.findall(r"\(path (\S+) (\d+)\s+([-\d\s]+)\)", body):
            v = [int(x) for x in coords.split()]
            pts = [(v[i] / k, -v[i + 1] / k) for i in range(0, len(v), 2)]
            for (x1, y1), (x2, y2) in zip(pts, pts[1:]):
                tr = pcbnew.PCB_TRACK(b)
                tr.SetStart(pcbnew.VECTOR2I(mm(x1), mm(y1))); tr.SetEnd(pcbnew.VECTOR2I(mm(x2), mm(y2)))
                tr.SetWidth(mm(int(width) / k)); tr.SetLayer(b.GetLayerID(layer)); tr.SetNet(net)
                b.Add(tr); nt += 1
        for name, x, y in re.findall(r'\(via "Via\[0-1\]_(\d+:\d+)_um" (-?\d+) (-?\d+)', body):
            d, dr = [int(q) / 1000.0 for q in name.split(":")]
            via = pcbnew.PCB_VIA(b)
            via.SetPosition(pcbnew.VECTOR2I(mm(int(x) / k), mm(-int(y) / k)))
            via.SetWidth(mm(d)); via.SetDrill(mm(dr)); via.SetNet(net)
            b.Add(via); nv += 1
    print("tracks", nt, "vias", nv)

if __name__ == "__main__":
    out = os.path.join(HERE, "HPX-Core_LTES.kicad_pcb")
    if "--import-ses" in sys.argv:
        tmp = os.path.join(HERE, "work", "noroute.kicad_pcb")
        build().Save(tmp)                  # 固定した線は .ses に入らないので、それだけ入れた基板に読む
        b = pcbnew.LoadBoard(tmp)
        import_ses(b, os.path.join(HERE, "work", "routed.ses"))
        zones(b)
        b.Save(out)
        print("saved", out)
        b = pcbnew.LoadBoard(out)
        print("unconnected:", b.GetConnectivity().GetUnconnectedCount(True))
        pcbnew.WriteDRCReport(b, os.path.join(HERE, "work", "drc.rpt"), pcbnew.EDA_UNITS_MILLIMETRES, True)
        bom_cpl(b)
    else:
        os.makedirs(os.path.join(HERE, "work"), exist_ok=True)
        b = build()
        p = os.path.join(HERE, "work", "unrouted.kicad_pcb")
        b.Save(p)
        b = pcbnew.LoadBoard(p)
        dsn = os.path.join(HERE, "work", "unrouted.dsn")
        print("dsn:", pcbnew.ExportSpecctraDSN(b, dsn))
        # KiCad 7 の書き出しでは Power クラスにネットが入らないので、ここで移す
        import re
        t = open(dsn).read()
        m = re.search(r'\(class kicad_default "" (.*?)\n\s*\(circuit', t, re.S)
        names = m.group(1).split()
        keep = [n for n in names if n not in POWER_NETS]
        t = t[:m.start(1)] + " ".join(keep) + t[m.end(1):]
        t = t.replace("(class Power\n", "(class Power " + " ".join(POWER_NETS) + "\n")
        open(dsn, "w").write(t)
