<?php
// LINE で送ったメモ・作業記録を、AI (Claude) で読み取って HPX-note に記録する。line_webhook.php が読み込む。
//
//   LINE を連携した人が、LINE公式アカウントのトークに話し言葉で送る (スマホの音声入力で文字にしたものでよい)
//     例「山の蜂場の1番、女王いた、王台なし、糖液2リットルあげた、30分」
//   → AI が「どの蜂場・巣箱か」「メモ (内検など) か作業記録か」「作業の種類・時間」を読み取り、memos.json / works.json に書く
//   → 「記録しました」と LINE で返事をする (返事は月の通数に数えられない)。
//
//   ・巣箱が分からない・作業の時間が分からないときは、記録する前に LINE で聞き返す (番号や「30分」で答える)
//   ・「取り消し」と送ると、LINE で最後に記録したものを消す (30分以内)
//   ・「使い方」と送ると、送り方の例を返す
//   ・養蜂の質問 (「質問」で始める、または AI が質問だと読んだ文) には、画面の「質問をする」(hpx_kb.php) と同じしくみで、
//     日本養蜂協会などの資料と HPX の資料 (HPX-Server に同梱) の中だけから AI が答える。LINE では画面より短く (150字くらい) 答え、出典を後ろに付ける。答えは画面の「質問をする」の控えにも残す
//   ・手書きの記録の写真を送ると、AI が文字を読み取り、読み取った文と記録する内容を返す。「OK」と送るまで記録しない
//     (直すところは文で送る → 読み直す。読みにくかった所は一覧にして確かめてもらう。記録したメモには元の写真を付ける)
//   ・書き先は、ふつうの画面と同じ (蜂場の持ち主のフォルダ)。記録には via = 'line' を付ける
//
//   設定は config.php の $HPX_AI_KEY (Claude の API キー)。空なら、この機能は動かない (いままでどおり)。
//   AI に送るのは、送られた文と、その人の蜂場・巣箱の名前、作業の種類とタグの一覧だけ。
//
//   この file は hpx_site.php (S_AS_UID でその人として読む) の後に読み込む。
declare(strict_types=1);

require_once __DIR__ . '/hpx_ai_note.php';
require_once __DIR__ . '/hpx_kb.php';

const LN_PENDING_MIN = 30;    // 聞き返したことに答えられる時間 (分)
const LN_UNDO_MIN = 30;       // 「取り消し」できる時間 (分)
const LN_ASK_MAX = 20;        // 聞き返すときに並べる候補の数の上限
const LN_PHOTO_MIN = 60;      // 写真の読み取りを「OK」で記録できる時間 (分)
const LN_Q_CITES = 2;        // LINE の答えに付ける出典の数の上限
const LN_OK_WORDS = ['ok', 'オーケー', 'おけ', 'はい', 'いいよ', 'いいです', 'よい', '良い', 'よし', '記録', '記録する', '記録して', '保存', 'お願いします', 'おねがいします', '👍'];

function ln_state_path(): string { return data_dir() . '/line_note_state.json'; }

// その人 (LINE の宛先) の状態: pending (聞き返し中) / last (最後に記録したもの) / day・n (今日 AI を使った回数)
function ln_state(string $to): array
{
    $s = json_load(ln_state_path())[$to] ?? [];
    return is_array($s) ? $s : [];
}
function ln_state_set(string $to, callable $fn): void
{
    json_update(ln_state_path(), function (array $all) use ($to, $fn) {
        $v = $fn(is_array($all[$to] ?? null) ? $all[$to] : []);
        if ($v) $all[$to] = $v; else unset($all[$to]);
        return $all;
    });
}

// ====================================================================
// 聞き返し
// ====================================================================

// まだ決まっていないこと。[記録の番号, 'target' か 'minutes'] か null
function ln_need(array $recs): ?array
{
    foreach ($recs as $i => $r) {
        if ($r['a'] === null) return [$i, 'target'];
        if ($r['kind'] === 'work' && $r['min'] <= 0) return [$i, 'minutes'];
    }
    return null;
}

