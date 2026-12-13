<?php
declare(strict_types=1);
// Proposal-Seiten für CRM-Kunden: Einstellungen per Chat ändern (Claude), Vorschau, Veröffentlichen auf www.bdriven-digital.com/proposal/<ordner>/.
// Die Seiten selbst bestehen nur aus ihren Einstellungen; Aufbau, Design und Standardtexte kommen aus der Vorlage auf der Homepage.
// Die Website darf auf dem Server nicht außerhalb von httpdocs schreiben. Deshalb legt „Veröffentlichen“ die fertige Seite in eine
// Warteschlange, und der Cronjob (push/send.php slack, alle 5 Minuten) kopiert sie in den Ordner der Homepage.
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/crm_lib.php';

const PROP_TBL = 'tblKgProposals0001';
const PROP_SITE = 'https://www.bdriven-digital.com';
const PROP_MODEL = 'claude-sonnet-4-6';
const PROP_RESERVED = ['assets', 'index', 'template', 'vorlage', 'proposal'];

/* ---------- Datensätze ---------- */
function prop_deal(int $uid, string $dealId): ?array {
  $st = kg_db()->prepare('SELECT id, fields FROM records WHERE id=? AND user_id=? AND base=? AND tbl=?'); $st->execute([$dealId, $uid, CRM_BASE, CRM_TBL]);
  $r = $st->fetch(PDO::FETCH_ASSOC);
  return $r ? ['id' => $r['id'], 'f' => json_decode($r['fields'], true) ?: []] : null;
}
function prop_rows(int $uid): array {
  $st = kg_db()->prepare('SELECT id, fields FROM records WHERE user_id=? AND base=? AND tbl=?'); $st->execute([$uid, CRM_BASE, PROP_TBL]);
  return array_map(fn($r) => ['id' => $r['id'], 'f' => json_decode($r['fields'], true) ?: []], $st->fetchAll(PDO::FETCH_ASSOC));
}
function prop_row(int $uid, string $dealId): ?array {
  foreach (prop_rows($uid) as $r) if (($r['f']['Deal'] ?? '') === $dealId) return $r;
  return null;
}
function prop_save(array $row): void { crm_write($row['id'], $row['f']); }
function prop_config(array $row): array { $c = json_decode((string)($row['f']['Config'] ?? '{}'), true); return is_array($c) ? $c : []; }
function prop_chat(array $row): array { $c = json_decode((string)($row['f']['Chat'] ?? '[]'), true); return is_array($c) ? $c : []; }

// Startwerte aus der CRM-Karte: Kundenname (Firma, sonst Name) und der Wert als Preis
function prop_initial(array $deal): array {
  $c = ['client' => trim((string)(($deal['f']['Firma'] ?? '') ?: ($deal['f']['Name'] ?? '')))];
  $w = (float)($deal['f']['Wert'] ?? 0); if ($w > 0) $c['price'] = ['amount' => (int)round($w)];
  return prop_clean_config($c);
}
function prop_get_or_create(int $uid, array $deal): array {
  $row = prop_row($uid, $deal['id']);
  if ($row) return $row;
  $c = prop_initial($deal);
  $f = ['Deal' => $deal['id'], 'Name' => (string)($deal['f']['Name'] ?? ''), 'Slug' => prop_slugify($c['client'] ?? ''), 'Config' => json_encode((object)$c, JSON_UNESCAPED_UNICODE), 'State' => 'draft', 'Geaendert' => gmdate('c')];
  return ['id' => crm_insert($uid, PROP_TBL, $f), 'f' => $f];
}
// Was die App über eine Seite wissen muss
function prop_public(array $row, int $uid): array {
  $f = $row['f']; $cfg = prop_config($row);
  return ['id' => $row['id'], 'deal' => $f['Deal'] ?? '', 'slug' => $f['Slug'] ?? '', 'state' => $f['State'] ?? 'draft', 'url' => $f['Url'] ?? '', 'error' => $f['Error'] ?? '',
    'published' => $f['Published'] ?? '', 'dirty' => ($f['State'] ?? '') === 'live' && ($f['PubHash'] ?? '') !== prop_hash($cfg), 'canUndo' => isset($f['Prev']),
    'config' => (object)$cfg, 'chat' => prop_chat($row), 'hasKey' => (bool)kg_get($uid, 'anthropic_key')];
}
function prop_hash(array $cfg): string { return substr(hash('sha256', json_encode($cfg, JSON_UNESCAPED_UNICODE)), 0, 16); }

