<?php
// ユーザー管理ページ(サーバー管理者だけ。前の名前は「アカウント管理」→「サーバー管理」。2026-11-20 TARO の指定で「サーバーの設定」と区別するため「ユーザー管理」に): アカウントの発行・停止・再開・削除、パスワード再設定のリンク、サーバー管理者の追加。
//   アカウントの登録方法の切り替え (招待 / 申請→承認 / 自由登録) と、届いた申請の承認・お断り。
//   全アカウントのデータのダウンロード (データ利用に同意したアカウントの分。export_all.php)。
//   発行すると招待メールが届き、本人がリンクを開いてパスワードを決めると使えるようになる。
//   メールが届かないときのために、招待・再設定のリンクはこの画面にも出す(本人に別の方法で伝えられる)。
//   削除したアカウントのデータは消さずに、データフォルダの deleted/<アカウントID>-<日時>/ に移す。
declare(strict_types=1);
require __DIR__ . '/hpx_site.php';
if (empty($ME['admin'])) {
    http_response_code(403);
    exit('このページはサーバー管理者だけが開けます。');
}

// 招待・再設定のメールを送る。画面に出すリンクを $_SESSION['admin_link'] に置く
function send_link(array $u, string $kind): void
{
    global $ME;
    $url = link_url(link_issue($kind, (string)$u['id']));
    $approve = $kind === 'approve';   // 登録の申請を承認したとき (リンクは招待と同じ)
    if ($approve) $kind = 'invite';
    $invite = $kind === 'invite';
    [$ok] = account_mail((string)$u['email'], $invite ? '【HPX】アカウントのご案内' : '【HPX】パスワードの再設定',
        ($approve
            ? $u['name'] . " さん\n\nHPX 蜂場管理のアカウント登録の申請が承認されました。\n次のリンクを開いて、パスワードを決めてください (" . A_LINK_HOURS . "時間有効)。\n"
              . "ログインには、このメールアドレス (" . $u['email'] . ") を使います。\n\n"
            : ($invite
            ? $u['name'] . " さん\n\n" . $ME['name'] . " さんが、HPX 蜂場管理のアカウントを作りました。\n次のリンクを開いて、パスワードを決めてください (" . A_LINK_HOURS . "時間有効)。\n"
              . "ログインには、このメールアドレス (" . $u['email'] . ") を使います。\n\n"
            : $u['name'] . " さん\n\nサーバー管理者が、パスワードの再設定のリンクを出しました。\n次のリンクを開いて、新しいパスワードを決めてください (" . A_LINK_HOURS . "時間有効)。\n\n"))
        . $url . "\n");
    $_SESSION['admin_link'] = ['email' => (string)$u['email'], 'url' => $url, 'mailed' => $ok, 'kind' => $kind];
}