function ln_rec_label(array $site, array $r): string
{
    $what = $r['kind'] === 'task' ? 'タスク「' . (string)$r['title'] . '」'
        : ($r['kind'] === 'work' ? '作業記録「' . $r['wtype'] . '」' : 'メモ' . ($r['type'] !== '' ? '「' . $r['type'] . '」' : ''));
    $txt = $r['text'] !== '' ? ' ' . mb_strimwidth($r['text'], 0, 40, '…') : '';
    return ($r['a'] !== null ? target_label($site, $r['a'], $r['h']) . ' の' : '') . $what . $txt;
}

// 聞き返す文。候補 (番号で選ぶ) も返す
function ln_ask(array $site, array $recs, array $need): array
{
    [$i, $what] = $need;
    $r = $recs[$i];
    if ($what === 'minutes') {
        return ['', ln_rec_label($site, $r) . "\n\nかかった時間を教えてください (例「30分」「1時間半」)。\n時間なしでメモとして残すときは「メモ」、やめるときは「やめる」と送ってください。"];
    }
    $cand = $r['cand'];
    if (!$cand) {   // 候補が無ければ、蜂場と巣箱をすべて並べる
        foreach ($site['apiaries'] as $aid => $a) {
            $cand[] = [(string)$aid, ''];
            foreach (hives_of($site, (string)$aid) as $hid => $x) $cand[] = [(string)$aid, (string)$hid];
        }
    }
    $cand = array_slice($cand, 0, LN_ASK_MAX);
    $o = ln_rec_label($site, $r) . "\n\nどの蜂場・巣箱の記録ですか？ 番号で答えてください。\n";
    foreach ($cand as $n => [$a, $h]) $o .= ($n + 1) . '. ' . target_label($site, $a, $h) . "\n";
    return [$cand, $o . "\nやめるときは「やめる」と送ってください。"];
}

// 「30分」「1時間半」「90」などを分に。分からなければ 0
function ln_minutes_of(string $t): int
{
    $t = mb_convert_kana($t, 'n');
    if (preg_match('/^(\d+(?:\.\d+)?)\s*(分|ふん|ぷん)?$/u', $t, $m)) return (int)round((float)$m[1]);
    if (preg_match('/^(\d+(?:\.\d+)?)\s*時間\s*(半|(\d+)\s*分)?$/u', $t, $m)) return (int)round((float)$m[1] * 60) + (($m[2] ?? '') === '半' ? 30 : (int)($m[3] ?? 0));
    return 0;
}

// 記録の一覧 (「・日付 対象 / 内容」を並べた文)。対象や時間がまだ分からないものは、そう書く
function ln_recs_text(array $site, array $recs): string
{
    $o = '';
    foreach ($recs as $r) {
        $tl = $r['a'] !== null ? target_label($site, $r['a'], $r['h']) : '(蜂場・巣箱はあとで聞きます)';
        if ($r['kind'] === 'task') {
            $due = (string)($r['due'] ?? '');
            $o .= "\n・" . $tl . "\n  タスク「" . (string)$r['title'] . '」'
                . ($due !== '' ? ' 期限 ' . date('n/j', strtotime($due)) . '(' . ['日', '月', '火', '水', '木', '金', '土'][(int)date('w', strtotime($due))] . ')' : ' 期限なし')
                . ($r['workers'] ? ' 担当 ' . implode('・', array_map('user_name', $r['workers'])) : '')
                . (!empty($r['ttags']) ? "\n  " . implode('・', $r['ttags']) : '');
            if ($r['text'] !== '') $o .= "\n  " . mb_strimwidth($r['text'], 0, 120, '…');
            continue;
        }
        $d = date('n/j', strtotime($r['date']));
        $o .= "\n・{$d} " . $tl . "\n  ";
        if ($r['kind'] === 'work') {
            $o .= '作業記録「' . $r['wtype'] . '」' . ($r['min'] > 0 ? ln_hm($r['min']) : ' (時間はあとで聞きます)') . ($r['workers'] ? ' ' . implode('・', array_map('user_name', $r['workers'])) : '') . ($r['honey'] !== null && mb_strpos($r['wtype'], '採蜜') !== false ? ' 採蜜 ' . $r['honey'] . 'kg' : '');
        } else {
            $o .= 'メモ' . ($r['type'] !== '' ? '「' . $r['type'] . '」' : '') . ($r['type'] === '内検' && $r['min'] > 0 ? ' (作業記録も ' . ln_hm($r['min']) . ')' : '');
            $chips = memo_chips($r);
            foreach ($r['inspect'] as $k => $v) if (!is_array($v)) $chips[] = $k === 'frames' ? '蜂数 ' . $v . '枚群' : M_INSPECT[$k][0] . ' ' . $v;
            if ($r['mite']) $chips[] = 'ダニ調査 ' . mite_text($r['mite']);
            if ($chips) $o .= "\n  " . implode('・', $chips);
        }
        if ($r['text'] !== '') $o .= "\n  " . mb_strimwidth($r['text'], 0, 120, '…');
    }
    return $o;
}

