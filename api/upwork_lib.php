<?php

// Portfolio-Projekte aus dem Knowledge File (Links trägt Dominic in Kongrow ein)
const UW_PORTFOLIO_DEFAULT = [
  'Home care provider (local SEO)', 'Painting company (WordPress)', 'Intensive care provider (Webflow) + SEO case study',
  'Tile consulting company (WordPress)', 'Beauty studio (local SEO)', 'Home care provider (WordPress)',
  'Digital marketing agency (Framer)', 'Creative agency (Webflow)', 'Interior design company (Webflow)',
  'Adult day care provider (WordPress)', 'WordPress website with animated hero',
];
// Upwork-Job-Alerts: liest die Alert-Mails aus dem verbundenen Gmail-Postfach, speichert die Jobs und filtert sie.
// Kongrow spricht dabei nie mit Upwork selbst – es verarbeitet nur Mails im eigenen Postfach.
// Bricht nie mit kg_json ab (wird auch vom Cronjob benutzt).
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/notify_lib.php';

const UW_LABEL = 'Upwork-Jobs';

function uw_db(): PDO {
  static $done = false;
  $db = kg_db();
  if (!$done) {
    $done = true;
    $db->exec('CREATE TABLE IF NOT EXISTS upwork_jobs (
      id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, msg_id TEXT NOT NULL, job_key TEXT, url TEXT, title TEXT NOT NULL,
      kind TEXT, budget TEXT, rate_min REAL, rate_max REAL, snippet TEXT, skills TEXT, verified INTEGER, spent TEXT, country TEXT,
      received TEXT NOT NULL, status TEXT NOT NULL, reason TEXT, updated TEXT, UNIQUE(user_id, msg_id))');
    $db->exec('CREATE INDEX IF NOT EXISTS uw_status ON upwork_jobs(user_id, status, received)');
    // jeder Job nur einmal pro Nutzer (egal ob aus Alert-Mail oder manuell)
    try { $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uw_jobkey ON upwork_jobs(user_id, job_key) WHERE job_key IS NOT NULL'); } catch (Throwable $e) {}
    $cols = array_column($db->query('PRAGMA table_info(upwork_jobs)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('rating', $cols, true)) $db->exec('ALTER TABLE upwork_jobs ADD COLUMN rating TEXT');
    foreach (['draft', 'draft_answers', 'draft_notes', 'draft_ts'] as $c) if (!in_array($c, $cols, true)) $db->exec("ALTER TABLE upwork_jobs ADD COLUMN $c TEXT");
    foreach (['boosted', 'connects'] as $c) if (!in_array($c, $cols, true)) $db->exec("ALTER TABLE upwork_jobs ADD COLUMN $c INTEGER");
    if (!in_array('app_url', $cols, true)) $db->exec('ALTER TABLE upwork_jobs ADD COLUMN app_url TEXT');
    // Upwork-Drafter (Server): Ergebnis der Prüfung und Aufträge aus der App
    foreach (['ai_state', 'ai_reason', 'ai_needs', 'ai_details', 'ai_ts', 'ai_req', 'ai_req_text', 'ai_req_ts', 'ai_arrived'] as $c) if (!in_array($c, $cols, true)) $db->exec("ALTER TABLE upwork_jobs ADD COLUMN $c TEXT");   // Original-Link aus der Mail (öffnet auf dem iPhone die Upwork-App)
    $db->exec('CREATE TABLE IF NOT EXISTS upwork_deleted (user_id INTEGER NOT NULL, job_key TEXT NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY(user_id, job_key))');
    // Altlast aus dem ersten Parser: Links im Titel („Titel...: https://…“) entfernen
    foreach ($db->query("SELECT id, title FROM upwork_jobs WHERE title LIKE '%http%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
      $t = trim((string)preg_replace(['#\s*:?\s*<?https?://\S*>?#i', '/\s*:\s*$/'], ['', ''], $r['title']));
      if ($t !== '' && $t !== $r['title']) $db->prepare('UPDATE upwork_jobs SET title=? WHERE id=?')->execute([$t, $r['id']]);
    }
    // Bewerbungs-Log fürs Google Sheet (bleibt dauerhaft, auch wenn der Job aus der Liste gelöscht wird)
    $db->exec('CREATE TABLE IF NOT EXISTS upwork_applied (user_id INTEGER NOT NULL, job_key TEXT NOT NULL, url TEXT, title TEXT, budget TEXT, country TEXT, source TEXT, applied_at TEXT NOT NULL, PRIMARY KEY(user_id, job_key))');
    $ac = array_column($db->query('PRAGMA table_info(upwork_applied)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('sheet_row', $ac, true)) $db->exec('ALTER TABLE upwork_applied ADD COLUMN sheet_row INTEGER');
    $db->exec('CREATE TABLE IF NOT EXISTS upwork_seen (user_id INTEGER NOT NULL, msg_id TEXT NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY(user_id, msg_id))');
    // Reparatur: Jobs aus dem neuen Mail-Layout mit kaputtem Titel (z. B. nur „)“) entfernen und ihre Mail
    // als ungelesen fürs Einlesen markieren, damit sie beim nächsten Abruf mit dem verbesserten Parser neu kommen
    $bad = $db->query("SELECT id, user_id, msg_id, title, url, received FROM upwork_jobs WHERE status IN ('neu','gefiltert','gemerkt') AND (draft IS NULL OR draft = '')")->fetchAll(PDO::FETCH_ASSOC);
    $relinked = [];
    foreach ($bad as $r) {
      $badTitle = !uw_has_words((string)$r['title']) || preg_match('/^\s*(more|read more|see more)\s*$/i', (string)$r['title']);
      // Jobs aus dem neuen Layout ohne Link (Tracking-Links wurden noch nicht aufgelöst): einmalig neu einlesen
      $noLink = (string)$r['url'] === '' && !str_starts_with((string)$r['msg_id'], 'manual:') && strtotime((string)$r['received']) > time() - 3 * 86400;
      if ($noLink && !$badTitle) {
        $u = (int)$r['user_id']; if (!isset($relinked[$u])) $relinked[$u] = kg_get($u, 'uw_relinked', []) ?: [];
        if (in_array($r['msg_id'], $relinked[$u], true)) continue;
        $relinked[$u][] = $r['msg_id'];
      } elseif (!$badTitle) continue;
      $db->prepare('DELETE FROM upwork_jobs WHERE id=?')->execute([$r['id']]);
      $db->prepare('DELETE FROM upwork_seen WHERE user_id=? AND msg_id=?')->execute([$r['user_id'], explode('#', (string)$r['msg_id'])[0]]);
    }
    foreach ($relinked as $u => $list) kg_set($u, 'uw_relinked', array_slice($list, -300));
    // App-Links (Original-Link aus der Mail) für Jobs der letzten 3 Tage nachtragen: Mail einmal erneut lesen, Job bleibt wie er ist
    $miss = $db->query("SELECT user_id, msg_id FROM upwork_jobs WHERE (app_url IS NULL OR app_url='') AND msg_id NOT LIKE 'manual:%'")->fetchAll(PDO::FETCH_ASSOC);
    $done = [];
    foreach ($miss as $r) {
      $u = (int)$r['user_id']; $base = explode('#', (string)$r['msg_id'])[0];
      if (!isset($done[$u])) $done[$u] = kg_get($u, 'uw_applinked', []) ?: [];
      if (in_array($base, $done[$u], true)) continue;
      $done[$u][] = $base;
      $db->prepare('DELETE FROM upwork_seen WHERE user_id=? AND msg_id=?')->execute([$u, $base]);
    }
    foreach ($done as $u => $list) kg_set($u, 'uw_applinked', array_slice($list, -500));
  }
  return $db;
}

function uw_settings(int $uid): array {
  $s = kg_get($uid, 'upwork_filter', []);
  return [
    'exclude' => array_values(array_filter(array_map('trim', (array)($s['exclude'] ?? [])), 'strlen')),
    'only_verified' => !empty($s['only_verified']),
    'min_rate' => max(0, (float)($s['min_rate'] ?? 0)),
    'archive' => array_key_exists('archive', $s) ? !empty($s['archive']) : true,
  ];
}

/* ---------- Mail auslesen ---------- */
function uw_lines(string $text): array {
  $text = str_replace(["\r\n", "\r", "\xC2\xA0"], ["\n", "\n", ' '], $text);
  $out = [];
  foreach (explode("\n", $text) as $l) { $l = trim(preg_replace('/\s+/u', ' ', $l)); if ($l !== '') $out[] = $l; }
  return $out;
}
function uw_parts(string $line): array { return array_values(array_filter(array_map('trim', preg_split('/\s+[•·|]\s+/u', $line)), 'strlen')); }
function uw_money(string $s): ?float { $s = str_replace(',', '', $s); if (!preg_match('/([\d.]+)\s*([kKmM])?/', $s, $m)) return null; $v = (float)$m[1]; if (!empty($m[2])) $v *= strtolower($m[2]) === 'k' ? 1000 : 1000000; return $v; }

// Bereinigt eine Zeile: Links raus, Reste wie „Titel: “ oder „<>“ entfernen
function uw_clean_line(string $l): string {
  $l = preg_replace('#<?\(?\[?https?://\S+\]?\)?>?#i', ' ', $l);
  $l = preg_replace('/\s*[:\-–]\s*$/u', '', trim(preg_replace('/\s+/u', ' ', $l)));
  return trim($l);
}
// Titel säubern: offene Klammer am Ende ("Titel ("), lose Klammern, Doppelpunkt
function uw_trim_title(string $t): string {
  $t = trim(preg_replace('/\s*[(\[{]\s*[)\]}]\s*/u', ' ', $t));
  $t = preg_replace(['/\s*[(\[{:\-–]\s*$/u', '/^\s*[)\]}:\-–]\s*/u'], '', $t);
  if (substr_count($t, '(') < substr_count($t, ')')) $t = preg_replace('/\s*\)\s*$/u', '', $t);
  return trim($t);
}
// sinnvolle Zeile = mindestens 3 Buchstaben
function uw_has_words(string $l): bool { return (bool)preg_match('/\p{L}.*\p{L}.*\p{L}/u', $l); }
function uw_noise(string $l): bool {
  return $l === '' || preg_match('/^[-=_*·•.\s]+$/u', $l) || preg_match('/do not apply via email|only upwork applications will be accepted/i', $l);
}
function uw_stop(string $l): bool { return (bool)preg_match('/^(view job|see (all|more) jobs|you received this|you are receiving|unsubscribe|manage your|this email was sent|©)/i', $l); }
const UW_HEAD = '/^(posted|new job alert|new jobs?|jobs? (you might like|matching)|hi |hello |this job was just posted|these jobs|view job|skills?$|recommended)/i';

// Neues Alert-Layout (ab Nov. 2026): Titel, darunter „( Link )“, Beschreibung, „more ( Link )“, „Fixed / price: / $500“ bzw. „Hourly: / $10-$100“,
// „• Dauer“, „Payment verified / • 5.0 / • $227 / spent / • Land“, Skills mit je einem Link, „Posted …“, „View job details ( Link )“.
// Wird hier in das bisherige Zeilenformat übersetzt, damit der normale Parser es versteht. Liefert null, wenn es nicht dieses Layout ist.
// Tracking-Link aus der Mail (link.t.upwork.com/…) auflösen, bis die echte Job-Adresse mit ~0… kommt
function uw_resolve_link(string $url): string {
  static $cache = [];
  if (preg_match('/~0[0-9a-z]{10,}/i', $url)) return $url;
  if (isset($cache[$url])) return $cache[$url];
  $u = $url;
  for ($hop = 0; $hop < 5; $hop++) {
    if (!preg_match('#^https://([a-z0-9-]+\.)*upwork\.com/#i', $u)) break;   // nur Upwork-Adressen aufrufen
    $ch = curl_init($u);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 8,
      CURLOPT_RANGE => '0-2048', CURLOPT_USERAGENT => 'Mozilla/5.0 (Kongrow)']);
    $res = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL); curl_close($ch);
    if ($loc === '' && preg_match('/~0[0-9a-z]{10,}/i', $res, $m)) { $GLOBALS['uw_app_links'][strtolower($m[0])] = $url; return $cache[$url] = 'https://www.upwork.com/jobs/' . $m[0]; }   // Zwischenseite mit Job-ID im Inhalt
    if ($code < 300 || $code >= 400 || $loc === '') break;
    $u = $loc;
    if (preg_match('/~0[0-9a-z]{10,}/i', $u, $m)) { $GLOBALS['uw_app_links'][strtolower($m[0])] = $url; return $cache[$url] = $u; }
  }
  return $cache[$url] = '';
}
function uw_v2_normalize(string $text): ?string {
  if (!preg_match('/view job details/i', $text) || !preg_match('/proposal when you.{0,3}re ready/iu', $text)) return null;
  $t = preg_replace('/[\x{034F}\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  $t = preg_replace('/\(\s*(https?:\/\/[^\s)]+)\s*\)/u', ' [[URL:$1]] ', $t);   // „( Link )“ auch über Zeilen hinweg
  $L = [];
  foreach (preg_split('/\R/u', $t) as $l) {
    $l = trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)); if ($l === '') continue;
    // Zeile nur mit Link gehört zur Zeile davor (z. B. Skill-Name, dann „( Link )“)
    if ($L && preg_match('/^(\[\[URL:[^\]]+\]\]\s*)+$/', $l)) { $L[count($L) - 1] .= ' ' . $l; continue; }
    $L[] = $l;
  }
  $urlOf = fn($l) => preg_match('/\[\[URL:([^\]]+)\]\]/', $l, $m) ? $m[1] : '';
  $strip = fn($l) => trim(preg_replace('/\s*\[\[URL:[^\]]+\]\]\s*/', ' ', $l));
  $out = []; $i = 0; $n = count($L);
  // Start: nach „… submit a proposal when you’re ready.“
  while ($i < $n && !preg_match('/proposal when you.{0,3}re ready/iu', $L[$i])) $i++;
  $i++;
  while ($i < $n) {
    // Block bis „View job details“
    $blk = []; while ($i < $n && !preg_match('/^view job details/i', $L[$i])) { $blk[] = $L[$i]; $i++; }
    $viewUrl = $i < $n ? $urlOf($L[$i]) : ''; $i++;
    if (!$blk || !preg_grep('/^(fixed|hourly)\b/i', $blk)) continue;   // z. B. Fußzeile
    $k = 0; $m = count($blk);
    // Titel (kann über mehrere Zeilen gehen, bis zum ersten Link)
    $title = []; $jobUrl = '';
    while ($k < $m) { $u = $urlOf($blk[$k]); $s0 = $strip($blk[$k]); if ($s0 !== '') $title[] = $s0; $k++; if ($u !== '') { $jobUrl = $u; break; } if (count($title) > 3) break; }
    // Beschreibung bis „more“ bzw. bis zum Budget
    $desc = [];
    while ($k < $m && !preg_match('/^(fixed|hourly)\b/i', $blk[$k])) {
      $s0 = $strip($blk[$k]); $k++;
      if (preg_match('/^more$/i', $s0) || $s0 === '') continue;
      $desc[] = $s0;
    }
    // Budget
    $budget = ''; $kind = '';
    if ($k < $m && preg_match('/^fixed/i', $blk[$k])) {
      $kind = 'Fixed-price'; $tail = preg_replace('/^fixed[\s-]*(price)?:?\s*/i', '', $blk[$k]); $k++;
      if ($tail === '' && $k < $m && preg_match('/^price:?\s*(.*)$/i', $blk[$k], $pm)) { $tail = trim($pm[1]); $k++; }
      if ($tail === '' && $k < $m && preg_match('/^\$/', $blk[$k])) { $tail = $blk[$k]; $k++; }
      $budget = $tail;
    } elseif ($k < $m && preg_match('/^hourly/i', $blk[$k])) {
      $kind = 'Hourly'; $tail = trim(preg_replace('/^hourly:?\s*/i', '', $blk[$k])); $k++;
      if ($tail === '' && $k < $m && preg_match('/^\$/', $blk[$k])) { $tail = $blk[$k]; $k++; }
      $budget = $tail;
    }
    $extra = []; while ($k < $m && preg_match('/^•/u', $blk[$k])) { $extra[] = trim(ltrim($blk[$k], "• ")); $k++; }
    // Kunde: „Payment verified“ + „• 5.0“ + „• $227“ + „spent“ + „• Land“
    $client = [];
    if ($k < $m && preg_match('/^payment/i', $blk[$k])) {
      $client[] = $blk[$k]; $k++;
      while ($k < $m && $urlOf($blk[$k]) === '' && !preg_match('/^posted/i', $blk[$k])) {
        $s0 = trim(ltrim($blk[$k], "• "));
        if (preg_match('/^spent$/i', $s0) && $client) $client[count($client) - 1] .= ' spent';
        elseif (preg_match('/^\d(\.\d)?$/', $s0)) $client[] = $s0 . ' stars';
        else $client[] = $s0;
        $k++;
      }
    }
    // Skills: Zeilen mit Link
    $skills = [];
    while ($k < $m && !preg_match('/^posted/i', $blk[$k])) { if ($urlOf($blk[$k]) !== '') { $s0 = $strip($blk[$k]); if ($s0 !== '') $skills[] = $s0; } $k++; }
    $url = $jobUrl !== '' && preg_match('/~0[0-9a-z]{10,}/i', $jobUrl) ? $jobUrl : (preg_match('/~0[0-9a-z]{10,}/i', $viewUrl) ? $viewUrl : '');
    if ($url === '') foreach ([$jobUrl, $viewUrl] as $cand) { if ($cand !== '' && ($r = uw_resolve_link($cand)) !== '') { $url = $r; if (preg_match('/~0[0-9a-z]{10,}/i', $r, $km)) $GLOBALS['uw_app_links'][strtolower($km[0])] = $cand; break; } }
    $out[] = implode(' ', $title);
    if ($kind !== '') $out[] = $kind . ($kind === 'Hourly' ? ': ' : ': ') . $budget . ($extra ? ' • Est. time: ' . implode(' • ', $extra) : '');
    if ($desc) $out[] = preg_replace('/^(project )?(description|overview|summary):?\s+/i', '', implode(' ', $desc));
    if ($skills) $out[] = 'Skills: ' . implode(' • ', $skills);
    if ($client) $out[] = implode(' • ', $client);
    if ($url !== '') $out[] = 'View job: ' . $url;
    $out[] = '';
  }
  return $out ? "New job alert\n\n" . implode("\n", $out) : null;
}

// Liefert alle Jobs einer Alert-Mail (Upwork schickt teils mehrere in einer Mail)
function uw_parse_all(string $text, string $html = '', string $subject = ''): array {
  if (($v2 = uw_v2_normalize($text)) !== null) $text = $v2;
  // Links aus Text und HTML sammeln, bevor sie entfernt werden
  $links = [];
  if (preg_match_all('#https?://[^\s<>"\'\)\]]+#i', $text, $m)) foreach ($m[0] as $u) $links[] = $u;
  if ($html !== '' && preg_match_all('#href=["\']([^"\']+)["\']#i', $html, $m)) foreach ($m[1] as $u) $links[] = html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $jobLinks = [];
  foreach ($links as $u) if (preg_match('/(~0[0-9a-z]{10,})/i', $u, $k) && preg_match('#upwork\.com/#i', $u)) {
    $key = $k[1]; $clean = 'https://www.upwork.com/jobs/' . $key;
    if (!isset($jobLinks[$key])) $jobLinks[$key] = $clean;
  }
  // Zeilen bereinigen
  $L = [];
  foreach (uw_lines($text) as $l) {
    $c = uw_clean_line($l);
    // Reste vom entfernten Link: eine Zeile nur aus Klammern/Satzzeichen gehört zur vorigen Zeile
    if ($c !== '' && !preg_match('/[\p{L}\p{N}]/u', $c)) { if ($L) $L[count($L) - 1] = uw_trim_title($L[count($L) - 1] . $c); continue; }
    // neues Upwork-Layout: „Fixed“ / „Hourly“ in einer Zeile, „price“ / „rate“ in der nächsten
    if ($L && preg_match('/^(price|rate|-?price:?|-?rate:?)\b/i', $c) && preg_match('/^(Hourly|Fixed)[- ]?$/i', $L[count($L) - 1])) { $L[count($L) - 1] = rtrim($L[count($L) - 1], ' -') . ' ' . $c; continue; }
    if (!uw_noise($c)) $L[] = $c;
  }
  $budgetIdx = [];
  foreach ($L as $i => $l) if (preg_match('/^(Hourly|Fixed[- ]?price|Fixed)\b/i', $l)) $budgetIdx[] = $i;
  if (!$budgetIdx) return [];
  // Titel-Position je Job
  $titleIdx = [];
  foreach ($budgetIdx as $n => $b) {
    $t = null; $min = $n ? $budgetIdx[$n - 1] + 1 : 0;
    for ($i = $b - 1; $i >= $min; $i--) { if (preg_match(UW_HEAD, $L[$i]) || preg_match('/payment (un)?verified|\bspent\b|matches your saved search|take a look and submit/i', $L[$i]) || !uw_has_words($L[$i])) continue; $t = $i; break; }
    $titleIdx[$n] = $t;
  }
  $keys = array_keys($jobLinks); $out = [];
  foreach ($budgetIdx as $n => $b) {
    $title = $titleIdx[$n] !== null ? uw_trim_title($L[$titleIdx[$n]]) : '';
    $subj = uw_trim_title(trim(preg_replace('/^(new job( alert)?|job alert)\s*[:\-–]\s*/i', '', $subject)));
    if (!uw_has_words($title) && count($budgetIdx) === 1) $title = $subj;
    if (!uw_has_words($title)) continue;
    if ($title === '') continue;
    $end = isset($budgetIdx[$n + 1]) ? ($titleIdx[$n + 1] ?? $budgetIdx[$n + 1]) : count($L);
    for ($i = $b + 1; $i < $end; $i++) if (uw_stop($L[$i])) { $end = $i; break; }
    $seg = array_slice($L, $b + 1, max(0, $end - $b - 1));
    // Budget
    $line = $L[$b];
    if (count(uw_parts($line)) < 2 && isset($seg[0]) && preg_match('/^(\$|budget|est|\d+\s*(to|-)\s*\d+\s*(months?|weeks?))/i', $seg[0])) $line .= ' • ' . array_shift($seg);
    $bp = uw_parts($line);
    $kind = stripos($bp[0], 'hour') !== false ? 'Stundensatz' : 'Festpreis';
    // „Hourly: $20.00 - $38.00“ – Betrag steht direkt hinter dem Doppelpunkt
    $first = preg_match('/^[^:]+:\s*(.+)$/', $bp[0], $fm) ? [trim($fm[1])] : [];
    $parts = array_values(array_filter(array_merge($first, array_slice($bp, 1)), fn($p) => !preg_match('/^posted\b/i', $p)));
    $parts = array_map(fn($p) => preg_replace(['/^est\.? ?time:?\s*/i', '/^est\.? ?budget:?\s*/i', '/^budget:?\s*/i'], ['Dauer ', '', ''], $p), $parts);
    $budget = trim(implode(' · ', $parts));
    $rmin = $rmax = null;
    if (preg_match_all('/\$\s?([\d,]+(?:\.\d+)?\s*[kK]?)/', $line, $mm)) { $vals = array_map('uw_money', $mm[1]); $rmin = $vals[0]; $rmax = $vals[count($vals) - 1]; }
    // Kundenzeile(n)
    $verified = null; $spent = ''; $country = ''; $rating = ''; $c = null;
    foreach ($seg as $i => $l) if (preg_match('/payment (un)?verified|\bspent\b/i', $l)) { $c = $i; break; }
    $body = $c === null ? $seg : array_slice($seg, 0, $c);
    if ($c !== null) {
      $cl = $seg[$c];
      for ($i = $c + 1; $i < min(count($seg), $c + 3); $i++) {
        if (preg_match('/spent|verified|^\$|^[A-Z][A-Za-z .\'-]{2,30}$/', $seg[$i]) && !preg_match('/\b(skills?|more)\b/i', $seg[$i])) $cl .= ' • ' . $seg[$i]; else break;
      }
      $verified = preg_match('/payment unverified/i', $cl) ? 0 : (preg_match('/payment verified/i', $cl) ? 1 : null);
      if (preg_match('/(\$\s?[\d.,]+\s*[kKmM]?\+?)\s*spent/i', $cl, $mm)) $spent = str_replace(' ', '', $mm[1]);
      if (preg_match('/([0-5](?:\.\d+)?)\s*stars?/i', $cl, $mm)) $rating = $mm[1];
      foreach (array_reverse(uw_parts($cl)) as $p) { $p = trim(rtrim($p, "-–— \t")); if ($p !== '' && !preg_match('/verified|spent|\$|\d/i', $p) && mb_strlen($p) <= 40) { $country = $p; break; } }
    }
    // Beschreibung und Skills
    $tnorm = mb_strtolower(rtrim(preg_replace('/(…|\.\.\.)$/u', '', $title)));
    $desc = []; $skills = []; $inSkills = false; $cut = false;
    foreach ($body as $l) {
      if (preg_match('/^skills?\s*:?\s*(.*)$/i', $l, $sm)) { $inSkills = true; if ($sm[1] !== '') $skills[] = $sm[1]; continue; }
      if ($inSkills || $cut) { $skills[] = $l; continue; }
      // wiederholten (vollständigen) Titel als Titel übernehmen statt in die Beschreibung
      if ($tnorm !== '' && str_starts_with(mb_strtolower($l), $tnorm) && mb_strlen($l) <= 160 && !preg_match('/(…|\.\.\.)\s*more$/u', $l)) { if (preg_match("/(…|\\.\\.\\.)$/u", $title)) $title = $l; continue; }
      $desc[] = $l;
      if (preg_match('/(…|\.\.\.)\s*more$/u', $l)) $cut = true;
    }
    if (!$cut && count($desc) > 1 && !$inSkills) { $skills = array_merge(array_slice($desc, 1), $skills); $desc = [$desc[0]]; }
    $snippet = trim(preg_replace('/\s*(…|\.\.\.)\s*more$/u', '…', implode(' ', $desc)));
    if (mb_strlen($snippet) > 320) $snippet = mb_substr($snippet, 0, 317) . '…';
    $sk = [];
    foreach ($skills as $s) foreach (uw_parts($s) as $p) { $p = trim($p, " ·•:"); if ($p !== '' && mb_strlen($p) <= 40 && !preg_match('/^\+?\d+ more$/i', $p)) $sk[] = $p; }
    $sk = array_slice(array_values(array_unique($sk)), 0, 8);
    $key = $keys[count($budgetIdx) === count($keys) ? $n : (count($budgetIdx) === 1 ? 0 : -1)] ?? null;
    $out[] = ['title' => $title, 'kind' => $kind, 'budget' => $budget, 'rate_min' => $rmin, 'rate_max' => $rmax, 'snippet' => $snippet,
      'skills' => implode(' · ', $sk), 'verified' => $verified, 'spent' => $spent, 'country' => $country, 'rating' => $rating, 'url' => $key ? $jobLinks[$key] : '', 'job_key' => $key, 'app_url' => $key ? ($GLOBALS['uw_app_links'][strtolower($key)] ?? '') : ''];
  }
  return $out;
}
function uw_parse(string $text, string $html = '', string $subject = ''): ?array { return uw_parse_all($text, $html, $subject)[0] ?? null; }

/* ---------- Filter ---------- */
// Grund für das Aussortieren oder null
function uw_filter_reason(array $j, array $s): ?string {
  $hay = ' ' . $j['title'] . ' ' . ($j['snippet'] ?? '') . ' ' . ($j['skills'] ?? '') . ' ';
  foreach ($s['exclude'] as $w) {
    if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/iu', $hay)) return 'Ausschlusswort „' . $w . '“';
  }
  if ($s['only_verified'] && (int)($j['verified'] ?? -1) === 0) return 'Zahlung nicht verifiziert';
  if ($s['min_rate'] > 0 && ($j['kind'] ?? '') === 'Stundensatz' && $j['rate_max'] !== null && (float)$j['rate_max'] < $s['min_rate']) return 'Stundensatz unter ' . rtrim(rtrim(number_format($s['min_rate'], 2, '.', ''), '0'), '.') . ' $';
  return null;
}
// Filter neu auf offene Jobs anwenden (nach Änderung der Einstellungen)
function uw_refilter(int $uid): void {
  $s = uw_settings($uid); $db = uw_db();
  $st = $db->prepare("SELECT * FROM upwork_jobs WHERE user_id=? AND status IN ('neu','gefiltert')"); $st->execute([$uid]);
  $up = $db->prepare('UPDATE upwork_jobs SET status=?, reason=? WHERE id=?');
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) { $r = uw_filter_reason($j, $s); $up->execute([$r ? 'gefiltert' : 'neu', $r, $j['id']]); }
}

