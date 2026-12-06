<?php
declare(strict_types=1);
// Harden the session cookie; HTTPS deployments receive the Secure attribute.
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
if (PHP_VERSION_ID >= 70300) {
    // SameSite option is supported from PHP 7.3.
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => $isHttps,
        'httponly' => true, 'samesite' => 'Lax'
    ]);
} else {
    // PHP 7.2 compatibility: the options-array form is not available.
    session_set_cookie_params(0, '/', '', $isHttps, true);
}
session_start();
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private');

// Change this path if you prefer to keep the database outside the document root.
$dataDir = __DIR__ . '/data';
if (!is_dir($dataDir)) { mkdir($dataDir, 0770, true); }
$db = new PDO('sqlite:' . $dataDir . '/schedule.sqlite');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec("CREATE TABLE IF NOT EXISTS events (id TEXT PRIMARY KEY, title TEXT NOT NULL, dates TEXT NOT NULL, created_at TEXT NOT NULL, admin_token_hash TEXT, admin_token TEXT)");
// Migrate databases created by earlier versions.
$eventColumns = $db->query('PRAGMA table_info(events)')->fetchAll(PDO::FETCH_ASSOC);
if (!in_array('admin_token_hash', array_column($eventColumns, 'name'), true)) {
    $db->exec('ALTER TABLE events ADD COLUMN admin_token_hash TEXT');
}
if (!in_array('admin_token', array_column($eventColumns, 'name'), true)) {
    $db->exec('ALTER TABLE events ADD COLUMN admin_token TEXT');
}
$db->exec("CREATE TABLE IF NOT EXISTS answers (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id TEXT NOT NULL, name TEXT NOT NULL, values_json TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(event_id,name), FOREIGN KEY(event_id) REFERENCES events(id) ON DELETE CASCADE)");