function ln_saved_text(array $site, array $recs, string $note, bool $photo = false): string
{
    $o = "HPX-note に記録しました。\n" . ln_recs_text($site, $recs);
    if ($photo && in_array('memo', array_column($recs, 'kind'), true)) $o .= "\n\n(メモには、送った写真も付けました)";
    if ($note !== '') $o .= "\n\n(" . $note . ')';
    $o .= "\n\n違っていたら「取り消し」と送ってください (" . LN_UNDO_MIN . "分以内)。画面で直すこともできます。\n" . site_url('memo.php');
    return $o;
}

function ln_help(): string
{
    return "LINE で送った文を、HPX-note のメモ・作業記録・タスクにします。\n話し言葉のままで大丈夫です (スマホのキーボードのマイクで声を文字にして送れます)。\n\n"
        . "送り方の例:\n・山の蜂場の1番、女王いた、卵あり、王台なし、30分\n・きのう里の蜂場で給餌、糖液を全部の巣箱に、1時間\n・2番の巣箱の前にスズメバチが10匹くらい\n・来週の土曜までに山の蜂場に継箱を用意、鈴木さん担当 (タスク)\n\n"
        . "手書きの記録 (ノートや記録用紙) は、写真を送ってください。文字を読み取って、記録する前に確かめてもらいます。\n\n"
        . "蜂場や巣箱が分からないときは聞き返します。\n\n"
        . (kb_has_bee()
            ? "養蜂や HPX の使い方の質問もできます。日本養蜂協会などの資料と HPX の資料の中から、AI が短く答えます。\n「質問」を先に付けると、記録とまちがえません。\n・質問 ダニの寄生率はどう調べる?\n・質問 センサーの電池の残りはどこで見る?\n\n"
            : "HPX の使い方の質問もできます。HPX の資料の中から、AI が短く答えます。\n「質問」を先に付けると、記録とまちがえません。\n・質問 センサーの電池の残りはどこで見る?\n\n")
        . "「取り消し」… 最後に記録したものを消す (" . LN_UNDO_MIN . "分以内)\n「使い方」… この説明\n\n"
        . "記録した内容は HPX-note で見られます。\n" . site_url('memo.php');
}

