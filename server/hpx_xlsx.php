<?php
// CSV ファイルをまとめて、1つの Excel ファイル (.xlsx) にする (2026-12-10 TARO: データ一括ダウンロードを Excel でも)。
//   1つの CSV を1枚のシートにする。シート名は CSV の名前 (.csv を除く、31文字まで、Excel で使えない文字は _ に)。
//   1枚のシートに入るのは 1,048,576 行まで。超えたら見出しをくり返して次のシート「名前 (2)」へ分ける。
//   外の部品は使わず、PHP の ZipArchive と XML だけで作る。文字はセルにそのまま入れ (共有文字列は使わない)、
//   数字だけのもの (先頭が0の数字は除く) は数値として入れる。見出しの行は太字にして、下へ動かしても見えるよう固定する。
//   大きな CSV でも使うメモリが増えないよう、シートは1行ずつ一時ファイルに書く。
declare(strict_types=1);

if (!defined('XLSX_MAX_ROWS')) define('XLSX_MAX_ROWS', 1048576);   // Excel の1シートの行数の上限 (見出しの行も含む。試すときだけ先に小さく決められる)
const XLSX_MAX_CELL = 32767;     // 1つのセルに入る文字数の上限

// $csvs: [[シート名にする名前 (例 '蜂場.csv'), CSV ファイルのパス], ...] (CSV は UTF-8、BOM はあってもなくてもよい)
// $front: 最初のシートに入れる文の行 (例 はじめにお読みください)。空なら入れない
// $tmpDir: 一時ファイルを置くフォルダ。成功すれば true
function xlsx_from_csvs(string $xlsxPath, array $csvs, string $frontName, array $front, string $tmpDir): bool
{
    $z = new ZipArchive();
    if ($z->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return false;
    $sheets = [];   // [シート名, 一時ファイル]
    $used = [];
    $tmp = [];
    $newSheet = function (string $base) use (&$used, &$sheets, &$tmp, $tmpDir) {
        $name = xlsx_sheet_name($base, $used);
        $p = $tmpDir . '/xlsx_' . bin2hex(random_bytes(6)) . '.xml';
        $fh = fopen($p, 'wb');
        $tmp[] = $p;
        $sheets[] = [$name, $p];
        return $fh;
    };
    if ($front) {
        $fh = $newSheet($frontName);
        xlsx_sheet_open($fh, false);
        $r = 0;
        foreach ($front as $ln) fwrite($fh, xlsx_row(++$r, [(string)$ln], false));
        xlsx_sheet_close($fh);
        fclose($fh);
    }
    foreach ($csvs as [$nm, $path]) {
        $in = @fopen($path, 'rb');
        if (!$in) continue;
        if (fread($in, 3) !== "\xEF\xBB\xBF") rewind($in);   // Excel 用の UTF-8 の印 (BOM) は読み飛ばす
        $base = preg_replace('/\.csv$/u', '', (string)$nm);
        $head = fgetcsv($in);
        if (!is_array($head)) { fclose($in); continue; }
        $part = 1;
        $fh = $newSheet($base);
        xlsx_sheet_open($fh, true);
        fwrite($fh, xlsx_row(1, $head, true));
        $r = 1;
        while (($row = fgetcsv($in)) !== false) {
            if ($row === [null]) continue;   // 空の行
            if ($r >= XLSX_MAX_ROWS) {   // このシートはいっぱい。見出しをくり返して次のシートへ
                xlsx_sheet_close($fh);
                fclose($fh);
                $fh = $newSheet($base . ' (' . (++$part) . ')');
                xlsx_sheet_open($fh, true);
                fwrite($fh, xlsx_row(1, $head, true));
                $r = 1;
            }
            fwrite($fh, xlsx_row(++$r, $row, false));
        }
        fclose($in);
        xlsx_sheet_close($fh);
        fclose($fh);
    }
    if (!$sheets) { $fh = $newSheet('データなし'); xlsx_sheet_open($fh, false); xlsx_sheet_close($fh); fclose($fh); }

    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
        . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
    $wb = '';
    $wbRels = '';
    foreach ($sheets as $i => [$name, $p]) {
        $n = $i + 1;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wb .= '<sheet name="' . xlsx_esc($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $z->addFile($p, 'xl/worksheets/sheet' . $n . '.xml');
    }
    $nS = count($sheets);
    $z->addFromString('[Content_Types].xml', $ct . '</Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
        . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
        . '</Relationships>');
    $z->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<bookViews><workbookView/></bookViews><sheets>' . $wb . '</sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels
        . '<Relationship Id="rId' . ($nS + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>');
    // 文字: 游ゴシック (日本の字形)。スタイル 0 = ふつう、1 = 太字 (見出し)
    $z->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="游ゴシック"/><family val="3"/><charset val="128"/></font>'
        . '<font><b/><sz val="11"/><name val="游ゴシック"/><family val="3"/><charset val="128"/></font></fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>');
    $z->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:creator>HPX-note</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $z->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>HPX-note</Application></Properties>');
    $ok = $z->close();
    foreach ($tmp as $p) @unlink($p);
    return $ok;
}

// シート名: 31文字まで、Excel で使えない文字 \ / ? * [ ] : は _ に、同じ名前があれば後ろに (2) などを付ける
function xlsx_sheet_name(string $s, array &$used): string
{
    $s = trim(preg_replace('#[\\\\/?*\[\]:]#u', '_', $s), "' ");
    if ($s === '') $s = 'シート';
    $cut = fn(string $x, int $n) => mb_substr($x, 0, $n, 'UTF-8');
    $name = $cut($s, 31);
    for ($i = 2; isset($used[mb_strtolower($name, 'UTF-8')]); $i++) {
        $suf = ' (' . $i . ')';
        $name = $cut($s, 31 - mb_strlen($suf, 'UTF-8')) . $suf;
    }
    $used[mb_strtolower($name, 'UTF-8')] = true;
    return $name;
}

function xlsx_sheet_open($fh, bool $freeze): void
{
    fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . ($freeze ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' : '')
        . '<sheetFormatPr defaultRowHeight="18"/><cols><col min="1" max="1" width="' . ($freeze ? 18 : 120) . '" customWidth="1"/></cols><sheetData>');
}

function xlsx_sheet_close($fh): void
{
    fwrite($fh, '</sheetData></worksheet>');
}

// 列の番号 (0 から) を A, B, …, Z, AA … に
function xlsx_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}

function xlsx_esc(string $s): string
{
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);   // XML に入れられない制御文字
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
}

// 1行分の XML。数字だけの値は数値に (先頭が0の「0123」のようなものや、けたの多いものは文字のまま)
function xlsx_row(int $r, array $vals, bool $bold): string
{
    $o = '<row r="' . $r . '">';
    foreach (array_values($vals) as $i => $v) {
        $v = (string)$v;
        if ($v === '') continue;
        $ref = xlsx_col($i) . $r;
        if (!$bold && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d{1,10})?$/', $v)) {
            $o .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
        } else {
            if (mb_strlen($v, 'UTF-8') > XLSX_MAX_CELL) $v = mb_substr($v, 0, XLSX_MAX_CELL, 'UTF-8');
            $o .= '<c r="' . $ref . '" t="inlineStr"' . ($bold ? ' s="1"' : '') . '><is><t xml:space="preserve">' . xlsx_esc($v) . '</t></is></c>';
        }
    }
    return $o . '</row>';
}