/* ---------- Ordnername ---------- */
function prop_slugify(string $s): string {
  $s = strtr(mb_strtolower(trim($s)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', '&' => ' ']);
  $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s); if (is_string($t) && $t !== '') $s = $t;
  $s = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($s)), '-');
  return substr($s, 0, 60);
}
function prop_slug_ok(string $s): bool { return (bool)preg_match('/^[a-z0-9](?:[a-z0-9-]{0,58}[a-z0-9])?$/', $s) && !in_array($s, PROP_RESERVED, true); }

/* ---------- Einstellungen prüfen ---------- */
// Text ohne HTML: spitze Klammern fallen weg, damit über Texte (auch aus Job-Beschreibungen) nie Code auf die Seite kommt
function prop_str($v, int $max): string { return is_scalar($v) ? mb_substr(trim(str_replace(['<', '>'], '', (string)$v)), 0, $max) : ''; }
function prop_link($v): string { $s = prop_str($v, 500); return preg_match('#^(https://|/proposal/)[^\s"\'<>]+$#', $s) ? $s : ''; }
function prop_list($v, int $max, callable $fn): array {
  if (!is_array($v)) return [];
  $out = [];
  foreach (array_slice(array_values($v), 0, $max) as $x) { $y = $fn($x); if ($y !== '' && $y !== [] && $y !== null) $out[] = $y; }
  return $out;
}
function prop_obj($v, array $shape): array {
  if (!is_array($v)) return [];
  $out = [];
  foreach ($shape as $k => $max) {
    if (!array_key_exists($k, $v)) continue;
    if ($max === 'num') { if (is_numeric($v[$k])) $out[$k] = $v[$k] + 0; }
    elseif ($max === 'link') { $l = prop_link($v[$k]); if ($l !== '') $out[$k] = $l; }
    else { $s = prop_str($v[$k], (int)$max); if ($s !== '') $out[$k] = $s; }
  }
  return $out;
}
// Nur bekannte Felder mit passendem Typ bleiben übrig; alles andere fällt weg
function prop_clean_config($c): array {
  if (!is_array($c)) return [];
  $o = [];
  foreach (['client' => 120, 'quote' => 700] as $k => $max) { $s = prop_str($c[$k] ?? '', $max); if ($s !== '') $o[$k] = $s; }
  $w = prop_link($c['walkthrough'] ?? ''); if ($w !== '') $o['walkthrough'] = $w;
  foreach (['hero' => ['h1' => 160, 'h1em' => 160, 'lead' => 400], 'price' => ['title' => 120, 'pill' => 60, 'sub' => 240, 'currency' => 6, 'amount' => 'num', 'note' => 400]] as $k => $shape) {
    $x = prop_obj($c[$k] ?? null, $shape); if ($x) $o[$k] = $x;
  }
  if (is_array($c['intro'] ?? null)) {
    $x = prop_obj($c['intro'], ['h2' => 160, 'h2em' => 160, 'text' => 900]);
    $chips = prop_list($c['intro']['chips'] ?? null, 3, fn($s) => prop_str($s, 40)); if ($chips) $x['chips'] = $chips;
    if ($x) $o['intro'] = $x;
  }
  if (is_array($c['about'] ?? null)) {
    $x = prop_obj($c['about'], ['noteK' => 120, 'note' => 500]);
    $p = prop_list($c['about']['p'] ?? null, 5, fn($s) => prop_str($s, 900)); if ($p) $x['p'] = $p;
    if ($x) $o['about'] = $x;
  }
  $lists = [
    'reviews' => [14, fn($s) => prop_str($s, 1400)],
    'included' => [14, fn($s) => prop_str($s, 200)],
    'build' => [10, fn($x) => prop_obj($x, ['q' => 160, 'duration' => 120, 'a' => 900])],
    'faq' => [14, fn($x) => prop_obj($x, ['q' => 200, 'a' => 900])],
    'running' => [6, fn($x) => prop_obj($x, ['q' => 120, 'meta' => 60, 'a' => 500])],
    'work' => [8, fn($x) => prop_obj($x, ['t' => 200, 'kind' => 60, 'url' => 'link', 'img' => 'link', 'alt' => 200, 'video' => 'link'])],
  ];
  foreach ($lists as $k => [$max, $fn]) { if (!array_key_exists($k, $c)) continue; $l = prop_list($c[$k], $max, $fn); if ($l) $o[$k] = $l; }
  if (isset($o['work'])) { $o['work'] = array_values(array_filter($o['work'], fn($w) => !empty($w['t']) && !empty($w['img']))); if (!$o['work']) unset($o['work']); }
  if (is_array($c['stats'] ?? null)) { $s = prop_list($c['stats'], 3, fn($x) => prop_obj($x, ['n' => 'num', 'suffix' => 12, 'd' => 60])); if (count($s) === 3) $o['stats'] = $s; }
  return $o;
}

