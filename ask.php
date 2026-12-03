<?php
/* Vision ask endpoint — the Apple Watch (Shortcut) door.
   Dictate on the watch -> Shortcut sends the question here -> this
   asks Vision's own engine and returns one short spoken answer as JSON:
     {"ok": true, "answer": "...", "source": "model"}
   A Shortcut reads the "answer" value and speaks it with Speak Text.

   Design notes (2026-11-25, built from the live site code, not deployed yet):
   - Same gate as api.php/search.php: the caller must send the
     X-Vision-Client: vision-1 header (Shortcuts can send custom headers
     in "Get Contents of URL"). A bare browser visit without it gets 403.
   - Same config as api.php: vision-config.php on the SERVER is read at
     runtime, so this uses whatever engine the site already points at
     (Hostless qwen2.5-coder-0.5b since 2026-11-25). Deploy ONLY this file
     — do NOT re-upload the local vision-config.php, which still holds the
     old dead trycloudflare address.
   - No token cap, per his word 2026-11-25 ("unlimited, do not use
     tokens"). The answer is kept short by the system prompt instead,
     because a watch speaks the answer aloud.
   - Curl timeout is 55s: Apple Shortcuts gives up on a request after
     about 60s, so the endpoint must answer or fail before that.
   - Brain facts are NOT attached server-side in this version — the brain
     lives in the page (brain-web.json) and this endpoint talks to the
     engine only. General questions answer fine; questions that need a
     specific brain fact may answer from the model alone. That is the
     known v1 limit, stated plainly, not hidden.
   - On engine failure this still returns HTTP 200 with a spoken
     apology in "answer" and "ok": false, so the Shortcut speaks
     something useful instead of failing silently on the wrist. */

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/* Gate: only Vision's own clients call this (see vision-guard.php). */
require __DIR__ . '/vision-guard.php';
vision_require_client();

$cfgFile = __DIR__ . '/vision-config.php';
if (is_file($cfgFile)) { include $cfgFile; }

if (isset($_GET['ping'])) {
  vision_rate_limit('ask-ping', 30);
  /* Honest ping, same as api.php: "ok" only if the engine itself answers.
     The old version reported ok unconditionally, which hid a dead engine.
     The endpoint address stays server-side — only the verdict is returned. */
  if (!isset($VISION_ENDPOINT) || !$VISION_ENDPOINT) {
    echo json_encode(['ok' => false, 'message' => 'no engine configured']);
    exit;
  }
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
  echo json_encode([
    'ok'      => $ok,
    'message' => $ok ? 'connected' : 'endpoint not answering',
  ]);
  exit;
}

vision_rate_limit('ask', 20);

/* Question: GET ?q= (simplest for Shortcuts) or POST {"q": "..."}. */
$q = '';
if (isset($_GET['q'])) {
  $q = trim((string) $_GET['q']);
} else {
  $raw = file_get_contents('php://input');
  $in = json_decode($raw, true);
  if (is_array($in) && isset($in['q'])) $q = trim((string) $in['q']);
}
if ($q === '') {
  http_response_code(400);
  echo json_encode(['ok' => false, 'answer' => '', 'error' => 'bad_request', 'message' => 'q required']);
  exit;
}
/* A dictated question is a sentence or two, not a document.
   Multibyte-safe cap: byte-based substr could cut a UTF-8 character in
   half and make json_encode fail downstream (build 2026-11-29-28). */
if (mb_strlen($q, 'UTF-8') > 1000) $q = mb_substr($q, 0, 1000, 'UTF-8');

if (!isset($VISION_ENDPOINT) || !$VISION_ENDPOINT) {
  echo json_encode(['ok' => false, 'answer' => 'Vision has no engine configured right now.', 'error' => 'no_engine']);
  exit;
}

$model = isset($VISION_MODEL) && $VISION_MODEL ? $VISION_MODEL : 'qwen2.5-coder-0.5b';
$key = isset($VISION_KEY) ? $VISION_KEY : '';
$url = rtrim($VISION_ENDPOINT, '/') . '/chat/completions';

$system = 'You are Vision, a personal assistant answering on an Apple Watch. '
  . 'Answer the question in one to three short sentences, in plain spoken words. '
  . 'No markdown, no headings, no bullet lists, no code blocks, no preamble like "Sure" or "Here is". '
  . 'If the user asked for code, give the shortest correct version with no explanation. '
  . 'Be concise, concrete and honest; if you do not know, say so in one sentence.';

$payload = [
  'model'       => $model,
  'messages'    => [
    ['role' => 'system', 'content' => $system],
    ['role' => 'user',   'content' => $q],
  ],
  'temperature' => 0.7,
];
/* No max_tokens: his engine, his call — it generates until it finishes. */

$ch = curl_init($url);
curl_setopt_array($ch, [
  CURLOPT_POST           => true,
  CURLOPT_POSTFIELDS     => json_encode($payload),
  CURLOPT_RETURNTRANSFER => true,
  CURLOPT_CONNECTTIMEOUT => 6,
  CURLOPT_TIMEOUT        => 55,
  CURLOPT_HTTPHEADER     => [
    'Content-Type: application/json',
    'Authorization: Bearer ' . $key,
  ],
]);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

if ($body === false || $code >= 400) {
  /* The raw curl error can embed the upstream engine address — log it
     server-side, return only a generic detail. */
  error_log('vision ask: engine unreachable: ' . ($err ? $err : ('engine HTTP ' . $code)));
  echo json_encode([
    'ok'     => false,
    'answer' => 'Sorry — Vision’s engine isn’t answering right now. Try again in a minute.',
    'error'  => 'engine_unreachable',
    'detail' => 'engine unreachable',
  ]);
  exit;
}

$j = json_decode($body, true);
$text = isset($j['choices'][0]['message']['content']) ? trim((string) $j['choices'][0]['message']['content']) : '';
if ($text === '') {
  echo json_encode([
    'ok'     => false,
    'answer' => 'Sorry — Vision came back empty. Try asking it a different way.',
    'error'  => 'empty_answer',
  ]);
  exit;
}

/* Make it speakable: strip markdown the engine may still emit. */
$text = str_replace(['**', '__', '## ', '# '], '', $text);
$text = preg_replace('/```[a-z]*\s*/i', '', $text);
$text = preg_replace('/`([^`]*)`/', '$1', $text);
$text = trim(preg_replace('/[ \t]+/u', ' ', $text));

echo json_encode([
  'ok'     => true,
  'answer' => $text,
  'source' => 'model',
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
