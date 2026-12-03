<?php
/* Vision model proxy — keeps the router key on the server, never in the page.
   Endpoint + key + preferred model live in vision-config.php next to this file.

   Keep this cheap: free hosting kills the PHP pool if one request holds a
   worker too long (that surfaces as 502 Bad Gateway for the whole account).
   So: one attempt, hard 80s timeout, no fallback model. (The single
   exception is the leak retry below: if an answer comes back with the
   model's scratchpad showing, the SAME request is retried once — same
   model, same timeout — before anything is served.) (45s since
   2026-11-25: Vision's own engine on Hostless generates ~6 tokens/s on its
   half CPU, so 22s cut off nearly every real answer mid-generation. 80s +
   no token cap later the same day, at the owner's word — the engine is his
   own, there is no per-token meter; answers run until the model finishes,
   bounded only by its context window and this timeout.) */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://vision.page.gd');
header('Access-Control-Allow-Headers: Content-Type, X-Vision-Client');
header('Access-Control-Allow-Methods: POST, OPTIONS, GET');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/* Gate: only Vision's own page/extension call this (see vision-guard.php). */
require __DIR__ . '/vision-guard.php';
vision_require_client();

$cfgFile = __DIR__ . '/vision-config.php';
if (is_file($cfgFile)) { include $cfgFile; }

if (!isset($VISION_ENDPOINT) || !$VISION_ENDPOINT) {
  echo json_encode(['error' => 'no_engine', 'message' => 'No engine configured yet.']);
  exit;
}

if (isset($_GET['ping'])) {
  vision_rate_limit('api-ping', 30);
  /* Honest ping: "ok" only if the engine endpoint itself answers.
     A configured-but-dead endpoint (an expired tunnel, a sleeping host)
     must report NOT ok — the old version echoed ok:true whenever a config
     existed, which made the page believe a dead engine was alive. */
  $probeUrl = rtrim($VISION_ENDPOINT, '/') . '/models';
  $ch = curl_init($probeUrl);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT        => 4,
    CURLOPT_NOBODY         => false,
  ]);
  curl_exec($ch);
  $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  $ok = ($code === 200);
  /* The endpoint address itself stays server-side — the page only needs
     the verdict (it used to be echoed here, which leaked it to anyone). */
  echo json_encode([
    'ok'      => $ok,
    'message' => $ok ? 'connected' : 'endpoint not answering',
  ]);
  exit;
}

vision_rate_limit('api', 40);

$raw = file_get_contents('php://input');
$in  = json_decode($raw, true);
if (!is_array($in) || empty($in['messages'])) {
  http_response_code(400);
  echo json_encode(['error' => 'bad_request', 'message' => 'messages[] required']);
  exit;
}
/* Size caps: a chat turn is a handful of messages, not a document dump. */
if (count($in['messages']) > 12) {
  http_response_code(400);
  echo json_encode(['error' => 'bad_request', 'message' => 'too many messages']);
  exit;
}
$totalChars = 0;
foreach ($in['messages'] as $m) { $totalChars += strlen((string) (isset($m['content']) ? $m['content'] : '')); }
if ($totalChars > 20000) {
  http_response_code(400);
  echo json_encode(['error' => 'bad_request', 'message' => 'messages too large']);
  exit;
}

/* No token cap: the caller's max_tokens is passed through only if they
   set a positive one; otherwise the field is omitted entirely and the
   engine generates until it finishes on its own (his engine, his call). */
$maxTokens = isset($in['max_tokens']) ? (int) $in['max_tokens'] : 0;
if ($maxTokens < 0) $maxTokens = 0;

$temperature = isset($in['temperature']) ? (float) $in['temperature'] : 0.7;
if ($temperature < 0)   $temperature = 0;
if ($temperature > 1.5) $temperature = 1.5;
$key = isset($VISION_KEY) ? $VISION_KEY : '';
$url = rtrim($VISION_ENDPOINT, '/') . '/chat/completions';

/* A reasoning model can dump its plan into `content` instead of answering. */
function vision_leaked($text) {
  $low = strtolower(substr($text, 0, 120));
  foreach (['first, i need', 'let me', 'i need to', 'the user asks', 'the user wants',
            'we need to', 'okay,', 'so, i must', 'i should think'] as $b) {
    if (strpos($low, $b) !== false) return true;
  }
  return false;
}

