<?php
/* Vision web search — server-side fetch so results render inside the panel.
   Google returns a bot interstitial to servers, so DuckDuckGo HTML is primary,
   Bing is the fallback, and Wikipedia is the last resort. Keep it short: free
   hosting kills the PHP pool on long requests. */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://vision.page.gd');
header('Access-Control-Allow-Headers: Content-Type, X-Vision-Client');
header('Access-Control-Allow-Methods: GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

/* Gate: only Vision's own page/extension call this (see vision-guard.php). */
require __DIR__ . '/vision-guard.php';
vision_require_client();
vision_rate_limit('search', 30);

$q = isset($_GET['q']) ? trim($_GET['q']) : '';
if ($q === '') { echo json_encode(['error' => 'no_query', 'results' => []]); exit; }
/* A search query is a phrase, not a document — cap it at 300 chars. */
if (strlen($q) > 300) $q = substr($q, 0, 300);

/* Result cache (safe batch 2026-11-30): ten minutes per normalized query,
   in a private temp dir. Repeat questions are common (the page re-asks on
   every visit) and each uncached one costs a live scrape of DDG/Bing.
   This lookup runs only after the gate + rate limit above; only real,
   non-empty results are ever stored (see the bottom of this file), so a
   transient failure can never become ten minutes of "no results". */
function search_cache_dir() {
  $dir = sys_get_temp_dir() . '/vision-search-cache';
  if (!is_dir($dir)) @mkdir($dir, 0700, true);
  return $dir;
}

function search_cache_get($key) {
  $file = search_cache_dir() . '/' . $key . '.json';
  if (!is_file($file)) return null;
  if (time() - (int) @filemtime($file) >= 600) return null;
  $raw = @file_get_contents($file);
  if ($raw === false || $raw === '') return null;
  $j = json_decode($raw, true);
  if (!is_array($j) || empty($j['results'])) return null;
  return $raw;
}

function search_cache_put($key, $payload) {
  $dir = search_cache_dir();
  $fp = @fopen($dir . '/' . $key . '.json', 'c');
  if ($fp === false) return;
  if (flock($fp, LOCK_EX)) {
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, $payload);
    fflush($fp);
    flock($fp, LOCK_UN);
  }
  fclose($fp);
  /* Opportunistic sweep: drop entries older than the TTL so the cache
     dir cannot grow without bound. */
  $dh = @opendir($dir);
  if ($dh) {
    $now = time();
    while (($f = readdir($dh)) !== false) {
      if (substr($f, -5) !== '.json') continue;
      $p = $dir . '/' . $f;
      if ($now - (int) @filemtime($p) >= 600) @unlink($p);
    }
    closedir($dh);
  }
}

$cacheKey = sha1($q);
$cached = search_cache_get($cacheKey);
if ($cached !== null) { echo $cached; exit; }

function fetch_html($url, $seconds) {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 3,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT        => $seconds,
    CURLOPT_ENCODING       => '',
    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
    CURLOPT_HTTPHEADER     => ['Accept-Language: en-US,en;q=0.9'],
  ]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($body === false || $code >= 400) return null;
  return $body;
}

function clean_text($s) {
  $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  return trim(preg_replace('/\s+/u', ' ', $s));
}

function real_url($href) {
  if (strpos($href, 'uddg=') !== false) {
    $parts = parse_url($href);
    if (isset($parts['query'])) {
      parse_str($parts['query'], $qs);
      if (!empty($qs['uddg'])) return $qs['uddg'];
    }
  }
  if (strpos($href, '//') === 0) return 'https:' . $href;
  return $href;
}

function parse_ddg($html) {
  $out = [];
  if (!class_exists('DOMDocument')) return $out;
  $doc = new DOMDocument();
  libxml_use_internal_errors(true);
  $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
  libxml_clear_errors();
  $xp = new DOMXPath($doc);

  $links = $xp->query('//a[contains(@class,"result__a")]');
  $snips = $xp->query('//a[contains(@class,"result__snippet")] | //div[contains(@class,"result__snippet")]');
  $n = 0;    /* kept results — the 10-cap counts these */
  $idx = 0;  /* every link examined — snippet nodes are indexed by this,
                so a skipped ad can't shift later snippets onto the wrong
                titles (build 2026-11-29-28) */
  foreach ($links as $a) {
    if ($n >= 10) break;
    $myIdx = $idx;
    $idx++;

    /* drop sponsored rows: y.js redirects and result--ad blocks */
    $rawHref = $a->getAttribute('href');
    $node = $a;
    $isAd = (strpos($rawHref, 'y.js') !== false);
    for ($up = 0; $up < 4 && $node; $up++) {
      $cls = (string) $node->getAttribute('class');
      if (strpos($cls, 'result--ad') !== false || strpos($cls, 'result--sponsored') !== false) { $isAd = true; break; }
      $node = $node->parentNode;
    }
    if ($isAd) continue;

    $title = clean_text($a->textContent);
    $href  = real_url($rawHref);
    if ($title === '' || $href === '' || strpos($href, 'duckduckgo.com/y.js') !== false) continue;
    $snippet = ($snips && $snips->length > $myIdx) ? clean_text($snips->item($myIdx)->textContent) : '';
    $out[] = ['title' => $title, 'url' => $href, 'snippet' => $snippet];
    $n++;
  }
  return $out;
}

function parse_bing($html) {
  $out = [];
  if (!class_exists('DOMDocument')) return $out;
  $doc = new DOMDocument();
  libxml_use_internal_errors(true);
  $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
  libxml_clear_errors();
  $xp = new DOMXPath($doc);

  foreach ($xp->query('//li[contains(@class,"b_algo")]') as $li) {
    if (count($out) >= 10) break;
    $a = $xp->query('.//h2//a', $li);
    if (!$a->length) continue;
    $title = clean_text($a->item(0)->textContent);
    $url   = $a->item(0)->getAttribute('href');
    $p     = $xp->query('.//p', $li);
    $snip  = $p->length ? clean_text($p->item(0)->textContent) : '';
    if ($title === '' || $url === '') continue;
    $out[] = ['title' => $title, 'url' => $url, 'snippet' => $snip];
  }
  return $out;
}

function wiki_results($q) {
  $url = 'https://en.wikipedia.org/w/api.php?action=query&list=search&srlimit=6&format=json&srsearch=' . urlencode($q);
  $body = fetch_html($url, 6);
  if (!$body) return [];
  $j = json_decode($body, true);
  $out = [];
  foreach ((isset($j['query']['search']) ? $j['query']['search'] : []) as $r) {
    $out[] = [
      'title'   => $r['title'],
      'url'     => 'https://en.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $r['title'])),
      'snippet' => clean_text($r['snippet']) . '…',
    ];
  }
  return $out;
}

$provider = 'duckduckgo';
$results = [];

$html = fetch_html('https://html.duckduckgo.com/html/?q=' . urlencode($q), 8);
if ($html) $results = parse_ddg($html);

if (!$results) {
  $provider = 'bing';
  $html = fetch_html('https://www.bing.com/search?q=' . urlencode($q) . '&count=10', 8);
  if ($html) $results = parse_bing($html);
}

if (!$results) {
  $provider = 'wikipedia';
  $results = wiki_results($q);
}

if (!$results) { $provider = 'none'; }

$json = json_encode(['query' => $q, 'provider' => $provider, 'results' => $results], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($json === false) { $json = json_encode(['query' => $q, 'provider' => 'none', 'results' => []]); }
else if ($results) { search_cache_put($cacheKey, $json); }
echo $json;
