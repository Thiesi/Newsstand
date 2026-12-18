# Newsstand

A web reader for Usenet, written for NETWORK XXIII's own INN news server at
[News.NETWORKXXIII.de](https://News.NETWORKXXIII.de/).

- **Reading (anonymous):** all newsgroups on the server (about 47,000). A browsable hierarchy and a
  search over group names and descriptions. Thread lists built from `References`. Articles with MIME,
  charset and `format=flowed` decoding. Email addresses are partly hidden (`jona…@example.com`).
- **Logged in:** log in with your NETWORK XXIII account at the central login service (OpenID Connect;
  Newsstand never sees the password). You then see full addresses and a raw article view, and you can
  start threads and reply. Posts go out from
  the login address; only the display name can be changed. If `account_portal_url` is set, the
  account bar links there for password changes.
- **INN stays in charge** of logins, posting rules, spam filtering and moderation. Newsstand is only a
  client.

The plan and the decisions behind it are in [docs/PLAN.md](docs/PLAN.md).

## Requirements

- PHP 8.3 or later with `mbstring`, `iconv` and `openssl`. `intl` is optional. No framework, no
  Composer and no database.
- An NNTP server on the **loopback interface**. The client refuses any other host. Newsstand must never
  talk to an address that is trusted to post without login.
- A web server that sends every request that isn't a file in `public/` to `public/index.php`. For
  Apache: `DocumentRoot …/public` and `FallbackResource /index.php`.

## Setup

1. Copy `config.example.php` to a path outside the checkout and adjust it. Point the `NEWSSTAND_CONFIG`
   environment variable at it, both in the PHP-FPM pool and in the crontab.
   For development, `config.local.php` in the project root is used instead (ignored by git).
2. Make `var_dir` (and `session_dir`, if set) writable by the web user only.
3. Build the group cache, and refresh it every 15 minutes from cron:

   ```sh
   */15 * * * * php /path/to/newsstand/bin/refresh-groups.php
   ```

   It is quiet unless something fails. Use `-v` for timings. It also prunes the article cache, expired
   sessions and old throttle counters.

## After changing the server

Run the self-check as the web user, with the same `NEWSSTAND_CONFIG` as the pool:

```sh
php bin/check-server.php [--group=NAME] [--inetd-limit=N] [--offline]
```

It checks PHP, the configuration, the files and the age of the group cache. Then it uses one NNTP
connection to check that the server refuses posting without login and that `LIST`, `GROUP`, `OVER` and
`ARTICLE` work. It never logs in and never posts. Exit code: 0 all fine, 1 warnings, 2 failures.

What Newsstand depends on:

| Dependency | What it needs | If it breaks |
|---|---|---|
| NNTP listener | `nnrpd` on loopback, port from the config | nothing loads |
| Read-only until login | greeting says "(no posting)"; anonymous `POST` gets 480 | **anonymous visitors could post**: stop the site |
| Central login | the OpenID Connect provider (`oidc_issuer`), reachable over HTTPS from PHP (`allow_url_fopen`) | logins fail; reading works |
| Post tokens | INN's loopback authenticator accepts `nxt1.` tokens signed with `post_token_key` (public key on INN's side) and checks the account centrally | posting fails; reading works |
| Spawn limit | none since 2026-12-18 (standalone `nnrpd -D` on loopback, `nntp_spawn_limit` 0). If the listener runs from inetd again: inetd's limit in `nntp_spawn_limit`, well above `nntp_budget_per_minute` + `nntp_budget_burst` | the listener closes for everyone for 10 minutes |
| Commands | `LIST ACTIVE`, `LIST NEWSGROUPS`, `GROUP`, `OVER` (overview data), `ARTICLE`, `POST` | the matching pages fail |
| Group status | `y` or `m` in the active file for groups that take posts | posting is refused |
| PHP | 8.3+ with `mbstring`, `iconv`, `openssl` (AES-256-GCM); works within 64 MB and without PCRE JIT | pages fail |
| Configuration | `NEWSSTAND_CONFIG` set in both the pool and the crontab | the wrong or no config is used |
| Cron | `bin/refresh-groups.php` every 15 minutes | stale group list; old sessions and counters pile up |
| Files | `var_dir` (caches, sessions, limit counters, `log/posts.log`) writable by the web user only | logins or posting fail; moving it logs everyone out |

## Development