// ====================================================================
// 1通を受け取って返事の文を返す (返事が要らなければ '')
// ====================================================================
function line_note_handle(string $to, string $raw): string
{
    global $UID;
    $site = site_load();
    $text = trim(mb_convert_kana($raw, 'asKV'));
    $cmd = preg_replace('/[\s。、!！?？]+/u', '', $text) ?? '';
    $st = ln_state($to);
    $pending = (is_array($st['pending'] ?? null) && (int)($st['pexp'] ?? 0) > time()) ? $st['pending'] : null;

    if (in_array($cmd, ['使い方', 'つかいかた', 'ヘルプ', 'help'], true)) return ln_help();
    // 「質問」で始まる文は質問として答える (聞き返し中・写真の確認中でも、そのまま続けられるように状態は変えない)
    if (($q = ln_question_of($text)) !== null) {
        if ($q === '') return "「質問 ダニの寄生率はどう調べる?」のように、「質問」の後ろに聞きたいことを続けて送ってください。";
        return line_question($q, false) . ($pending ? "\n\n(前の" . (!empty($pending['confirm']) ? '写真の確認' : '聞き返し') . "は、そのまま続けられます)" : '');
    }
    if (in_array($cmd, ['取り消し', '取消', '取消し', 'とりけし', '取り消す', '消して'], true)) {
        $last = (is_array($st['last'] ?? null) && (int)($st['lexp'] ?? 0) > time()) ? $st['last'] : [];
        if (!$last) return "取り消せる記録がありません (LINE で記録してから " . LN_UNDO_MIN . "分以内だけ取り消せます)。\n前の記録は HPX-note の画面で消してください。";
        $n = ln_undo($last);
        ln_state_set($to, function (array $s) { unset($s['last'], $s['lexp']); return $s; });
        return "最後に LINE で記録したものを取り消しました。" . ($n === 0 && count($last) > 0 ? "\n(画面ですでに消されていたかもしれません)" : '');
    }
    if ($pending && in_array($cmd, ['やめる', 'やめ', 'キャンセル', '中止', 'いいえ'], true)) {
        ln_state_set($to, function (array $s) { unset($s['pending'], $s['pexp']); return $s; });
        if (!empty($pending['photo'])) ln_photo_clear($UID);
        return '記録をやめました。';
    }

    // 写真の読み取りを確かめているところ: 「OK」で記録、それ以外の文は直しとして読み直す
    if ($pending && !empty($pending['confirm'])) {
        if (in_array(mb_strtolower($cmd), LN_OK_WORDS, true)) {
            $recs = (array)$pending['recs'];
            return ln_finish($to, $site, $recs, (string)($pending['note'] ?? ''), ln_photo_src((string)$pending['text'], (string)($pending['fix'] ?? '')),
                (array)$pending['orig'], (string)($pending['fix'] ?? '') !== '', true);
        }
        if (!ai_quota_use($UID)) return "今日 AI で読み取れる回数 (" . ai_day_max() . "回) を使い切りました。「OK」でこのまま記録するか、画面で直してください。\n" . site_url('ai_note.php?photo=line');
        $fix = trim((string)($pending['fix'] ?? '') . "\n" . mb_substr($text, 0, 500));
        [$recs, , $note] = ln_parse($site, ln_photo_src((string)$pending['text'], $fix));
        if ($recs === null) return "ごめんなさい、いま読み直せませんでした。少し待ってもう一度送るか、画面で直してください。\n" . site_url('ai_note.php?photo=line');
        if (!$recs) return "直した内容では、記録にするものが見つかりませんでした。もう一度、直すところを送ってください。\nやめるときは「やめる」と送ってください。";
        ln_state_set($to, function (array $s) use ($recs, $note, $fix) {
            $s['pending'] = array_merge((array)$s['pending'], ['recs' => $recs, 'note' => $note, 'fix' => $fix]);
            $s['pexp'] = time() + LN_PHOTO_MIN * 60;
            return $s;
        });
        return ln_photo_confirm($site, $recs, $note, (string)$pending['text'], [], true);
    }

    // 聞き返したことへの答え
    if ($pending) {
        $recs = (array)$pending['recs'];
        [$i, $what] = (array)$pending['need'];
        $ok = false;
        if ($what === 'target' && preg_match('/^\d{1,2}$/', mb_convert_kana($cmd, 'n'))) {
            $c = ((array)$pending['cand'])[(int)mb_convert_kana($cmd, 'n') - 1] ?? null;
            if (is_array($c) && isset($site['apiaries'][$c[0]]) && ($c[1] === '' || ($site['hives'][$c[1]]['apiary'] ?? '') === $c[0])) {
                // 同じく決まっていない記録には、同じ対象を使う
                foreach ($recs as $k => $r) if ($r['a'] === null && ($k === $i || $r['cand'] === $recs[$i]['cand'])) { $recs[$k]['a'] = $c[0]; $recs[$k]['h'] = $c[1]; }
                $ok = true;
            }
        } elseif ($what === 'minutes') {
            if (in_array($cmd, ['メモ', 'めも', 'なし', '時間なし'], true)) {
                $r = $recs[$i];
                $recs[$i] = array_merge($r, ['kind' => 'memo', 'type' => 'その他', 'text' => trim($r['wtype'] . ' ' . $r['text']), 'wtype' => '']);
                $ok = true;
            } elseif (($m = ln_minutes_of($cmd)) > 0 && $m <= 1440) {
                $recs[$i]['min'] = $m;
                $ok = true;
            }
        }
        if ($ok) return ln_finish($to, $site, $recs, (string)($pending['note'] ?? ''), (string)($pending['src'] ?? ''), is_array($pending['orig'] ?? null) ? $pending['orig'] : null, true, !empty($pending['photo']));
        if (preg_match('/^\d{1,2}$/', mb_convert_kana($cmd, 'n')) || ($what === 'minutes' && mb_strlen($cmd) <= 8)) {
            return $what === 'target' ? '一覧の番号で答えてください。やめるときは「やめる」と送ってください。' : '「30分」のように時間で答えてください。時間なしなら「メモ」、やめるときは「やめる」と送ってください。';
        }
        // それ以外は新しい記録として読む (前の聞き返しはやめる)
        ln_state_set($to, function (array $s) { unset($s['pending'], $s['pexp']); return $s; });
    }

    if (!$site['apiaries']) return "まだ蜂場が登録されていません。HPX-note で蜂場と巣箱を登録してから送ってください。\n" . site_url('apiary.php');

    // AI を使う回数の上限 (1人1日。画面の AIメモ・記録と合わせて)
    if (!ai_quota_use($UID)) return "今日 AI で記録できる回数 (" . ai_day_max() . "回) を使い切りました。HPX-note の画面で入力してください。\n" . site_url('memo.php');

    [$recs, $notRec, $note, $isQ] = ln_parse($site, $text);
    if ($recs === null) {
        @file_put_contents(data_dir() . '/line_note.log', date('c') . " {$UID} AI FAILED {$note}\n", FILE_APPEND);
        return "ごめんなさい、いま読み取りができませんでした。少し待ってもう一度送るか、HPX-note の画面で入力してください。\n" . site_url('memo.php');
    }
    @file_put_contents(data_dir() . '/line_note.log', date('c') . " {$UID} records=" . count($recs) . "\n", FILE_APPEND);
    // 記録が無く、養蜂の質問だった → 質問として答える (AI の回数は、上で数えた1回だけ)
    if (!$recs && $isQ) return line_question(mb_substr($text, 0, KB_Q_MAX), true);
    if (!$recs) {
        return $notRec ? "メモや作業記録として送るときは、どの蜂場・巣箱で、何を見た・何をしたかを書いてください。\n養蜂の質問は「質問」を先に付けて送ってください (例「質問 越冬前の給餌の量は?」)。\n送り方の例は「使い方」と送ると出ます。"
            : "記録にする内容が読み取れませんでした。" . ($note !== '' ? "\n(" . $note . ')' : '') . "\n送り方の例は「使い方」と送ると出ます。";
    }
    $msg = ln_finish($to, $site, $recs, $note, $text, $recs);
    // 記録と質問が一緒だったら、記録だけにして、質問は分けて送ってもらう (1通で2つ答えると長くなるので)
    return $isQ ? $msg . "\n\n質問も入っていたようです。答えてほしいときは「質問」を先に付けて、質問だけを送ってください。" : $msg;
}

