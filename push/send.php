<?php
// Versand der Erinnerungen. Aufruf per Plesk-Cronjob:
//   php push/send.php morning    (5:30)
//   php push/send.php evening    (20:30)
//   php push/send.php test       (Testnachricht)
//   php push/send.php slack      (alle 5 Min: neue Slack-Nachrichten, E-Mails und Upwork-Jobs)
//   php push/send.php upwork     (nur Upwork-Job-Alerts)
require __DIR__ . '/lib.php';
require_once __DIR__ . '/../api/lib.php';
// Tägliche Datensicherung läuft mit dem Erinnerungs-Cronjob mit
try { $bk = kg_backup(); if ($bk) echo 'Backup: ' . basename($bk) . "\n"; } catch (Throwable $e) { echo 'Backup-Fehler: ' . $e->getMessage() . "\n"; }
$type = $argv[1] ?? ($_GET['type'] ?? '');
if (PHP_SAPI !== 'cli') {               // Aufruf über den Browser nur mit Geheimwort (für Tests)
  kg_ensure_data_dir();
  $secretFile = KG_DATA_DIR . '/secret.txt';
  if (!file_exists($secretFile)) file_put_contents($secretFile, bin2hex(random_bytes(12)));
  if (($_GET['key'] ?? '') !== trim(file_get_contents($secretFile))) { http_response_code(403); exit('forbidden'); }
  header('Content-Type: text/plain; charset=utf-8');
}
$messages = [
  'morning' => ['title' => 'Guten Morgen 🌅', 'body' => 'Zeit für deine Morgenreflexion. Starte bewusst in den Tag.', 'url' => './?open=morning'],
  'evening' => ['title' => 'Abendreflexion 🌙', 'body' => 'Hak deine Dailys ab und mach deine Abendreflexion.', 'url' => './?open=evening'],
  'test'    => ['title' => 'Kongrow', 'body' => 'Push funktioniert ✓', 'url' => './'],
];
// Neue Slack-Nachrichten und E-Mails melden (Cronjob alle 5 Minuten: php push/send.php slack)
$prefsAll = [];
if (in_array($type, ['slack', 'upwork', 'morning', 'evening'], true)) {
  require_once __DIR__ . '/../api/notify_lib.php';
  kg_settings_init();
  foreach (kg_db()->query('SELECT id FROM users')->fetchAll(PDO::FETCH_COLUMN) as $u) $prefsAll[(int)$u] = n_prefs((int)$u);
}
if (($type === 'morning' || $type === 'evening') && $prefsAll && !array_filter($prefsAll, fn($p) => n_on($p, $type))) { echo date('c') . " $type: in den Einstellungen ausgeschaltet\n"; exit(0); }
// Upwork-Job-Alerts aus Gmail übernehmen (vor der Mail-Prüfung, damit die Alerts nicht zusätzlich als E-Mail gemeldet werden)
if ($type === 'slack' || $type === 'upwork') {
  require_once __DIR__ . '/../api/upwork_lib.php';
  $upMsgs = [];
  foreach ($prefsAll as $u => $p) {
    try {
      $r = uw_fetch_new($u);
      if ($r['error']) echo date('c') . ' upwork: ' . $r['error'] . "\n";
      else echo date('c') . ' upwork: ' . count($r['new']) . ' neu, ' . $r['filtered'] . " aussortiert\n";
      // läuft der Server-Drafter, meldet er sich selbst mit dem Ergebnis (Entwurf, Input nötig, prüfen) – dann hier keine zweite Push-Nachricht pro Job
      if ($r['new'] && n_on($p, 'upwork') && !uw_drafter_active($u)) $upMsgs = array_merge($upMsgs, uw_push_messages($r['new']));
    } catch (Throwable $e) { echo 'Upwork-Fehler: ' . $e->getMessage() . "\n"; }
    // Zuverlässigkeit: Sheet-Einträge nachholen, fehlende Claude-Entwürfe melden, einmal am Tag Selbsttest
    try { $q = uw_sheet_queue_run($u); if ($q['done'] || $q['left']) echo date('c') . " sheet-queue: {$q['done']} nachgetragen, {$q['left']} offen\n"; } catch (Throwable $e) { echo 'Sheet-Queue-Fehler: ' . $e->getMessage() . "\n"; }
    try { if (n_on($p, 'upwork')) $upMsgs = array_merge($upMsgs, uw_draft_wait_check($u)); } catch (Throwable $e) { echo 'Entwurf-Check-Fehler: ' . $e->getMessage() . "\n"; }
    try {
      $now = new DateTime('now', new DateTimeZone('Europe/Berlin'));
      if ((int)$now->format('G') >= 9 && kg_get($u, 'uw_selftest_day') !== $now->format('Y-m-d')) {
        kg_set($u, 'uw_selftest_day', $now->format('Y-m-d'));
        $t = uw_selftest($u);
        echo date('c') . ' selbsttest: ' . ($t['problems'] ? implode(' | ', $t['problems']) : 'alles ok') . "\n";
        if ($t['problems']) $upMsgs[] = ['title' => '⚠️ Kongrow-Check: ' . count($t['problems']) . ' Problem' . (count($t['problems']) > 1 ? 'e' : ''), 'body' => implode("\n", array_slice($t['problems'], 0, 4)), 'url' => './?open=upwork&check=1', 'tag' => 'upwork-selftest'];
      }
    } catch (Throwable $e) { echo 'Selbsttest-Fehler: ' . $e->getMessage() . "\n"; }
    // Upwork-Drafter auf dem Server: meldet er sich länger als 30 Min. nicht, einmal Bescheid geben (und wenn er wieder läuft)
    try {
      $ds = (int)kg_get($u, 'drafter_seen', 0); $alarm = (int)kg_get($u, 'drafter_alarm', 0);
      if ($ds && time() - $ds > 1800 && !$alarm) {
        kg_set($u, 'drafter_alarm', time());
        $upMsgs[] = ['title' => '⚠️ Upwork-Drafter meldet sich nicht', 'body' => 'Seit ' . (new DateTime('@' . $ds))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('H:i') . ' Uhr kein Lebenszeichen vom Server. Neue Jobs werden gerade nicht bearbeitet.', 'url' => './?open=upwork', 'tag' => 'upwork-drafter'];
      } elseif ($ds && time() - $ds <= 1800 && $alarm) {
        kg_set($u, 'drafter_alarm', 0);
        $upMsgs[] = ['title' => '✅ Upwork-Drafter läuft wieder', 'body' => 'Der Server meldet sich wieder, liegengebliebene Jobs werden nachgeholt.', 'url' => './?open=upwork', 'tag' => 'upwork-drafter'];
      }
    } catch (Throwable $e) {}
    // Pomodoro: verpasste Timer-Push nachholen (falls der Hintergrund-Wartevorgang abgebrochen wurde)
    try {
      $pt = kg_get($u, 'pomo_timer');
      if (is_array($pt) && empty($pt['sent']) && (int)($pt['at'] ?? 0) <= time() && (int)$pt['at'] > time() - 3600) { $pt['sent'] = time(); kg_set($u, 'pomo_timer', $pt); $upMsgs[] = ['title' => $pt['title'], 'body' => $pt['body'], 'url' => './?open=pomo', 'tag' => 'pomo']; }
    } catch (Throwable $e) {}
    // CRM: gebuchte Sales Calls im Kalender den Leads zuordnen (höchstens alle 30 Min.)
    try {
      if (time() - (int)kg_get($u, 'crm_cal_check', 0) >= 1800) {
        kg_set($u, 'crm_cal_check', time());
        require_once __DIR__ . '/../api/crm_lib.php';
        $cm = crm_calendar_check($u);
        if ($cm) { echo date('c') . ' crm: ' . count($cm) . " Call(s) zugeordnet\n"; $upMsgs = array_merge($upMsgs, $cm); }
      }
    } catch (Throwable $e) { echo 'CRM-Kalender-Fehler: ' . $e->getMessage() . "\n"; }
    // Withings: einmal täglich ab 8:30 das Gewicht abgleichen (bei Fehler bis 12 Uhr alle 30 Min. erneut)
    try {
      $now = new DateTime('now', new DateTimeZone('Europe/Berlin')); $hm = (int)$now->format('Gi'); $day = $now->format('Y-m-d');
      $wt = kg_get($u, 'withings_tok');
      if (!empty($wt['refresh']) && $hm >= 830 && $hm < 1200 && kg_get($u, 'withings_auto_day') !== $day && time() - (int)kg_get($u, 'withings_auto_try', 0) >= 1800) {
        kg_set($u, 'withings_auto_try', time());
        require_once __DIR__ . '/../api/withings_lib.php';
        $w = w_sync($u);
        kg_set($u, 'withings_auto_day', $day);
        echo date('c') . ' withings: ' . $w['days'] . " Tag(e) übernommen\n";
      }
    } catch (Throwable $e) { echo 'Withings-Fehler: ' . $e->getMessage() . "\n"; }
  }
  // Proposal-Seiten: in der App freigegebene Seiten auf die Homepage stellen (die Website selbst darf dort nicht schreiben)
  try {
    require_once __DIR__ . '/../api/proposal_lib.php';
    $pm = prop_run_queue();
    if ($pm) { echo date('c') . ' proposal: ' . count($pm) . " Seite(n) veröffentlicht\n"; $upMsgs = array_merge($upMsgs, $pm); }
  } catch (Throwable $e) { echo 'Proposal-Fehler: ' . $e->getMessage() . "\n"; }
  if ($upMsgs) echo kg_push_all($upMsgs) . " Gerät(e) für Upwork benachrichtigt\n";
  if ($type === 'upwork') exit(0);
}
// Tagesablauf: zum Start eines Blocks erinnern (läuft im 5-Minuten-Takt mit)
if ($type === 'slack') {
  try {
    $now = new DateTime('now', new DateTimeZone('Europe/Berlin'));
    $nowMin = (int)$now->format('G') * 60 + (int)$now->format('i'); $wd = ((int)$now->format('N')) - 1; $day = $now->format('Y-m-d');
    $tgMsgs = [];
    foreach ($prefsAll as $u => $p) {
      if (!n_on($p, 'tagesablauf')) continue;
      $st = kg_db()->prepare('SELECT id, fields FROM records WHERE user_id=? AND base=? AND tbl=?'); $st->execute([$u, 'appFqTB9ogHBBIFU9', 'tblKgTagesplan001']);
      $sent = kg_get($u, 'tag_push_sent', []); if (($sent['day'] ?? '') !== $day) $sent = ['day' => $day, 'ids' => []];
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $f = json_decode($r['fields'], true) ?: [];
        if (empty($f['Erinnern']) || !preg_match('/^(\d{1,2}):(\d{2})$/', $f['Von'] ?? '', $m)) continue;
        $tage = array_map('intval', array_filter(explode(',', $f['Tage'] ?? '0,1,2,3,4,5,6'), fn($x) => $x !== ''));
        $start = (int)$m[1] * 60 + (int)$m[2];
        if (!in_array($wd, $tage, true) || $nowMin < $start || $nowMin - $start > 9 || in_array($r['id'], $sent['ids'], true)) continue;
        $items = json_decode($f['Items'] ?? '[]', true) ?: [];
        $body = implode(' · ', array_map(fn($i) => ($i['text'] ?? '') . (!empty($i['min']) ? ' ' . $i['min'] . ' Min.' : ''), array_slice($items, 0, 5)));
        $tgMsgs[] = ['title' => '🗓️ ' . ($f['Name'] ?? 'Mein Tag') . ' · ' . $f['Von'], 'body' => $body ?: 'Dein Block startet jetzt.', 'url' => './?open=tag', 'tag' => 'tag-' . $r['id']];
        $sent['ids'][] = $r['id'];
      }
      kg_set($u, 'tag_push_sent', $sent);
    }
    if ($tgMsgs) echo kg_push_all($tgMsgs) . " Gerät(e) für Tagesablauf benachrichtigt\n";
  } catch (Throwable $e) { echo 'Tagesablauf-Fehler: ' . $e->getMessage() . "\n"; }
}
if ($type === 'slack') {
  require_once __DIR__ . '/../api/slack_lib.php';
  $new = [];
  foreach ($prefsAll as $u => $p) {
    try { foreach (s_new_messages($u) as $n) if (n_on($p, 'slack:' . $n['team'])) $new[] = $n + ['kind' => 'slack']; } catch (Throwable $e) { echo 'Slack-Fehler: ' . $e->getMessage() . "\n"; }
    try { $new = array_merge($new, n_mail_new($u)); } catch (Throwable $e) { echo 'Mail-Fehler: ' . $e->getMessage() . "\n"; }
  }
  if (!$new) { echo date('c') . " nachrichten: nichts Neues\n"; exit(0); }
  $line = fn($n) => $n['kind'] === 'slack' ? $n['from'] . ': ' . $n['text'] : '✉️ ' . $n['from'] . ': ' . $n['subject'];
  if (count($new) === 1) {
    $n = $new[0];
    if ($n['kind'] === 'slack') $messages['slack'] = ['title' => $n['from'] . ' · ' . $n['conv'], 'body' => $n['text'] ?: 'Neue Nachricht', 'url' => './?open=slack&team=' . rawurlencode($n['team']) . '&ch=' . rawurlencode($n['channel']), 'tag' => 'slack-' . $n['channel']];
    else $messages['slack'] = ['title' => '✉️ ' . $n['from'] . ' · ' . $n['account'], 'body' => $n['subject'], 'url' => './?open=mail&src=' . rawurlencode($n['src']) . '&acc=' . rawurlencode($n['accountId']) . '&id=' . rawurlencode($n['id']), 'tag' => 'mail-' . $n['id']];
  } else {
    $ns = count(array_filter($new, fn($n) => $n['kind'] === 'slack')); $nm = count($new) - $ns;
    $title = trim(($ns ? $ns . ' Slack' : '') . ($ns && $nm ? ' · ' : '') . ($nm ? $nm . ' E-Mail' . ($nm > 1 ? 's' : '') : '')) . ' neu';
    $messages['slack'] = ['title' => $title, 'body' => implode("\n", array_map($line, array_slice($new, -4))), 'url' => './?open=nachrichten', 'tag' => 'nachrichten'];
  }
}
if (!isset($messages[$type])) { echo "Unbekannter Typ. Erlaubt: morning, evening, test, slack\n"; exit(1); }
$vapid = kg_vapid();
$subs = kg_subs_load();
$keep = [];
foreach ($subs as $s) {
  try { $code = kg_send($s, $messages[$type], $vapid); } catch (Throwable $e) { $code = 0; }
  echo date('c') . " $type -> " . parse_url($s['endpoint'], PHP_URL_HOST) . " : $code\n";
  if ($code !== 404 && $code !== 410) $keep[] = $s;   // abgelaufene Abos entfernen
}
kg_subs_save($keep);
echo count($keep) . " Gerät(e) aktiv\n";
