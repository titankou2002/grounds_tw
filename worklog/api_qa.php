<?php
// 問日本的問題清單：議題 → 問題 → 回覆。每段文字存成 {tw, cn, ja} 三種語言。
// 資料在伺服器 qa_data.json（不進 repo、部署不覆蓋）。翻譯用 .wl_anthropic_key（Gemini 或 Claude）。
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($a, $code = 200) { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }

$FILE = __DIR__ . '/qa_data.json';
$LOCK = __DIR__ . '/qa_data.lock';

function qa_load($f) {
    $d = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($f)), true);
    if (!is_array($d)) $d = [];
    if (!isset($d['topics']) || !is_array($d['topics'])) $d['topics'] = [];
    return $d;
}
function qa_save($f, $d) {
    $d['updatedAt'] = time();
    $tmp = $f . '.tmp.' . getmypid();
    file_put_contents($tmp, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    rename($tmp, $f);
}
function qa_for($d, $side) {
    if ($side !== 'jp') return $d;
    foreach ($d['topics'] as $ti => $t)
        foreach ((array)($t['questions'] ?? []) as $qi => $q)
            foreach ((array)($q['replies'] ?? []) as $ri => $r)
                unset($d['topics'][$ti]['questions'][$qi]['replies'][$ri]['hist'], $d['topics'][$ti]['questions'][$qi]['replies'][$ri]['editedAt']);
    return $d;
}
// 附件只收 api_upload.php 存下來的檔案路徑
function qa_files($a) {
    $res = [];
    foreach ((array)$a as $f) {
        if (!is_array($f) || !preg_match('#^files/\d{6}/[a-f0-9]{20}\.(jpg|png|webp|gif|pdf|docx|xlsx|pptx|doc|xls|ppt|mp4|mov|webm)$#', (string)($f['url'] ?? ''))) continue;
        $res[] = ['url' => $f['url'], 'name' => mb_substr((string)($f['name'] ?? ''), 0, 120), 'type' => (string)($f['type'] ?? 'file'), 'size' => (int)($f['size'] ?? 0)];
        if (count($res) >= 10) break;
    }
    return $res;
}
function qa_id($p) { return $p . base_convert((string)(int)(microtime(true) * 1000), 10, 36) . bin2hex(random_bytes(2)); }

function qa_http($url, $headers, $payload) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => array_merge(['content-type: application/json'], $headers),
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($body === false) return [null, 0];
    return [json_decode($body, true), $code];
}

