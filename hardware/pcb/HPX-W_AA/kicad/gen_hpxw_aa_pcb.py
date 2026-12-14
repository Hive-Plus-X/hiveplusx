# HPX-W 単三リチウム版 JLCPCB 基板を作る (KiCad 7 pcbnew)
import sys, pcbnew as P
OUT = sys.argv[1]
mm = P.FromMM
b = P.BOARD()
W, H = 124.0, 34.0
# design rules (JLCPCB 2層の普通の条件より余裕をもたせる)
ds = b.GetDesignSettings()
ds.m_TrackMinWidth = mm(0.2); ds.m_MinClearance = mm(0.2); ds.m_ViasMinSize = mm(0.6)
ds.m_MinThroughDrill = mm(0.3); ds.m_CopperEdgeClearance = mm(0.4)

nets = {}
def net(n):
    if n not in nets:
        ni = P.NETINFO_ITEM(b, n); b.Add(ni); nets[n] = ni
    return nets[n]
for n in ["GND", "+3V3", "DT", "SCK"]: net(n)

def V(x, y): return P.VECTOR2I(mm(x), mm(y))

# 外形
def line(x1, y1, x2, y2, layer=P.Edge_Cuts, w=0.1):
    s = P.PCB_SHAPE(b); s.SetShape(P.SHAPE_T_SEGMENT); s.SetStart(V(x1, y1)); s.SetEnd(V(x2, y2))
    s.SetLayer(layer); s.SetWidth(mm(w)); b.Add(s)
def rect(x1, y1, x2, y2, layer, w=0.15):
    line(x1, y1, x2, y1, layer, w); line(x2, y1, x2, y2, layer, w); line(x2, y2, x1, y2, layer, w); line(x1, y2, x1, y1, layer, w)
rect(0, 0, W, H, P.Edge_Cuts, 0.1)

def text(t, x, y, size=1.0, layer=P.F_SilkS, th=0.15, just=0):
    tx = P.PCB_TEXT(b); tx.SetText(t); tx.SetPosition(V(x, y)); tx.SetLayer(layer)
    tx.SetTextSize(V(size, size)); tx.SetTextThickness(mm(th))
    if just: tx.SetHorizJustify(P.GR_TEXT_H_ALIGN_LEFT if just < 0 else P.GR_TEXT_H_ALIGN_RIGHT)
    b.Add(tx); return tx

parts = []  # (ref, value, footprint name, lcsc, x, y, rot, smd)
def fp_new(ref, value, name, x, y, rot=0):
    f = P.FOOTPRINT(b); f.SetReference(ref); f.SetValue(value)
    f.SetFPID(P.LIB_ID("HPX", name)); f.SetPosition(V(x, y)); b.Add(f)
    f.Reference().SetTextSize(V(0.8, 0.8)); f.Reference().SetTextThickness(mm(0.12))
    f.Value().SetLayer(P.F_Fab)
    return f
def pad(f, num, dx, dy, netname, smd=False, sx=1.7, sy=1.7, drill=1.0, shape=None):
    p = P.PAD(f); p.SetNumber(str(num))
    if smd:
        p.SetAttribute(P.PAD_ATTRIB_SMD); p.SetShape(P.PAD_SHAPE_ROUNDRECT); p.SetRoundRectRadiusRatio(0.25)
        p.SetLayerSet(p.SMDMask())
    else:
        p.SetAttribute(P.PAD_ATTRIB_PTH); p.SetShape(shape or P.PAD_SHAPE_CIRCLE)
        p.SetDrillSize(V(drill, drill)); p.SetLayerSet(p.PTHMask())
    p.SetSize(V(sx, sy))
    f.Add(p)
    p.SetPos0(V(dx, dy)); p.SetPosition(f.GetPosition() + V(dx, dy))
    if netname: p.SetNet(net(netname))
    return p
def fpline(f, x1, y1, x2, y2, layer=P.F_SilkS, w=0.15):
    s = P.FP_SHAPE(f); s.SetShape(P.SHAPE_T_SEGMENT); s.SetLayer(layer); s.SetWidth(mm(w))
    s.SetStart(f.GetPosition() + V(x1, y1)); s.SetEnd(f.GetPosition() + V(x2, y2)); s.SetLocalCoord(); f.Add(s)