if (is_post()) {
    $act = (string)($_POST['act'] ?? '');
    if ($act === 'create') {
        $email = email_norm((string)($_POST['email'] ?? ''));
        $name = str_in('name', 40);
        if (!email_ok($email) || $name === '') redirect('admin.php', 'メールアドレスと表示名を入れてください。');
        if (user_by_email($email)) redirect('admin.php', 'そのメールアドレスのアカウントはもうあります。');
        $uid = user_create($email, $name, !empty($_POST['admin']));
        if ($uid === '') redirect('admin.php', 'アカウントを作れませんでした。');
        send_link(user_get($uid), 'invite');
        redirect('admin.php', '「' . $name . '」のアカウントを作りました。');
    }
    if ($act === 'signup_set') {
        $m = (string)($_POST['signup'] ?? '');
        if (!isset(A_SIGNUP_MODES[$m])) redirect('admin.php#signup');
        server_conf_set(['signup' => $m]);
        redirect('admin.php#signup', 'アカウントの登録方法を「' . A_SIGNUP_MODES[$m] . '」にしました。');
    }
    $u = user_get((string)($_POST['uid'] ?? ''));
    if (!$u) redirect('admin.php');
    $self = $u['id'] === $UID;
    $nm = '「' . $u['name'] . '」';
    // そのユーザーとして画面を見る (見るだけ。hpx_auth.php の view_as_*)。蜂場のページから始める
    if ($act === 'view_as') {
        if ($self || ($u['status'] ?? '') === 'pending') redirect('admin.php');
        $_SESSION['view_as'] = (string)$u['id'];
        redirect('apiary.php');
    }
    // 登録の申請: 承認すると招待中になり、パスワードを決めるリンクをメールで送る。断ると申請を消す
    if (($u['status'] ?? '') === 'pending') {
        if ($act === 'approve') {
            user_set($u['id'], ['status' => 'invited', 'approved' => time(), 'approved_by' => $UID]);
            send_link(user_get($u['id']), 'approve');
            redirect('admin.php', $nm . 'の申請を承認し、案内のメールを送りました。');
        }
        if ($act === 'reject') {
            if (is_dir(account_dir($u['id']))) dir_remove(account_dir($u['id']));   // 申請のときに作った空のフォルダ
            token_forget($u['id']);
            users_update(function (array $us) use ($u) { unset($us[$u['id']]); return $us; });
            redirect('admin.php', $nm . 'の申請をお断りしました (申請を消しました。メールは送っていません)。');
        }
        redirect('admin.php');
    }
    if ($act === 'invite' && ($u['status'] ?? '') === 'invited') { send_link($u, 'invite'); redirect('admin.php', $nm . 'に招待メールを送り直しました。'); }
    if ($act === 'reset' && ($u['status'] ?? '') === 'active') { send_link($u, 'reset'); redirect('admin.php', $nm . 'のパスワード再設定のリンクを出しました。'); }
    if ($act === 'name_set') {
        $name = str_in('name', 40);
        if ($name === '') redirect('admin.php', '表示名を入れてください。');
        user_set($u['id'], ['name' => $name]);
        redirect('admin.php', $nm . 'の表示名を「' . $name . '」にしました。');
    }
    if ($act === 'payfree') {   // 有料プラン: 支払いなしで使える / 支払いが要る (hpx_pay.php)
        $on = !empty($_POST['free']);
        user_set($u['id'], ['pay_free' => $on]);
        redirect('admin.php', $nm . ($on ? 'を「支払いなし」にしました。' : 'を「支払いが要る」にしました。'));
    }
    if ($act === 'paycancel') {   // 有料プラン: 期間の終わりで解約 (利用者が plan.php で解約したときと同じ)
        $p = is_array($u['pay'] ?? null) ? $u['pay'] : [];
        if ((string)($p['sub'] ?? '') === '' || !in_array((string)($p['st'] ?? ''), ['ACTIVE', 'PENDING'], true) || !empty($p['cancel_at'])) redirect('admin.php', $nm . 'には解約できる定期支払いがありません。');
        [$ok, $msg] = pay_call('cancel', (string)$p['sub']);
        pay_log('cancel by admin ' . $UID . ' for ' . $u['id'] . ' ' . ($ok ? 'ok ' . $msg : 'NG ' . $msg));
        if (!$ok) redirect('admin.php', $nm . 'の解約ができませんでした (' . $msg . ')。');
        pay_set($u['id'], ['cancel_at' => $msg !== '' ? $msg : date('Y-m-d')]);
        redirect('admin.php', $nm . 'の有料プランを解約しました。' . ($msg !== '' ? date('Y年n月j日', (int)strtotime($msg)) . 'からは支払いが止まり、使えなくなります (それまでは使えます)。' : ''));
    }
    if ($self) redirect('admin.php', '自分のアカウントは、ここでは停止・削除・権限の変更をできません。');
    if ($act === 'stop') {
        user_set($u['id'], ['status' => 'stopped', 'status_before' => (string)$u['status']]);
        redirect('admin.php', $nm . 'を停止しました。ログインできず、HPX-Core からの記録も受け付けません (データは残っています)。');
    }
    if ($act === 'start' && ($u['status'] ?? '') === 'stopped') {
        user_set($u['id'], ['status' => (string)($u['pw'] ?? '') !== '' ? 'active' : 'invited']);
        redirect('admin.php', $nm . 'を再開しました。');
    }
    // サーバー管理者 / 一般アカウント の切り替え(一覧の「権限」のプルダウン。admin_on / admin_off は前の版のボタン)
    if ($act === 'admin_set') $act = (string)($_POST['role'] ?? '') === 'admin' ? 'admin_on' : 'admin_off';
    if ($act === 'admin_on' || $act === 'admin_off') {
        if (is_demo($u) && $act === 'admin_on') redirect('admin.php', 'デモ用アカウントはサーバー管理者にできません。');
        if (!empty($u['admin']) === ($act === 'admin_on')) redirect('admin.php');
        user_set($u['id'], ['admin' => $act === 'admin_on']);
        redirect('admin.php', $nm . ($act === 'admin_on' ? 'をサーバー管理者にしました。' : 'を一般アカウントにしました。'));
    }
    if ($act === 'delete') {
        if (($u['status'] ?? '') !== 'stopped') redirect('admin.php', '削除する前に、アカウントを停止してください。');
        if (email_norm((string)($_POST['confirm'] ?? '')) !== $u['email']) redirect('admin.php', '確認のメールアドレスが違います。削除していません。');
        $dest = data_dir() . '/deleted/' . $u['id'] . '-' . date('Ymd-His');
        @mkdir(dirname($dest), 0700, true);
        if (is_dir(account_dir($u['id'])) && !@rename(account_dir($u['id']), $dest)) redirect('admin.php', 'データを移せませんでした。削除していません。');
        token_forget($u['id']);
        team_forget_user($u['id']);
        users_update(function (array $us) use ($u) { unset($us[$u['id']]); return $us; });
        redirect('admin.php', $nm . 'を削除しました。データはデータフォルダの deleted/' . basename($dest) . '/ に残っています。');
    }
    redirect('admin.php');
}