/* ---------- Gmail ---------- */
function uw_b64(string $s): string { return base64_decode(strtr($s, '-_', '+/')); }
function uw_bodies(array $payload): array {
  $plain = ''; $html = '';
  $walk = function ($p) use (&$walk, &$plain, &$html) {
    $mt = $p['mimeType'] ?? '';
    if (!empty($p['body']['data']) && ($p['filename'] ?? '') === '') {
      if ($mt === 'text/plain' && $plain === '') $plain = uw_b64($p['body']['data']);
      if ($mt === 'text/html' && $html === '') $html = uw_b64($p['body']['data']);
    }
    foreach ($p['parts'] ?? [] as $c) $walk($c);
  };
  $walk($payload);
  return [$plain, $html];
}
function uw_label_id(int $uid, string $at): ?string {
  $c = kg_get($uid, 'upwork_label'); if (!empty($c['id'])) return $c['id'];
  $r = kg_http('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/labels', ['Authorization: Bearer ' . $at]);
  foreach (($r['json']['labels'] ?? []) as $l) if (strcasecmp($l['name'] ?? '', UW_LABEL) === 0) { kg_set($uid, 'upwork_label', ['id' => $l['id']]); return $l['id']; }
  $r = kg_http('POST', 'https://gmail.googleapis.com/gmail/v1/users/me/labels', ['Authorization: Bearer ' . $at, 'Content-Type: application/json'],
    json_encode(['name' => UW_LABEL, 'labelListVisibility' => 'labelShow', 'messageListVisibility' => 'show']));
  if (!empty($r['json']['id'])) { kg_set($uid, 'upwork_label', ['id' => $r['json']['id']]); return $r['json']['id']; }
  return null;
}