def fprect(f, x1, y1, x2, y2, layer=P.F_SilkS, w=0.15):
    fpline(f, x1, y1, x2, y1, layer, w); fpline(f, x2, y1, x2, y2, layer, w)
    fpline(f, x2, y2, x1, y2, layer, w); fpline(f, x1, y2, x1, y1, layer, w)

P0 = 2.54
# 穴の格子 (取付穴の位置合わせ用: 今のユニバーサル基板 TNF34-124 と同じ 列1 = x 3.58, 行A = y 3.03)
def gx(col): return 3.58 + (col - 1) * P0
def gy(row): return 3.03 + (row - 1) * P0   # row 1=A

# --- XIAO nRF52840 用の低いピンソケット 7ピン×2 (USB は上) ---
XL, XT = 40.0, 8.5
XR = XL + 6 * P0
C3V = XR + 2.3      # 3V3 の縦の線の x (XIAO の右)
left = ["DT", "SCK", None, None, None, None, None]          # D0..D6
right = [None, "GND", "+3V3", None, None, None, None]       # 5V,GND,3V3,D10,D9,D8,D7
lname = ["D0", "D1", "D2", "D3", "D4", "D5", "D6"]
rname = ["5V", "GND", "3V3", "D10", "D9", "D8", "D7"]
for ref, xx, nl, names, lbl_dx in (("J1", XL, left, lname, 1.6), ("J2", XR, right, rname, 2.4)):
    f = fp_new(ref, "PinSocket_1x07_P2.54_H5.0", "PinSocket_1x07_P2.54_Vertical_Low", xx, XT + 3 * P0)
    for i in range(7):
        pad(f, i + 1, 0, (i - 3) * P0, nl[i], shape=P.PAD_SHAPE_RECT if i == 0 else None)
    fprect(f, -1.27, -3.5 * P0, 1.27, 3.5 * P0)
    f.Reference().SetPosition(V(xx, XT + 6 * P0 + 2.4))
    parts.append((ref, "Female header 1x7 2.54mm H=5.0mm", "PinSocket_1x07_P2.54_Vertical_Low", "C27985232", xx, XT + 3 * P0, 0, False))
    for i, nm in enumerate(names):
        text(nm, xx + lbl_dx, XT + i * P0, 0.8, th=0.12, just=(-1 if lbl_dx > 0 else 1))
rect(XL - 1.9, XT - 3.4, XR + 1.9, XT + 6 * P0 + 1.6, P.F_SilkS, 0.12)
text("XIAO", (XL + XR) / 2, XT + 6 * P0 - 1.0, 0.9, th=0.13)
text("USB", (XL + XR) / 2, XT - 2.3, 0.9, th=0.13)

# --- HX711 モジュール (20×35mm を寝かせて付ける。右に GND DT SCK VCC、左に E+ E- A- A+ B- B+) ---
H4X, H4Y = 32.4, 11.79            # 4ピン側 (GND の穴)。下に端子台を置くため上へ寄せた
H6X, H6Y = H4X - 25.4, H4Y - P0   # 6ピン側 (E+ の穴)、10穴はなれ (TARO 実測の CR123A 版と同じ)
f = fp_new("J3", "HX711 module 4P", "HX711_4P", H4X, H4Y + 1.5 * P0)
for i, nn in enumerate(["GND", "DT", "SCK", "+3V3"]):
    pad(f, i + 1, 0, (i - 1.5) * P0, nn, shape=P.PAD_SHAPE_RECT if i == 0 else None)
f.Reference().SetPosition(V(H4X + 0.2, H4Y - 4.6))
for i, nm in enumerate(["GND", "DT", "SCK", "VCC"]):
    text(nm, H4X - 1.5, H4Y + i * P0, 0.8, th=0.12, just=1)