page_head('ユーザー管理', 'admin.php');
echo flash_html();
$link = $_SESSION['admin_link'] ?? null;
unset($_SESSION['admin_link']);
if (is_array($link)) {
    echo '<div class="card flash"><p>' . ($link['mailed'] ? h($link['email']) . ' にメールを送りました。' : '<span class="ng">' . h($link['email']) . ' へのメールを送れませんでした。</span> 下のリンクを本人に伝えてください。')
        . '</p><p><label class="muted">' . ($link['kind'] === 'invite' ? '招待' : 'パスワード再設定') . 'のリンク (' . A_LINK_HOURS . '時間有効。この画面を離れると、もう出ません)</label>'
        . '<input type="text" readonly value="' . h($link['url']) . '" onclick="this.select()"></p></div>';
}

echo '<details class="addbox"><summary><span class="plus">＋</span>アカウントを発行</summary><div class="card form"><form method="post">' . csrf_field()
    . '<input type="hidden" name="act" value="create">'
    . '<p><label>メールアドレス (ログインに使います)</label><input type="email" name="email" required style="width:100%"></p>'
    . '<p><label>表示名</label><input type="text" name="name" maxlength="40" required></p>'
    . '<p><label><input type="checkbox" name="admin" value="1"> サーバー管理者にする (アカウントを発行・停止できる)</label></p>'
    . '<p class="muted">招待された人は、メールのリンクからパスワードを決めるときに、データの利用への同意にチェックします。</p>'
    . '<button type="submit">発行して招待メールを送る</button></form></div></details>';

