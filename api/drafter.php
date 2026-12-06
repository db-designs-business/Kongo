<?php
declare(strict_types=1);
// Schnittstelle für den Upwork-Drafter auf Dominics Server (check_alerts.py).
// Der Drafter meldet hier jedes Ergebnis (Entwurf, Input nötig, prüfen, übersprungen, fehlgeschlagen)
// und holt Aufträge ab, die Dominic in der App gegeben hat (neu schreiben mit Input, trotzdem Entwurf).
// Zugang mit demselben geheimen Schlüssel wie der Claude-Connector: api/drafter.php?key=…  (oder Header X-Kongrow-Key)
require __DIR__ . '/upwork_lib.php';

header('Cache-Control: no-store');
$key = (string)($_SERVER['HTTP_X_KONGROW_KEY'] ?? ($_GET['key'] ?? ''));
$uid = null;
if (preg_match('/^[a-f0-9]{40}$/', $key)) {
  kg_settings_init();
  foreach (kg_db()->query('SELECT id FROM users')->fetchAll(PDO::FETCH_COLUMN) as $u) {
    $k = kg_get((int)$u, 'mcp_key');
    if (is_string($k) && hash_equals($k, $key)) { $uid = (int)$u; break; }
  }
}
if ($uid === null) kg_json(['error' => ['message' => 'Ungültiger Schlüssel']], 401);

$db = uw_db();
$in = kg_input();
$action = (string)($_GET['action'] ?? ($in['action'] ?? ''));
kg_set($uid, 'drafter_seen', time());   // Lebenszeichen: Drafter läuft

function dr_key(string $url): ?string { return preg_match('/(~0[0-9a-z]{10,})/i', $url, $m) ? $m[1] : null; }
function dr_s($v, int $max): string { return mb_substr(trim((string)$v), 0, $max); }