/* ---------- Vorlage auf der Homepage ---------- */
function prop_cache(): array { $f = kg_data_dir() . '/proposal-cache.json'; $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null; return is_array($j) ? $j : []; }
// Versionsnummer (?v=…) und Standardinhalte der Vorlage, 10 Minuten gemerkt
function prop_template(bool $fresh = false): array {
  $c = prop_cache();
  if (!$fresh && !empty($c['v']) && !empty($c['defaults']) && time() - (int)($c['ts'] ?? 0) < 600) return $c;
  $r = kg_http('GET', PROP_SITE . '/proposal/', [], null, 15);
  $v = ($r['code'] === 200 && preg_match('#/proposal/assets/proposal\.js\?v=(\d+)#', (string)$r['body'], $m)) ? $m[1] : ($c['v'] ?? '1');
  $d = kg_http('GET', PROP_SITE . '/proposal/assets/defaults.js?v=' . $v, [], null, 15);
  $defaults = $c['defaults'] ?? null;
  if ($d['code'] === 200 && preg_match('/window\.PROPOSAL_DEFAULTS\s*=\s*(\{.*\})\s*;?\s*$/s', (string)$d['body'], $m)) { $j = json_decode($m[1], true); if (is_array($j)) $defaults = $j; }
  $out = ['v' => $v, 'defaults' => $defaults, 'ts' => time()];
  if ($defaults) @file_put_contents(kg_data_dir() . '/proposal-cache.json', json_encode($out, JSON_UNESCAPED_UNICODE), LOCK_EX);
  return $out;
}

// Die fertige Kundenseite. In der Vorschau lädt sie Design und Bilder direkt von der Homepage.
function prop_page_html(array $cfg, string $recId, bool $preview = false): string {
  $t = prop_template(); $v = rawurlencode((string)$t['v']) . ($preview ? '&t=' . time() : '');
  $client = htmlspecialchars((string)($cfg['client'] ?? ''), ENT_QUOTES);
  $title = $client !== '' ? "Website Proposal for $client | BDRIVEN" : 'Website Proposal | BDRIVEN';
  $desc = 'A personal website design proposal from BDRIVEN, bringing web design and SEO together to build a stronger digital presence. You work with me directly, not an agency.';
  $json = json_encode((object)$cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PRETTY_PRINT);
  $base = $preview ? '<base href="' . PROP_SITE . '/">' . "\n" : '';
  // Vorschau: Sprunglinks (#scope …) würden wegen der Basisadresse die Seite verlassen, deshalb hier selbst scrollen
  $prev = $preview ? "<script>document.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a');if(!a)return;var h=a.getAttribute('href')||'';if(h.charAt(0)==='#'){e.preventDefault();var t=document.getElementById(h.slice(1));if(t)t.scrollIntoView({behavior:'smooth'});}else{a.target='_blank';a.rel='noopener';}},true);</script>\n" : '';
  return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
{$base}<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$title}</title>
<!-- Proposal pages stay out of search engines -->
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="description" content="{$desc}">
<meta property="og:title" content="A website that works as hard as you do | BDRIVEN">
<meta property="og:description" content="{$desc}">
<meta property="og:type" content="website">
<link rel="icon" href="/favicon.ico">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Sora:wght@400;500;600;700&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/proposal/assets/proposal.css?v={$v}">
</head>
<body>
<!-- kongrow-proposal:{$recId} -->
<script>
window.PROPOSAL = {$json};
</script>
<script src="/proposal/assets/defaults.js?v={$v}"></script>
<script src="/proposal/assets/proposal.js?v={$v}"></script>
{$prev}</body>
</html>