f = fp_new("J5", "HX711 module 6P", "HX711_6P", H6X, H6Y + 2.5 * P0)
for i, nn in enumerate(["E+", "E-", "A-", "A+", None, None]):
    pad(f, i + 1, 0, (i - 2.5) * P0, nn, shape=P.PAD_SHAPE_RECT if i == 0 else None)
f.Reference().SetPosition(V(H6X - 0.4, H6Y - 2.6))
for i, nm in enumerate(["E+", "E-", "A-", "A+", "B-", "B+"]):
    text(nm, H6X + 1.5, H6Y + i * P0, 0.8, th=0.12, just=-1)
MX1, MY1 = H6X - 4.8, H6Y + 2.5 * P0 - 10.0
rect(MX1, MY1, H4X + 4.8, MY1 + 20.0, P.F_SilkS, 0.12)
text("HX711 module", (MX1 + H4X + 4.8) / 2, MY1 + 15.5, 1.0)

# --- 端子台 (はんだ付けせず、ねじで線を留める) KF301-5.0-2P (LCSC C474881)、線を入れる口は基板の下の辺 ---
TBY = 30.0                   # ピンの列
TBD_BACK, TBD_FRONT = 3.8, 3.8   # ピンから本体の後ろ・前まで (目安、本体の奥行き約 7.6mm)
def tblock(ref, x0, nets_, value):
    f = fp_new(ref, value, "TerminalBlock_KF301-5.0_1x02_P5.00mm", x0 + 2.5, TBY)
    for i, nn in enumerate(nets_):
        pad(f, i + 1, -2.5 + 5.0 * i, 0, nn, sx=2.4, sy=2.4, drill=1.3, shape=P.PAD_SHAPE_RECT if i == 0 else None)
    fprect(f, -5.0, -TBD_BACK, 5.0, TBD_FRONT)
    f.Reference().SetVisible(False)
    parts.append((ref, "Screw terminal block 2P 5.0mm KF301-5.0-2P", "TerminalBlock_KF301-5.0_1x02_P5.00mm", "C474881", x0 + 2.5, TBY, 0, False))
    return f
# ロードセル: 2P を2つ並べて 4本 (左から A+ A- E- E+)
LCX = [9.5, 14.5, 19.5, 24.5]
tblock("J6", LCX[0], ["A+", "A-"], "Load cell A+ A-")
tblock("J7", LCX[2], ["E-", "E+"], "Load cell E- E+")
text("LOAD CELL", 29.2, 29.0, 0.9, th=0.13, just=-1)
text("A+ A- E- E+", 29.2, 31.0, 0.9, th=0.13, just=-1)
# 電池ボックス: 左 BAT+、右 BAT-
BPX, BMX = 43.5, 48.5
BY = TBY
tblock("J4", BPX, ["+3V3", "GND"], "Battery AA x2")
text("BAT", 53.6, 29.0, 0.9, th=0.13, just=-1)
text("+  -", 53.6, 31.0, 0.9, th=0.13, just=-1)

# --- コンデンサー (SMD, JLCPCB が実装) ---
def cap(ref, val, name, lcsc, x, y, n1, n2, w, l, half):
    f = fp_new(ref, val, name, x, y)
    pad(f, 1, -half, 0, n1, smd=True, sx=w, sy=l)
    pad(f, 2, half, 0, n2, smd=True, sx=w, sy=l)
    fprect(f, -half - w / 2 - 0.25, -l / 2 - 0.25, half + w / 2 + 0.25, l / 2 + 0.25, P.F_Fab, 0.1)
    f.Reference().SetPosition(V(x, y - l / 2 - 0.9))
    parts.append((ref, val, name, lcsc, x, y, 0, True))
    return f
# コンデンサーは XIAO の下 (ソケットの間、XIAO の 3V3 ピンのすぐ横)
C1X, C1Y = XR - 4.6, XT + 2 * P0
C2X, C2Y = XR - 4.3 + 0.9125 - 0.9125, XT + 4 * P0
cap("C1", "100uF 6.3V X5R 1206", "C_1206_3216Metric", "C15008", C1X, C1Y, "GND", "+3V3", 1.15, 1.8, 1.475)
cap("C2", "100nF 50V X7R 0805", "C_0805_2012Metric", "C49678", C2X, C2Y, "GND", "+3V3", 1.025, 1.4, 0.9125)