// Neue Alert-Mails verarbeiten. Liefert ['new' => [Jobs, die durch den Filter kamen], 'filtered' => n, 'error' => ?string]
function uw_log(int $uid, string $line): void {
  $l = kg_get($uid, 'upwork_log', []); $l[] = date('d.m. H:i:s') . ' ' . $line; kg_set($uid, 'upwork_log', array_slice($l, -40));
}
// $deep = true (manuell „Jetzt prüfen“): auch schon gesehene Alert-Mails erneut auslesen und fehlende Jobs nachtragen
function uw_fetch_new(int $uid, bool $deep = false): array {
  $res = ['new' => [], 'filtered' => 0, 'error' => null];
  $at = n_google_token($uid);
  if ($at === '') { $res['error'] = 'Google ist nicht verbunden.'; uw_note($uid, $res); return $res; }
  $db = uw_db(); $s = uw_settings($uid); $auth = ['Authorization: Bearer ' . $at];
  // Neuer Parser: offene Jobs einmalig neu einlesen
  if ((int)(kg_get($uid, 'upwork_pv', 0)) < 2) {
    $db->prepare("DELETE FROM upwork_jobs WHERE user_id=? AND status IN ('neu','gefiltert')")->execute([$uid]);
    $db->prepare('DELETE FROM upwork_seen WHERE user_id=?')->execute([$uid]);
    kg_set($uid, 'upwork_pv', 2);
    $quiet = true;   // neu eingelesene alte Jobs nicht noch einmal per Push melden
  }
  $r = kg_http('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/messages?' . http_build_query(['maxResults' => 25, 'q' => 'from:upwork.com newer_than:2d -in:trash']), $auth);
  if (($r['code'] ?? 0) >= 400 || ($r['code'] ?? 0) === 0) { $res['error'] = 'Gmail: ' . (($r['json']['error']['message'] ?? '') ?: ('Fehler ' . $r['code'])); uw_note($uid, $res); return $res; }
  $ids = array_map(fn($m) => $m['id'], $r['json']['messages'] ?? []);
  if ($ids && !$deep) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT msg_id FROM upwork_seen WHERE user_id=? AND msg_id IN ($in)"); $st->execute(array_merge([$uid], $ids));
    $ids = array_values(array_diff($ids, $st->fetchAll(PDO::FETCH_COLUMN)));
  }
  if (!$ids) { uw_cleanup($uid); uw_note($uid, $res); return $res; }
  $urls = []; foreach (array_slice($ids, 0, 15) as $id) $urls[$id] = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/' . $id . '?format=full';
  $seen = $db->prepare('INSERT OR IGNORE INTO upwork_seen(user_id,msg_id,ts) VALUES(?,?,?)');
  $ins = $db->prepare('INSERT OR IGNORE INTO upwork_jobs(user_id,msg_id,job_key,url,title,kind,budget,rate_min,rate_max,snippet,skills,verified,spent,country,rating,received,status,reason,updated,app_url)
    VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
  $label = null; $labelTried = false;
  foreach (kg_http_multi($urls, $auth) as $id => $m) {
    if (!$m || empty($m['id'])) continue;   // bei Fehler nächstes Mal erneut versuchen
    $seen->execute([$uid, $id, time()]);
    $h = []; foreach ($m['payload']['headers'] ?? [] as $x) $h[strtolower($x['name'])] = $x['value'];
    [$plain, $html] = uw_bodies($m['payload'] ?? []);
    $text = $plain !== '' ? $plain : kg_html_to_text(preg_replace(['#</(td|th)>#i', '#</(span|a|b|strong)>#i'], ['$0' . "\n", '$0 '], $html));
    if (!preg_match('/job alert|matches your alert|view job details/i', $text)) continue;   // andere Upwork-Mails bleiben unangetastet
    kg_set($uid, 'uw_alert_seen', time());   // für den Selbsttest
    $jobs = uw_parse_all($text, $html, (string)($h['subject'] ?? ''));
    if (!$jobs) { uw_log($uid, 'Alert-Mail ohne erkannten Job: ' . mb_substr((string)($h['subject'] ?? ''), 0, 60)); continue; }
    kg_set($uid, 'uw_alert_parsed', time());
    $received = gmdate('c', (int)(($m['internalDate'] ?? 0) / 1000) ?: time());
    foreach ($jobs as $n => $j) {
      // gleicher Job schon aus einer anderen Mail da?
      if ($j['job_key']) {
        $d = $db->prepare('SELECT 1 FROM upwork_jobs WHERE user_id=? AND job_key=? UNION SELECT 1 FROM upwork_deleted WHERE user_id=? AND job_key=?'); $d->execute([$uid, $j['job_key'], $uid, $j['job_key']]);
        if ($d->fetchColumn()) {   // schon da oder von dir gelöscht: höchstens den App-Link nachtragen
          if (!empty($j['app_url'])) $db->prepare("UPDATE upwork_jobs SET app_url=? WHERE user_id=? AND job_key=? AND (app_url IS NULL OR app_url='')")->execute([$j['app_url'], $uid, $j['job_key']]);
          // vom Server-Drafter zuerst angelegt: Details aus der Mail nachtragen
          $db->prepare("UPDATE upwork_jobs SET msg_id=?, kind=?, budget=?, rate_min=?, rate_max=?, snippet=?, skills=?, verified=?, spent=?, country=?, rating=?, url=COALESCE(NULLIF(url,''), ?) WHERE user_id=? AND job_key=? AND msg_id LIKE 'manual:drafter:%'")
            ->execute([$n ? $id . '#' . $n : $id, $j['kind'], $j['budget'], $j['rate_min'], $j['rate_max'], $j['snippet'], $j['skills'], $j['verified'], $j['spent'], $j['country'], $j['rating'] ?? '', $j['url'], $uid, $j['job_key']]);
          continue;
        }
      } elseif ($deep) { $d = $db->prepare('SELECT 1 FROM upwork_jobs WHERE user_id=? AND msg_id=?'); $d->execute([$uid, $n ? $id . '#' . $n : $id]); if ($d->fetchColumn()) continue; }
      $reason = uw_filter_reason($j, $s);
      $ins->execute([$uid, $n ? $id . '#' . $n : $id, $j['job_key'], $j['url'], $j['title'], $j['kind'], $j['budget'], $j['rate_min'], $j['rate_max'], $j['snippet'], $j['skills'],
        $j['verified'], $j['spent'], $j['country'], $j['rating'] ?? '', $received, $reason ? 'gefiltert' : 'neu', $reason, gmdate('c'), $j['app_url'] ?? '']);
      if ($ins->rowCount() < 1) continue;
      $j['id'] = (int)$db->lastInsertId();
      if ($reason) $res['filtered']++; else $res['new'][] = $j;
      uw_log($uid, ($deep ? 'nachgetragen: ' : 'neu: ') . mb_substr($j['title'], 0, 60) . ($reason ? ' (aussortiert: ' . $reason . ')' : ''));
    }
    // Mail als gelesen markieren und (falls eingestellt) aus dem Posteingang in das Label „Upwork-Jobs“ verschieben
    $mod = ['removeLabelIds' => ['UNREAD']];
    if ($s['archive']) {
      if (!$labelTried) { $labelTried = true; $label = uw_label_id($uid, $at); }
      $mod['removeLabelIds'][] = 'INBOX';
      if ($label) $mod['addLabelIds'] = [$label];
    }
    kg_http('POST', 'https://gmail.googleapis.com/gmail/v1/users/me/messages/' . $id . '/modify', array_merge($auth, ['Content-Type: application/json']), json_encode($mod));
  }
  uw_cleanup($uid);
  if (!empty($quiet)) $res['new'] = [];
  uw_note($uid, $res);
  return $res;
}
function uw_note(int $uid, array $res): void {
  if ($res['error']) uw_log($uid, 'Fehler: ' . $res['error']);
  kg_set($uid, 'upwork_last', ['ts' => time(), 'new' => count($res['new']), 'filtered' => $res['filtered'], 'error' => $res['error']]);
}
// Datensparsam: nicht beworbene Jobs nach 14 Tagen löschen, beworbene nach 120 Tagen
function uw_cleanup(int $uid): void {
  $db = uw_db();
  // „In Arbeit“ (Entwurf oder Drafter-Ergebnis, nicht beworben): nach 3 Tagen entfernen, außer ein Auftrag an den Drafter läuft gerade
  $db->prepare("DELETE FROM upwork_jobs WHERE user_id=? AND status IN ('neu','gemerkt') AND received < ? AND ((draft IS NOT NULL AND draft<>'') OR (ai_state IS NOT NULL AND ai_state NOT IN ('','skip'))) AND (ai_req IS NULL OR ai_req='')")->execute([$uid, gmdate('c', time() - 3 * 86400)]);
  // Unbearbeitete Jobs (Neu/Aus, ohne Entwurf, ohne Drafter-Ergebnis außer „übersprungen“, kein laufender Auftrag) nach 2 Tagen entfernen
  $db->prepare("DELETE FROM upwork_jobs WHERE user_id=? AND status IN ('neu','gefiltert','uebersprungen') AND received < ? AND (draft IS NULL OR draft='') AND (ai_state IS NULL OR ai_state IN ('','skip')) AND (ai_req IS NULL OR ai_req='')")->execute([$uid, gmdate('c', time() - 2 * 86400)]);
  $db->prepare("DELETE FROM upwork_jobs WHERE user_id=? AND status NOT IN ('beworben','gemerkt') AND received < ?")->execute([$uid, gmdate('c', time() - 14 * 86400)]);
  $db->prepare("DELETE FROM upwork_jobs WHERE user_id=? AND status='gemerkt' AND received < ?")->execute([$uid, gmdate('c', time() - 45 * 86400)]);
  $db->prepare("DELETE FROM upwork_jobs WHERE user_id=? AND received < ?")->execute([$uid, gmdate('c', time() - 120 * 86400)]);
  $db->prepare('DELETE FROM upwork_seen WHERE user_id=? AND ts < ?')->execute([$uid, time() - 7 * 86400]);
  $db->prepare('DELETE FROM upwork_deleted WHERE user_id=? AND ts < ?')->execute([$uid, time() - 30 * 86400]);
}