switch ($action) {
  case 'ping':
    kg_json(['ok' => true]);

  case 'backup':
    // Tägliche Sicherung vom Server (Entwürfe, Verlauf, Regeln – ohne Passwörter), 14 Tage aufbewahren
    $raw = base64_decode((string)($in['data'] ?? ''), true);
    if ($raw === false || strlen($raw) < 20 || strlen($raw) > 20 * 1024 * 1024) kg_json(['error' => ['message' => 'Sicherung fehlt oder ist zu groß']], 400);
    $dir = kg_data_dir() . '/drafter-backups';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $f = $dir . '/drafter-' . date('Y-m-d') . '.tar.gz';
    file_put_contents($f, $raw); @chmod($f, 0600);
    $all = glob($dir . '/drafter-*.tar.gz') ?: []; sort($all);
    while (count($all) > 14) @unlink(array_shift($all));
    kg_set($uid, 'drafter_backup', time());
    kg_json(['ok' => true, 'bytes' => strlen($raw), 'kept' => min(14, count($all))]);

  case 'requests':
    // offene Aufträge aus der App
    $st = $db->prepare("SELECT id, job_key, url, title, budget, snippet, ai_req, ai_req_text, ai_needs, draft FROM upwork_jobs WHERE user_id=? AND ai_req IS NOT NULL AND ai_req<>'' ORDER BY ai_req_ts LIMIT 5");
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
      if (!$r['job_key']) continue;
      $out[] = ['job_url' => 'https://www.upwork.com/jobs/' . $r['job_key'], 'title' => $r['title'], 'budget' => $r['budget'], 'snippet' => $r['snippet'],
        'type' => $r['ai_req'], 'input' => (string)$r['ai_req_text'], 'needs' => (string)$r['ai_needs'], 'draft' => (string)$r['draft']];
    }
    kg_json(['ok' => true, 'requests' => $out]);

  case 'report':
    $jk = dr_key((string)($in['job_url'] ?? ''));
    if (!$jk) kg_json(['error' => ['message' => 'job_url mit ~0… fehlt']], 400);
    $decision = (string)($in['decision'] ?? '');
    if (!in_array($decision, ['match', 'review', 'skip', 'failed'], true)) kg_json(['error' => ['message' => 'Unbekannte Entscheidung']], 400);
    $needs = dr_s($in['needs'] ?? '', 1500);
    if (preg_match('/^(none|keine?s?|-)\.?$/i', $needs)) $needs = '';
    $state = $decision === 'match' && $needs !== '' ? 'input' : $decision;
    $proposal = dr_s($in['proposal'] ?? '', 6000);
    $notes = dr_s($in['notes'] ?? '', 3000);
    $details = dr_s($in['details'] ?? '', 4000);
    $reason = dr_s($in['reason'] ?? '', 600);
    $title = dr_s($in['title'] ?? '', 200);
    $budget = dr_s($in['budget'] ?? '', 120);
    $fromApp = !empty($in['from_request']);
    $now = gmdate('c');
    $st = $db->prepare('SELECT * FROM upwork_jobs WHERE user_id=? AND job_key=?'); $st->execute([$uid, $jk]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
      // Job kennt Kongrow noch nicht (Drafter war schneller als der Mail-Abruf): anlegen, Details kommen beim nächsten Abruf dazu
      $del = $db->prepare('SELECT 1 FROM upwork_deleted WHERE user_id=? AND job_key=?'); $del->execute([$uid, $jk]);
      if ($del->fetchColumn() && !$fromApp) kg_json(['ok' => true, 'ignored' => 'von Dominic gelöscht']);
      $kind = preg_match('/hourly|stund/i', $budget) ? 'Stundensatz' : ($budget !== '' ? 'Festpreis' : 'Manuell');
      $db->prepare("INSERT INTO upwork_jobs(user_id,msg_id,job_key,url,title,kind,budget,snippet,received,status,updated) VALUES(?,?,?,?,?,?,?,'',?,'neu',?)")
        ->execute([$uid, 'manual:drafter:' . $jk, $jk, 'https://www.upwork.com/jobs/' . $jk, $title !== '' ? $title : 'Upwork-Job ' . $jk, $kind, $budget, $now, $now]);
      $st->execute([$uid, $jk]); $row = $st->fetch(PDO::FETCH_ASSOC);
    }
    $id = (int)$row['id'];
    $sets = ['ai_state=?', 'ai_reason=?', 'ai_needs=?', 'ai_details=?', 'ai_ts=?', 'ai_req=NULL', 'ai_req_text=NULL', 'ai_req_ts=NULL', 'updated=?'];
    $vals = [$state, $reason, $needs, $details, $now, $now];
    if ($decision === 'match' && $proposal !== '') {
      // Dominics eigene Änderungen nicht überschreiben, außer er hat den Entwurf selbst neu angefordert
      $edited = trim((string)$row['draft']) !== '' && !$fromApp;
      if (!$edited) { $sets[] = 'draft=?'; $sets[] = 'draft_notes=?'; $sets[] = 'draft_ts=?'; array_push($vals, $proposal, $notes, $now); }
    }
    // Ein Entwurf oder eine Frage an Dominic holt den Job aus „Aus“ zurück
    if (in_array($state, ['match', 'input', 'review'], true) && in_array($row['status'], ['gefiltert', 'uebersprungen'], true) && ($row['status'] === 'gefiltert' || $fromApp)) { $sets[] = "status='neu'"; $sets[] = 'reason=NULL'; }
    // Vom Drafter aussortiert: unter „Aus“ mit Grund (kein Push)
    if ($state === 'skip' && $row['status'] === 'neu') { $sets[] = "status='gefiltert'"; $sets[] = 'reason=?'; $vals[] = 'Drafter: ' . ($reason !== '' ? $reason : 'passt nicht'); }
    if ($title !== '' && (str_starts_with((string)$row['title'], 'Upwork-Job ') || preg_match('/(…|\.\.\.)\s*$/u', (string)$row['title']))) { $sets[] = 'title=?'; $vals[] = $title; }
    $vals[] = $id;
    $db->prepare('UPDATE upwork_jobs SET ' . implode(', ', $sets) . ' WHERE id=?')->execute($vals);
    $st->execute([$uid, $jk]); $row = $st->fetch(PDO::FETCH_ASSOC);
    uw_draft_wait_set($uid, $id, false);
    uw_log($uid, 'Drafter: ' . (UW_AI_LABELS[$state] ?? $state) . ' – ' . mb_substr((string)$row['title'], 0, 60));
    // Push (übersprungene Jobs ohne Push)
    $pushed = 0;
    if ($state !== 'skip' && $row['status'] !== 'beworben') {
      $t = mb_substr((string)$row['title'], 0, 80);
      $msg = match ($state) {
        'match' => ['title' => '✍️ Proposal fertig', 'body' => $t . ($row['budget'] ? ' · ' . $row['budget'] : ''), 'url' => './?open=upwork&job=' . $id . '&draft=1'],
        'input' => ['title' => '✋ Dein Input nötig', 'body' => $t . ' – ' . mb_substr($needs, 0, 90), 'url' => './?open=upwork&job=' . $id . '&draft=1'],
        'review' => ['title' => '👀 Bitte prüfen', 'body' => $t . ' – ' . mb_substr($reason, 0, 90), 'url' => './?open=upwork&job=' . $id],
        default => ['title' => '⚠️ Entwurf fehlgeschlagen', 'body' => $t . ($reason ? ' – ' . mb_substr($reason, 0, 80) : ''), 'url' => './?open=upwork&job=' . $id],
      };
      $msg['tag'] = 'upwork-ai-' . $id;
      try {
        require_once __DIR__ . '/../push/lib.php';
        if (n_on(n_prefs($uid), 'upwork')) { ob_start(); $pushed = kg_push_all([$msg]); ob_end_clean(); }
      } catch (Throwable $e) { if (ob_get_level()) ob_end_clean(); }
    }
    kg_json(['ok' => true, 'id' => $id, 'state' => $state, 'pushed' => $pushed]);
}
kg_json(['error' => ['message' => 'Unbekannte Aktion']], 400);