# --- 足の長いコンデンサー用の穴 (基板だけ頼んで自分で付けるとき。C1/C2 の代わり、どちらか片方だけ付ける) ---
# XIAO の下は高さが足りないので、XIAO の上 (USB 側) の基板のはしに置く。間かく 5.08mm
CTY = 2.6
def tcap(ref, label, xg):
    f = fp_new(ref, label, "C_Disc_P5.08mm_THT", xg + 2.54, CTY)
    pad(f, 1, -2.54, 0, "GND", sx=1.6, sy=1.6, drill=0.8)
    pad(f, 2, 2.54, 0, "+3V3", sx=1.6, sy=1.6, drill=0.8, shape=P.PAD_SHAPE_RECT)
    f.Reference().SetVisible(False)
    text(label, xg + 2.54, CTY, 0.8, th=0.12)
    return f
CT1X, CT2X = 41.0, 49.5
tcap("C3", "100u", CT1X)
tcap("C4", "0.1u", CT2X)

# --- 取付穴 (TNF34-124 と同じ位置のつもり。実物で要確認) ---
MH = [(gx(1), gy(1)), (gx(47), gy(1)), (gx(1), gy(12)), (gx(47), gy(12))]
for i, (x, y) in enumerate(MH):
    f = fp_new("H%d" % (i + 1), "M2.3 tapping screw", "MountingHole_2.7mm", x, y)
    p = P.PAD(f); p.SetNumber(""); p.SetAttribute(P.PAD_ATTRIB_NPTH); p.SetShape(P.PAD_SHAPE_CIRCLE)
    p.SetSize(V(2.7, 2.7)); p.SetDrillSize(V(2.7, 2.7)); p.SetLayerSet(p.UnplatedHoleMask()); f.Add(p); p.SetPos0(V(0, 0)); p.SetPosition(V(x, y))
    c = P.FP_SHAPE(f); c.SetShape(P.SHAPE_T_CIRCLE); c.SetLayer(P.F_SilkS); c.SetWidth(mm(0.12))
    c.SetStart(V(x, y)); c.SetEnd(V(x + 2.8, y)); c.SetLocalCoord(); f.Add(c)
    f.Reference().SetVisible(False)

# 電池ボックスを貼る場所 (秋月 117271 57.1×32mm、右端から約 3mm)
BXL = W - 6.5 - 57.1   # 右の取付穴2つにネジが通るよう右はしから 6.5mm あける
rect(BXL, 1.0, W - 6.5, H - 1.0, P.F_SilkS, 0.15)
text("AA x2 battery box (double-sided tape)", BXL + 28.5, H / 2 - 1.5, 1.2, th=0.18)
text("Akizuki 117271  57.1 x 32 mm", BXL + 28.5, H / 2 + 1.5, 1.0)
text("HPX-W AA v1.2  hive+x", 20.0, 3.2, 1.0, th=0.15)
text("github.com/Hive-Plus-X/hiveplusx", BXL + 28.5, H / 2 + 4.5, 0.9, th=0.13)

# --- 配線 (表) ---
def trk(pts, netname, w=0.5, layer=P.F_Cu):
    for (x1, y1), (x2, y2) in zip(pts, pts[1:]):
        t = P.PCB_TRACK(b); t.SetStart(V(x1, y1)); t.SetEnd(V(x2, y2)); t.SetWidth(mm(w))
        t.SetLayer(layer); t.SetNet(net(netname)); b.Add(t)
def via(x, y, netname):
    v = P.PCB_VIA(b); v.SetPosition(V(x, y)); v.SetWidth(mm(0.8)); v.SetDrill(mm(0.4)); v.SetNet(net(netname)); b.Add(v)
