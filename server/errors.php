<?php
// エラーの記録 (サーバー管理者だけ。歯車の「エラーの記録」)。2026-12-09 TARO要望
//   PHP のエラーと、ブラウザの JavaScript のエラーを、いつ・どのページ・どんなエラー・どのユーザーか、新しい順に出す (hpx_errlog.php)。
//   利用者からトラブルの連絡があったとき、まずここで原因の見当をつけ、必要ならユーザー管理の「画面を見る」で同じ画面を見る。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';
if (empty($ME['admin'])) {
    http_response_code(403);
    exit('このページはサーバー管理者だけが開けます。');
}

if (is_post()) {
    if ((string)($_POST['act'] ?? '') === 'clear' && function_exists('err_clear')) {
        err_clear();
        redirect('errors.php', 'エラーの記録をすべて消しました。');
    }
    redirect('errors.php');
}

$kind = in_array($_GET['kind'] ?? '', ['php', 'js'], true) ? (string)$_GET['kind'] : '';
$who = is_uid((string)($_GET['u'] ?? '')) ? (string)$_GET['u'] : '';
$rows = function_exists('err_read') ? err_read(1000) : [];
$all = count($rows);
$rows = array_values(array_filter($rows, fn($r) => ($kind === '' || ($r['kind'] ?? '') === $kind) && ($who === '' || ($r['uid'] ?? '') === $who || ($r['as'] ?? '') === $who)));
$rows = array_slice($rows, 0, 300);

page_head('エラーの記録', 'errors.php');
echo flash_html();
echo '<h1>エラーの記録</h1>'
    . '<p class="muted">HPX-note で起きたエラーを、新しい順に出しています。<b>PHP</b> はサーバーで起きたエラー、<b>ブラウザ</b> は利用者のスマホ・パソコンの画面で起きたエラーです。'
    . '同じエラーは10分に1回だけ記録し、その間に起きた回数を「回数」に入れています。記録が 1MB をこえると、古い分から消します。パスワードやキーなど秘密の値は記録しません。</p>';
$q = fn(array $p) => 'errors.php' . (($p = array_filter($p)) ? '?' . http_build_query($p) : '');
echo '<p class="tabs">';
foreach (['' => 'すべて', 'php' => 'PHP (サーバー)', 'js' => 'ブラウザ'] as $k => $lb) echo '<a href="' . h($q(['kind' => $k, 'u' => $who])) . '"' . ($kind === $k ? ' class="on"' : '') . '>' . h($lb) . '</a>';
if ($who !== '') echo '<a href="' . h($q(['kind' => $kind])) . '">✕ ' . h(user_name($who)) . ' さんだけ を解除</a>';
echo '</p>';

if (!$rows) {
    echo '<p class="card">' . ($all ? 'この条件のエラーはありません。' : 'エラーの記録はありません。') . '</p>';
} else {
    $users = users_all();
    $nameOf = fn(string $id) => $id === '' ? '' : (isset($users[$id]) ? (string)($users[$id]['name'] ?? $id) : $id . ' (削除済み)');
    echo '<div class="wrap"><table class="errs"><tr><th>日時</th><th>種類</th><th>ユーザー</th><th>ページ</th><th>エラー</th><th>回数</th></tr>';
    foreach ($rows as $r) {
        $uid = (string)($r['uid'] ?? '');
        $as = (string)($r['as'] ?? '');
        $user = $uid === '' ? '<span class="muted">ログイン前</span>'
            : '<a href="' . h($q(['kind' => $kind, 'u' => $as !== '' ? $as : $uid])) . '">' . h($nameOf($as !== '' ? $as : $uid)) . '</a>'
              . ($as !== '' ? '<br><span class="muted">(' . h($nameOf($uid)) . ' さんが見ていたとき)</span>' : '');
        $isJs = ($r['kind'] ?? '') === 'js';
        $lv = (string)($r['level'] ?? '');
        $badge = '<span class="' . ($isJs ? 'warn' : (in_array($lv, ['Fatal', 'Parse', 'Error'], true) ? 'ng' : 'warn')) . '">' . ($isJs ? 'ブラウザ' : 'PHP ' . h($lv)) . '</span>';
        $where = trim((string)($r['file'] ?? '') . (!empty($r['line']) ? ' ' . (int)$r['line'] . '行' : ''));
        $detail = '';
        if (!empty($r['trace'])) $detail .= '<details><summary class="muted">呼び出し履歴</summary><pre>' . h((string)$r['trace']) . '</pre></details>';
        if (!empty($r['ua'])) $detail .= '<div class="muted" style="font-size:.8em">' . h((string)$r['ua']) . '</div>';
        echo '<tr><td style="white-space:nowrap">' . h(date('Y-m-d H:i:s', (int)($r['t'] ?? 0))) . '</td><td style="white-space:nowrap">' . $badge . '</td>'
            . '<td>' . $user . '</td><td style="word-break:break-all">' . h((string)($r['page'] ?? '')) . (($r['method'] ?? '') === 'POST' ? ' <span class="muted">(保存など)</span>' : '') . '</td>'
            . '<td style="word-break:break-word">' . h((string)($r['msg'] ?? '')) . ($where !== '' ? '<br><span class="muted">' . h($where) . '</span>' : '') . $detail . '</td>'
            . '<td class="n">' . (int)($r['n'] ?? 1) . '</td></tr>';
    }
    echo '</table></div>';
    if ($all > 300) echo '<p class="muted">新しい300件まで出しています (記録は全部で ' . $all . ' 件以上)。</p>';
}
echo '<style>table.errs pre{white-space:pre-wrap;font-size:.8em;margin:4px 0;background:#f6f7f8;padding:4px}</style>';
echo '<h2>記録を消す</h2><form method="post" onsubmit="return window.confirm(\'エラーの記録をすべて消します。よろしいですか?\')">' . csrf_field()
    . '<input type="hidden" name="act" value="clear"><button type="submit">エラーの記録をすべて消す</button></form>'
    . '<p class="muted">直したあとに消しておくと、新しく起きたエラーだけが見えて分かりやすくなります。</p>';
echo '</body></html>';