// ====================================================================
// 養蜂・HPX の質問に答える (画面の「質問をする」と同じしくみ、答えは短く)
// ====================================================================

// 「質問」「Q」で始まる文なら、その後ろ (質問の文) を返す。ちがえば null
function ln_question_of(string $text): ?string
{
    if (!preg_match('/^(?:質問|しつもん|[QＱqｑ](?=[\s:：.、。]|$))[\s:：.、。!！]*(.*)$/us', $text, $m)) return null;
    return mb_substr(trim($m[1]), 0, KB_Q_MAX);
}

// 質問に答えて、LINE の返事の文を返す。$counted: AI の回数をもう数えたか (記録として読んだ後に質問と分かったとき)
function line_question(string $q, bool $counted): string
{
    global $UID;
    if (!kb_load()) return "質問に答えるための資料が、このサーバーにまだ入っていません。\n(サーバー管理者が資料のデータを入れると使えます)";
    if (!$counted && !ai_quota_use($UID)) return "今日 AI を使える回数 (" . ai_day_max() . "回) を使い切りました。明日また送ってください。";
    [$a, $err] = kb_ask($q, true);
    @file_put_contents(data_dir() . '/kb_ask.log', date('c') . " {$UID} line " . ($a === null ? 'AI FAILED ' . $err : 'found=' . (int)$a['found'] . ' cites=' . count($a['cites'])) . "\n", FILE_APPEND);
    if ($a === null) return "ごめんなさい、いま答えられませんでした。少し待ってもう一度送ってください。";
    $a['via'] = 'line';
    kb_hist_add($UID, $q, $a);   // 画面の「質問をする」の控えにも残す (画面からくわしく聞き直せる)
    $o = (string)$a['answer'];
    $cites = array_slice((array)$a['cites'], 0, LN_Q_CITES);
    if ($cites) $o .= "\n\n📖 出典\n・" . implode("\n・", array_map(fn($c) => (string)$c[0], $cites));
    return $o . "\n\nくわしい答え・出典のページは画面で:\n" . site_url('kb.php');
}

