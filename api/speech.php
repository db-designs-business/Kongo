<?php
// Sprechtraining: Aussprache-Analyse über Microsoft Azure Speech (Pronunciation Assessment).
// Der Azure-Key liegt verschlüsselt in den Einstellungen des Nutzers, nie im Code.
require_once __DIR__ . '/lib.php';
$uid = kg_require_user();
$action = $_GET['action'] ?? 'status';
$in = kg_input();

function sp_cfg(int $uid): ?array { $c = kg_get($uid, 'azure_speech'); return (is_array($c) && !empty($c['key']) && !empty($c['region'])) ? $c : null; }

// Ein Stück Audio (max. 30 s) bewerten lassen
function sp_assess(array $c, string $wav, string $ref): array {
  $params = ['ReferenceText' => $ref, 'GradingSystem' => 'HundredMark', 'Granularity' => 'Phoneme', 'Dimension' => 'Comprehensive',
    'EnableMiscue' => $ref !== '' ? 'True' : 'False', 'EnableProsodyAssessment' => 'True'];
  $url = 'https://' . rawurlencode($c['region']) . '.stt.speech.microsoft.com/speech/recognition/conversation/cognitiveservices/v1?language=de-DE&format=detailed';
  $r = kg_http('POST', $url, [
    'Ocp-Apim-Subscription-Key: ' . $c['key'],
    'Content-Type: audio/wav; codecs=audio/pcm; samplerate=16000',
    'Accept: application/json',
    'Pronunciation-Assessment: ' . base64_encode(json_encode($params, JSON_UNESCAPED_UNICODE)),
  ], $wav, 40);
  if ($r['code'] === 401 || $r['code'] === 403) throw new RuntimeException('Azure lehnt den Key ab. Bitte Key und Region prüfen.');
  if ($r['code'] >= 400 || !is_array($r['json'])) throw new RuntimeException('Azure-Fehler (' . $r['code'] . ')' . ($r['error'] ? ': ' . $r['error'] : ''));
  return $r['json'];
}

// WAV (16 kHz, 16 bit, mono) in Stücke von max. 28 s teilen
function sp_split_wav(string $wav): array {
  $pcm = substr($wav, 44); $max = 28 * 16000 * 2; $out = [];
  for ($o = 0; $o < strlen($pcm); $o += $max) {
    $part = substr($pcm, $o, $max); if (strlen($part) < 16000) break;   // Reste unter 0,5 s weglassen
    $out[] = 'RIFF' . pack('V', 36 + strlen($part)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($part)) . $part;
  }
  return $out;
}

