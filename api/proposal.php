<?php
// Proposal-Seiten zu CRM-Karten.
//   GET  ?action=list                      -> { items:[{deal,slug,state,url,dirty}] }   (für die Anzeige im CRM)
//   GET  ?action=get&deal=REC              -> Einstellungen, Chat, Status (legt den Entwurf beim ersten Aufruf an)
//   GET  ?action=preview&deal=REC          -> die Seite als HTML (für die Vorschau im Editor)
//   POST ?action=chat    {deal, message}   -> Claude ändert die Einstellungen
//   POST ?action=undo    {deal}            -> letzte Änderung zurücknehmen
//   POST ?action=reset   {deal}            -> zurück auf die Startwerte aus der Karte
//   POST ?action=publish {deal, slug}      -> Seite in die Warteschlange (Cronjob stellt sie online)
//   POST ?action=unpublish {deal}          -> Seite wieder von der Homepage nehmen
//   GET  ?action=status&deal=REC           -> prüft, ob die Seite schon online ist
require __DIR__ . '/proposal_lib.php';
$uid = kg_require_user();
$action = (string)($_GET['action'] ?? 'get');
$in = kg_input();
$fail = fn(string $m, int $code = 400) => kg_json(['error' => ['message' => $m]], $code);

if ($action === 'list') {
  kg_json(['items' => array_map(fn($r) => ['deal' => $r['f']['Deal'] ?? '', 'slug' => $r['f']['Slug'] ?? '', 'state' => $r['f']['State'] ?? 'draft', 'url' => $r['f']['Url'] ?? '',
    'dirty' => ($r['f']['State'] ?? '') === 'live' && ($r['f']['PubHash'] ?? '') !== prop_hash(prop_config($r))], prop_rows($uid))]);
}

$dealId = (string)($_GET['deal'] ?? ($in['deal'] ?? ''));
if (!preg_match('/^rec[A-Za-z0-9]{14}$/', $dealId)) $fail('Karte fehlt.');
$deal = prop_deal($uid, $dealId);
if (!$deal) $fail('Karte nicht gefunden.', 404);
$row = prop_get_or_create($uid, $deal);
$url = fn(string $slug) => PROP_SITE . '/proposal/' . $slug . '/';

switch ($action) {
  case 'get':
    kg_json(prop_public($row, $uid));

  case 'preview':
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex, nofollow');
    echo prop_page_html(prop_config($row), $row['id'], true);
    exit;

  case 'chat':
    $msg = prop_str($in['message'] ?? '', 4000);
    if ($msg === '') $fail('Bitte schreib, was geändert werden soll.');
    @set_time_limit(180);
    $res = prop_ai($uid, $row, $msg, $deal);
    if (isset($res['error'])) $fail($res['error'], 502);
    $old = prop_config($row);
    $chat = prop_chat($row);
    $chat[] = ['r' => 'u', 't' => $msg, 'd' => gmdate('c')];
    $chat[] = ['r' => 'a', 't' => $res['reply'], 'd' => gmdate('c')];
    $row['f']['Chat'] = json_encode(array_slice($chat, -60), JSON_UNESCAPED_UNICODE);
    if (prop_hash($res['config']) !== prop_hash($old)) {
      $row['f']['Prev'] = json_encode((object)$old, JSON_UNESCAPED_UNICODE);
      $row['f']['Config'] = json_encode((object)$res['config'], JSON_UNESCAPED_UNICODE);
    }
    $row['f']['Geaendert'] = gmdate('c');
    prop_save($row);
    kg_json(prop_public($row, $uid) + ['reply' => $res['reply'], 'changed' => prop_hash($res['config']) !== prop_hash($old)]);

  case 'undo':
    if (!isset($row['f']['Prev'])) $fail('Es gibt nichts zum Zurücknehmen.');
    $cur = $row['f']['Config'] ?? '{}';
    $row['f']['Config'] = $row['f']['Prev']; $row['f']['Prev'] = $cur;
    $chat = prop_chat($row); $chat[] = ['r' => 'a', 't' => 'Letzte Änderung zurückgenommen.', 'd' => gmdate('c')];
    $row['f']['Chat'] = json_encode(array_slice($chat, -60), JSON_UNESCAPED_UNICODE);
    prop_save($row);
    kg_json(prop_public($row, $uid));

  case 'reset':
    $row['f']['Prev'] = $row['f']['Config'] ?? '{}';
    $row['f']['Config'] = json_encode((object)prop_initial($deal), JSON_UNESCAPED_UNICODE);
    $chat = prop_chat($row); $chat[] = ['r' => 'a', 't' => 'Zurück auf die Startwerte aus der Karte gesetzt.', 'd' => gmdate('c')];
    $row['f']['Chat'] = json_encode(array_slice($chat, -60), JSON_UNESCAPED_UNICODE);
    prop_save($row);
    kg_json(prop_public($row, $uid));

  case 'publish':
    $slug = prop_slugify((string)($in['slug'] ?? ($row['f']['Slug'] ?? '')));
    if (!prop_slug_ok($slug)) $fail('Der Ordnername darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten.');
    foreach (prop_rows($uid) as $o) if ($o['id'] !== $row['id'] && ($o['f']['Slug'] ?? '') === $slug && in_array($o['f']['State'] ?? '', ['live', 'queued'], true)) $fail('Der Ordnername „' . $slug . '“ wird schon von „' . ($o['f']['Name'] ?? 'einer anderen Karte') . '“ benutzt.');
    $cfg = prop_config($row);
    if (empty($cfg['client'])) $fail('Es fehlt noch der Kundenname auf der Seite.');
    prop_template(true);   // aktuelle Versionsnummer der Vorlage holen
    // Ordner umbenannt? Dann den alten von der Homepage nehmen
    $oldSlug = (string)($row['f']['Slug'] ?? '');
    $rename = $oldSlug !== '' && $oldSlug !== $slug && ($row['f']['State'] ?? '') === 'live';
    prop_enqueue('write', $slug, $row['id'], prop_page_html($cfg, $row['id']), $rename ? $oldSlug : '');
    $row['f']['Slug'] = $slug; $row['f']['Url'] = $url($slug); $row['f']['State'] = 'queued'; $row['f']['PubHash'] = prop_hash($cfg); $row['f']['Name'] = (string)($deal['f']['Name'] ?? ''); unset($row['f']['Error']);
    prop_save($row);
    prop_run_queue();   // klappt nur, wenn die Website in den Homepage-Ordner schreiben darf; sonst übernimmt der Cronjob
    $row = prop_row($uid, $dealId);
    kg_json(prop_public($row, $uid));

  case 'unpublish':
    $slug = (string)($row['f']['Slug'] ?? '');
    if (!in_array($row['f']['State'] ?? '', ['live', 'queued', 'error'], true) || !prop_slug_ok($slug)) $fail('Die Seite ist nicht online.');
    prop_enqueue('delete', $slug, $row['id']);
    $row['f']['State'] = 'queued_off'; unset($row['f']['Error']);
    prop_save($row);
    prop_run_queue();
    $row = prop_row($uid, $dealId);
    kg_json(prop_public($row, $uid));

  case 'status':
    kg_json(prop_public($row, $uid));
}
$fail('Unbekannte Aktion');