// 決まっていないことがあれば聞き返し、全部決まれば書いて返事をする
//   $src・$orig: 送られた文と AI が読み取った記録 (聞き返しに答えてもらったら、直した例として残す)
//   $photo: 手書きの記録の写真から読んだもの (記録したメモに写真を付けて、写真を片づける)
function ln_finish(string $to, array $site, array $recs, string $note, string $src = '', ?array $orig = null, bool $asked = false, bool $photo = false): string
{
    $need = ln_need($recs);
    if ($need) {
        [$cand, $msg] = ln_ask($site, $recs, $need);
        ln_state_set($to, function (array $s) use ($recs, $need, $cand, $note, $src, $orig, $photo) {
            $s['pending'] = ['recs' => $recs, 'need' => $need, 'cand' => $cand, 'note' => $note, 'src' => $src, 'orig' => $orig ?? $recs, 'photo' => $photo];
            $s['pexp'] = time() + LN_PENDING_MIN * 60;
            return $s;
        });
        return $msg;
    }
    $done = ln_save($site, $recs, 'line', $photo ? ln_photo_path($GLOBALS['UID']) : '');
    if ($photo) ln_photo_clear($GLOBALS['UID']);
    if ($asked && $orig !== null) ln_learn_add($GLOBALS['UID'], $site, $src, $orig, $recs, 'line');
    ln_state_set($to, function (array $s) use ($done) {
        unset($s['pending'], $s['pexp']);
        $s['last'] = $done;
        $s['lexp'] = time() + LN_UNDO_MIN * 60;
        return $s;
    });
    return ln_saved_text($site, $recs, $note, $photo);
}

// ====================================================================
// 手書きの記録の写真
// ====================================================================

