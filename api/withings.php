<?php
// Withings-Waage: OAuth + Abgleich der Messungen in die Gewicht-Tabelle
require_once __DIR__ . '/withings_lib.php';
$action = $_GET['action'] ?? 'status';

if ($action === 'callback') {
  // Withings prüft die Callback-URL beim Anlegen der App per Aufruf ohne Parameter
  if (empty($_GET['state']) && empty($_GET['code'])) { header('Content-Type: text/plain'); exit('OK'); }
  $state = (string)($_GET['state'] ?? ''); kg_settings_init(); $uid = null;
  foreach (kg_db()->query('SELECT DISTINCT user_id FROM settings')->fetchAll(PDO::FETCH_COLUMN) as $u) {
    $s = kg_get((int)$u, 'withings_state');
    if ($s && hash_equals($s['v'], $state) && $s['exp'] > time()) { $uid = (int)$u; break; }
  }
  if ($uid === null) { http_response_code(400); exit('Ungültiger oder abgelaufener Anmeldevorgang.'); }
  kg_set($uid, 'withings_state', null);
  $tok = empty($_GET['code']) ? null : w_token_request($uid, ['grant_type' => 'authorization_code', 'code' => (string)$_GET['code'], 'redirect_uri' => w_redirect_uri()]);
  kg_back_to_app('open=settings&withings=' . ($tok ? 'ok' : 'error'));
}

$uid = kg_require_user();
$in = kg_input();

try {
switch ($action) {
  case 'status':
    $cfg = kg_get($uid, 'withings_cfg'); $tok = kg_get($uid, 'withings_tok');
    kg_json(['configured' => !empty($cfg['client_id']), 'connected' => !empty($tok['refresh']), 'lastSync' => $tok['lastSync'] ?? null, 'lastError' => $tok['lastError'] ?? null, 'lastErrorTs' => $tok['lastErrorTs'] ?? null, 'redirect_uri' => w_redirect_uri()]);

  case 'config':
    $cid = trim((string)($in['client_id'] ?? '')); $sec = trim((string)($in['client_secret'] ?? ''));
    if (strlen($cid) < 20 || strlen($sec) < 20) kg_json(['error' => ['message' => 'Client-ID oder Secret sieht nicht richtig aus.']], 400);
    kg_set($uid, 'withings_cfg', ['client_id' => $cid, 'client_secret' => $sec]);
    kg_json(['ok' => true]);

  case 'connect':
    $cfg = kg_get($uid, 'withings_cfg');
    if (empty($cfg['client_id'])) kg_json(['error' => ['message' => 'Zuerst Client-ID und Secret eintragen.']], 400);
    $state = bin2hex(random_bytes(16)); kg_set($uid, 'withings_state', ['v' => $state, 'exp' => time() + 900]);
    kg_json(['url' => 'https://account.withings.com/oauth2_user/authorize2?' . http_build_query(['response_type' => 'code', 'client_id' => $cfg['client_id'], 'scope' => 'user.metrics', 'redirect_uri' => w_redirect_uri(), 'state' => $state])]);

  case 'disconnect':
    kg_set($uid, 'withings_tok', null);
    kg_json(['ok' => true]);

  case 'sync':
    kg_json(w_sync($uid, !empty($_GET['full'])));
}
} catch (WithingsError $e) {
  kg_json(['error' => array_filter(['type' => $e->type, 'message' => $e->getMessage()])], $e->getCode() ?: 502);
}
kg_json(['error' => ['message' => 'Unbekannte Aktion']], 400);
