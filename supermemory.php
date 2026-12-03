<?php
/* Vision -> Supermemory proxy. Keeps the API key server-side.
   Actions: search (GET ?action=search&q=...), add (POST ?action=add with JSON {content}).
   Writes disabled 2026-11-29 by owner decision (audit M1); search/status remain. */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://vision.page.gd');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Vision-Client');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/* Gate: Vision's stored memories are not world-readable/writable —
   only Vision's own page calls this (see vision-guard.php). */
require __DIR__ . '/vision-guard.php';
vision_require_client();
vision_rate_limit('supermemory', 60);

require __DIR__ . '/vision-config.php';
if (empty($SUPERMEMORY_KEY)) { echo json_encode(['error' => 'no_key']); exit; }

$base = 'https://api.supermemory.ai';
$action = isset($_GET['action']) ? $_GET['action'] : 'search';
$container = isset($SUPERMEMORY_CONTAINER) ? $SUPERMEMORY_CONTAINER : 'vision';

function sm_request($method, $path, $body) {
  global $SUPERMEMORY_KEY;
  $ch = curl_init('https://api.supermemory.ai' . $path);
  $hdrs = ['Authorization: Bearer ' . $SUPERMEMORY_KEY, 'Content-Type: application/json'];
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_HTTPHEADER     => $hdrs,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT        => 15,
  ]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
  $resp = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return [$code, $resp === false ? '' : $resp];
}

if ($action === 'search') {
  $q = isset($_GET['q']) ? $_GET['q'] : '';
  if ($q === '') { echo json_encode(['results' => []]); exit; }
  list($code, $resp) = sm_request('POST', '/v3/search', [
    'q' => $q, 'containerTag' => $container, 'limit' => 8
  ]);
  $j = json_decode($resp, true);
  $out = [];
  foreach (($j['results'] ?? []) as $res) {
    $chunks = $res['chunks'] ?? [];
    if ($chunks) foreach ($chunks as $c) $out[] = ['title' => $res['title'] ?? 'memory', 'snippet' => $c['content'] ?? '', 'id' => $res['documentId'] ?? null];
    else $out[] = ['title' => $res['title'] ?? 'memory', 'snippet' => $res['summary'] ?? '', 'id' => $res['documentId'] ?? null];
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
  vision_rate_limit('supermemory-add', 10);
  $input = json_decode(file_get_contents('php://input'), true);
  $content = isset($input['content']) ? $input['content'] : '';
  if ($content === '') { echo json_encode(['error' => 'no_content']); exit; }
  if (is_string($content) && strlen($content) > 10240) { echo json_encode(['error' => 'content_too_large']); exit; }
  list($code, $resp) = sm_request('POST', '/v3/documents', [
    'content' => $content, 'containerTag' => $container, 'metadata' => ['source' => 'vision.page.gd']
  ]);
  $j = json_decode($resp, true);
  echo json_encode(['id' => $j['id'] ?? null, 'status' => $j['status'] ?? null, 'http' => $code]);
  exit;
}

if ($action === 'status') {
  list($code, $resp) = sm_request('GET', '/v3/settings', null);
  echo json_encode(['connected' => $code >= 200 && $code < 300, 'http' => $code]);
  exit;
}

echo json_encode(['error' => 'unknown_action']);