// 読み取った結果を見せて、確かめてもらう文
function ln_photo_confirm(array $site, array $recs, string $note, string $text, array $unsure, bool $again = false): string
{
    $o = ($again ? "直したところを入れて、読み直しました。まだ記録していません。\n" : "手書きの記録を読み取りました。まだ記録していません。\n");
    if (!$again) {
        $o .= "\n■ 写真から読み取った文\n" . mb_strimwidth($text, 0, 1600, '…') . "\n";
        if ($unsure) $o .= "\n■ 読みにくかった所 (〔 〕? の所。確かめてください)\n・" . implode("\n・", array_slice(ln_unsure_lines($unsure), 0, 15)) . "\n";
    }
    $o .= "\n■ 記録する内容 (" . count($recs) . "件)" . ln_recs_text($site, $recs) . "\n";
    if ($note !== '') $o .= "\n(" . $note . ")\n";
    return $o . "\n合っていれば「OK」と送ってください。\n"
        . "違うところは、正しく書いて送ってください (例「3番ではなく5番」「王台はなし」)。\n"
        . "やめるときは「やめる」。\n"
        . "画面でくわしく直すときは: " . site_url('ai_note.php?photo=line');
}

// 写真を1枚受け取って返事の文を返す
function line_photo_handle(string $to, string $messageId): string
{
    global $UID;
    $site = site_load();
    if (!$site['apiaries']) return "まだ蜂場が登録されていません。HPX-note で蜂場と巣箱を登録してから送ってください。\n" . site_url('apiary.php');
    if (!ai_quota_use($UID)) return "今日 AI で記録できる回数 (" . ai_day_max() . "回) を使い切りました。HPX-note の画面で入力してください。\n" . site_url('memo.php');
    $tmp = data_dir() . '/line_photo_' . bin2hex(random_bytes(4)) . '.tmp';
    $ok = line_content($messageId, $tmp) && ln_photo_store($UID, $tmp);
    @unlink($tmp);
    if (!$ok) return "写真を受け取れませんでした。もう一度送ってください (大きすぎる写真は受け取れません)。";
    $st = ln_state($to);
    $was = is_array($st['pending'] ?? null) && (int)($st['pexp'] ?? 0) > time();
    ln_state_set($to, function (array $s) { unset($s['pending'], $s['pexp']); return $s; });   // 前の聞き返しはやめる

    [$ph, $err] = ln_photo_read($site, $UID);
    if ($ph === null) return "ごめんなさい、いま写真を読み取れませんでした。少し待ってもう一度送ってください。";
    $pre = $was ? "(前の確認はやめて、新しい写真を読みました)\n\n" : '';
    if ($ph['text'] === '') {
        ln_photo_clear($UID);
        return $pre . "写真から手書きの記録が読み取れませんでした。" . ($ph['note'] !== '' ? "\n(" . $ph['note'] . ")" : '')
            . "\n明るい所で、紙全体がまっすぐ大きく写るように撮って、もう一度送ってください。";
    }
    [$recs, , $note] = ln_parse($site, ln_photo_src($ph['text']));
    $note = trim($ph['note'] . ($ph['note'] !== '' && $note !== '' ? ' / ' : '') . $note);
    if ($recs === null || !$recs) {
        return $pre . "写真から読み取った文:\n" . mb_strimwidth($ph['text'], 0, 1600, '…') . "\n\n"
            . ($recs === null ? "ごめんなさい、記録に分けるところでうまくいきませんでした。" : "この文から、記録にする内容が見つかりませんでした。")
            . "\n画面で文を直してから読み取れます: " . site_url('ai_note.php?photo=line');
    }
    ln_state_set($to, function (array $s) use ($recs, $note, $ph) {
        $s['pending'] = ['confirm' => true, 'photo' => true, 'recs' => $recs, 'orig' => $recs, 'note' => $note, 'text' => $ph['text'], 'fix' => ''];
        $s['pexp'] = time() + LN_PHOTO_MIN * 60;
        return $s;
    });
    return $pre . ln_photo_confirm($site, $recs, $note, $ph['text'], $ph['unsure']);
}