// 一次翻一批字串。回傳同長度陣列，每格 {tw, cn, ja}；失敗的格子三種語言都放原文，並標 tx=0。
function qa_translate(array $texts) {
    $fallback = array_map(function ($t) { return ['tw' => $t, 'cn' => $t, 'ja' => $t, 'tx' => trim($t) === '' ? 1 : 0]; }, $texts);
    $todo = array_filter($texts, function ($t) { return trim($t) !== ''; });
    if (!$todo) return $fallback;
    $keyFile = __DIR__ . '/.wl_anthropic_key';
    $key = is_readable($keyFile) ? trim((string)file_get_contents($keyFile)) : '';
    if ($key === '') return $fallback;

    $system = "You translate short business messages between a Taiwanese team and their Japanese head office (shoe brand opening a store in Taiwan). "
        . "For each input string, detect its language and return it in three versions: tw = Traditional Chinese (Taiwan wording), cn = Simplified Chinese (convert every character, mainland wording), ja = natural polite Japanese (です/ます). "
        . "Keep the original meaning, numbers, names, brand names and line breaks. Do not add explanations. If the input is already in a target language, keep that version as is. "
        . "Return only JSON: an array with exactly one object {\"tw\":...,\"cn\":...,\"ja\":...} per input, same order.";
    $idx = array_keys($todo);
    $user = json_encode(array_values($todo), JSON_UNESCAPED_UNICODE);
    $arr = null;
    for ($try = 0; $try < 2 && !is_array($arr); $try++) {

        $text = '';
    if (strpos($key, 'sk-ant-') === 0) {
        [$j, $code] = qa_http('https://api.anthropic.com/v1/messages',
            ['anthropic-version: 2023-06-01', 'x-api-key: ' . $key],
            ['model' => 'claude-sonnet-5-5', 'max_tokens' => 8000, 'system' => $system, 'messages' => [['role' => 'user', 'content' => $user]]]);
        if ($code === 200) foreach (($j['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
    } else {
        [$j, $code] = qa_http('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent',
            ['x-goog-api-key: ' . $key],
            ['systemInstruction' => ['parts' => [['text' => $system]]],
             'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
             'generationConfig' => ['responseMimeType' => 'application/json', 'maxOutputTokens' => 16000, 'temperature' => 0.2, 'thinkingConfig' => ['thinkingBudget' => 0]]]);
        if ($code === 200) foreach (($j['candidates'][0]['content']['parts'] ?? []) as $p) if (isset($p['text'])) $text .= $p['text'];
    }
    $text = trim(preg_replace('/^```(?:json)?|```$/m', '', $text));
    $arr = json_decode($text, true);
    if (!is_array($arr) || count($arr) !== count($idx)) $arr = null;
    }
    if (!is_array($arr)) return $fallback;
    $res = $fallback;
    foreach ($idx as $k => $i) {
        $o = $arr[$k] ?? null;
        if (!is_array($o) || empty($o['tw']) || empty($o['cn']) || empty($o['ja'])) continue;
        $res[$i] = ['tw' => (string)$o['tw'], 'cn' => (string)$o['cn'], 'ja' => (string)$o['ja'], 'tx' => 1];
    }
    return $res;
}

function qa_str($v, $max) { $v = trim((string)$v); return mb_substr($v, 0, $max); }

if ($_SERVER['REQUEST_METHOD'] === 'GET') out(['success' => true, 'data' => qa_for(qa_load($FILE), ($_GET['side'] ?? '') === 'jp' ? 'jp' : 'tw')]);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['success' => false, 'error' => 'Method'], 405);

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$op = (string)($in['op'] ?? '');
$side = in_array($in['side'] ?? '', ['tw', 'jp'], true) ? $in['side'] : 'tw';

// 先翻譯（慢），再上鎖寫入。
$tx = [];
switch ($op) {
    case 'add_topic':
    case 'edit_topic':
        $title = qa_str($in['title'] ?? '', 200);
        if ($title === '') out(['success' => false, 'error' => 'empty'], 400);
        $note = qa_str($in['note'] ?? '', 2000);
        $qs = array_values(array_filter(array_map(function ($q) { return qa_str($q, 1000); }, (array)($in['questions'] ?? []))));
        $tx = qa_translate(array_merge([$title, $note], $qs));
        foreach ($tx as $i => &$t) { $t['o'] = [$title, $note][$i] ?? $qs[$i - 2]; } unset($t);
        break;
    case 'add_q':
    case 'edit_q':
    case 'add_reply':
    case 'edit_reply':
        $text = qa_str($in['text'] ?? '', 4000);
        $files = qa_files($in['files'] ?? []);
        if ($text === '' && ($op === 'edit_reply' || !$files)) out(['success' => false, 'error' => 'empty'], 400);
        $tx = qa_translate([$text]);
        $tx[0]['o'] = $text;
        break;
}

$lock = fopen($LOCK, 'c');
flock($lock, LOCK_EX);
$d = qa_load($FILE);
$T = &$d['topics'];
$findT = function ($id) use (&$T) { foreach ($T as $i => $t) if ($t['id'] === $id) return $i; return -1; };
$findQ = function ($ti, $id) use (&$T) { foreach (($T[$ti]['questions'] ?? []) as $i => $q) if ($q['id'] === $id) return $i; return -1; };
$now = time();
$res = ['success' => true];

$ti = isset($in['topic']) ? $findT((string)$in['topic']) : -1;
$qi = ($ti >= 0 && isset($in['q'])) ? $findQ($ti, (string)$in['q']) : -1;
$needT = ['edit_topic', 'del_topic', 'move_topic', 'add_q', 'edit_q', 'del_q', 'set_q', 'move_q', 'add_reply', 'edit_reply', 'del_reply'];
$needQ = ['edit_q', 'del_q', 'set_q', 'move_q', 'add_reply', 'edit_reply', 'del_reply'];
if (in_array($op, $needT, true) && $ti < 0) { flock($lock, LOCK_UN); out(['success' => false, 'error' => 'no topic'], 404); }
if (in_array($op, $needQ, true) && $qi < 0) { flock($lock, LOCK_UN); out(['success' => false, 'error' => 'no question'], 404); }

$mkQ = function ($t) use ($now) { return ['id' => qa_id('q'), 'text' => $t, 'status' => 'open', 'replies' => [], 'createdAt' => $now]; };

switch ($op) {
    case 'add_topic':
        $qsTx = array_slice($tx, 2);
        $T[] = ['id' => qa_id('t'), 'title' => $tx[0], 'note' => $tx[1], 'questions' => array_map($mkQ, $qsTx), 'createdAt' => $now];
        break;
    case 'edit_topic':
        $T[$ti]['title'] = $tx[0];
        $T[$ti]['note'] = $tx[1];
        break;
    case 'del_topic':
        array_splice($T, $ti, 1);
        break;
    case 'move_topic':
        $to = $ti + ((int)($in['dir'] ?? 0) < 0 ? -1 : 1);
        if ($to >= 0 && $to < count($T)) { $x = $T[$ti]; $T[$ti] = $T[$to]; $T[$to] = $x; }
        break;
    case 'add_q':
        $T[$ti]['questions'][] = $mkQ($tx[0]);
        break;
    case 'edit_q':
        $T[$ti]['questions'][$qi]['text'] = $tx[0];
        break;
    case 'del_q':
        array_splice($T[$ti]['questions'], $qi, 1);
        break;
    case 'move_q':
        $Q = &$T[$ti]['questions'];
        $to = $qi + ((int)($in['dir'] ?? 0) < 0 ? -1 : 1);
        if ($to >= 0 && $to < count($Q)) { $x = $Q[$qi]; $Q[$qi] = $Q[$to]; $Q[$to] = $x; }
        unset($Q);
        break;
    case 'set_q':
        $st = (string)($in['status'] ?? '');
        if (!in_array($st, ['open', 'done'], true)) { flock($lock, LOCK_UN); out(['success' => false, 'error' => 'bad status'], 400); }
        $T[$ti]['questions'][$qi]['status'] = $st;
        break;
    case 'add_reply':
        $T[$ti]['questions'][$qi]['replies'][] = ['id' => qa_id('r'), 'name' => qa_str($in['name'] ?? '', 40) ?: ($side === 'jp' ? 'Japan' : 'Taiwan'), 'side' => $side, 'text' => $tx[0], 'files' => $files, 'at' => $now];
        break;
    case 'edit_reply':
        // 改回覆：舊版本存進 hist（只有台灣網頁看得到）。日本只能改日本的回覆。
        $ok = false;
        foreach ($T[$ti]['questions'][$qi]['replies'] as &$r) {
            if ($r['id'] !== (string)($in['reply'] ?? '')) continue;
            if ($side === 'jp' && ($r['side'] ?? '') !== 'jp') break;
            $r['hist'][] = ['text' => $r['text'], 'at' => $r['editedAt'] ?? $r['at']];
            $r['text'] = $tx[0];
            $r['editedAt'] = $now;
            $ok = true;
            break;
        }
        unset($r);
        if (!$ok) { flock($lock, LOCK_UN); out(['success' => false, 'error' => 'no reply'], 404); }
        break;
    case 'del_reply':
        $R = &$T[$ti]['questions'][$qi]['replies'];
        $R = array_values(array_filter($R, function ($r) use ($in) { return $r['id'] !== (string)($in['reply'] ?? ''); }));
        unset($R);
        break;
    default:
        flock($lock, LOCK_UN);
        out(['success' => false, 'error' => 'bad op'], 400);
}
qa_save($FILE, $d);
flock($lock, LOCK_UN);
$res['data'] = qa_for($d, $side);
$res['translated'] = $tx ? (int)min(array_map(function ($t) { return $t['tx'] ?? 0; }, $tx)) : 1;
out($res);