// Push-Nachrichten für neue Jobs
function uw_push_messages(array $jobs): array {
  $line = fn($j) => trim(implode(' · ', array_filter([($j['kind'] === 'Stundensatz' ? 'Std. ' : '') . $j['budget'], $j['country'], $j['spent'] ? $j['spent'] . ' ausgegeben' : ''])));
  if (count($jobs) <= 3) return array_map(fn($j) => ['title' => '💼 ' . $j['title'], 'body' => $line($j) ?: 'Neuer Upwork-Job', 'url' => './?open=upwork&job=' . $j['id'], 'tag' => 'upwork-' . $j['id']], $jobs);
  return [['title' => '💼 ' . count($jobs) . ' neue Upwork-Jobs', 'body' => implode("\n", array_map(fn($j) => $j['title'], array_slice($jobs, 0, 4))), 'url' => './?open=upwork', 'tag' => 'upwork']];
}

/* ---------- Screening-Antworten: als JSON-Liste [{question, answer}] gespeichert ---------- */
// Alte Freitext-Fassung („Frage“ / darunter Antwort, Leerzeile dazwischen) in Paare zerlegen
function uw_answers_list(string $stored): array {
  $stored = trim($stored); if ($stored === '') return [];
  $j = json_decode($stored, true);
  if (is_array($j)) return array_values(array_filter(array_map(fn($x) => ['question' => trim((string)($x['question'] ?? '')), 'answer' => (string)($x['answer'] ?? '')], $j), fn($x) => $x['question'] !== '' || trim($x['answer']) !== ''));
  $out = [];
  foreach (preg_split('/\n\s*\n/', str_replace("\r", '', $stored)) as $block) {
    $lines = array_values(array_filter(array_map('trim', explode("\n", $block)), 'strlen')); if (!$lines) continue;
    $q = preg_replace('/^(q|f|frage|question)\s*[:.)]\s*/i', '', array_shift($lines));
    $a = preg_replace('/^(a|antwort|answer)\s*[:.)]\s*/i', '', implode("\n", $lines));
    $out[] = ['question' => $q, 'answer' => $a];
  }
  return $out;
}
// Eingabe (Liste oder Text) als JSON-Liste speichern
function uw_answers_json($in): string {
  if (is_string($in)) $list = uw_answers_list($in);
  elseif (is_array($in)) $list = uw_answers_list(json_encode($in, JSON_UNESCAPED_UNICODE));
  else $list = [];
  foreach ($list as &$x) { $x['question'] = mb_substr($x['question'], 0, 1000); $x['answer'] = mb_substr($x['answer'], 0, 5000); } unset($x);
  return $list ? json_encode(array_slice($list, 0, 20), JSON_UNESCAPED_UNICODE) : '';
}