switch ($action) {
  case 'status':
    $c = sp_cfg($uid);
    kg_json(['configured' => (bool)$c, 'region' => $c['region'] ?? '']);

  case 'save':
    $key = trim((string)($in['key'] ?? '')); $region = strtolower(trim((string)($in['region'] ?? '')));
    if ($key === '' && $region === '') { kg_set($uid, 'azure_speech', null); kg_json(['ok' => true, 'configured' => false]); }
    if (!preg_match('/^[a-z0-9]{2,40}$/', $region)) kg_json(['error' => ['message' => 'Region bitte so angeben, wie Azure sie zeigt, z. B. westeurope oder germanywestcentral.']], 400);
    if (strlen($key) < 20) kg_json(['error' => ['message' => 'Der Key sieht nicht vollständig aus.']], 400);
    // Key mit einer Mini-Anfrage prüfen (Token holen)
    $t = kg_http('POST', 'https://' . $region . '.api.cognitive.microsoft.com/sts/v1.0/issueToken', ['Ocp-Apim-Subscription-Key: ' . $key, 'Content-Length: 0'], '', 15);
    if ($t['code'] !== 200) kg_json(['error' => ['message' => 'Azure hat Key oder Region nicht akzeptiert (' . $t['code'] . ').']], 400);
    kg_set($uid, 'azure_speech', ['key' => $key, 'region' => $region]);
    kg_json(['ok' => true, 'configured' => true, 'region' => $region]);

  case 'tts':
    // Text mit natürlicher deutscher Stimme vorlesen lassen (MP3)
    $c = sp_cfg($uid); if (!$c) kg_json(['error' => ['message' => 'Aussprache-Analyse ist nicht eingerichtet.']], 409);
    $text = trim((string)($in['text'] ?? '')); if ($text === '' || mb_strlen($text) > 1500) kg_json(['error' => ['message' => 'Text fehlt oder ist zu lang.']], 400);
    $rate = max(-40, min(20, (int)($in['rate'] ?? 0)));
    $voice = preg_match('/^de-DE-[A-Za-z]+Neural$/', (string)($in['voice'] ?? '')) ? $in['voice'] : 'de-DE-ConradNeural';
    $ssml = "<speak version='1.0' xml:lang='de-DE'><voice name='" . $voice . "'><prosody rate='" . $rate . "%'>" . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</prosody></voice></speak>";
    $r = kg_http('POST', 'https://' . rawurlencode($c['region']) . '.tts.speech.microsoft.com/cognitiveservices/v1', [
      'Ocp-Apim-Subscription-Key: ' . $c['key'], 'Content-Type: application/ssml+xml',
      'X-Microsoft-OutputFormat: audio-24khz-48kbitrate-mono-mp3', 'User-Agent: kongrow'], $ssml, 40);
    if ($r['code'] !== 200 || !is_string($r['body']) || strlen($r['body']) < 200) kg_json(['error' => ['message' => 'Vorlesen fehlgeschlagen (' . $r['code'] . ').']], 502);
    header('Content-Type: audio/mpeg'); header('Cache-Control: private, max-age=86400');
    echo $r['body']; exit;

  case 'assess':
    $c = sp_cfg($uid); if (!$c) kg_json(['error' => ['message' => 'Aussprache-Analyse ist nicht eingerichtet.']], 409);
    $wav = base64_decode((string)($in['audio'] ?? ''), true);
    if ($wav === false || strlen($wav) < 16044 || substr($wav, 0, 4) !== 'RIFF') kg_json(['error' => ['message' => 'Audio fehlt oder ist kein WAV.']], 400);
    if (strlen($wav) > 12 * 1024 * 1024) kg_json(['error' => ['message' => 'Aufnahme zu lang.']], 413);
    $ref = trim((string)($in['text'] ?? ''));
    $parts = sp_split_wav($wav);
    if (count($parts) > 1) $ref = '';   // Vorgabetext lässt sich nicht sicher auf Stücke verteilen: dann frei bewerten
    $res = []; $words = []; $stats = [];
    $acc = ['AccuracyScore' => 0, 'FluencyScore' => 0, 'ProsodyScore' => 0, 'CompletenessScore' => 0, 'PronScore' => 0]; $wt = 0; $have = [];
    try {
      foreach (array_slice($parts, 0, 11) as $p) {
        $j = sp_assess($c, $p, $ref);
        // Mit Vorgabetext nichts erkannt: einmal ohne Vorgabe versuchen
        if ((($j['RecognitionStatus'] ?? '') !== 'Success' || empty($j['NBest'][0])) && $ref !== '') { $j = sp_assess($c, $p, ''); }
        $stats[] = $j['RecognitionStatus'] ?? '?';
        if (($j['RecognitionStatus'] ?? '') !== 'Success' || empty($j['NBest'][0])) continue;
        $nb = $j['NBest'][0]; $w = max(1, count($nb['Words'] ?? []));
        foreach ($acc as $k => $_) if (isset($nb[$k])) { $acc[$k] += $nb[$k] * $w; $have[$k] = ($have[$k] ?? 0) + $w; }
        $wt += $w; $res[] = $nb['Display'] ?? ($j['DisplayText'] ?? '');
        foreach ($nb['Words'] ?? [] as $x) {
          $ph = array_map(fn($p) => ['p' => $p['Phoneme'] ?? '', 's' => round($p['PronunciationAssessment']['AccuracyScore'] ?? $p['AccuracyScore'] ?? 0)], $x['Phonemes'] ?? []);
          $pa = $x['PronunciationAssessment'] ?? $x;
          $pros = $pa['Feedback']['Prosody'] ?? ($x['Feedback']['Prosody'] ?? []);
          $words[] = ['w' => $x['Word'] ?? '', 's' => round($pa['AccuracyScore'] ?? 0), 'e' => $pa['ErrorType'] ?? 'None', 'ph' => $ph,
            'br' => array_values(array_diff($pros['Break']['ErrorTypes'] ?? [], ['None'])), 'in' => array_values(array_diff($pros['Intonation']['ErrorTypes'] ?? [], ['None']))];
        }
      }
    } catch (RuntimeException $e) { kg_json(['error' => ['message' => $e->getMessage()]], 502); }
    if (!$wt) {
      $why = in_array('InitialSilenceTimeout', $stats) ? 'Am Anfang war zu lange Stille.' : (in_array('NoMatch', $stats) ? 'Die Sprache war zu leise oder undeutlich für die Erkennung.' : 'Status: ' . implode(', ', array_unique($stats)));
      kg_json(['error' => ['message' => 'Azure hat keine Sprache erkannt. ' . $why]], 422);
    }
    $scores = []; foreach ($acc as $k => $v) if (!empty($have[$k])) $scores[$k] = round($v / $have[$k], 1);
    kg_json(['ok' => true, 'scores' => $scores, 'text' => trim(implode(' ', $res)), 'words' => array_slice($words, 0, 400), 'scripted' => $ref !== '', 'parts' => count($parts)]);
}
kg_json(['error' => ['message' => 'Unbekannte Aktion']], 400);
