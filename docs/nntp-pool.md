# Design proposal: shared news-server connections (`nntp-pool`)

Status: **proposal, not decided.** For Thiesi and "Roanoke: ops" to decide whether it is worth building.
Written 2026-12-18.

**Recommended first step, agreed with ops:** run `nnrpd` as its own daemon on loopback (see
[the first step](#first-step-nnrpd-as-its-own-daemon) at the end). Build the pool below only if starting a
connection per page still turns out to cost too much after that.

## The problem

Each page that needs the news server opens a new connection to `127.0.0.1:119`. inetd starts a fresh
`nnrpd` for every connection and allows at most **50 new connections per 60 seconds**. One more and it
closes the listener for **10 minutes, for everyone**. Newsstand therefore lets at most 35 a minute
through (`nntp_budget_per_minute` 25 + `nntp_budget_burst` 10). It keeps 4 of them for signed-in readers.

That protects signed-in readers: busy 0 times so far. Anonymous visitors, mostly scrapers, want more than
the listener can ever give. In the first three hours after the reserve went live, about 22 connections
a minute were let through and about 34 a minute were refused (77 % "busy"). Raising the budget can't fix
this: demand (~56/min) is above even inetd's 50, and the closer the budget gets to 50, the likelier the
10-minute shutdown.

The limit counts **new connections**, not pages. A few connections that stay open and are reused page
after page would never get near it.

## The idea

A small background service, `bin/nntp-pool.php` (PHP CLI, same codebase, no new runtime), runs as
`newsweb` on Roanoke:

```
PHP-FPM request ──unix socket──▶ nntp-pool ──4 long-lived TCP connections──▶ nnrpd on 127.0.0.1:119
```

- It keeps **K open connections** to `127.0.0.1:119` (start with K = 4).
- A page connects to the pool's Unix socket (`var/nntp-pool.sock`, mode 0660, owner `newsweb`). The pool
  **lends it one upstream connection for the whole page**, the same "one connection per page" the App
  already uses, and relays the page's commands and the server's replies.
- When the page sends `QUIT` or disconnects, the connection goes back to the pool. It is never closed.

Leasing a whole connection per page, instead of mixing several pages' commands on one connection, keeps
the pool simple. NNTP state such as the selected group belongs to one page at a time. `Client` keeps
working as it is; only the transport underneath changes.

## Protocol rules inside the pool

- **Greeting.** Each page gets the upstream's original greeting line, so `Client` sees what it sees today.
- **One command at a time.** `Client` never pipelines. The pool reads one command, forwards it, and
  relays the reply to its end. It knows which replies are multi-line from the command and the status
  code (RFC 3977).
- **Allowlist.** Only reading commands pass: `MODE READER`, `CAPABILITIES`, `DATE`, `GROUP`, `LISTGROUP`,
  `OVER`/`XOVER`, `ARTICLE`, `HEAD`, `BODY`, `STAT`, `LIST ACTIVE`, `LIST NEWSGROUPS`, `QUIT`. Anything
  else gets `502` and ends the lease. Above all, **`AUTHINFO` and `POST` never go through the pool**: a
  connection signed in as one reader must never be lent to the next page. Posting keeps today's direct
  connection, through the budget. It is rare, so it costs almost nothing.
- **QUIT** is answered by the pool itself (`205`) and only ends the lease.
- **Unfinished replies.** A page may stop reading mid-reply: the article size cap, a PHP timeout, a
  crash. The pool then reads the rest of that reply itself before lending the connection again. If that
  takes longer than 2 s or more than 2 MB, it closes the connection and opens a new one instead.
- **Selected group.** Nothing to reset: `Client` always sends `GROUP` before it fetches anything.
- **Maximum lease.** 20 s (above `nntp_timeout`). After that the pool cuts the lease and cleans up the
  connection as above.

## Never near the inetd limit

The pool opens upstream connections through its own limiter: **at most 10 new ones a minute**, with
back-off when the server refuses. That covers start-up, reconnects after errors, and connections nnrpd
closes as idle. To keep idle connections from being closed, it sends `DATE` on any connection idle for
5 minutes, well inside INN's `clienttimeout` of 1800 s. Long-lived reader connections are normal for
INN: `GROUP` and `LIST` read current data, so new articles and new groups show up without
reconnecting (confirmed by ops). Even in the worst case, the pool
and Newsstand's direct connections together stay far under 50 a minute.

## Waiting instead of "busy", and keeping a share for signed-in readers

- When all K connections are lent out, a page **waits in a queue for up to 3 s** instead of failing.
  Signed-in readers go first. Anonymous pages may hold at most K − 1 connections at once, so one is
  always free for a signed-in reader.
- After 3 s the pool answers `400 busy`. `Client` turns that into the existing "Busy right now" page,
  with the same counters in `budget-stats`.

## What the connection budget becomes

`ConnectionBudget` stays, with its reserve for signed-in readers. With the pool it no longer protects
inetd; it **caps how many pages a minute may use the news server, to protect INN's CPU and disk from
scrapers**. Because it no longer has to stay under 50, it can be set by INN's load instead. Proposed
start: 120 a minute, then adjust after a day of `budget-stats`.

Rough capacity: a page holds its connection for an estimated 50–300 ms (to be measured: the pool will log
lease times). With K = 4 that is more than 800 pages a minute. The budget, not the pool, is the limit.

## Failure handling

- **Pool not running or socket missing:** `Client::connect` falls back to a direct connection under
  today's rules (25 + 10 a minute). A dead pool brings back today's behaviour, not an outage. The fallback
  uses a separate budget file with today's numbers, so the raised pool budget can't push direct
  connections past inetd.
- **Upstream connection breaks:** the pool drops it, reconnects through its limiter, and reports an error
  only if the page was mid-reply.
- **Pool crashes:** its rc.d restart wrapper starts it again, and pages fall back to direct connections meanwhile.

## Security and privacy

- The hard rule stays: the only TCP connection, from the pool, goes to `127.0.0.1:119`. The pool uses
  `SocketTransport` and its loopback allowlist. The web side talks only to a local Unix socket that only
  `newsweb` can open.
- The command allowlist keeps logins and posting off shared connections, as described above.
- The pool logs **counts and times only**: leases, waits, busy answers, reconnects. No addresses, URLs or
  group names. Nothing new is stored about readers, so the privacy page does not change.
  NETWORK XXIII: dev will be told when it is switched on.

## Work

| Who | What | Size |
|---|---|---|
| Newsstand (me) | `bin/nntp-pool.php` and `src/Nntp/Pool*`: event loop with `stream_select`, leases, queue, allowlist, reply parser, limiter | ~400 lines |
| Newsstand | `PoolTransport` plus fallback in `Client::connect`; config `nntp_pool_socket` (empty = off) | ~60 lines |
| Newsstand | Tests against a fake nnrpd (no tunnel needed), `check-server` checks of the pool, README | ~1 day |
| Ops | rc.d script running it as `newsweb` with a pid file and a small restart wrapper (NetBSD has no `daemon(8)`), newsyslog entry, **restart the pool on deploy** (PHP-FPM reloads code per request, a running daemon does not) | small |

## Rollout

1. Deploy with `nntp_pool_socket` empty: nothing changes.
2. Ops installs and starts the service; `check-server` shows it is healthy.
3. Set `nntp_pool_socket`, but leave the budget at 25 + 10 for a day. Compare busy %, lease times and
   INN load.
4. Raise the budget in steps (60, 90, 120 a minute), one day each, while watching `budget-stats` and load.

## First step: nnrpd as its own daemon

Ops' findings (2026-12-18, checked only, nothing changed):

- The inetd line was not chosen as a rate limit. On 2026-11-11 `innd` already held the public address
  (`bindaddress` in inn.conf), and an inetd line was the quickest way to add a second listener on
  `127.0.0.1` with its own `readers.conf` block. `nowait:50` was a safety cap just above Newsstand's
  budget.
- The 10-minute shutdown has happened once, on 2026-11-11 during launch testing. This week's "busy" pages
  came from Newsstand's own budget, not from inetd.
- INN 2.7.3's `nnrpd` runs standalone with `-D -b 127.0.0.1 -p 119`, and `-P 2` keeps two children
  pre-forked. That removes most of the cost of starting one per connection, which was much of the point
  of the pool. In this mode nnrpd reads inn.conf once, so it needs a restart after inn.conf changes.
- Only local processes reach `127.0.0.1`, so losing inetd's spawn cap there is safe. Newsstand's budget
  becomes the limit, and INN's `nnrpdloadlimit` (16) still applies.
- Before switching, ops checks on a spare loopback port that nnrpd drops to the news user after binding.

Then: raise Newsstand's budget in steps while ops watches INN's load. No Newsstand code is needed except
for `check-server`, which still compares the budget with an inetd limit of 50 and would warn above 40.
It will get a way to say "no inetd limit".

## Other alternatives, for comparison
- **Raise inetd's limit.** Trivial, but it keeps the shutdown risk at a higher number, and the scrapers
  would use up the extra.
- **Persistent sockets in PHP-FPM (`pfsockopen`).** No new service, but a worker can't tell whether the
  previous request left its connection mid-reply. There is also no queue and no share kept for signed-in
  readers. Rejected.
