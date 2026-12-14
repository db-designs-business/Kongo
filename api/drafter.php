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
// Job anlegen, falls Kongrow ihn noch nicht kennt (Drafter war schneller als der Mail-Abruf). Gibt [Zeile, neu angelegt?] zurück, null wenn von Dominic gelöscht.
function dr_row(PDO $db, int $uid, string $jk, string $title, string $budget, bool $force): ?array {
  $st = $db->prepare('SELECT * FROM upwork_jobs WHERE user_id=? AND job_key=?'); $st->execute([$uid, $jk]);
  $row = $st->fetch(PDO::FETCH_ASSOC);
  if ($row) return [$row, false];
  $del = $db->prepare('SELECT 1 FROM upwork_deleted WHERE user_id=? AND job_key=?'); $del->execute([$uid, $jk]);
  if ($del->fetchColumn() && !$force) return null;
  $now = gmdate('c');
  $kind = preg_match('/hourly|stund/i', $budget) ? 'Stundensatz' : ($budget !== '' ? 'Festpreis' : 'Manuell');
  $db->prepare("INSERT INTO upwork_jobs(user_id,msg_id,job_key,url,title,kind,budget,snippet,received,status,updated) VALUES(?,?,?,?,?,?,?,'',?,'neu',?)")
    ->execute([$uid, 'manual:drafter:' . $jk, $jk, 'https://www.upwork.com/jobs/' . $jk, $title !== '' ? $title : 'Upwork-Job ' . $jk, $kind, $budget, $now, $now]);
  $st->execute([$uid, $jk]);
  return [$st->fetch(PDO::FETCH_ASSOC), true];
}
function dr_push(int $uid, array $msg): int {
  try {
    require_once __DIR__ . '/../push/lib.php';
    if (!n_on(n_prefs($uid), 'upwork')) return 0;
    ob_start(); $n = kg_push_all([$msg]); $GLOBALS['dr_push_log'] = trim((string)ob_get_clean()); return (int)$n;
  } catch (Throwable $e) { if (ob_get_level()) ob_end_clean(); return 0; }
}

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

  case 'proposals':
    // Abend-Abgleich vom Server: Stand jeder Bewerbung (aus Upwork) ins verknüpfte Google Sheet schreiben.
    // Erwartet {proposals:[{job_url, title, created (ISO), boosted, connects, viewed, messaged, call, arrived (ISO, optional)}]}
    $list = array_slice((array)($in['proposals'] ?? []), 0, 200);
    if (empty(kg_get($uid, 'upwork_sheet')['id'])) kg_json(['error' => ['message' => 'Kein Google Sheet verknüpft']], 409);
    $c = uw_sheet_ctx($uid); if (!$c) kg_json(['error' => ['message' => 'Sheet nicht erreichbar']], 409);
    $k = $c['cols'];
    $last = max(array_map(fn($x) => ord($x) - 64, array_filter([$k['date'], $k['connects'], $k['title'], $k['delay'], $k['link'], $k['boosted'], $k['outbid'], $k['viewed'], $k['messaged'], $k['call']])));
    $vals = uw_sheet_get($c, 'A1:' . uw_col_letter($last - 1) . '5000');
    if ($vals === null) kg_json(['error' => ['message' => 'Sheet konnte nicht gelesen werden']], 409);
    $ix = fn($L) => $L ? ord($L) - 65 : null;
    $cell = fn($r, $L) => $L ? trim((string)($vals[$r - 1][$ix($L)] ?? '')) : '';
    $norm = fn($t) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string)$t)));
    $tz = new DateTimeZone('Europe/Berlin');
    $delay = function (?string $from, ?string $to) {
      if (!$from || !$to) return '';
      $s = strtotime($to) - strtotime($from); if ($s < 0 || $s > 30 * 86400) return '';
      if ($s < 3600) { $m = max(1, (int)round($s / 60)); return $m . ($m == 1 ? ' min' : ' mins'); }
      if ($s >= 86400) return '24+ hours';
      $h = round($s / 1800) / 2; return ($h == 1 ? '1 hour' : rtrim(rtrim(number_format($h, 1, '.', ''), '0'), '.') . ' hours');
    };
    $writes = []; $out = ['updated' => 0, 'added' => 0, 'skipped' => 0, 'rows' => []];
    $next = null; $firstNew = null;
    // Time Delay erst ab der ersten Zeile, in der schon ein Wert steht (davor wurde das nicht erfasst)
    $delayFrom = PHP_INT_MAX;
    if ($k['delay']) foreach ($vals as $i => $r) if ($i + 1 > $k['header_row'] && trim((string)($r[$ix($k['delay'])] ?? '')) !== '') { $delayFrom = $i + 1; break; }
    foreach ($list as $p) {
      $url = dr_s($p['job_url'] ?? '', 300); $jk = dr_key($url); $title = dr_s($p['title'] ?? '', 250);
      if (!$jk && $title === '') { $out['skipped']++; continue; }
      // Zeile finden: erst über den Job-Link, dann über den exakten Titel (ältere Zeilen ohne Link)
      $row = 0;
      $pid = preg_replace('/\D/', '', (string)($p['proposal_id'] ?? ''));
      if ($k['link']) foreach ($vals as $i => $r) {
        $lnk = (string)($r[$ix($k['link'])] ?? '');
        if (($jk && uw_same_job($lnk, 'https://www.upwork.com/jobs/' . $jk)) || ($pid !== '' && preg_match('~/proposals/' . $pid . '\b~', $lnk))) { $row = $i + 1; break; }
      }
      if (!$row && $title !== '') foreach ($vals as $i => $r) {
        if ($i + 1 <= $k['header_row'] || !uw_same_title((string)($r[$ix($k['title'])] ?? ''), $title)) continue;
        $lnk = $k['link'] ? trim((string)($r[$ix($k['link'])] ?? '')) : '';
        if ($lnk === '' || !$jk || !uw_url_key($lnk)) { $row = $i + 1; break; }   // Zeile ohne Job-Link (älter) – sonst gehört sie zu einem anderen Job
      }
      // Job in Kongrow: als „beworben“ markieren (bleibt erhalten) und Eingangszeit für Time Delay
      $job = null;
      if ($jk) { $st = $db->prepare('SELECT * FROM upwork_jobs WHERE user_id=? AND lower(job_key)=lower(?)'); $st->execute([$uid, $jk]); $job = $st->fetch(PDO::FETCH_ASSOC) ?: null; }
      if ($job && $job['status'] !== 'beworben' && empty($in['dry_run'])) $db->prepare("UPDATE upwork_jobs SET status='beworben', updated=? WHERE id=?")->execute([gmdate('c'), $job['id']]);
      // Eingang des Jobs: Mail-Zeit aus Kongrow (am genauesten), sonst was der Drafter mitschickt
      $arrived = ($job['received'] ?? '') ?: dr_s($p['arrived'] ?? '', 40);
      $created = dr_s($p['created'] ?? '', 40);
      $new = false;
      if (!$row) {
        if ($next === null) { $next = uw_sheet_next_row($c); if (!$next) kg_json(['error' => ['message' => 'Sheet wirkt leer oder ist nicht lesbar – nichts eingetragen']], 409); }
        $row = $next++; $new = true; $out['added']++; if ($firstNew === null) $firstNew = $row;
        $d = $created ? (new DateTime($created))->setTimezone($tz)->format('n/j/Y') : (new DateTime('now', $tz))->format('n/j/Y');
        $writes[] = [$k['date'] . $row, [[$d]]]; $writes[] = [$k['title'] . $row, [[$title]]];
        if ($jk && $k['link']) $writes[] = [$k['link'] . $row, [['https://www.upwork.com/jobs/' . $jk]]];
        $vals[$row - 1] = [];
      } else $out['updated']++;
      $set = function ($L, $v, bool $onlyEmpty, bool $keepYes = false) use (&$writes, $cell, $row) {
        if (!$L || $v === '' || $v === null) return; $cur = $cell($row, $L);
        if ($onlyEmpty && $cur !== '') return; if ($keepYes && strcasecmp($cur, 'yes') === 0) return; if ($cur === (string)$v) return;
        $writes[] = [$L . $row, [[$v]]];
      };
      if (isset($p['boosted'])) $set($k['boosted'], $p['boosted'] ? 'Yes' : 'No', false);
      if (!empty($p['connects'])) $set($k['connects'], (int)$p['connects'], true);
      if (isset($p['viewed'])) $set($k['viewed'], $p['viewed'] ? 'Yes' : 'No', false, true);
      if (isset($p['messaged'])) $set($k['messaged'], $p['messaged'] ? 'Yes' : 'No', false, true);
      if (!empty($p['call'])) $set($k['call'], 'Yes', false);
      if ($new || $row >= $delayFrom) $set($k['delay'], $delay($arrived ?: null, $created ?: null), empty($in['overwrite_delay']));
      $out['rows'][] = ['row' => $row, 'new' => $new, 'title' => mb_substr($title, 0, 60)];
    }
    if (!empty($in['dry_run'])) { kg_set($uid, 'proposals_dry', ['ts' => time()] + $out + ['changes' => array_map(fn($w) => $w[0] . '=' . $w[1][0][0], $writes)]); }
    if (!empty($in['dry_run'])) kg_json(['ok' => true, 'dry_run' => true] + $out + ['cells' => count($writes), 'changes' => array_map(fn($w) => $w[0] . '=' . $w[1][0][0], $writes)]);
    if ($firstNew !== null) uw_sheet_copy_format($c, $firstNew - 1, $firstNew, $next - 1);   // Dropdowns wie in der Zeile darüber
    if ($writes && !uw_sheet_put($c, $writes)) kg_json(['error' => ['message' => 'Schreiben ins Sheet fehlgeschlagen']], 502);
    kg_set($uid, 'proposals_sync', ['ts' => time(), 'updated' => $out['updated'], 'added' => $out['added']]);
    kg_json(['ok' => true] + $out + ['cells' => count($writes)]);

  case 'arrived':
    // Neuer Alert beim Drafter angekommen: sofort Bescheid geben (das Ergebnis der Prüfung kommt später und ersetzt diese Nachricht)
    $jk = dr_key((string)($in['job_url'] ?? ''));
    if (!$jk) kg_json(['error' => ['message' => 'job_url mit ~0… fehlt']], 400);
    $title = dr_s($in['title'] ?? '', 200); $budget = dr_s($in['budget'] ?? '', 120);
    $res = dr_row($db, $uid, $jk, $title, $budget, false);
    if (!$res) kg_json(['ok' => true, 'ignored' => 'von Dominic gelöscht']);
    [$row, $created] = $res;
    $id = (int)$row['id'];
    if (!$created) kg_json(['ok' => true, 'id' => $id, 'pushed' => 0]);
    $db->prepare('UPDATE upwork_jobs SET ai_arrived=? WHERE id=?')->execute([gmdate('c'), $id]);
    $pushed = dr_push($uid, ['title' => '💼 Neuer Upwork-Job', 'body' => mb_substr((string)$row['title'], 0, 90) . ($budget !== '' ? ' · ' . $budget : '') . "\nDrafter prüft …", 'url' => './?open=upwork&job=' . $id, 'tag' => 'upwork-ai-' . $id]);
    kg_json(['ok' => true, 'id' => $id, 'pushed' => $pushed, 'push_log' => $GLOBALS['dr_push_log'] ?? '']);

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
    $res = dr_row($db, $uid, $jk, $title, $budget, $fromApp);
    if (!$res) kg_json(['ok' => true, 'ignored' => 'von Dominic gelöscht']);
    $row = $res[0];
    $st = $db->prepare('SELECT * FROM upwork_jobs WHERE user_id=? AND job_key=?');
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
    if ($state === 'skip' && !empty($row['ai_arrived']) && !$fromApp) {
      // Ankunfts-Nachricht durch das Ergebnis ersetzen (gleicher Tag), damit du weißt, warum der Job aussortiert wurde
      $pushed = dr_push($uid, ['title' => '⏭️ Übersprungen', 'body' => mb_substr((string)$row['title'], 0, 80) . ($reason ? ' – ' . mb_substr($reason, 0, 90) : ''), 'url' => './?open=upwork&job=' . $id, 'tag' => 'upwork-ai-' . $id]);
    }
    if ($state !== 'skip' && $row['status'] !== 'beworben') {
      $t = mb_substr((string)$row['title'], 0, 80);
      $msg = match ($state) {
        'match' => ['title' => '✍️ Proposal fertig', 'body' => $t . ($row['budget'] ? ' · ' . $row['budget'] : ''), 'url' => './?open=upwork&job=' . $id . '&draft=1'],
        'input' => ['title' => '✋ Dein Input nötig', 'body' => $t . ' – ' . mb_substr($needs, 0, 90), 'url' => './?open=upwork&job=' . $id . '&draft=1'],
        'review' => ['title' => '👀 Bitte prüfen', 'body' => $t . ' – ' . mb_substr($reason, 0, 90), 'url' => './?open=upwork&job=' . $id],
        default => ['title' => '⚠️ Entwurf fehlgeschlagen', 'body' => $t . ($reason ? ' – ' . mb_substr($reason, 0, 80) : ''), 'url' => './?open=upwork&job=' . $id],
      };
      $msg['tag'] = 'upwork-ai-' . $id;
      $pushed = dr_push($uid, $msg);
    }
    kg_json(['ok' => true, 'id' => $id, 'state' => $state, 'pushed' => $pushed]);
}
kg_json(['error' => ['message' => 'Unbekannte Aktion']], 400);