HTML;
}

/* ---------- Änderungen per Chat (Claude) ---------- */
function prop_ai(int $uid, array $row, string $message, array $deal): array {
  $ak = kg_get($uid, 'anthropic_key');
  if (empty($ak['v'])) return ['error' => 'Für den Chat fehlt der Anthropic-Schlüssel. Du trägst ihn unter Einstellungen → Sprachsteuerung ein.'];
  $tpl = prop_template(); if (empty($tpl['defaults'])) return ['error' => 'Die Vorlage auf der Homepage ist gerade nicht erreichbar. Bitte gleich nochmal versuchen.'];
  $cfg = prop_config($row);
  $system = <<<TXT
Du bearbeitest die Einstellungen einer Angebotsseite (Proposal) von Dominic Brecht, BDRIVEN Digital, für einen Upwork-Interessenten.
Die Seite entsteht aus STANDARDWERTEN plus EINSTELLUNGEN. Die Einstellungen enthalten nur, was von den Standardwerten abweicht.

So arbeitest du:
- Dominic schreibt auf Deutsch, was er ändern will. Du setzt genau das um und änderst sonst nichts.
- Gib mit dem Werkzeug update_proposal immer die KOMPLETTEN neuen Einstellungen zurück (alles, was abweichen soll), nicht nur die Änderung.
- Die Seite ist englisch: Alle Texte auf der Seite schreibst du in natürlichem Englisch. Deine Antwort an Dominic (reply) ist deutsch, ein bis drei kurze Sätze: was du geändert hast.
- Erfinde nichts: keine Preise, Reviews, Kundennamen, Zahlen, Projekte oder Links, die Dominic nicht genannt hat. Fehlt dir etwas, ändere nichts und frag in reply danach.
- Soll etwas wieder wie in der Vorlage sein, lass das Feld weg.
- hero, intro, price und about überschreiben einzelne Felder. Listen (reviews, included, build, work, faq, running, stats) ersetzen immer die ganze Liste: Wer einen Eintrag ändert, schreibt die ganze Liste hin (übernimm die übrigen Einträge aus den Standardwerten oder den bisherigen Einstellungen).

Felder:
- client: Kundenname im Hero.
- walkthrough: persönliches Video im Hero. Nur ein https-Link. Bei Loom immer die Einbettungsform https://www.loom.com/embed/ID (einen Teilen-Link https://www.loom.com/share/ID wandelst du um). Ein Link auf .mp4 oder .webm wird als Videoplayer gezeigt.
- hero: { h1, h1em (türkiser zweiter Teil), lead }
- intro: { h2, h2em, text, chips (genau drei kurze Begriffe) }
- quote: das große Kundenzitat unter dem Intro.
- build: Projektschritte [{ q (Titel), duration (z. B. "Estimated: 2–3 workdays"), a (Beschreibung) }]
- work: Projekte [{ t (Titel), kind, url, img, alt, video (optional) }]. Bild- und Videopfade nur aus den Standardwerten oder von Dominic genannte https-Links.
- faq: [{ q, a }]
- price: { title, pill, sub, currency, amount (Zahl ohne Währung), note }
- included: Liste der enthaltenen Leistungen.
- running: laufende Kosten [{ q, meta, a }], der letzte Eintrag ist die Summe.
- stats: genau drei Einträge [{ n (Zahl), suffix, d }]
- about: { p (Liste von Absätzen), noteK, note }
- reviews: Liste von Review-Texten.
TXT;
  $msgs = [];
  foreach (array_slice(prop_chat($row), -10) as $m) {
    $role = ($m['r'] ?? '') === 'u' ? 'user' : 'assistant'; $text = trim((string)($m['t'] ?? '')); if ($text === '') continue;
    if ($msgs && $msgs[count($msgs) - 1]['role'] === $role) $msgs[count($msgs) - 1]['content'] .= "\n\n" . $text; else $msgs[] = ['role' => $role, 'content' => $text];
  }
  while ($msgs && $msgs[0]['role'] !== 'user') array_shift($msgs);
  $ctx = 'KUNDE AUS DEM CRM: ' . json_encode(['Name' => $deal['f']['Name'] ?? '', 'Firma' => $deal['f']['Firma'] ?? '', 'Wert' => $deal['f']['Wert'] ?? '', 'Notiz' => mb_substr((string)($deal['f']['Notiz'] ?? ''), 0, 1200)], JSON_UNESCAPED_UNICODE)
    . "\n\nSTANDARDWERTE:\n" . json_encode($tpl['defaults'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    . "\n\nAKTUELLE EINSTELLUNGEN:\n" . json_encode((object)$cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    . "\n\nÄNDERUNGSWUNSCH:\n" . $message;
  if ($msgs && $msgs[count($msgs) - 1]['role'] === 'user') $msgs[count($msgs) - 1]['content'] .= "\n\n" . $ctx; else $msgs[] = ['role' => 'user', 'content' => $ctx];
  $tool = ['name' => 'update_proposal', 'description' => 'Speichert die neuen Einstellungen der Angebotsseite und die kurze Antwort an Dominic.',
    'input_schema' => ['type' => 'object', 'properties' => ['reply' => ['type' => 'string', 'description' => 'Kurze Antwort auf Deutsch'], 'config' => ['type' => 'object', 'description' => 'Die kompletten neuen Einstellungen']], 'required' => ['reply', 'config']]];
  $r = kg_http('POST', getenv('KG_ANTHROPIC_URL') ?: 'https://api.anthropic.com/v1/messages', ['Content-Type: application/json', 'x-api-key: ' . $ak['v'], 'anthropic-version: 2023-06-01'],
    json_encode(['model' => PROP_MODEL, 'max_tokens' => 8000, 'system' => $system, 'messages' => $msgs, 'tools' => [$tool], 'tool_choice' => ['type' => 'tool', 'name' => 'update_proposal']], JSON_UNESCAPED_UNICODE), 150);
  if ($r['code'] !== 200) return ['error' => 'Claude ist gerade nicht erreichbar (' . ($r['json']['error']['message'] ?? ('Fehler ' . $r['code'] . ($r['error'] ? ': ' . $r['error'] : ''))) . ').'];
  foreach ($r['json']['content'] ?? [] as $b) {
    if (($b['type'] ?? '') === 'tool_use' && is_array($b['input'] ?? null)) {
      if (($r['json']['stop_reason'] ?? '') === 'max_tokens') return ['error' => 'Die Änderung war zu groß für einen Schritt. Bitte in kleineren Teilen ändern.'];
      return ['reply' => prop_str($b['input']['reply'] ?? '', 1200) ?: 'Geändert.', 'config' => prop_clean_config($b['input']['config'] ?? [])];
    }
  }
  return ['error' => 'Claude hat keine Änderung zurückgegeben. Bitte nochmal versuchen.'];
}

/* ---------- Veröffentlichen (Warteschlange + Cronjob) ---------- */
function prop_queue_dir(): string { $d = kg_data_dir() . '/proposal-queue'; if (!is_dir($d)) @mkdir($d, 0700, true); return $d; }
// Auftrag ablegen: 'write' (Seite schreiben) oder 'delete' (Ordner entfernen)
// $oldSlug: bisheriger Ordner bei einer Umbenennung; er wird erst entfernt, wenn die neue Seite steht
function prop_enqueue(string $op, string $slug, string $recId, string $html = '', string $oldSlug = ''): void {
  file_put_contents(prop_queue_dir() . '/' . $slug . '.json', json_encode(['op' => $op, 'slug' => $slug, 'rec' => $recId, 'html' => $html, 'old' => $oldSlug, 'ts' => time()], JSON_UNESCAPED_UNICODE), LOCK_EX);
}
// Ordner einer Karte entfernen (nur wenn er wirklich von dieser Karte stammt)
function prop_remove_dir(string $dir, string $marker): bool {
  $index = $dir . '/index.html';
  if (!is_dir($dir)) return true;
  if (!is_file($index) || strpos((string)file_get_contents($index), $marker) === false) return false;
  foreach (@scandir($dir) ?: [] as $x) if ($x !== '.' && $x !== '..' && is_file($dir . '/' . $x)) @unlink($dir . '/' . $x);
  return @rmdir($dir);
}
// Ordner /proposal der Homepage auf dem Server (neuestes Release, in dem die Vorlage liegt)
function prop_target_dir(): ?string {
  $root = dirname(__DIR__, 3);
  $hits = @glob($root . '/bdriven-digital.com/release-*/public/proposal/assets/proposal.js') ?: [];
  if (!$hits) return null;
  sort($hits);
  return dirname(end($hits), 2);
}
// Arbeitet die Warteschlange ab. Läuft im Cronjob (darf in den Ordner der Homepage schreiben); von der Website aus ist es nur ein Versuch.
// Rückgabe: Push-Nachrichten für erledigte Aufträge.
function prop_run_queue(): array {
  $files = @glob(prop_queue_dir() . '/*.json') ?: [];
  if (!$files) return [];
  $target = prop_target_dir();
  if (!$target || !is_writable($target)) return [];
  $msgs = [];
  foreach ($files as $file) {
    $job = json_decode((string)@file_get_contents($file), true);
    if (!is_array($job) || !prop_slug_ok((string)($job['slug'] ?? ''))) { @unlink($file); continue; }
    $dir = $target . '/' . $job['slug']; $index = $dir . '/index.html'; $marker = '<!-- kongrow-proposal:' . $job['rec'] . ' -->';
    $st = kg_db()->prepare('SELECT id, user_id, fields FROM records WHERE id=?'); $st->execute([$job['rec']]); $r = $st->fetch(PDO::FETCH_ASSOC);
    $f = $r ? (json_decode($r['fields'], true) ?: []) : null;
    $err = '';
    // Nie einen fremden Ordner anfassen: existiert er schon, muss er von genau dieser Karte stammen
    $foreign = is_dir($dir) && !(is_file($index) && strpos((string)file_get_contents($index), $marker) !== false);
    if ($foreign) $err = 'Der Ordner „' . $job['slug'] . '“ existiert auf der Homepage schon und gehört nicht zu dieser Karte. Bitte einen anderen Ordnernamen wählen.';
    elseif ($job['op'] === 'delete') {
      if (!prop_remove_dir($dir, $marker)) $err = 'Der Ordner konnte nicht entfernt werden.';
    } else {
      if (!is_dir($dir) && !@mkdir($dir, 0755)) $err = 'Der Ordner konnte nicht angelegt werden.';
      elseif (@file_put_contents($index, (string)$job['html'], LOCK_EX) === false) $err = 'Die Seite konnte nicht geschrieben werden.';
      else @chmod($index, 0644);
    }
    $old = (string)($job['old'] ?? '');
    if ($err === '' && $job['op'] === 'write' && $old !== '' && $old !== $job['slug'] && prop_slug_ok($old)) prop_remove_dir($target . '/' . $old, $marker);
    @unlink($file);
    if ($f === null) continue;
    if ($err !== '' && $job['op'] === 'write' && $old !== '') {   // Umbenennen gescheitert: die bisherige Seite bleibt online
      $f['State'] = 'live'; $f['Slug'] = $old; $f['Url'] = PROP_SITE . '/proposal/' . $old . '/'; $f['Error'] = $err; unset($f['PubHash']);
    }
    elseif ($err !== '') { $f['State'] = 'error'; $f['Error'] = $err; }
    elseif ($job['op'] === 'delete') { $f['State'] = 'offline'; unset($f['Error'], $f['Url'], $f['PubHash']); }
    else { $f['State'] = 'live'; $f['Published'] = gmdate('c'); unset($f['Error']); }
    crm_write($r['id'], $f);
    if (PHP_SAPI === 'cli' && $job['op'] === 'write') {
      $msgs[] = $err !== '' ? ['title' => '⚠️ Proposal-Seite nicht veröffentlicht', 'body' => $err, 'url' => './?open=crm&deal=' . ($f['Deal'] ?? ''), 'tag' => 'prop-' . $r['id']]
        : ['title' => '✅ Proposal-Seite ist online', 'body' => (string)($f['Name'] ?? '') . "\n" . (string)($f['Url'] ?? ''), 'url' => './?open=crm&deal=' . ($f['Deal'] ?? ''), 'tag' => 'prop-' . $r['id']];
    }
  }
  return $msgs;
}