$users = users_all();
uasort($users, fn($a, $b) => (int)($a['created'] ?? 0) <=> (int)($b['created'] ?? 0));
// 登録の申請 (承認待ち)
$pending = array_filter($users, fn($u) => ($u['status'] ?? '') === 'pending');
$users = array_filter($users, fn($u) => ($u['status'] ?? '') !== 'pending');
if ($pending) {
    echo '<h2 id="apply">登録の申請 (' . count($pending) . ')</h2><div class="wrap"><table><tr><th>表示名</th><th>メールアドレス</th><th>ひとこと</th><th>申請日時</th><th>操作</th></tr>';
    foreach ($pending as $uid => $u) {
        $f = fn(string $act, string $label, string $confirm) => '<form class="inl" method="post" onsubmit="return window.confirm(\'' . h($confirm) . '\')">' . csrf_field()
            . '<input type="hidden" name="uid" value="' . h((string)$uid) . '"><input type="hidden" name="act" value="' . $act . '"><button type="submit">' . h($label) . '</button></form> ';
        echo '<tr><td>' . h((string)($u['name'] ?? '')) . '</td><td>' . h((string)($u['email'] ?? '')) . '</td><td>' . h((string)($u['apply_note'] ?? '')) . '</td>'
            . '<td>' . h(date('Y-m-d H:i', (int)($u['created'] ?? 0))) . '</td>'
            . '<td>' . $f('approve', '承認する', $u['name'] . ' さんを承認して、案内のメールを送ります。よろしいですか?')
            . $f('reject', 'お断りする', $u['name'] . ' さんの申請を消します (メールは送りません)。よろしいですか?') . '</td></tr>';
    }
    echo '</table></div><p class="muted">承認すると、パスワードを決めるリンクがメールで届きます (' . A_LINK_HOURS . '時間有効)。</p>';
}
$stText = ['active' => '<span class="ok">利用中</span>', 'invited' => '<span class="warn">招待中</span>', 'stopped' => '<span class="ng">停止中</span>'];
$payOn = pay_on();
// 表の見た目 (2026-12-09 TARO: 列幅の偏りを直し、操作のボタンを1つずつ枠で分ける)
//   表示名とメールアドレスは1つの列 (名前の下に小さくメール)。短い列は折り返さない。
//   操作は「操作 ▾」を押すと、枠のあるボタンが縦に出る (画面を見る=青、停止・削除=赤で少し離す。TARO が B案を選んだ)
echo '<style>table.ulist td{vertical-align:top}table.ulist .nw{white-space:nowrap}table.ulist .em{font-size:.85em;color:#555;word-break:break-all}'
    . '.ops{display:flex;flex-direction:column;align-items:stretch;gap:6px;min-width:8.5em}.ops form{margin:0}.ops details{margin:0}'
    . '.ops .opb{display:block;width:100%;box-sizing:border-box;padding:4px 10px;border:1px solid #9aa3ad;border-radius:6px;background:#fff;color:#234;font-size:.85em;cursor:pointer;white-space:nowrap;text-align:center}'
    . '.ops .opb:hover{background:#eef3f8}.ops .opb.view{border-color:#1565c0;color:#1565c0}.ops .opb.stop{border-color:#e0b4b4;color:#c62828;margin-top:6px}.ops .opb.stop:hover{background:#fff7f7}'
    . '.ops summary.opb{list-style:none}.ops summary.opb::-webkit-details-marker{display:none}'
    . '.opm{margin:0;min-width:8.5em}.opm>summary.opb{display:block;list-style:none;padding:4px 10px;border:1px solid #9aa3ad;border-radius:6px;background:#fff;color:#234;font-size:.85em;cursor:pointer;text-align:center;white-space:nowrap}'
    . '.opm>summary.opb::-webkit-details-marker{display:none}.opm[open]>summary.opb{background:#eef3f8}.opm>.ops{margin-top:6px;padding:6px;border:1px solid #ccd;border-radius:6px;background:#fafbfc}'
    // スマホ (幅600px以下) は「アカウント」と「操作」の2列にまとめる (2026-12-10 TARO 案A、センサページと同じ作り)
    //   .pc = パソコンだけの列、.mo = スマホだけで出す中身 (アカウントの列に入れる)。パソコンは今のまま
    . '.ulist .mo{display:none}@media(max-width:600px){table.ulist .pc{display:none}table.ulist .mo{display:block}table.ulist span.mo{display:inline}table.ulist td,table.ulist th{padding:7px 7px}'
    . 'table.ulist .mo .r1{display:flex;flex-wrap:wrap;align-items:center;gap:4px 10px;margin:5px 0 2px}table.ulist .mo .r1 select{padding:3px 6px;font-size:.9em}'
    . 'table.ulist .mo .r2{font-size:.8em;color:#666;line-height:1.5}table.ulist .mo .r2 span{white-space:nowrap}table.ulist .mo .r2 span+span::before{content:"・";color:#aaa}table.ulist td.op{width:1%}.opm,.ops{min-width:7.5em}}</style>'
    // 「操作 ▾」は1つだけ開く。外を押したら閉じる
    . '<script>document.addEventListener("click",function(e){document.querySelectorAll("details.opm[open]").forEach(function(d){if(!d.contains(e.target))d.open=false;});});</script>';