```sh
php -S 127.0.0.1:8080 -t public public/index.php   # dev server
php tests/run.php                                  # tests (no network)
php bin/bench-cache.php                            # page timings against the group cache
php bin/scan-leaks.php --per=8 --groups=12         # address-hiding check against real groups
```

Set `site_url` to `http://127.0.0.1:8080` in `config.local.php`, so login cookies work without HTTPS.

The tests use a scripted fake NNTP server and never connect anywhere. `bin/scan-leaks.php` connects to
the configured server: it is rationed to about 10 connections a minute.

## How it works

- **No page loads the full group list.** The cron job splits it into one small JSON file per hierarchy
  level, plus a flat search index. Pages are fast without OPcache or APCu.
- **NNTP is rationed.** Each page opens at most one connection, and thread lists and articles are cached
  in files. A shared token bucket keeps new connections below the server's limit. When the bucket is
  empty, visitors get a saved copy or a 503 with `Retry-After`.
- **One function hides addresses** (`src/Privacy/Obfuscator.php`). Templates must pass article-derived
  text through it. `tests/ObfuscationTest.php` renders real-world-style articles through the real pages
  and searches the HTML with an independent leak detector. When an address slips through, add the
  article (with example addresses) to `tests/fixtures/articles/`.
- **Logins go through the central login service** (OpenID Connect: authorization code with PKCE, ID
  token checked against the provider's keys). The account address comes from the `email` claim.
- **Silent login.** While a central session exists, the login service sets the domain cookie
  `nx_sso_hint` (`oidc_sso_hint_cookie`; empty turns this off). A visitor who has it but is not logged in
  here is sent from a reading page to the login service with `prompt=none`,
  and comes back logged in or, without a message, anonymous. On `consent_required` (the login service
  only accepts remembered consent for `prompt=none`) it asks once more without `prompt=none`, which the
  login service completes without a page. The cookie `__Host-newsstand-sso` pauses silent logins:
  "tried" for 10 minutes after one that did not work, "out" for the rest of the browser session after
  logging out. A successful login clears it, so when that session ends the next reading page tries again.
  Visitors without the hint never see a redirect. As a loop breaker, at most 5 tries per address in
  10 minutes.
- **Posting uses signed tokens, not passwords.** For each post, Newsstand signs a 60-second token
  (`src/Auth/PostToken.php`, ECDSA P-256) and sends it to INN as the `AUTHINFO` password. INN's loopback
  authenticator holds only the public key, accepts each token once, and checks the account centrally.
  Create the key pair with `bin/make-post-token-key.php`.
- **Sessions store no secrets in readable form.** The cookie is `<id>.<key>`. The server keeps the ID
  token (used only to end the central session at logout) encrypted under a key that only the cookie has.
- **Abuse limits:**
  - login callbacks are limited per IP (the login service itself guards against password guessing);
  - `/login` answers obvious crawlers (no cookies, a robot's user agent) with a plain page instead of
    starting a login flow at the login service; it is also in `robots.txt` and linked with `nofollow`;
  - each user may post 5 times per 10 minutes and 30 times per day, to at most 3 groups;
  - every post is logged in `var/log/posts.log` (time, user, visitor IP, Message-ID, groups), and every
    login in `var/log/logins.log` (time, address, visitor IP, result), since INN only sees
    `127.0.0.1`. Tokens are never logged.
- **Web protections:** a strict Content-Security-Policy with no JavaScript (article pages allow only
  their own `reader.js`, for keyboard shortcuts, without any fetching), CSRF tokens plus an Origin
  check on every form, and `__Host-` cookies. Logged-in pages are never publicly cacheable.

## Status page

`status/` is the public status and peering page of the news server (feeds, traffic, spool, spam
filter, filter log, peering policy and INN examples). It works two ways:

- **Static, while the reader is offline:** the vhost's DocumentRoot points at `status/`.
- **As the reader's front page:** with the DocumentRoot at `public/`, the app serves `/` as
  `status/index.html` with a "Read in the browser" section (search, largest hierarchies, most active
  groups) after its heading, and serves `/status.css`, `/status.js` and `/console.css` from `status/`. The sentence
  saying the reader is offline is replaced there. Only this page gets `script-src 'self'` and
  `connect-src 'self'`; every other page keeps a CSP without scripts. The group list is at `/browse`.
  `tests/FrontPageTest.php` fails if `status/index.html` loses the markers the app splits it on.

The Apache `Alias` for `/status/data/` stays in both setups. In development, set `status_data_dir` in
`config.local.php` (for example to `tests/fixtures/status`) and the app serves that path itself.

- **Files:** `index.html`, `status.css`, `status.js` and `console.css`. Header, tokens and fonts come
  from `https://NetWorkXXIII.de/site.css`, as on the reader pages. `console.css` gives the status page
  and every reader page the look of the central login (backdrop, panels with the red signal bar,
  buttons, inputs, notices); a panel is any element with the class `console`. The app adds `?v=` with a
  hash of the files' timestamps to these URLs, so a deploy shows at once. No build step and no
  dependencies.
  The page uses no inline scripts or style attributes, so a reader-style Content-Security-Policy only
  needs `script-src 'self'` added.
- **Data:** the page fetches four JSON files from `/status/data/` and links INN's raw reports from the
  same place. On the server that path is an Apache `Alias` to a directory outside the docroot, written
  every minute by an exporter on the news server (it lives in the Roanoke repo, not here).

  | File | Contents |
  |---|---|
  | `usenet.json` | server, incoming and outgoing feeds per peer, Cleanfeed counters, spool buffers |
  | `peers24h.json` | articles per hour and peer over the last 24 hours (incoming accepted, outgoing accepted, `outgoing_offered`) |
  | `daily.json` | the same per day, last 30 days |
  | `filter.json` | articles innd rejected over a rolling window (time, reason, peer, Message-ID) |
  | `inn_status.txt`, `innfeed.status.txt`, `cnfsstat.txt`, `cleanfeed.txt` | INN's own reports, linked for readers without JavaScript |

  Times are ISO 8601 UTC, sizes are integer bytes, and every counter block carries `period_s`, the
  seconds it covers: incoming feeds count the last 24 hours (from innd's log; the figures since each
  peer connected are under `session`), outgoing feeds count since innfeed last reset its counters. `tests/fixtures/status/` holds a real export, except for
  `filter.json`, which uses example Message-IDs. Missing fields show as "–", and a missing optional
  file only blanks its own block.
- **Sitemap:** `/sitemap.xml` lists the front page (with the status page), the group list and the
  hierarchy pages two levels deep with at least 5 groups, built from the group cache and kept per cache
  build. Group and article pages are left
  out: each costs a news-server connection when not cached. `public/robots.txt` points at it.
- **Thread navigation:** article pages show "Message 3 of 12 in this thread" with First, Previous,
  Next and Last, above the headers and after the article, in the order of the thread list. It is built
  from the overview of the 200-number block around the article, the block before and the two after,
  cached per block and fetched within the page's one connection; when no connection is possible, old
  copies are used or the bar is left out. A thread reaching beyond those blocks is shown in part.
  After the article, the whole thread follows as a tree with the current message marked (folded when
  it has more than 25 messages). `public/reader.js` adds keys: N next, P previous, F first, L last,
  R reply, U back to the group; each follows a link on the page, so all of it works without the script.
- **Crawlers and crowds:** `public/robots.txt` shuts AI and LLM crawlers out completely (Thiesi,
  2026-12-18); ordinary search engines keep the general rules. Readers who are not signed in leave
  `nntp_budget_reserved` tokens of the connection budget for signed-in readers, and count cached thread
  lists and articles as fresh for longer (`cache_fresh_*_anonymous`). A swarm of scrapers on many
  addresses then gets "Busy right now" on uncached pages, but signed-in readers and posting still
  connect. Rendered anonymous article pages are cached per code version, so a deploy shows at once.
  `php bin/budget-stats.php [--hours=24]` shows, per hour and for anonymous and signed-in readers,
  how reading pages were served: cache hit, new connection, old copy, busy or server down. The
  counts live in `var/budget-stats/` (numbers only, one file per UTC day, kept 14 days).
- **Without JavaScript**, the live blocks stay hidden and the page links the raw files. The contact
  address is not in the HTML: the page shows "news at NETWORKXXIII.de", and `status.js` builds the
  `mailto:` link.
- **Peer colours** come from a fixed order (by `since`, then name), so a peer keeps its colour in every
  table and chart. The eight series colours in `status.css` were checked for colour-vision deficiencies
  against the panel colour. A ninth peer would be drawn grey.
- **Development:** `php -S 127.0.0.1:8081 bin/status-dev.php` serves `status/` and the fixtures. Set
  `STATUS_DATA=/path/to/export` to use other data.

## Licence

BSD 2-Clause, see [LICENSE](LICENSE).
