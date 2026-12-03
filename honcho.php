<?php
/* Vision -> Honcho proxy. Keeps the API key server-side.
   Writes disabled 2026-11-29 by owner decision (audit M1); search/status remain. */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://vision.page.gd');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Vision-Client');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/* Gate: only Vision's own page calls this (see vision-guard.php). */
require __DIR__ . '/vision-guard.php';
vision_require_client();
vision_rate_limit('honcho', 60);

require __DIR__ . '/vision-config.php';
if (empty($HONCHO_KEY)) { echo json_encode(['error' => 'no_key']); exit; }

$ws = isset($HONCHO_WORKSPACE) ? $HONCHO_WORKSPACE : 'vision';
$session = isset($HONCHO_SESSION) ? $HONCHO_SESSION : 'vision_session';

function honcho_request($method, $path, $body) {
  global $HONCHO_KEY;
  $ch = curl_init('https://api.honcho.dev' . $path);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $HONCHO_KEY, 'Content-Type: application/json'],
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT        => 15,
  ]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
  $resp = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return [$code, $resp === false ? '' : $resp];
}

$action = isset($_GET['action']) ? $_GET['action'] : 'search';

if ($action === 'status') {
  list($code, $resp) = honcho_request('POST', '/v3/workspaces', ['id' => $ws]);
  echo json_encode(['connected' => $code >= 200 && $code < 300, 'http' => $code]);
  exit;
}

if ($action === 'search') {
  $q = isset($_GET['q']) ? $_GET['q'] : '';
  if ($q === '') { echo json_encode(['results' => []]); exit; }
  list($code, $resp) = honcho_request('POST', '/v3/workspaces/' . $ws . '/sessions/' . $session . '/search', ['query' => $q, 'limit' => 8]);
  $j = json_decode($resp, true);
  $out = [];
  foreach (($j ?? []) as $m) {
    $out[] = ['title' => 'memory', 'snippet' => $m['content'] ?? '', 'id' => $m['id'] ?? null];
  }
  echo json_encode(['results' => $out, 'http' => $code]);
  exit;
}

if ($action === 'add') {
  /* Writes disabled 2026-11-29 by owner decision (audit M1): the write
     endpoint was protected only by a public header, so memory saving is
     off on the public site. Short-circuit before any rate-limit/upstream
     code runs; the old add code below is unreachable. */
  http_response_code(403);
  echo json_encode(['error' => 'writes_disabled']);
  exit;
  /* Writes get their own tighter limit (10/min/IP) on top of the general
     60/min — reads/search/status keep the general one. Shrinks the window
     for memory-store abuse until writes get a real credential of their own. */
  vision_rate_limit('honcho-add', 10);
  $input = json_decode(file_get_contents('php://input'), true);
  $content = isset($input['content']) ? $input['content'] : '';
  if ($content === '') { echo json_encode(['error' => 'no_content']); exit; }
  if (is_string($content) && strlen($content) > 10240) { echo json_encode(['error' => 'content_too_large']); exit; }
  list($code, $resp) = honcho_request('POST', '/v3/workspaces/' . $ws . '/sessions/' . $session . '/messages', [
    'messages' => [['peer_id' => 'user', 'content' => $content]]
  ]);
  $j = json_decode($resp, true);
  $id = (is_array($j) && isset($j[0]['id'])) ? $j[0]['id'] : null;
  echo json_encode(['id' => $id, 'status' => $id ? 'done' : 'error', 'http' => $code]);
  exit;
}

echo json_encode(['error' => 'unknown_action']);
