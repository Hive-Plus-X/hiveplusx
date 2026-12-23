<?php
// 質問をする (旧名 資料に聞く): 資料の中だけから AI が答えるページ (メニュー「AI」の中)。
//   資料は、HPX の資料 (kb/hpx_kb.json、HPX-Server に同梱) と、養蜂の資料 (data/kb/kb.json、日本養蜂協会のウェブサイトと養蜂マニュアル・手引書など。配布しない) の2つ。
//   答えには「資料名 (年) ◯ページ」の出典と、元の PDF のそのページを開くリンクを付ける。しくみは hpx_kb.php。
//   使えるのは HPX-note にログインした人だけ。config.php の $HPX_AI_KEY が空、または資料が2つとも無いと使えない。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';
require __DIR__ . '/hpx_ai_note.php';
require __DIR__ . '/hpx_kb.php';

const KB_PAGE = 'kb.php';

if (is_post()) {
    $act = (string)($_POST['act'] ?? '');
    if ($act === 'ask') {
        $q = str_in('q', KB_Q_MAX);
        if (!ai_key_on() || !kb_load()) redirect(KB_PAGE);
        if (is_demo($ME) && !ai_demo_on()) redirect(KB_PAGE, 'デモ用アカウントでは AI は使えません。');
        if ($q === '') redirect(KB_PAGE, '質問を入れてください。');
        $_SESSION['kb_q'] = $q;
        if (!ai_quota_use($UID)) redirect(KB_PAGE, ai_over_text($ME));
        [$a, $err] = kb_ask($q);
        @file_put_contents(data_dir() . '/kb_ask.log', date('c') . " {$UID} " . ($a === null ? 'AI FAILED ' . $err : 'found=' . (int)$a['found'] . ' cites=' . count($a['cites'])) . "\n", FILE_APPEND);
        if ($a === null) redirect(KB_PAGE, 'いま AI で答えられませんでした。少し待ってもう一度押してください。');
        kb_hist_add($UID, $q, $a, is_demo($ME));
        unset($_SESSION['kb_q']);
        redirect(KB_PAGE . '#ans');
    }
    if ($act === 'del') {
        $id = (string)($_POST['id'] ?? '');
        if ($id === '*' || preg_match('/^[0-9a-f]{10}$/', $id)) kb_hist_del($UID, $id, is_demo($ME));
        redirect(KB_PAGE, $id === '*' ? '質問の控えをすべて消しました。' : '');
    }
    redirect(KB_PAGE);
}

page_head('Q＆A - ' . S_TITLE, KB_PAGE);
echo flash_html();
echo '<p class="tabs"><a href="kb.php" class="on">Q＆A</a><a href="ai_note.php">AIメモ・記録</a></p>';
$kb = kb_load();
if (!ai_key_on()) {
    echo '<p class="card">Q＆A は、サーバーに Claude の API キーが設定されていないため使えません (サーバー管理者が config.php の $HPX_AI_KEY に入れると使えます)。</p></body></html>';
    exit;
}
if (!$kb) {
    echo '<p class="card">資料のデータが見つかりません。HPX-Server のファイル一式 (kb/hpx_kb.json) をもう一度アップロードしてください。</p></body></html>';
    exit;
}

// 上の説明文。kb.json に intro があればそれを使う (GitHub に入れない資料の名前は kb.json 側に書く)
//   HPX の資料だけのサーバー (養蜂の資料を入れていない) では、HPX のことだけに答えると書く
if ($kb['has_bee']) {
    $intro = trim((string)($kb['intro'] ?? '')) ?: '日本養蜂協会の公開資料などを参考にして、AI が質問に答えます。他の情報は参照しないので、確かな答えを得ることができます。'
        . '出典も示されます。複数の資料に情報があるときは、新しい年情報をもとに答えます。';
    if ($kb['has_hpx']) $intro .= ' HPX (HPX-note の使い方・機器・サーバー) についての質問には、Hive Plus X の資料から答えます。';
} else {
    $intro = 'Hive Plus X の資料 (HPX-note の使い方ガイド・よくある質問・機器の作り方・サーバー導入マニュアルなど) の中から、AI が HPX についての質問に答えます。出典も示されます。'
        . 'このサーバーには養蜂の資料が入っていないため、養蜂のやり方についての質問には答えられません。';
}
$ph = $kb['has_bee'] ? '例: ヘギイタダニの寄生率はどう調べる? / 越冬前の給餌の量は? / センサーの電池の残りはどこで見る?'
    : '例: センサーの電池の残りはどこで見る? / 巣箱の重さの警報はどう設定する? / HPX-Core に何台のセンサーをつなげる?';
echo '<p class="muted">' . h($intro) . '</p>'
    . '<form method="post" class="card form">' . csrf_field() . '<input type="hidden" name="act" value="ask">'
    . '<p><textarea name="q" rows="3" maxlength="' . KB_Q_MAX . '" data-voice placeholder="' . h($ph) . '">' . h((string)($_SESSION['kb_q'] ?? '')) . '</textarea></p>'
    . '<button type="submit" onclick="this.disabled=true;this.textContent=\'資料を探して答えています… (30秒ほど)\';this.form.submit()">質問を送信</button> '
    . '<span class="muted">AIメモ・記録と合わせて' . h(ai_limit_text($ME)) . '</span>' . line_hint_html() . '</form>';
