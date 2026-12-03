<?php
/* Shared gate for Vision's PHP endpoints (second-opinion review fix, 2026-11-24).
   Two cheap layers:
   1) A custom header that only Vision's own page and extension send.
      A web page cannot add a custom header cross-origin without a CORS
      preflight we never grant, so drive-by browser calls die here.
      (A determined non-browser caller can copy the header out of the
      page source — it is a turnstile, not a vault. The vault layer is
      the rate limit below, plus the keys staying server-side.)
   2) A per-IP, per-endpoint rate limit kept in the system temp dir.
      The counter update holds one flock across the whole
      read-modify-write, so two requests landing in the same second
      cannot both read the old count and slip under the limit
      (atomic limiter, safe batch 2026-11-30). */

function vision_require_client() {
  $h = isset($_SERVER['HTTP_X_VISION_CLIENT']) ? $_SERVER['HTTP_X_VISION_CLIENT'] : '';
  if ($h !== 'vision-1') {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'forbidden']);
    exit;
  }
}

function vision_rate_limit($bucket, $maxPerMinute) {
  $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
  $dir = sys_get_temp_dir() . '/vision-rl';
  if (!is_dir($dir)) @mkdir($dir, 0700, true);
  $file = $dir . '/vision-rl-' . $bucket . '-' . md5($ip) . '.json';
  $now = time();
  $fp = @fopen($file, 'c+');
  if ($fp === false) {
    /* Fail closed: if the counter cannot be opened we cannot prove the
       caller is under the limit, so answer as if it were hit instead of
       waving the request through. */
    http_response_code(429);
    header('Content-Type: application/json; charset=utf-8');
    header('Retry-After: 60');
    echo json_encode(['error' => 'rate_limited', 'message' => 'Too many requests — give it a minute.']);
    exit;
  }
  /* One lock across read + increment + write: the old code read the file
     unlocked and only locked the write, so the race survived. */
  flock($fp, LOCK_EX);
  $raw = stream_get_contents($fp);
  $rec = json_decode($raw ? $raw : '', true);
  if (!is_array($rec) || $now - (int) (isset($rec['t']) ? $rec['t'] : 0) >= 60) $rec = ['t' => $now, 'n' => 0];
  $rec['n'] = (int) $rec['n'] + 1;
  ftruncate($fp, 0);
  rewind($fp);
  fwrite($fp, json_encode($rec));
  fflush($fp);
  flock($fp, LOCK_UN);
  fclose($fp);
  if ($rec['n'] > $maxPerMinute) {
    $retry = 60 - ($now - (int) $rec['t']);
    if ($retry < 1) $retry = 1;
    http_response_code(429);
    header('Content-Type: application/json; charset=utf-8');
    header('Retry-After: ' . $retry);
    echo json_encode(['error' => 'rate_limited', 'message' => 'Too many requests — give it a minute.']);
    exit;
  }
}