echo '<h2>アカウント (' . count($users) . ')</h2><div class="wrap"><table class="ulist"><tr><th><span class="pc">表示名・メールアドレス</span><span class="mo">アカウント</span></th><th class="pc">権限</th><th class="pc">状態</th>' . ($payOn ? '<th class="pc">有料プラン</th>' : '') . '<th class="pc">データ利用の同意</th><th class="pc">HPX-Core</th><th class="pc">最終ログイン</th><th>操作</th></tr>';
foreach ($users as $uid => $u) {
    $uid = (string)$uid;
    $st = (string)($u['status'] ?? '');
    $hubs = is_uid($uid) ? count(glob(account_hubs_dir($uid) . '/*/state.json') ?: []) : 0;
    $btn = fn(string $act, string $label, string $confirm = '', string $cls = '') => '<form method="post"' . ($confirm !== '' ? ' onsubmit="return window.confirm(\'' . h($confirm) . '\')"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="uid" value="' . h($uid) . '"><input type="hidden" name="act" value="' . $act . '">'
        . '<button class="opb' . ($cls !== '' ? ' ' . $cls : '') . '" type="submit">' . h($label) . '</button></form>';
    $ops = $uid !== $UID ? $btn('view_as', '👁 画面を見る', '', 'view') : '';   // そのユーザーと同じ画面を見るだけ (トラブルのときに状況を確かめる)
    if ($st === 'invited') $ops .= $btn('invite', '招待を送り直す');
    if ($st === 'active') $ops .= $btn('reset', 'パスワード再設定');
    if ($uid !== $UID) {
        $ops .= $st === 'stopped' ? $btn('start', '再開') : $btn('stop', '停止', $u['name'] . ' を停止します。よろしいですか?', 'stop');   // 停止は赤で、少し離す
        if ($st === 'stopped') {
            $ops .= '<details><summary class="opb stop">削除…</summary><form method="post" style="margin-top:4px">' . csrf_field()
                . '<input type="hidden" name="uid" value="' . h($uid) . '"><input type="hidden" name="act" value="delete">'
                . '<span class="muted">確認のためメールアドレスを入れてください</span><br><input type="text" name="confirm" autocomplete="off" required> '
                . '<button type="submit">削除</button></form></details>';
        }
    }
    // 権限: プルダウンで切り替える(選ぶとすぐ保存)。自分とデモ用アカウントは文字だけ
    $isAdm = !empty($u['admin']);
    if ($uid === $UID || is_demo($u)) {
        $role = h($isAdm ? 'サーバー管理者' : '一般アカウント') . (is_demo($u) ? ' <span class="muted">(デモ用)</span>' : '');
    } else {
        $role = '<form class="inl" method="post">' . csrf_field() . '<input type="hidden" name="uid" value="' . h($uid) . '"><input type="hidden" name="act" value="admin_set">'
            . '<select name="role" onchange="this.form.submit()"><option value="admin"' . ($isAdm ? ' selected' : '') . '>サーバー管理者</option>'
            . '<option value="general"' . (!$isAdm ? ' selected' : '') . '>一般アカウント</option></select></form>';
    }
    $ll = (int)($u['last_login'] ?? 0);
    $stH = $stText[$st] ?? h($st);
    $cons = is_demo($u) ? '' : (consent_given($u) ? '同意 ' . h(date('Y-m-d', (int)$u['consent'])) : '同意まだ');
    // スマホだけ: 状態・権限を1行、同意・HPX-Core・最終ログインを小さく1行 (パソコンでは別の列)
    $mo = '<div class="mo"><div class="r1">' . $stH . ' ' . $role . '</div>'
        . '<div class="r2">' . ($cons !== '' ? '<span>' . $cons . '</span>' : '') . '<span>HPX-Core ' . $hubs . '台</span>'
        . '<span>最終ログイン ' . ($ll ? h(date('Y-m-d H:i', $ll)) : '-') . '</span></div>'
        . ($payOn ? '<div class="r2">有料プラン: ' . admin_pay_cell($uid, ['id' => $uid] + $u) . '</div>' : '') . '</div>';
    echo '<tr><td><b>' . h((string)($u['name'] ?? '')) . '</b>' . ($uid === $UID ? ' <span class="muted">(自分)</span>' : '')
        . '<div class="em">' . h((string)($u['email'] ?? '')) . '</div>' . $mo
        . '<details class="rn"><summary class="muted">名前を変更</summary><form method="post">' . csrf_field() . '<input type="hidden" name="uid" value="' . h($uid) . '"><input type="hidden" name="act" value="name_set">'
        . '<input type="text" name="name" maxlength="40" required value="' . h((string)($u['name'] ?? '')) . '"> <button type="submit">保存</button></form></details></td>'
        . '<td class="nw pc">' . $role . '</td><td class="nw pc">' . $stH . '</td>'
        . ($payOn ? '<td class="pc">' . admin_pay_cell($uid, ['id' => $uid] + $u) . '</td>' : '')
        . '<td class="nw pc">' . (is_demo($u) ? '<span class="muted">-</span>' : (consent_given($u) ? '<span class="ok">同意</span><br><span class="muted">' . h(date('Y-m-d', (int)$u['consent'])) . '</span>' : '<span class="muted">まだ</span>')) . '</td>'
        . '<td class="n pc">' . $hubs . ' 台</td>'
        . '<td class="nw pc">' . ($ll ? h(date('Y-m-d', $ll)) . '<br><span class="muted">' . h(date('H:i', $ll)) . '</span>' : '<span class="muted">-</span>') . '</td>'
        . '<td class="op">' . ($ops !== '' ? '<details class="opm"><summary class="opb">操作 ▾</summary><div class="ops">' . $ops . '</div></details>' : '') . '</td></tr>';   // 押すとボタンが出る (2026-12-09 TARO B案)
}
echo '</table></div>';
if ($payOn) echo '<p class="muted">有料プラン: サーバー管理者とデモ用アカウントはいつも支払いなしです。「支払いなし」にチェックを入れた人も支払わずに使えます (今までの利用者や協力者など)。</p>';
echo '<p class="muted">停止したアカウントはログインできず、その HPX-Core からの記録も受け付けません。削除は停止してからできます (データは deleted/ フォルダに残ります)。'
    . '「データ利用の同意」が「まだ」の人は、前からのアカウントです。マイアカウントのページで同意できます。</p>'
    . '<p class="muted">「画面を見る」: トラブルのとき、その人と同じ画面を見て状況を確かめられます。<b>見るだけ</b>で、保存・削除・送信はできません。上の赤い帯の「見るのを終える」で自分の画面に戻ります。'
    . 'エラーが起きていないかは、歯車の「<a href="errors.php">エラーの記録</a>」で先に確かめられます。</p>';

// アカウントの登録方法
$mode = signup_mode();
echo '<h2 id="signup">アカウントの登録方法</h2><div class="card form"><form method="post">' . csrf_field() . '<input type="hidden" name="act" value="signup_set">';
$help = ['invite' => 'サーバー管理者が「＋アカウントを発行」で招待した人だけが使えます。',
    'apply' => 'ログインページに「アカウント登録を申請する」が出ます。届いた申請をこのページで承認すると、本人に案内のメールが届きます。',
    'open' => 'ログインページに「アカウントを登録する」が出ます。だれでもメールアドレスを入れるだけで登録できます (メールのリンクでパスワードを決めると使えます)。'];
foreach (A_SIGNUP_MODES as $k => $lb) {
    echo '<p><label style="display:flex;gap:6px;align-items:flex-start;cursor:pointer"><input type="radio" name="signup" value="' . $k . '"' . ($mode === $k ? ' checked' : '') . ' style="margin-top:.25em">'
        . '<span><b>' . h($lb) . '</b><br><span class="muted">' . h($help[$k]) . '</span></span></label></p>';
}
echo '<p class="muted">どの方法でも、登録するときに「データの利用への同意」へのチェックが要ります。</p>'
    . '<button type="submit">登録方法を保存</button></form>'
    . ($mode !== 'invite' ? '<p><label class="muted">登録のページ (人に伝えるとき)</label><input type="text" readonly value="' . h(site_url('login.php?signup=1')) . '" onclick="this.select()"></p>' : '')
    . '</div>';

// 全アカウントのデータのダウンロード
$nAll = count(array_filter($users, fn($u) => !is_demo($u)));
$nOk = count(array_filter($users, fn($u) => !is_demo($u) && consent_given($u)));
$exLast = export_all_last();
echo '<h2 id="export_all">全アカウントのデータのダウンロード</h2><div class="card form">'
    . '<p class="muted">前回のダウンロード: ' . (!empty($exLast['t']) ? h(date('Y-m-d H:i', (int)$exLast['t'])) : 'まだありません') . ' (' . dlr_days('HPX_EXPORT_REMIND_DAYS', 30) . ' 日あくと、お知らせを出します)</p>'
    . '<p>データ利用に同意したアカウント (' . $nOk . ' / ' . $nAll . ' 人) の、蜂場・巣箱・メモ・タスク・作業記録・センサの全期間の記録・機器と巣箱のつながりの履歴・AIメモで直した例を、アカウントごとのフォルダに分けて1つの ZIP にします。</p>'
    . '<p class="muted">同意していないアカウントと、デモ用アカウントの分は入りません。パスワードや機器用トークンは入りません。人数や記録が多いと、時間がかかり、ファイルも大きくなります。</p>'
    . '<form method="post" action="export_all.php">' . csrf_field()
    . '<p><label style="display:inline-flex;align-items:center;gap:4px"><input type="checkbox" name="photos" value="1" checked> 蜂場とメモの写真も入れる (大きくなることがあります)</label></p>'
    . '<p><label>HPX-CAM の写真</label>'
    . '<label style="display:inline-flex;align-items:center;gap:4px;margin-right:1em"><input type="radio" name="cams" value="none" checked> 入れない</label>'
    . '<label style="display:inline-flex;align-items:center;gap:4px;margin-right:1em"><input type="radio" name="cams" value="new"> 前回入れた日から' . ($exLast['cam_t'] ?? 0 ? ' (' . h(date('Y-m-d', (int)$exLast['cam_t'])) . ' 〜)' : ' (初めてなのですべて)') . '</label>'
    . '<label style="display:inline-flex;align-items:center;gap:4px"><input type="radio" name="cams" value="all"> すべて</label></p>'
    . '<p class="muted">カメラの写真はとても大きくなります (1台で1年に数GBになることがあります)。' . h(dlr_cam_note()) . '「前回入れた日から」で少しずつ保存すると軽くすみます。カメラの設定と、機器と巣箱のつながりの履歴はいつも入ります。</p>'
    . '<p><button type="submit"' . ($nOk === 0 ? ' disabled' : '') . '>全アカウントのデータをダウンロード</button></p></form></div>';

$log = @file(data_dir() . '/account_mail.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
if (is_array($log) && $log) {
    echo '<details><summary>アカウントのメールの送信履歴</summary><div class="wrap"><table>';
    foreach (array_slice(array_reverse($log), 0, 30) as $ln) echo '<tr><td>' . h($ln) . '</td></tr>';
    echo '</table></div></details>';
}
echo '</body></html>';

// 一覧の「有料プラン」の欄: 状態と「支払いなし」のチェック (押すとすぐ保存)
function admin_pay_cell(string $uid, array $u): string
{
    $t = h(pay_status_text(pay_status($u)));
    if (!empty($u['admin']) || is_demo($u)) return '<span class="muted">' . $t . '</span>';
    return '<span class="muted">' . $t . '</span><form class="inl" method="post">' . csrf_field() . '<input type="hidden" name="uid" value="' . h($uid) . '"><input type="hidden" name="act" value="payfree">'
        . '<input type="hidden" name="free" value="' . (!empty($u['pay_free']) ? '' : '1') . '">'
        . '<label style="display:flex;align-items:center;gap:4px;white-space:nowrap"><input type="checkbox"' . (!empty($u['pay_free']) ? ' checked' : '') . ' onchange="this.form.submit()"> 支払いなし</label></form>'
        . admin_pay_cancel_btn($uid, $u);
}

// 定期支払いが続いている人にだけ「期間の終わりで解約」ボタン
function admin_pay_cancel_btn(string $uid, array $u): string
{
    $p = is_array($u['pay'] ?? null) ? $u['pay'] : [];
    if ((string)($p['sub'] ?? '') === '' || !in_array((string)($p['st'] ?? ''), ['ACTIVE', 'PENDING'], true) || !empty($p['cancel_at'])) return '';
    return '<form class="inl" method="post" onsubmit="return window.confirm(\'' . h((string)($u['name'] ?? '')) . ' さんの有料プランを解約します。支払い済みの期間の終わりまでは使え、そのあと支払いが止まります。返金はしません (返金するなら Square の管理画面で)。よろしいですか?\')">'
        . csrf_field() . '<input type="hidden" name="uid" value="' . h($uid) . '"><input type="hidden" name="act" value="paycancel"><button class="link" type="submit">期間の終わりで解約</button></form>';
}