// Restore a participant’s previous input when they enter their name.
if (isset($_GET['lookup'])) {
    $lookupEvent = (string)($_GET['e'] ?? '');
    $lookupName = trim((string)($_GET['name'] ?? ''));
    header('Content-Type: application/json; charset=utf-8');
    if ($lookupEvent === '' || $lookupName === '') { echo '{}'; exit; }
    $lookup = $db->prepare('SELECT values_json FROM answers WHERE event_id=? AND name=?');
    $lookup->execute([$lookupEvent, $lookupName]);
    $answer = $lookup->fetchColumn();
    echo is_string($answer) ? $answer : '{}';
    exit;
}

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function text_length(string $s): int {
    if (function_exists('mb_strlen')) return mb_strlen($s, 'UTF-8');
    $n = preg_match_all('/./us', $s, $m);
    return $n === false ? strlen($s) : $n;
}
function new_id(): string { return bin2hex(random_bytes(8)); }
function valid_admin_token(array $event, string $token): bool {
    if ($token === '') return false;
    if (!empty($event['admin_token'])) return hash_equals($event['admin_token'], $token);
    // Keep existing events created before the plaintext-token migration usable.
    return !empty($event['admin_token_hash']) && hash_equals($event['admin_token_hash'], hash('sha256', $token));
}
function csrf(): string { if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function check_csrf(): void { if (!hash_equals(csrf(), (string)($_POST['csrf'] ?? ''))) { http_response_code(403); exit('不正なリクエストです。ページを再読み込みしてください。'); } }
function event_row(PDO $db, string $id): ?array { $s=$db->prepare('SELECT * FROM events WHERE id=?'); $s->execute([$id]); $r=$s->fetch(PDO::FETCH_ASSOC); return $r ?: null; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        $title = trim((string)($_POST['title'] ?? ''));
        $raw = preg_split('/\R/u', trim((string)($_POST['dates'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $dates = array_values(array_unique(array_map('trim', $raw)));
        if ($title === '' || count($dates) < 1 || count($dates) > 60 || text_length($title) > 100) {
            $error = 'タイトルと候補日程を入力してください（候補は1～60件）。';
        } else {
            $id = new_id();
            $adminToken = bin2hex(random_bytes(32));
            $s=$db->prepare('INSERT INTO events(id,title,dates,created_at,admin_token_hash,admin_token) VALUES(?,?,?,?,NULL,?)');
            $s->execute([$id,$title,json_encode($dates, JSON_UNESCAPED_UNICODE),date('c'),$adminToken]);
            header('Location: ?e=' . rawurlencode($id) . '&admin=' . rawurlencode($adminToken)); exit;
        }
    } elseif ($action === 'delete_event') {
        $id = (string)($_POST['event_id'] ?? '');
        $event = event_row($db, $id);
        $token = (string)($_POST['admin_token'] ?? '');
        if (!$event || !valid_admin_token($event, $token)) {
            http_response_code(403); exit('削除権限がありません。管理用URLを確認してください。');
        }
        // Delete answers explicitly as well as relying on the FK cascade.
        // This also cleans up databases created by older releases without a foreign key.
        $db->beginTransaction();
        try {
            $s = $db->prepare('DELETE FROM answers WHERE event_id=?');
            $s->execute([$id]);
            $s = $db->prepare('DELETE FROM events WHERE id=?');
            $s->execute([$id]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        header('Location: ?deleted=1'); exit;
    } elseif ($action === 'save') {
        $id = (string)($_POST['event_id'] ?? ''); $event = event_row($db,$id);
        if (!$event) { http_response_code(404); exit('イベントが見つかりません。'); }
        $name = trim((string)($_POST['name'] ?? ''));
        $vals = json_decode((string)($_POST['values'] ?? '{}'), true);
        $dates = json_decode($event['dates'], true);
        if ($name === '' || text_length($name)>40 || !is_array($vals)) { $error='名前または回答が正しくありません。'; }
        else {
            $clean=[];
            foreach ($dates as $i=>$unused) { $v=(string)($vals[(string)$i] ?? ''); $clean[(string)$i]=in_array($v,['○','△','×'],true)?$v:''; }
            $s=$db->prepare('INSERT OR REPLACE INTO answers(event_id,name,values_json,updated_at) VALUES(?,?,?,?)');
            $s->execute([$id,$name,json_encode($clean,JSON_UNESCAPED_UNICODE),date('c')]);
            $redirect = '?e=' . rawurlencode($id) . '&saved=1';
            $postedAdminToken = (string)($_POST['admin_token'] ?? '');
            if (valid_admin_token($event, $postedAdminToken)) {
                $redirect .= '&admin=' . rawurlencode($postedAdminToken);
            }
            header('Location: ' . $redirect); exit;
        }
    }
}

$eventId = (string)($_GET['e'] ?? '');
$event = $eventId !== '' ? event_row($db,$eventId) : null;
if ($eventId !== '' && !$event) { http_response_code(404); $notFound=true; }
$adminToken = (string)($_GET['admin'] ?? '');
$isAdmin = $event && valid_admin_token($event, $adminToken);
$answers=[];
if ($event) { $s=$db->prepare('SELECT name,values_json,updated_at FROM answers WHERE event_id=? ORDER BY id'); $s->execute([$eventId]); $answers=$s->fetchAll(PDO::FETCH_ASSOC); }
$dates = $event ? json_decode($event['dates'],true) : [];
$csrfToken=csrf();
$scheme = $isHttps ? 'https' : 'http';
$serverName = $_SERVER['SERVER_NAME'] ?? 'localhost';
$serverPort = (int)($_SERVER['SERVER_PORT'] ?? ($isHttps ? 443 : 80));
$defaultPort = $isHttps ? 443 : 80;
$hostForUrl = $serverName . (($serverPort !== $defaultPort) ? ':' . $serverPort : '');
$scriptPath = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
$participantUrl = $scheme . '://' . $hostForUrl . $scriptPath . '?e=' . rawurlencode($eventId);
?>
<!doctype html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $event ? h($event['title']) : '日程調整' ?></title>
<style>
:root{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;color:#263238;background:#f5f7fa}*{box-sizing:border-box}body{margin:0}.wrap{max-width:1100px;margin:32px auto;padding:0 16px}.panel{background:white;border:1px solid #e1e7ed;border-radius:12px;padding:22px;margin-bottom:18px;box-shadow:0 2px 8px #1020300a}h1{font-size:1.55rem;margin:0 0 18px}h2{font-size:1.1rem;margin:0 0 12px}label{display:block;font-weight:650;margin:12px 0 6px}input,textarea,button{font:inherit}input[type=text],textarea{width:100%;padding:11px;border:1px solid #cbd5df;border-radius:7px}textarea{min-height:180px;resize:vertical}.btn{border:0;border-radius:7px;padding:10px 17px;background:#1769aa;color:white;cursor:pointer}.muted{color:#647482;font-size:.9rem}.error{color:#b42318}.share{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.share input{flex:1;min-width:230px}.table-scroll{overflow-x:auto}table{border-collapse:separate;border-spacing:0;width:100%;min-width:520px}th,td{border-right:1px solid #e2e8ee;border-bottom:1px solid #e2e8ee;padding:8px;text-align:center}th:first-child,td:first-child{position:sticky;left:0;background:#f8fafc;text-align:left;z-index:1;min-width:125px;border-left:1px solid #e2e8ee}thead th{background:#f0f4f8;border-top:1px solid #e2e8ee}thead th:first-child{z-index:2}.cell{width:48px;height:40px;border:1px solid #d4dce4;border-radius:6px;background:white;cursor:pointer;font-size:1.2rem;touch-action:pan-x pan-y;user-select:none}.cell[data-v="○"]{background:#e7f6ed;color:#137333}.cell[data-v="△"]{background:#fff5d9;color:#946200}.cell[data-v="×"]{background:#fdebea;color:#b42318}.cell:focus{outline:2px solid #1769aa}.answer-options{display:flex;justify-content:center;gap:6px}.answer-choice{min-width:42px;height:38px;padding:0 6px;border:1px solid #cbd5df;border-radius:6px;background:#fff;cursor:pointer;font-size:1.15rem;touch-action:none;user-select:none}.answer-choice[data-value="○"]{color:#137333}.answer-choice[data-value="△"]{color:#946200}.answer-choice[data-value="×"]{color:#b42318}.answer-choice[data-value=""]{font-size:.82rem;color:#52616d;min-width:52px}.answer-choice[aria-pressed="true"]{outline:2px solid #1769aa;outline-offset:1px}.answer-choice[aria-pressed="true"][data-value="○"]{background:#e7f6ed}.answer-choice[aria-pressed="true"][data-value="△"]{background:#fff5d9}.answer-choice[aria-pressed="true"][data-value="×"]{background:#fdebea}.toolbar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:12px 0}.tool{padding:7px 12px;border:1px solid #cbd5df;border-radius:7px;background:white;cursor:pointer}.tool.active{outline:2px solid #1769aa;background:#eef6fc}.tool[data-tool="○"]{background:#e7f6ed;color:#137333}.tool[data-tool="△"]{background:#fff5d9;color:#946200}.tool[data-tool="×"]{background:#fdebea;color:#b42318}.legend{display:flex;gap:12px;flex-wrap:wrap;font-size:.9rem}.legend span{padding:3px 7px;border-radius:5px}.summary{font-size:.85rem;color:#52616d}.yes{background:#e7f6ed;color:#137333;font-weight:700}.maybe{background:#fff5d9;color:#946200;font-weight:700}.no{background:#fdebea;color:#b42318;font-weight:700}.namebox{max-width:300px}.notice{padding:10px;background:#eaf6ee;border-radius:7px;color:#176b37;margin-bottom:12px}
</style></head><body><main class="wrap">
<?php if (isset($_GET['deleted'])): ?><section class="panel"><h1>イベントを削除しました</h1><p>イベントと保存されていた回答を削除しました。</p><a href="?">トップへ戻る</a></section>
<?php elseif (!empty($notFound)): ?><section class="panel"><h1>イベントが見つかりません</h1><a href="?">トップへ戻る</a></section>
<?php elseif (!$event): ?>
<section class="panel"><h1>日程調整を作成</h1><p class="muted">イベント名と候補日程を入力してください。候補日程は1行に1つ入力します。</p>
<?php if (!empty($error)): ?><p class="error"><?=h($error)?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=h($csrfToken)?>"><input type="hidden" name="action" value="create"><label for="title">イベント名</label><input id="title" name="title" type="text" maxlength="100" placeholder="例：研究室ミーティングの日程調整" required><label for="dates">候補日程</label><textarea id="dates" name="dates" required placeholder="12月10日（水） 13:00～&#10;12月11日（木） 15:00～&#10;12月12日（金） 10:00～"></textarea><p class="muted">最大60候補まで登録できます。</p><button class="btn">イベントを作成</button></form></section>
<?php else: ?>
<section class="panel"><h1><?=h($event['title'])?></h1><div class="share"><input id="shareUrl" type="text" readonly value="<?=h($participantUrl)?>"><button class="btn" type="button" onclick="copyUrl()">URLをコピー</button></div><p class="muted">このURLを参加者に共有してください。名前が同じ場合は、前回の回答を上書きします。</p><?php if(isset($_GET['saved'])): ?><div class="notice">回答を保存しました。</div><?php endif; ?><?php if($isAdmin): ?><div style="margin-top:16px;padding-top:14px;border-top:1px solid #e2e8ee"><p class="muted">管理者として開いています。</p><form method="post" onsubmit="return confirm('このイベントと全員の回答を完全に削除します。よろしいですか？');"><input type="hidden" name="csrf" value="<?=h($csrfToken)?>"><input type="hidden" name="action" value="delete_event"><input type="hidden" name="event_id" value="<?=h($eventId)?>"><input type="hidden" name="admin_token" value="<?=h($adminToken)?>"><button class="tool" type="submit" style="color:#b42318;border-color:#e3a5a1">イベントを削除</button></form></div><?php endif; ?></section>
<section class="panel"><h2>回答状況（全員の回答）</h2><?php if(!$answers): ?><p class="muted">まだ回答はありません。</p><?php else: ?><div class="table-scroll"><table><thead><tr><th>候補日程</th><?php foreach($answers as $a): ?><th><?=h($a['name'])?></th><?php endforeach; ?></tr></thead><tbody><?php foreach($dates as $i=>$date): ?><tr><td><?=h($date)?></td><?php foreach($answers as $a): $v=json_decode($a['values_json'],true)?:[]; $x=$v[(string)$i]??''; ?><td class="<?= $x==='○'?'yes':($x==='△'?'maybe':($x==='×'?'no':'')) ?>"><?=h($x)?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div><p class="summary">回答者 <?=count($answers)?> 人</p><?php endif; ?></section>
<section class="panel"><h2>自分の回答を入力</h2><label for="name">お名前</label><input class="namebox" id="name" type="text" maxlength="40" placeholder="お名前"><div class="toolbar"><span class="muted">○・△・×・消去のいずれかを押したままドラッグすると、通過した行に入力できます。</span></div>
<div class="legend"><span class="yes">○：参加可能</span><span class="maybe">△：未定</span><span class="no">×：参加不可</span></div>
<form id="answerForm" method="post"><input type="hidden" name="csrf" value="<?=h($csrfToken)?>"><input type="hidden" name="action" value="save"><input type="hidden" name="event_id" value="<?=h($eventId)?>"><input type="hidden" name="admin_token" value="<?=h($isAdmin ? $adminToken : '')?>"><input type="hidden" name="name" id="postName"><input type="hidden" name="values" id="postValues"><div class="table-scroll" style="margin-top:14px"><table><thead><tr><th>候補日程</th><th>あなたの回答</th></tr></thead><tbody><?php foreach($dates as $i=>$date): ?><tr><td><?=h($date)?></td><td><div class="answer-options" data-index="<?=$i?>" data-v="" aria-label="<?=h($date)?>の回答"><?php foreach(["○","△","×",""] as $symbol): ?><button class="answer-choice" type="button" data-value="<?=$symbol?>" aria-label="<?=h($date)?> <?=h($symbol ?: "消去")?>" aria-pressed="false"><?=$symbol ?: "消去"?></button><?php endforeach; ?></div></td></tr><?php endforeach; ?></tbody></table></div><p style="margin-top:16px"><button class="btn" type="submit">回答を保存</button></p></form></section>

<?php endif; ?>
<footer class="muted" style="text-align:center;padding:12px"><a href="guide.php">使い方・回答方法</a> ｜ Simple Schedule — PHP + SQLite</footer></main>
<script>
const answerGroups=[...document.querySelectorAll('.answer-options')];let dragging=false,dragValue='',visited=new Set();
const nameInput=document.getElementById('name');
const draftKey='schedule-draft-<?=h($eventId)?>';
function paint(group,value){if(!group)return;group.dataset.v=value;group.querySelectorAll('.answer-choice').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.value===value)));}
function saveDraft(){try{if(nameInput)sessionStorage.setItem(draftKey,JSON.stringify({name:nameInput.value,values:Object.fromEntries(answerGroups.map(g=>[g.dataset.index,g.dataset.v]))}));}catch(_){}}
let restoredDraft=false;
try{const draft=JSON.parse(sessionStorage.getItem(draftKey)||'null');if(draft&&typeof draft.name==='string'&&draft.name){nameInput.value=draft.name;answerGroups.forEach(g=>paint(g,draft.values?.[g.dataset.index]||''));restoredDraft=true;}}catch(_){}
function applyAt(group,value){if(group&&!visited.has(group)){paint(group,value);visited.add(group);}}
answerGroups.forEach(group=>group.addEventListener('pointerdown',e=>{const choice=e.target.closest('.answer-choice');if(!choice||e.button!==0)return;e.preventDefault();dragging=true;dragValue=choice.dataset.value;visited.clear();applyAt(group,dragValue);saveDraft();}));
document.addEventListener('pointermove',e=>{if(!dragging||!(e.buttons&1))return;const target=document.elementFromPoint(e.clientX,e.clientY);const group=target?.closest?.('.answer-options');applyAt(group,dragValue);saveDraft();});
document.addEventListener('pointerup',()=>{dragging=false;});
document.addEventListener('pointercancel',()=>{dragging=false;});
let lookupTimer,lookupSequence=0;
nameInput?.addEventListener('input',()=>{saveDraft();clearTimeout(lookupTimer);const sequence=++lookupSequence;lookupTimer=setTimeout(async()=>{const name=nameInput.value.trim();if(!name){answerGroups.forEach(g=>paint(g,''));return;}try{const response=await fetch(`?e=<?=h(rawurlencode($eventId))?>&lookup=1&name=${encodeURIComponent(name)}`,{cache:'no-store'});const values=await response.json();if(sequence===lookupSequence&&name===nameInput.value.trim()){answerGroups.forEach(g=>paint(g,values[g.dataset.index]||''));saveDraft();}}catch(_){}},250);});
document.getElementById('answerForm')?.addEventListener('submit',e=>{const name=nameInput.value.trim();if(!name){e.preventDefault();alert('お名前を入力してください。');return;}document.getElementById('postName').value=name;const values={};answerGroups.forEach(group=>values[group.dataset.index]=group.dataset.v);document.getElementById('postValues').value=JSON.stringify(values);try{sessionStorage.removeItem(draftKey);}catch(_){}});
function copyUrl(){const el=document.getElementById('shareUrl');el.select();if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(el.value).then(()=>alert('URLをコピーしました。'));}else{document.execCommand('copy');alert('URLをコピーしました。');}}
</script></body></html>
