# vision.page.gd

Source of the Vision website — the page, its PHP endpoints, service worker, and brain shards, exactly as deployed to InfinityFree (`/htdocs`). Private backup and source of truth for the site's code; the live copy on the server is what visitors get.

## Layout

- `index.html` / `v3.html` — the page (byte-identical copies; both are uploaded on every deploy)
- `api.php`, `ask.php`, `search.php`, `vision-guard.php`, `supermemory.php`, `honcho.php` — endpoints (all gated by the `X-Vision-Client: vision-1` header)
- `brain-p1.json` … `brain-p11.json` — the brain shards the page loads
- `sw.js`, `manifest.webmanifest`, `.htaccess`, `ext-version.json`

## Deploy rules

- **Never upload `vision-config.php` from anywhere but the server.** The server's copy holds the live engine endpoint and keys; it is deliberately not in this repo.
- InfinityFree serves the previous HTML for minutes after an upload — always verify a deploy with a cache-busting URL (`?cb=...`).
- If the brain shards change, bump `BRAIN_V` in `index.html` and the `?v=` on the shard URLs together.
- Icons and images (PNG) are not in this repo — the upload route used here carries text files only. They live on the server and in the local site folder.
- `brain-web.json` (the single-file brain fallback, ~17 MB) is regenerated from the brain and is too large for this route; the shards above are the current set.

## Security

- This repo is public by choice: everything in it is already visible to anyone who visits the site. The brain shards are Wikipedia-derived and name-scrubbed; the `X-Vision-Client` header is an abuse filter, not a secret.
- The real secrets live only in the server's `vision-config.php` (engine endpoint and key, memory-service keys). It is gitignored here and must never be committed — see `.gitignore`.
- **If a key is ever compromised:** rotate it where it is issued, then update the value in the server's `vision-config.php`. Every endpoint reads that file at runtime, so nothing else needs to change and no deploy is required.
- Doors to the live site: the InfinityFree control panel (files/config) and this GitHub account (source). Keep both accounts' passwords in a password manager.