/* Cut a leaked scratchpad opening: drop everything through the end of the
   first sentence (the first '. ' or ".\n" boundary) when what remains is
   a real answer of at least 40 chars. Null when there is no clean cut. */
function vision_strip_leak($text) {
  $dotSpace = strpos($text, '. ');
  $dotNl = strpos($text, ".\n");
  $cut = false;
  if ($dotSpace !== false) $cut = $dotSpace;
  if ($dotNl !== false && ($cut === false || $dotNl < $cut)) $cut = $dotNl;
  if ($cut === false) return null;
  $rest = trim(substr($text, $cut + 1));
  if (strlen($rest) < 40) return null;
  return $rest;
}

function vision_try($url, $key, $model, $messages, $temperature, $maxTokens) {
  $payload = [
    'model'       => $model,
    'messages'    => $messages,
    'temperature' => $temperature,
  ];
  if ($maxTokens > 0) $payload['max_tokens'] = $maxTokens;
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => json_encode($payload),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 6,
    CURLOPT_TIMEOUT        => 80,
    CURLOPT_HTTPHEADER     => [
      'Content-Type: application/json',
      'Authorization: Bearer ' . $key,
    ],
  ]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  $err  = curl_error($ch);
  curl_close($ch);
  /* Third element: the raw body when the only problem is a leak, so the
     caller can retry / strip instead of discarding a real answer. */
  if ($body === false) return [null, $err ? $err : 'curl failed', null];
  if ($code >= 400)    return [null, 'engine HTTP ' . $code, null];
  $j = json_decode($body, true);
  $text = isset($j['choices'][0]['message']['content']) ? trim($j['choices'][0]['message']['content']) : '';
  $fin  = isset($j['choices'][0]['finish_reason']) ? $j['choices'][0]['finish_reason'] : '';
  if ($text === '')                            return [null, 'empty answer from ' . $model, null];
  if ($fin === 'length' && strlen($text) < 40) return [null, 'truncated answer from ' . $model, null];
  if (vision_leaked($text))                     return [null, 'scratchpad leak from ' . $model, $body];
  return [$body, null, null];
}

$preferred = isset($VISION_MODEL) && $VISION_MODEL ? $VISION_MODEL : 'qwen3.8-27b';
$asked = isset($in['model']) ? trim((string) $in['model']) : '';
/* Model allowlist: the engine is Vision's own model only. Whatever the
   caller asks for ('auto', 'vision', anything) resolves to the preferred
   model — there is no fallback to another company's engine. One attempt;
   a failure goes to the honest 502 below. */
$first = $preferred;

list($out, $err, $leakBody) = vision_try($url, $key, $first, $in['messages'], $temperature, $maxTokens);

if ($out === null && $leakBody !== null) {
  /* The engine answered, but the answer opens with scratchpad ("Let me
     think…", "Okay, the user asks…") — the old code discarded answers
     like that wholesale and reported a fake outage. Retry the same
     request once: the engine usually answers cleanly the second time.
     If it leaks again, cut the leaked first sentence when a real answer
     follows it; if there is no clean cut, serve the retry's text as-is —
     a slightly meta opening is better than a fake 502. */
  list($out2, $err2, $leakBody2) = vision_try($url, $key, $first, $in['messages'], $temperature, $maxTokens);
  if ($out2 !== null) {
    $out = $out2;
    $err = null;
  } else if ($leakBody2 !== null) {
    $j2 = json_decode($leakBody2, true);
    $t2 = isset($j2['choices'][0]['message']['content']) ? trim($j2['choices'][0]['message']['content']) : '';
    $stripped = ($t2 !== '') ? vision_strip_leak($t2) : null;
    if ($stripped !== null) {
      $j2['choices'][0]['message']['content'] = $stripped;
      $out = json_encode($j2);
    } else {
      $out = $leakBody2;
    }
    if ($out !== null) $err = null;
  }
}

if ($out === null) {
  /* The raw error can embed the upstream engine address (curl errors do) —
     log it server-side, tell the caller only that the engine is down. */
  error_log('vision api: engine unreachable: ' . $err);
  http_response_code(502);
  echo json_encode(['error' => 'engine_unreachable', 'message' => 'engine unreachable']);
  exit;
}

echo $out;