echo voice_js();

$hist = kb_hist($UID, is_demo($ME));
foreach ($hist as $k => $x) {
    $a = (array)($x['a'] ?? []);
    echo '<div class="card"' . ($k === 0 ? ' id="ans"' : '') . '>'
        . '<p style="margin:.2em 0"><b>Q.</b> ' . nl((string)($x['q'] ?? '')) . ' <span class="muted">' . h(date('n/j H:i', strtotime((string)($x['at'] ?? '')) ?: time())) . (($a['via'] ?? '') === 'line' ? ' LINE で質問 (短い答え)' : '') . '</span></p>'
        . '<p style="margin:.5em 0;line-height:1.9"><b>A.</b> ' . nl((string)($a['answer'] ?? '')) . '</p>';
    $cites = (array)($a['cites'] ?? []);
    if ($cites) {
        echo '<p class="muted" style="margin:.4em 0 .1em">出典</p><ul style="margin:.1em 0 .4em">';
        foreach ($cites as $c) echo '<li>' . kb_a((string)($c[1] ?? ''), (string)($c[0] ?? '')) . '</li>';
        echo '</ul>';
    }
    if (($a['via'] ?? '') === 'line') echo '<button type="button" class="link" data-q="' . h((string)($x['q'] ?? '')) . '" onclick="var t=document.querySelector(\'textarea[name=q]\');t.value=this.dataset.q;t.focus();window.scrollTo(0,0)">画面でくわしく聞き直す</button> ';
    echo '<form method="post" class="inl">' . csrf_field() . '<input type="hidden" name="act" value="del"><input type="hidden" name="id" value="' . h((string)($x['id'] ?? '')) . '">'
        . '<button type="submit" class="link">この質問を消す</button></form></div>';
    if ($k === 0 && count($hist) > 1) echo '<h2>前の質問</h2>';
}
if ($hist) echo '<form method="post" onsubmit="return window.confirm(\'質問の控えをすべて消します。よろしいですか?\')">' . csrf_field()
    . '<input type="hidden" name="act" value="del"><input type="hidden" name="id" value="*"><button type="submit" class="link">質問の控えをすべて消す</button></form>';

echo '<p class="muted" style="margin-top:1.5em">AI の答えはまちがうことがあります。大事なことは出典のページで確かめてください。薬剤の使い方や届出などは、最新の情報をラベルや役所でも確かめてください。</p>';
echo '<details><summary>答えのもとにしている資料 (' . count($kb['docs']) . ')</summary><ul>';
$docs = $kb['docs'];
usort($docs, fn($a, $b) => (int)$b['year'] <=> (int)$a['year']);
$kind = fn(array $d) => (string)($d['kind'] ?? '');
$li = fn(array $d) => '<li>' . kb_a((string)($d['url'] ?? ''), (string)$d['title']) . ($kind($d) === 'hpx' ? '' : ' (' . ($kind($d) === 'web' ? h(substr((string)($d['updated'] ?? ''), 0, 7)) . ' 更新' : (int)$d['year'] . '年') . ')') . '</li>';
$hpxs = array_filter($kb['docs'], fn($d) => $kind($d) === 'hpx');   // HPX の資料はサイトのページの順のまま
$pdfs = array_filter($docs, fn($d) => !in_array($kind($d), ['web', 'hpx'], true));
$webs = array_filter($docs, fn($d) => $kind($d) === 'web');
if ($hpxs) echo '<li>Hive Plus X の資料 (' . count($hpxs) . ')<ul>' . implode('', array_map($li, $hpxs)) . '</ul></li>';
if ($pdfs) echo '<li>PDF の資料 (' . count($pdfs) . ')<ul>' . implode('', array_map($li, $pdfs)) . '</ul></li>';
if ($webs) echo '<li>協会のウェブサイトのページ (' . count($webs) . ')<ul>' . implode('', array_map($li, $webs)) . '</ul></li>';
$pubs = array_values(array_unique(array_filter(array_merge([(string)($kb['publisher'] ?? '')], array_map(fn($d) => (string)($d['publisher'] ?? ''), $kb['docs'])))));
$when = [];
if ($kb['has_hpx']) $when[] = 'HPX の資料は ' . substr((string)($kb['hpx_built'] ?? ''), 0, 10);
if ($kb['has_bee']) $when[] = '養蜂の資料は ' . substr((string)($kb['built'] ?? ''), 0, 10);
echo '</ul><p class="muted">発行: ' . h(implode('、', $pubs)) . '。' . h(implode('、', $when)) . ' に取り込みました。</p></details>';
echo '</body></html>';

// リンク (url が空の資料は文字だけ)
function kb_a(string $url, string $text): string
{
    if ($url === '') return h($text);
    return '<a href="' . h($url) . '" target="_blank" rel="noopener">' . h($text) . '</a>';
}
