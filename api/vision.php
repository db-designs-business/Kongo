<?php
// Vision Board: Bilder mit Bildunterschrift, liegen in der SQLite-Datenbank (damit sie mit gesichert werden)
require_once __DIR__ . '/lib.php';
$uid = kg_require_user();
$action = $_GET['action'] ?? 'list';
$db = kg_db();
$db->exec('CREATE TABLE IF NOT EXISTS vision (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, caption TEXT NOT NULL DEFAULT \'\', mime TEXT NOT NULL, data BLOB NOT NULL, pos INTEGER NOT NULL DEFAULT 0, created TEXT NOT NULL)');

switch ($action) {
  case 'list':
    $st = $db->prepare('SELECT id, caption, pos, created FROM vision WHERE user_id=? ORDER BY pos, created');
    $st->execute([$uid]);
    kg_json(['items' => $st->fetchAll(PDO::FETCH_ASSOC)]);

  case 'img':
    $st = $db->prepare('SELECT mime, data FROM vision WHERE user_id=? AND id=?');
    $st->execute([$uid, (string)($_GET['id'] ?? '')]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) { http_response_code(404); exit; }
    header('Cache-Control: private, max-age=2592000, immutable');
    kg_send_attachment('vision.jpg', $r['mime'], $r['data'], false);

  case 'add':
    $in = kg_input();
    $data = base64_decode((string)($in['data'] ?? ''), true);
    if ($data === false || strlen($data) < 100) kg_json(['error' => ['message' => 'Bild konnte nicht gelesen werden.']], 400);
    if (strlen($data) > 4 * 1024 * 1024) kg_json(['error' => ['message' => 'Bild zu groß (max. 4 MB).']], 413);
    $info = @getimagesizefromstring($data);
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) kg_json(['error' => ['message' => 'Nur JPG, PNG, WebP oder GIF.']], 400);
    $cnt = $db->prepare('SELECT COUNT(*), COALESCE(MAX(pos), 0) FROM vision WHERE user_id=?'); $cnt->execute([$uid]);
    [$n, $max] = $cnt->fetch(PDO::FETCH_NUM);
    if ($n >= 40) kg_json(['error' => ['message' => 'Maximal 40 Bilder.']], 400);
    $id = bin2hex(random_bytes(8));
    $st = $db->prepare('INSERT INTO vision(id,user_id,caption,mime,data,pos,created) VALUES(?,?,?,?,?,?,?)');
    $st->bindValue(1, $id); $st->bindValue(2, $uid); $st->bindValue(3, mb_substr(trim((string)($in['caption'] ?? '')), 0, 120));
    $st->bindValue(4, $mime); $st->bindValue(5, $data, PDO::PARAM_LOB); $st->bindValue(6, (int)$max + 1); $st->bindValue(7, gmdate('c'));
    $st->execute();
    kg_json(['ok' => true, 'id' => $id]);

  case 'caption':
    $in = kg_input();
    $db->prepare('UPDATE vision SET caption=? WHERE user_id=? AND id=?')->execute([mb_substr(trim((string)($in['caption'] ?? '')), 0, 120), $uid, (string)($in['id'] ?? '')]);
    kg_json(['ok' => true]);

  case 'order':
    $in = kg_input(); $st = $db->prepare('UPDATE vision SET pos=? WHERE user_id=? AND id=?');
    foreach (array_values((array)($in['ids'] ?? [])) as $i => $id) $st->execute([$i, $uid, (string)$id]);
    kg_json(['ok' => true]);

  case 'delete':
    $in = kg_input();
    $db->prepare('DELETE FROM vision WHERE user_id=? AND id=?')->execute([$uid, (string)($in['id'] ?? '')]);
    kg_json(['ok' => true]);
}
kg_json(['error' => ['message' => 'Unbekannte Aktion']], 400);