/* ---------- Google Sheet: Bewerbung unten an Dominics eigene Liste anhängen ----------
   Ziel ist das erste Blatt des verknüpften Sheets (bei Dominic „Sheet1“) mit den Spalten
   B = Date (Text im Format MM.DD.YYYY, wie seine bisherigen Einträge), E = Job Title, F = Link to Job.
   Alle anderen Spalten (Connects, Boosted?, Dropdowns …) bleiben unberührt. Bestehende Zeilen werden nie überschrieben. */
function uw_sheet_ctx(int $uid): ?array {
  $sh = kg_get($uid, 'upwork_sheet'); if (empty($sh['id'])) return null;
  $at = n_google_token($uid); if ($at === '') return null;
  $h = ['Authorization: Bearer ' . $at, 'Content-Type: application/json'];
  $base = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($sh['id']);
  $r = kg_http('GET', $base . '?fields=sheets.properties', $h);
  if (($r['code'] ?? 0) >= 400 || ($r['code'] ?? 0) === 0) return null;
  $props = array_map(fn($x) => $x['properties'] ?? [], $r['json']['sheets'] ?? []);
  usort($props, fn($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
  // gespeichertes Blatt (sheetId, falls es umbenannt wird) – gilt nur für dieses Sheet; sonst „Proposals“, sonst das erste
  $want = kg_get($uid, 'upwork_apply_sheet');
  if (!is_array($want) || ($want['ss'] ?? '') !== $sh['id']) $want = null;
  $tab = null;
  if ($want) foreach ($props as $p) if ((int)($p['sheetId'] ?? -1) === (int)$want['tab']) $tab = $p;
  if (!$tab) foreach ($props as $p) if (strcasecmp(trim((string)($p['title'] ?? '')), 'Proposals') === 0) $tab = $p;
  if (!$tab) $tab = $props[0] ?? null; if (!$tab) return null;
  if (!$want) kg_set($uid, 'upwork_apply_sheet', ['ss' => $sh['id'], 'tab' => (int)$tab['sheetId']]);
  $c = ['h' => $h, 'base' => $base, 'q' => "'" . str_replace("'", "''", $tab['title']) . "'", 'sid' => (int)$tab['sheetId']];
  $c['cols'] = uw_sheet_cols($c);
  return $c;
}
// Spalten über die Überschriften finden (Zeile mit „Date“ in den ersten 10 Zeilen). Fehlt etwas, gilt das alte feste Layout.
function uw_col_letter(int $i): string { $s = ''; $i++; while ($i > 0) { $m = ($i - 1) % 26; $s = chr(65 + $m) . $s; $i = intdiv($i - 1, 26); } return $s; }
function uw_sheet_cols(array $c): array {
  $cols = ['date' => 'B', 'connects' => 'D', 'title' => 'E', 'delay' => null, 'link' => 'F', 'boosted' => 'G', 'outbid' => 'H', 'viewed' => 'I', 'messaged' => 'J', 'call' => 'K', 'header_row' => 1];
  $r = kg_http('GET', $c['base'] . '/values/' . rawurlencode($c['q'] . '!A1:Z10'), $c['h']);
  $vals = ($r['code'] ?? 0) === 200 ? ($r['json']['values'] ?? []) : [];
  $pat = ['date' => '/^date\b/i', 'connects' => '/connects/i', 'title' => '/job\s*title/i', 'delay' => '/time\s*delay/i', 'link' => '/link/i',
          'boosted' => '/^boosted/i', 'outbid' => '/outbid/i', 'viewed' => '/^viewed/i', 'messaged' => '/^messaged/i', 'call' => '/booked\s*call/i'];
  foreach ($vals as $ri => $row) {
    $row = array_map(fn($x) => trim((string)$x), $row);
    if (!preg_grep('/^date\b/i', $row)) continue;
    $found = [];
    foreach ($row as $ci => $txt) foreach ($pat as $k => $re) if (!isset($found[$k]) && $txt !== '' && preg_match($re, $txt)) { $found[$k] = uw_col_letter($ci); break; }
    if (isset($found['date'], $found['title'], $found['link'])) { $cols = array_merge($cols, ['delay' => null], $found); $cols['header_row'] = $ri + 1; }
    break;
  }
  return $cols;
}
// Liefert die Werte oder null, wenn das Lesen fehlgeschlagen ist (dann wird nichts geschrieben)
function uw_sheet_get(array $c, string $range): ?array {
  $r = kg_http('GET', $c['base'] . '/values/' . rawurlencode($c['q'] . '!' . $range), $c['h']);
  if (($r['code'] ?? 0) !== 200 || !is_array($r['json']) || !isset($r['json']['range'])) return null;
  return $r['json']['values'] ?? [];
}
// Werte wie von Hand eingegeben (Datum wird Datum, Zahl wird Zahl, passt zu den Dropdowns). Text, der wie eine Formel aussieht, bleibt Text.
function uw_sheet_put(array $c, array $data): bool {
  foreach ($data as &$d) foreach ($d[1] as &$row) foreach ($row as &$v) if (is_string($v) && preg_match('/^[=+\-@]/', $v)) $v = "'" . $v;
  unset($d, $row, $v);
  $r = kg_http('POST', $c['base'] . '/values:batchUpdate', $c['h'], json_encode(['valueInputOption' => 'USER_ENTERED',
    'data' => array_map(fn($d) => ['range' => $c['q'] . '!' . $d[0], 'values' => $d[1]], $data)], JSON_UNESCAPED_UNICODE));
  return ($r['code'] ?? 0) > 0 && $r['code'] < 400;
}
// Zeile finden, in der Kongrow diesen Job eingetragen hat (Spalte F = Link)
// Liefert die Zeilennummer, 0 = nicht gefunden, null = Sheet nicht lesbar
// Vergleich über die Job-ID (~02…), damit derselbe Job auch mit anderem Link-Format (…/apply/, ?source=…) nur einmal eingetragen wird
function uw_url_key(string $url): string { return preg_match('/(~0[0-9a-z]{10,})/i', $url, $m) ? strtolower($m[1]) : ''; }
function uw_same_job(string $cell, string $url): bool { $cell = trim($cell); if ($cell === '') return false; if ($cell === $url) return true; $k = uw_url_key($url); return $k !== '' && uw_url_key($cell) === $k; }
function uw_sheet_find(array $c, string $url, ?int $hint): ?int {
  $L = $c['cols']['link'];
  if ($hint) { $v = uw_sheet_get($c, $L . $hint); if ($v !== null && uw_same_job((string)($v[0][0] ?? ''), $url)) return $hint; }
  $all = uw_sheet_get($c, $L . '1:' . $L . '5000'); if ($all === null) return null;
  foreach ($all as $i => $row) if (uw_same_job((string)($row[0] ?? ''), $url)) return $i + 1;
  return 0;
}
// Format und Dropdowns (grün/rot) einer Vorlagenzeile auf neue Zeilen übertragen
function uw_sheet_copy_format(array $c, int $from, int $first, int $last): bool {
  if ($from < 1 || $first < 1 || $last < $first) return false;
  $src = ['sheetId' => $c['sid'], 'startRowIndex' => $from - 1, 'endRowIndex' => $from, 'startColumnIndex' => 0, 'endColumnIndex' => 26];
  $dst = ['sheetId' => $c['sid'], 'startRowIndex' => $first - 1, 'endRowIndex' => $last, 'startColumnIndex' => 0, 'endColumnIndex' => 26];
  $req = [['copyPaste' => ['source' => $src, 'destination' => $dst, 'pasteType' => 'PASTE_FORMAT']],
          ['copyPaste' => ['source' => $src, 'destination' => $dst, 'pasteType' => 'PASTE_DATA_VALIDATION']]];
  $r = kg_http('POST', $c['base'] . ':batchUpdate', $c['h'], json_encode(['requests' => $req]));
  return ($r['code'] ?? 0) === 200;
}
// Gleicher Job-Titel? Auch wenn einer abgeschnitten ist (z. B. von Hand gekürzt): ab 25 Zeichen zählt ein gleicher Anfang
function uw_same_title(string $a, string $b): bool {
  $n = fn($t) => mb_strtolower(trim(preg_replace('/\s+/', ' ', $t), " \t.()…"));
  $a = $n($a); $b = $n($b); if ($a === '' || $b === '') return false; if ($a === $b) return true;
  $s = mb_strlen($a) <= mb_strlen($b) ? $a : $b; $l = $s === $a ? $b : $a;
  return mb_strlen($s) >= 25 && str_starts_with($l, $s);
}
// Nächste freie Zeile unter dem letzten Eintrag (Spalten Datum bis Link). null = nicht lesbar, 0 = Sheet wirkt leer
function uw_sheet_next_row(array $c): ?int {
  $k = $c['cols']; $cols = array_filter([$k['date'], $k['title'], $k['link']]); sort($cols);
  $vals = uw_sheet_get($c, 'A1:' . end($cols) . '5000'); if ($vals === null) return null;
  $last = 0; foreach ($vals as $i => $r) if (implode('', array_map(fn($x) => trim((string)$x), array_slice($r, 1))) !== '') $last = $i + 1;
  return $last ? $last + 1 : 0;
}
// Beworben: Zeile anhängen bzw. „Doch nicht“: Datum/Titel/Link dieser Zeile leeren. Liefert ['ok','msg']
function uw_sheet_apply(int $uid, array $job, bool $on): array {
  if (empty(kg_get($uid, 'upwork_sheet')['id'])) return ['ok' => false, 'msg' => 'Kein Google Sheet verknüpft'];
  $c = uw_sheet_ctx($uid); if (!$c) return ['ok' => false, 'msg' => 'Sheet nicht erreichbar'];
  $db = uw_db(); $key = (string)($job['job_key'] ?: ('id' . $job['id']));
  $url = (string)($job['url'] ?: ''); if ($url === '') return ['ok' => false, 'msg' => 'Job ohne Link'];
  $st = $db->prepare('SELECT sheet_row FROM upwork_applied WHERE user_id=? AND job_key=?'); $st->execute([$uid, $key]); $hint = $st->fetchColumn() ?: null;
  $row = uw_sheet_find($c, $url, $hint ? (int)$hint : null);
  if ($row === null) return ['ok' => false, 'msg' => 'Sheet konnte nicht gelesen werden – nichts eingetragen'];
  if (!$on) {
    $k = $c['cols'];
    if ($row) uw_sheet_put($c, array_map(fn($col) => [$col . $row, [['']]], array_values(array_filter([$k['date'], $k['connects'], $k['title'], $k['delay'], $k['link'], $k['boosted']]))));
    $db->prepare('DELETE FROM upwork_applied WHERE user_id=? AND job_key=?')->execute([$uid, $key]);
    return ['ok' => true, 'msg' => 'Aus dem Sheet entfernt'];
  }
  if (!$row) {
    // nächste freie Zeile = unter dem letzten Eintrag in den Spalten B bis F
    $row = uw_sheet_next_row($c);
    if ($row === null) return ['ok' => false, 'msg' => 'Sheet konnte nicht gelesen werden – nichts eingetragen'];
    if ($row === 0) return ['ok' => false, 'msg' => 'Sheet wirkt leer – zur Sicherheit nichts eingetragen'];
    $k = $c['cols'];
    $date = (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('n/j/Y');
    uw_sheet_copy_format($c, $row - 1, $row, $row);
    if (!uw_sheet_put($c, [[$k['date'] . $row, [[$date]]], [$k['title'] . $row, [[(string)$job['title']]]], [$k['link'] . $row, [[$url]]]])) return ['ok' => false, 'msg' => 'Schreiben ins Sheet fehlgeschlagen'];
  }
  // Boosted? (Spalte G, Dropdown Yes/No) und Connects spent (Spalte D, Summe)
  $extra = [];
  if (isset($job['boosted']) && $job['boosted'] !== null) $extra[] = [$c['cols']['boosted'] . $row, [[(int)$job['boosted'] ? 'Yes' : 'No']]];
  if (isset($job['connects']) && $job['connects'] !== null) $extra[] = [$c['cols']['connects'] . $row, [[(int)$job['connects']]]];
  if ($extra) uw_sheet_put($c, $extra);
  $db->prepare('INSERT OR REPLACE INTO upwork_applied(user_id,job_key,url,title,budget,country,source,applied_at,sheet_row) VALUES(?,?,?,?,?,?,?,?,?)')
    ->execute([$uid, $key, $url, $job['title'], $job['budget'], $job['country'], str_starts_with((string)$job['msg_id'], 'manual:') ? 'Manuell' : 'Job-Alert', (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('Y-m-d H:i'), $row]);
  return ['ok' => true, 'msg' => 'Im Sheet eingetragen ✓ (Zeile ' . $row . ')', 'row' => $row];
}
// Titel im Sheet nachziehen (z. B. vollständiger Titel aus Claudes Entwurf)
function uw_sheet_title(int $uid, string $jobKey, string $title): void {
  $st = uw_db()->prepare('SELECT url, sheet_row FROM upwork_applied WHERE user_id=? AND job_key=?'); $st->execute([$uid, $jobKey]); $a = $st->fetch(PDO::FETCH_ASSOC);
  if (!$a) return; $c = uw_sheet_ctx($uid); if (!$c) return;
  $row = uw_sheet_find($c, (string)$a['url'], $a['sheet_row'] ? (int)$a['sheet_row'] : null);
  if ($row) uw_sheet_put($c, [[$c['cols']['title'] . $row, [[$title]]]]);   // nur wenn die Zeile sicher gefunden wurde
}

// Die 4 Blätter des alten KPI-Abgleichs aus dem verknüpften Sheet entfernen (nur genau diese Namen)
function uw_sheet_remove_kpi_tabs(int $uid): array {
  $sh = kg_get($uid, 'upwork_sheet'); if (empty($sh['id'])) return ['ok' => false, 'msg' => 'Kein Sheet verknüpft'];
  $at = n_google_token($uid); if ($at === '') return ['ok' => false, 'msg' => 'Google nicht verbunden'];
  $h = ['Authorization: Bearer ' . $at, 'Content-Type: application/json'];
  $base = 'https://sheets.googleapis.com/v4/spreadsheets/' . rawurlencode($sh['id']);
  $r = kg_http('GET', $base . '?fields=sheets.properties', $h);
  if (($r['code'] ?? 0) !== 200) return ['ok' => false, 'msg' => 'Sheet nicht lesbar'];
  $names = ['Upwork Übersicht', 'Upwork Tage', 'Upwork Wochen', 'Upwork Monate'];
  $req = []; $gone = [];
  foreach ($r['json']['sheets'] ?? [] as $x) if (in_array($x['properties']['title'] ?? '', $names, true)) { $req[] = ['deleteSheet' => ['sheetId' => $x['properties']['sheetId']]]; $gone[] = $x['properties']['title']; }
  if (!$req) return ['ok' => true, 'deleted' => []];
  $r = kg_http('POST', $base . ':batchUpdate', $h, json_encode(['requests' => $req]));
  return ($r['code'] ?? 0) === 200 ? ['ok' => true, 'deleted' => $gone] : ['ok' => false, 'msg' => $r['json']['error']['message'] ?? 'Löschen fehlgeschlagen'];
}

/* ---------- Zuverlässigkeit: unvollständige Jobs, Mail erneut lesen, Selbsttest, Warteschlange ---------- */
// Was beim Einlesen fehlt (leer = alles da). Manuelle Jobs werden nicht geprüft.
function uw_job_issues(array $r): array {
  if (str_starts_with((string)($r['msg_id'] ?? ''), 'manual:')) return [];
  $out = [];
  $t = (string)($r['title'] ?? '');
  if (!uw_has_words($t) || preg_match('/^\s*(more|read more|see more|upwork-job\b.*)\s*$/i', $t) || mb_strlen($t) < 6) $out[] = 'Titel';
  if ((string)($r['url'] ?? '') === '') $out[] = 'Link';
  if (trim((string)($r['budget'] ?? '')) === '') $out[] = 'Budget';
  return $out;
}
// Text einer Alert-Mail holen: ['text','html','subject'] oder ['error']
function uw_mail_get(int $uid, string $msgId): array {
  $at = n_google_token($uid); if ($at === '') return ['error' => 'Google ist nicht verbunden.'];
  $base = explode('#', $msgId)[0];
  $m = kg_http('GET', 'https://gmail.googleapis.com/gmail/v1/users/me/messages/' . rawurlencode($base) . '?format=full', ['Authorization: Bearer ' . $at]);
  if (($m['code'] ?? 0) === 404) return ['error' => 'Die Mail gibt es in Gmail nicht mehr (gelöscht?).'];
  if (($m['code'] ?? 0) !== 200 || empty($m['json']['id'])) return ['error' => 'Gmail: ' . (($m['json']['error']['message'] ?? '') ?: 'Fehler ' . ($m['code'] ?? 0))];
  $h = []; foreach ($m['json']['payload']['headers'] ?? [] as $x) $h[strtolower($x['name'])] = $x['value'];
  [$plain, $html] = uw_bodies($m['json']['payload'] ?? []);
  $text = $plain !== '' ? $plain : kg_html_to_text(preg_replace(['#</(td|th)>#i', '#</(span|a|b|strong)>#i'], ['$0' . "\n", '$0 '], $html));
  return ['text' => $text, 'html' => $html, 'subject' => (string)($h['subject'] ?? ''), 'date' => $h['date'] ?? ''];
}
// Job aus seiner Mail neu auslesen. Status, Entwurf und Notizen bleiben. Liefert ['ok','msg','fixed'=>[…]]
function uw_reparse(int $uid, int $id): array {
  $db = uw_db();
  $st = $db->prepare('SELECT * FROM upwork_jobs WHERE id=? AND user_id=?'); $st->execute([$id, $uid]); $job = $st->fetch(PDO::FETCH_ASSOC);
  if (!$job) return ['ok' => false, 'msg' => 'Job nicht gefunden'];
  if (str_starts_with((string)$job['msg_id'], 'manual:')) return ['ok' => false, 'msg' => 'Manuell gespeichert – es gibt keine Mail dazu'];
  $mail = uw_mail_get($uid, (string)$job['msg_id']); if (!empty($mail['error'])) return ['ok' => false, 'msg' => $mail['error']];
  $jobs = uw_parse_all($mail['text'], $mail['html'], $mail['subject']);
  if (!$jobs) return ['ok' => false, 'msg' => 'In der Mail wurde kein Job erkannt'];
  $n = (int)(explode('#', (string)$job['msg_id'])[1] ?? 0);
  $pick = null;
  if ($job['job_key']) foreach ($jobs as $j) if ($j['job_key'] === $job['job_key']) $pick = $j;
  if (!$pick) {   // über den Titel zuordnen, sonst über die Position in der Mail
    $t = mb_strtolower(mb_substr(preg_replace('/(…|\.\.\.)$/u', '', (string)$job['title']), 0, 30));
    if (uw_has_words($t)) foreach ($jobs as $j) if (str_starts_with(mb_strtolower($j['title']), $t)) { $pick = $j; break; }
  }
  if (!$pick) $pick = $jobs[$n] ?? (count($jobs) === 1 ? $jobs[0] : null);
  if (!$pick) return ['ok' => false, 'msg' => 'Job in der Mail nicht eindeutig gefunden'];
  $before = uw_job_issues($job);
  $set = []; $vals = [];
  foreach (['title', 'kind', 'budget', 'rate_min', 'rate_max', 'snippet', 'skills', 'verified', 'spent', 'country', 'rating', 'url', 'app_url'] as $f) {
    $v = $pick[$f] ?? null; if ($v === null || $v === '') continue;
    if ($f === 'title' && !in_array('Titel', $before, true) && mb_strlen((string)$v) <= mb_strlen((string)$job['title'])) continue;   // guter Titel bleibt (z. B. von Claude ergänzt)
    $set[] = "$f=?"; $vals[] = $v;
  }
  if ($pick['job_key'] && !$job['job_key']) {
    $d = $db->prepare('SELECT 1 FROM upwork_jobs WHERE user_id=? AND job_key=? AND id<>?'); $d->execute([$uid, $pick['job_key'], $id]);
    if ($d->fetchColumn()) return ['ok' => false, 'msg' => 'Diesen Job gibt es schon einmal in der Liste'];
    $set[] = 'job_key=?'; $vals[] = $pick['job_key'];
  }
  if (!$set) return ['ok' => true, 'msg' => 'Neu gelesen – nichts Neues gefunden', 'fixed' => []];
  $set[] = 'updated=?'; $vals[] = gmdate('c'); $vals[] = $id;
  $db->prepare('UPDATE upwork_jobs SET ' . implode(',', $set) . ' WHERE id=?')->execute($vals);
  $st->execute([$id, $uid]); $after = uw_job_issues($st->fetch(PDO::FETCH_ASSOC));
  $fixed = array_values(array_diff($before, $after));
  uw_log($uid, 'neu gelesen: ' . mb_substr((string)$pick['title'], 0, 60) . ($after ? ' (fehlt noch: ' . implode(', ', $after) . ')' : ' ✓'));
  return ['ok' => true, 'msg' => $after ? 'Neu gelesen · fehlt noch: ' . implode(', ', $after) : 'Neu gelesen ✓', 'fixed' => $fixed, 'missing' => $after];
}

// Warteschlange fürs Sheet: fehlgeschlagene Einträge später nachholen (pro Job zählt der letzte Wunsch)
function uw_sheet_queue(int $uid): array { $q = kg_get($uid, 'uw_sheet_queue', []); return is_array($q) ? $q : []; }
function uw_sheet_queue_add(int $uid, int $jobId, bool $on, string $why): void {
  $q = array_values(array_filter(uw_sheet_queue($uid), fn($e) => (int)$e['id'] !== $jobId));
  $q[] = ['id' => $jobId, 'on' => $on, 'ts' => time(), 'tries' => 0, 'why' => mb_substr($why, 0, 120)];
  kg_set($uid, 'uw_sheet_queue', array_slice($q, -50));
}
function uw_sheet_queue_drop(int $uid, int $jobId): void {
  $q = uw_sheet_queue($uid); $n = array_values(array_filter($q, fn($e) => (int)$e['id'] !== $jobId));
  if (count($n) !== count($q)) kg_set($uid, 'uw_sheet_queue', $n);
}
// Fehler, bei denen ein späterer Versuch nichts bringt
function uw_sheet_permanent(string $msg): bool { return (bool)preg_match('/Kein Google Sheet verknüpft|Job ohne Link/', $msg); }
function uw_sheet_queue_run(int $uid): array {
  $q = uw_sheet_queue($uid); if (!$q) return ['done' => 0, 'left' => 0];
  $db = uw_db(); $keep = []; $done = 0;
  foreach ($q as $e) {
    $st = $db->prepare('SELECT * FROM upwork_jobs WHERE id=? AND user_id=?'); $st->execute([(int)$e['id'], $uid]); $job = $st->fetch(PDO::FETCH_ASSOC);
    if (!$job || (($job['status'] === 'beworben') !== (bool)$e['on'])) continue;   // inzwischen anders entschieden
    try { $r = uw_sheet_apply($uid, $job, (bool)$e['on']); } catch (Throwable $ex) { $r = ['ok' => false, 'msg' => 'Sheet-Fehler']; }
    if ($r['ok']) { $done++; uw_log($uid, 'Sheet nachgetragen: ' . mb_substr((string)$job['title'], 0, 50)); continue; }
    if (uw_sheet_permanent($r['msg']) || time() - (int)$e['ts'] > 3 * 86400) { uw_log($uid, 'Sheet aufgegeben: ' . mb_substr((string)$job['title'], 0, 50) . ' (' . $r['msg'] . ')'); continue; }
    $e['tries'] = (int)($e['tries'] ?? 0) + 1; $e['why'] = $r['msg']; $keep[] = $e;
  }
  kg_set($uid, 'uw_sheet_queue', $keep);
  return ['done' => $done, 'left' => count($keep)];
}

// „Warte auf Entwurf“: nach Claude ✦ gemerkt, nach 10 Min. ohne Entwurf eine Push-Erinnerung
function uw_draft_waits(int $uid): array { $w = kg_get($uid, 'uw_draft_wait', []); return is_array($w) ? $w : []; }
function uw_draft_wait_set(int $uid, int $id, bool $on): void {
  $w = uw_draft_waits($uid); unset($w[(string)$id]);
  if ($on) $w[(string)$id] = ['ts' => time(), 'n' => 0];
  kg_set($uid, 'uw_draft_wait', $w);
}
// Liefert Push-Nachrichten für Entwürfe, die nicht angekommen sind
function uw_draft_wait_check(int $uid): array {
  $w = uw_draft_waits($uid); if (!$w) return [];
  $db = uw_db(); $msgs = []; $changed = false;
  foreach ($w as $id => $e) {
    $st = $db->prepare('SELECT title, draft FROM upwork_jobs WHERE id=? AND user_id=?'); $st->execute([(int)$id, $uid]); $j = $st->fetch(PDO::FETCH_ASSOC);
    if (!$j || trim((string)$j['draft']) !== '' || time() - (int)$e['ts'] > 86400) { unset($w[$id]); $changed = true; continue; }
    if (empty($e['n']) && time() - (int)$e['ts'] >= 600) {
      $w[$id]['n'] = 1; $changed = true;
      $msgs[] = ['title' => '⏳ Kein Entwurf angekommen', 'body' => mb_substr((string)$j['title'], 0, 80) . ' – Claude hat nichts in Kongrow gespeichert. Schau im Claude-Chat nach.', 'url' => './?open=upwork&job=' . (int)$id, 'tag' => 'upwork-wait-' . (int)$id];
    }
  }
  if ($changed) kg_set($uid, 'uw_draft_wait', $w);
  return $msgs;
}

// Täglicher Selbsttest: liefert ['ts','problems'=>[…],'ok'=>[…]]
function uw_selftest(int $uid): array {
  $p = []; $ok = [];
  $tok = kg_get($uid, 'google_tok');
  if (empty($tok['refresh'])) $p[] = 'Google ist nicht verbunden – Job-Alerts kommen nicht an.';
  elseif (n_google_token($uid) === '') $p[] = 'Google-Anmeldung abgelaufen – bitte in Kongrow neu verbinden.';
  else $ok[] = 'Google verbunden';
  $last = kg_get($uid, 'upwork_last');
  if (!empty($last['error'])) $p[] = 'Letzter Abruf fehlgeschlagen: ' . $last['error'];
  elseif (empty($last['ts']) || time() - (int)$last['ts'] > 3600) $p[] = 'Job-Alerts wurden seit ' . (empty($last['ts']) ? 'langem' : round((time() - (int)$last['ts']) / 3600) . ' Std.') . ' nicht abgerufen (Cronjob läuft nicht?).';
  else $ok[] = 'Abruf läuft';
  $seen = (int)kg_get($uid, 'uw_alert_seen', 0); $parsed = (int)kg_get($uid, 'uw_alert_parsed', 0);
  if (!$seen) {   // vor dem ersten Selbsttest: jüngster Job aus einer Alert-Mail
    $st = uw_db()->prepare("SELECT MAX(received) FROM upwork_jobs WHERE user_id=? AND msg_id NOT LIKE 'manual:%'"); $st->execute([$uid]);
    $seen = $parsed = ($m = $st->fetchColumn()) ? (int)strtotime($m) : 0;
  }
  $hours = $seen ? (time() - $seen) / 3600 : null;
  if ($hours === null || $hours > 24) $p[] = 'Seit ' . ($hours === null ? 'langem' : 'über ' . floor($hours) . ' Std.') . ' keine Upwork-Job-Alerts im Postfach. Gmail-Filter oder Alert-Einstellung bei Upwork prüfen.';
  elseif ($seen - $parsed > 3 * 3600) $p[] = 'Alert-Mails kommen an, aber Kongrow erkennt darin keine Jobs mehr (neues Mail-Layout?).';
  else $ok[] = 'Alerts kommen an';
  $db = uw_db();
  $st = $db->prepare("SELECT * FROM upwork_jobs WHERE user_id=? AND received > ? AND msg_id NOT LIKE 'manual:%'"); $st->execute([$uid, gmdate('c', time() - 86400)]);
  $bad = 0; $all = 0; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $all++; if (uw_job_issues($r)) $bad++; }
  if ($bad) $p[] = $bad . ' von ' . $all . ' Jobs der letzten 24 Std. nicht sauber gelesen (⚠️ in der Liste).'; elseif ($all) $ok[] = $all . ' Jobs sauber gelesen';
  if (!empty(kg_get($uid, 'upwork_sheet')['id'])) {
    if (uw_sheet_ctx($uid)) $ok[] = 'Sheet erreichbar'; else $p[] = 'Google Sheet nicht erreichbar – Bewerbungen werden nicht eingetragen.';
  }
  $q = uw_sheet_queue($uid);
  if ($q) $p[] = count($q) . ' Bewerbung' . (count($q) > 1 ? 'en warten' : ' wartet') . ' noch auf den Sheet-Eintrag.';
  $res = ['ts' => time(), 'problems' => $p, 'ok' => $ok];
  kg_set($uid, 'uw_selftest', $res);
  return $res;
}

/* ---------- Upwork-Drafter auf dem Server ---------- */
// Läuft der Drafter? (meldet sich jede Minute)
function uw_drafter_active(int $uid): bool { $t = (int)kg_get($uid, 'drafter_seen', 0); return $t > 0 && time() - $t < 1800; }
const UW_AI_LABELS = ['match' => 'Proposal bereit', 'input' => 'Dein Input nötig', 'review' => 'Bitte prüfen', 'skip' => 'Vom Drafter übersprungen', 'failed' => 'Entwurf fehlgeschlagen', 'working' => 'Drafter arbeitet'];