Y3 = 27.2   # 下を回る 3V3 の線 (XIAO のソケットと端子台のあいだ)
trk([(XL, XT), (36.0, XT), (36.0, H4Y + P0), (H4X, H4Y + P0)], "DT", 0.3)
trk([(XL, XT + P0), (37.6, XT + P0), (37.6, H4Y + 2 * P0), (H4X, H4Y + 2 * P0)], "SCK", 0.3)
trk([(XR, XT + 2 * P0), (C3V, XT + 2 * P0), (C3V, Y3), (34.6, Y3), (34.6, H4Y + 3 * P0), (H4X, H4Y + 3 * P0)], "+3V3")
trk([(BPX, Y3), (BPX, BY)], "+3V3")
trk([(C1X + 1.475, C1Y), (XR, C1Y)], "+3V3")
trk([(C2X + 0.9125, C2Y), (C2X + 0.9125, C1Y)], "+3V3")
for i, nn in enumerate(["E+", "E-", "A-", "A+"]):
    xx = LCX[3 - i]
    trk([(H6X, H6Y + i * P0), (xx, H6Y + i * P0), (xx, TBY)], nn, 0.4)
trk([(C3V, XT + 2 * P0), (C3V, 1.0), (CT1X + 5.08, 1.0), (CT1X + 5.08, CTY)], "+3V3")
trk([(CT2X + 5.08, CTY), (CT2X + 5.08, 1.0)], "+3V3")
for (x, y) in [(C1X - 2.9, C1Y), (C2X - 2.3, C2Y), (XR + 4.1, XT + P0 - 1.4),
               (H4X - 2.0, H4Y - 1.6), (BMX, 32.6), (114, 31.5), (BXL + 3, 31.8),
               (BXL + 3, 6), (114, 3), (10, 3), (30, 3.5), (3.6, 17), (3.6, 24.5), (52, 31.8), (38.5, 31.8)]:
    via(x, y, "GND")
for layer in (P.F_Cu, P.B_Cu):
    z = P.ZONE(b); z.SetLayer(layer); z.SetNet(net("GND")); z.SetLocalClearance(mm(0.3))
    z.SetMinThickness(mm(0.25)); z.SetPadConnection(P.ZONE_CONNECTION_THERMAL)
    z.SetThermalReliefGap(mm(0.4)); z.SetThermalReliefSpokeWidth(mm(0.5))
    ol = z.Outline(); ol.NewOutline()
    for x, y in [(0.3, 0.3), (W - 0.3, 0.3), (W - 0.3, H - 0.3), (0.3, H - 0.3)]:
        ol.Append(mm(x), mm(y))
    b.Add(z)
ds.SetAuxOrigin(V(0, H))
P.SaveBoard(OUT + "/HPX-W_AA.kicad_pcb", b)
b2 = P.LoadBoard(OUT + "/HPX-W_AA.kicad_pcb")
P.ZONE_FILLER(b2).Fill(b2.Zones())
P.SaveBoard(OUT + "/HPX-W_AA.kicad_pcb", b2)

# 部品表 (BOM) と部品の位置 (CPL)、JLCPCB の書式。原点 = 基板の左下、Y は上向き
import csv
smd = [p for p in parts]
groups = {}
for ref, val, fpn, lcsc, x, y, rot, s in parts:
    groups.setdefault((val, fpn, lcsc), []).append(ref)
with open(OUT + "/../jlcpcb/BOM.csv", "w", newline="", encoding="utf-8") as fo:
    w = csv.writer(fo); w.writerow(["Comment", "Designator", "Footprint", "LCSC Part #"])
    for (val, fpn, lcsc), refs in groups.items():
        w.writerow([val, ",".join(refs), fpn, lcsc])
with open(OUT + "/../jlcpcb/CPL.csv", "w", newline="", encoding="utf-8") as fo:
    w = csv.writer(fo); w.writerow(["Designator", "Mid X", "Mid Y", "Layer", "Rotation"])
    for ref, val, fpn, lcsc, x, y, rot, s in parts:
        w.writerow([ref, "%.3fmm" % x, "%.3fmm" % (H - y), "Top", "%d" % (rot if s else 0)])
print("ok", len(parts))
