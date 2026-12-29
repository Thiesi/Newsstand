<?php

declare(strict_types=1);

namespace Newsstand\Web;

use Newsstand\Auth\Session;
use Newsstand\Auth\SessionStore;
use Newsstand\Auth\Throttle;
use Newsstand\Config;
use Newsstand\Groups\GroupCache;
use Newsstand\Mime\Article;
use Newsstand\Nntp\BudgetExhausted;
use Newsstand\Nntp\BudgetStats;
use Newsstand\Nntp\Client;
use Newsstand\Nntp\ConnectionBudget;
use Newsstand\Nntp\GroupName;
use Newsstand\Nntp\NntpException;
use Newsstand\Nntp\OverviewEntry;
use Newsstand\Nntp\ResponseCache;
use Newsstand\Post\Composer;
use Newsstand\Auth\LoginLog;
use Newsstand\Auth\Oidc;
use Newsstand\Auth\OidcException;
use Newsstand\Auth\PostToken;
use Newsstand\Post\PostLog;
use Newsstand\Privacy\Obfuscator;
use Newsstand\Text\Charset;
use Newsstand\Text\Mailbox;
use Newsstand\Threads\Threader;
use Newsstand\Threads\ThreadNav;

/**
 * Front controller. URLs use group name plus article number, never Message-IDs (which can contain
 * real addresses):
 *
 *   /                 start page: search, largest hierarchies, most active groups
 *   /browse           all top-level hierarchies (A–Z index)
 *   /browse/de.comp   one level of the hierarchy
 *   /search?q=        search names and descriptions
 *   /g/de.test        thread list, newest first, paged with ?before=<article number>
 *   /g/de.test/123    one article
 *   /g/de.test/123/raw  the article as sent (logged-in users only)
 *   /login, /logout   AUTHINFO login against INN (POST /logout)
 *   /post?group=g[&reply=n]  compose a new thread or a reply (logged-in users only)
 *
 * Logged-in users see full addresses and get "Cache-Control: private"; anonymous pages are identical
 * for everyone and publicly cacheable.
 *
 * NNTP use is rationed (see Nntp\ConnectionBudget): at most one connection per page, thread lists and
 * articles come from Nntp\ResponseCache while fresh, groups missing from the group cache get a 404
 * without connecting, and when the budget is empty a stale copy or a 503 with Retry-After is served.
 * Readers who are not signed in count cached copies as fresh for longer and leave a reserved share of
 * the budget untouched, so a crowd of them (or a scraper) cannot lock signed-in readers out.
 */
final class App
{
    /** @var \Closure(): Client */
    private \Closure $connect;
    private ?Client $client = null;
    private View $view;
    private Obfuscator $obfuscator;
    private readonly ResponseCache $cache;
    private readonly ConnectionBudget $budget;
    private readonly BudgetStats $stats;
    private readonly SessionStore $sessions;
    private readonly Throttle $throttle;
    private readonly PostLog $postLog;
    private readonly LoginLog $loginLog;
    private ?Session $session = null;
    /** @var \Closure(string, string, array<string, string>, ?string): array{status: int, body: string} */
    private \Closure $http;
    private ?string $sessionCookie = null;
    private Request $request;

    /**
     * @param (\Closure(): Client)|null $connect for tests; defaults to the configured loopback listener
     * @param \Closure|null $http for tests; HTTPS to the central login service (see Oidc::streamHttp())
     */
    public function __construct(
        private readonly Config $config,
        private readonly GroupCache $groups,
        ?\Closure $connect = null,
        ?\Closure $http = null,
    ) {
        $this->connect = $connect ?? static fn (): Client => Client::connect($config);
        $this->http = $http ?? Oidc::streamHttp();
        $this->obfuscator = Obfuscator::anonymous();
        $this->view = new View(dirname(__DIR__, 2) . '/templates', $this->obfuscator);
        $this->request = new Request('GET', '/');
        $var = $config->string('var_dir');
        $this->cache = new ResponseCache($var . '/nntp-cache');
        $this->budget = new ConnectionBudget($var . '/nntp-budget', $config->int('nntp_budget_per_minute'), $config->int('nntp_budget_burst'));
        $this->stats = new BudgetStats($var . '/budget-stats');
        $sessionDir = $config->string('session_dir');
        $this->sessions = new SessionStore($sessionDir !== '' ? $sessionDir : $var . '/sessions', $config->int('session_idle'), $config->int('session_lifetime'));
        $this->throttle = new Throttle($var . '/throttle');
        $this->postLog = new PostLog($var . '/log/posts.log');
        $this->loginLog = new LoginLog($var . '/log/logins.log');
    }

    /** Cookies are Secure (and use the __Host- prefix) when the site is served over HTTPS. */
    public function secureCookies(): bool
    {
        return str_starts_with(strtolower($this->config->string('site_url')), 'https:');
    }

    public function sessionCookieName(): string
    {
        return $this->secureCookies() ? '__Host-newsstand' : 'newsstand';
    }

    private function loginCookieName(): string
    {
        return $this->secureCookies() ? '__Host-newsstand-login' : 'newsstand-login';
    }

    /**
     * No silent login while this is set: "tried" for 10 minutes after a silent login that did not work,
     * "out" for the rest of the browser session after logging out. A successful login clears it.
     */
    private function silentCookieName(): string
    {
        return $this->secureCookies() ? '__Host-newsstand-sso' : 'newsstand-sso';
    }

    /** Shorthand for anonymous GET requests (tests, benchmarks). */
    public function handle(string $method, string $uri): Response
    {
        return $this->handleRequest(new Request($method, $uri));
    }

    public function handleRequest(Request $request): Response
    {
        $this->request = $request;
        $this->sessionCookie = $request->cookie($this->sessionCookieName());
        $this->session = $this->sessionCookie !== null ? $this->sessions->load($this->sessionCookie) : null;
        $this->obfuscator = new Obfuscator($this->session !== null);
        $this->view = new View(dirname(__DIR__, 2) . '/templates', $this->obfuscator);

        $method = $request->method;
        $path = rawurldecode((string) parse_url($request->uri, PHP_URL_PATH));
        parse_str((string) parse_url($request->uri, PHP_URL_QUERY), $query);
        $q = static fn (string $k): string => is_string($query[$k] ?? null) ? $query[$k] : '';

        $posts = ['/logout', '/post'];
        if ($method === 'POST' && !in_array($path, $posts, true)) {
            return $this->withHeaders(new Response(405, 'Method not allowed', ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8']));
        }
        if ($method !== 'GET' && $method !== 'HEAD' && $method !== 'POST') {
            return $this->withHeaders(new Response(405, 'Method not allowed', ['Allow' => 'GET, HEAD, POST', 'Content-Type' => 'text/plain; charset=utf-8']));
        }

        $silent = $method === 'GET' && $this->session === null && self::isReadingPage($path) ? $this->silentLoginStart() : null;
        try {
            $response = match (true) {
                $silent !== null => $silent,
                $method === 'POST' && $path === '/logout' => $this->logout(),
                $method === 'POST' && $path === '/post' => $this->postSubmit(),
                $path === '/login' => $this->loginStart($q('next')),
                $path === '/login/callback' => $this->loginCallback($q('state'), $q('code'), $q('error')),
                $path === '/post' => $this->compose($q('group'), $q('reply')),
                (bool) preg_match('#^/g/([^/]+)/(\d{1,15})/raw$#D', $path, $m) => $this->raw($m[1], (int) $m[2]),
                $path === '/' => $this->home(),
                in_array($path, ['/status.css', '/status.js', '/console.css'], true) => $this->statusAsset(substr($path, 1)),
                $path === '/sitemap.xml' => $this->sitemap(),
                str_starts_with($path, '/status/data/') => $this->statusData(substr($path, strlen('/status/data/'))),
                $path === '/browse' => $this->browse('', $query),
                (bool) preg_match('#^/browse/([^/]+)$#D', $path, $m) => $this->browse($m[1], $query),
                $path === '/search' => $this->search(is_string($query['q'] ?? null) ? $query['q'] : ''),
                (bool) preg_match('#^/g/([^/]+)$#D', $path, $m) => $this->group($m[1], $query['before'] ?? null),
                (bool) preg_match('#^/g/([^/]+)/(\d{1,15})$#D', $path, $m) => $this->article($m[1], (int) $m[2]),
                default => $this->error(404, 'Not found', ''),
            };
        } catch (BudgetExhausted $e) {
            $this->count('busy');
            $response = $this->error(503, 'Busy right now', $this->session === null
                ? 'A lot of people are reading at the moment. Please try again in a minute, or sign in: signed-in readers have a share of the news server kept for them.'
                : 'A lot of people are reading at the moment. Please try again in a minute.');
            $response->headers['Retry-After'] = (string) max(1, $e->retryAfter);
        } catch (NntpException $e) {
            error_log('Newsstand NNTP error: ' . $e->getMessage());
            $this->count('down');
            $response = $this->error(503, 'News server unavailable', 'The news server is not answering right now. Please try again in a minute.');
            $response->headers['Retry-After'] = '60';
        } catch (\Throwable $e) {
            // Anything else is a bug: log it and still show a page with a way on, not a bare 500.
            error_log('Newsstand error: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            try {
                $response = $this->error(500, 'Something went wrong', 'This page could not be shown because of a problem on our side. Please try again in a minute.');
            } catch (\Throwable) {
                $response = new Response(500, "Something went wrong on News.NETWORKXXIII.de. Please try again in a minute.\n", ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
            }
        } finally {
            $this->client?->quit();
            $this->client = null;
        }
        if ($this->sessionCookie !== null && $this->session === null && !isset($response->cookies[$this->sessionCookieName()])) {
            $response->deleteCookie($this->sessionCookieName()); // expired or unknown session
        }
        return $this->withHeaders($response);
    }

    // ---- login -------------------------------------------------------------------------------

    /**
     * Logging in happens at the central login service (OpenID Connect, authorization code with PKCE).
     * State, nonce, PKCE verifier and the page to return to travel in a short-lived HttpOnly cookie; the
     * callback only accepts a response that matches it.
     */
    private function loginStart(string $next): Response
    {
        if ($this->session !== null) {
            return Response::redirect(self::safeNext($next), 303);
        }
        if ($this->request->isCrawler()) {
            // Crawlers that ignore robots.txt and rel="nofollow" would start a login flow at the login
            // service each time and never finish it.
            return new Response(200, "Logging in needs a web browser.
", ['Content-Type' => 'text/plain; charset=utf-8', 'X-Robots-Tag' => 'noindex, nofollow']);
        }
        $oidc = $this->oidc();
        if ($oidc === null) {
            return $this->loginProblem('Logging in is not available yet.', 503);
        }
        try {
            return $this->authorizationRedirect($oidc, $next, false);
        } catch (OidcException $e) {
            error_log('Newsstand login: ' . $e->getMessage());
            return $this->loginProblem('The login service is not answering right now. Please try again in a minute.', 503);
        }
    }

    /**
     * $silent: a silent login (prompt=none, its errors end quietly). $retry: its one retry without
     * prompt=none after consent_required, which the login service completes without a page.
     *
     * @throws OidcException when the provider's configuration cannot be loaded
     */
    private function authorizationRedirect(Oidc $oidc, string $next, bool $silent, bool $retry = false): Response
    {
        $flow = ['s' => Oidc::random(), 'n' => Oidc::random(), 'v' => Oidc::random(), 'next' => self::safeNext($next)];
        if ($silent) {
            $flow['silent'] = true;
        }
        if ($retry) {
            $flow['retry'] = true;
        }
        $url = $oidc->authorizationUrl($flow['s'], $flow['n'], $flow['v'], $silent && !$retry);
        $r = Response::redirect($url, 303);
        $r->headers['Cache-Control'] = 'no-store';
        $cookie = rtrim(strtr(base64_encode((string) json_encode($flow)), '+/', '-_'), '=');
        return $r->setCookie($this->loginCookieName(), $cookie, self::LOGIN_FLOW_SECONDS);
    }

    private const LOGIN_FLOW_SECONDS = 600;

    /** After a silent login that did not work, the next one waits this long. */
    private const SILENT_PAUSE_SECONDS = 600;

    /** Errors with which the login service answers a silent login when it cannot log the visitor in without a prompt. */
    private const SILENT_REFUSALS = ['login_required', 'interaction_required', 'consent_required', 'access_denied'];

    /**
     * Silent login: a visitor who is not logged in here but has the login service's hint cookie (it is set
     * while a central session exists) is sent once per browser session to the login service with
     * prompt=none, and comes back logged in or, silently, anonymous. Visitors without the hint, crawlers
     * among them, never see a redirect.
     */
    private function silentLoginStart(): ?Response
    {
        $req = $this->request;
        $hint = $this->config->string('oidc_sso_hint_cookie');
        if ($hint === '' || $req->cookie($hint) === null || $req->prefetch
            || $req->cookie($this->silentCookieName()) !== null    // tried already, or logged out
            || $req->cookie($this->loginCookieName()) !== null) {  // a login is under way in another tab
            return null;
        }
        $oidc = $this->oidc();
        // Loop breaker for a browser that sends the hint but refuses our cookies: at most 5 tries in 10
        // minutes per address, which ends such a loop before the browser's redirect limit.
        if ($oidc === null || $this->throttle->take('silent-login:' . Throttle::ipKey($req->ip), [600 => 5]) > 0) {
            return null;
        }
        try {
            return $this->authorizationRedirect($oidc, $req->uri, true)->setCookie($this->silentCookieName(), 'tried', self::SILENT_PAUSE_SECONDS);
        } catch (OidcException $e) {
            error_log('Newsstand silent login: ' . $e->getMessage());
            return null;
        }
    }

    /** Back to the page after a silent login that did not work: anonymous, without a message. */
    private function silentReturn(string $next): Response
    {
        $r = Response::redirect($next, 303);
        $r->headers['Cache-Control'] = 'no-store';
        return $r->setCookie($this->silentCookieName(), 'tried', self::SILENT_PAUSE_SECONDS);
    }

    /** The pages a silent login may start from: reading pages, not login, posting, data or assets. */
    private static function isReadingPage(string $path): bool
    {
        return in_array($path, ['/', '/browse', '/search'], true)
            || (bool) preg_match('#^/(?:browse/[^/]+|g/[^/]+|g/[^/]+/\d{1,15})$#D', $path);
    }

    private function loginCallback(string $state, string $code, string $error): Response
    {
        $req = $this->request;
        $raw = (string) $req->cookie($this->loginCookieName());
        $flow = json_decode((string) base64_decode(strtr($raw, '-_', '+/'), true), true);
        $done = fn (Response $r): Response => $r->deleteCookie($this->loginCookieName());
        if (!is_array($flow) || !is_string($flow['s'] ?? null) || !is_string($flow['n'] ?? null) || !is_string($flow['v'] ?? null)
            || $state === '' || !hash_equals($flow['s'], $state)) {
            if (in_array($error, self::SILENT_REFUSALS, true)) {
                return $done($this->silentReturn('/')); // a refusal without our cookie: nothing to show
            }
            return $done($this->loginProblem('The login took too long or was started in another window. Please try again.', 400));
        }
        $next = self::safeNext((string) ($flow['next'] ?? '/'));
        $silent = ($flow['silent'] ?? false) === true;
        if ($silent && $error === 'consent_required' && ($flow['retry'] ?? false) !== true && ($oidc = $this->oidc()) !== null) {
            // The login service only accepts remembered consent for prompt=none, and says so only after the
            // login and the grant check have passed. Asked once more without prompt=none, it reuses the
            // central session, implies consent and answers without a page.
            try {
                // The new flow cookie replaces the old one; the tried marker stays set.
                return $this->authorizationRedirect($oidc, $next, true, true)->setCookie($this->silentCookieName(), 'tried', self::SILENT_PAUSE_SECONDS);
            } catch (OidcException $e) {
                error_log('Newsstand silent login: ' . $e->getMessage());
                return $done($this->silentReturn($next));
            }
        }
        if ($silent && ($error !== '' || $code === '')) {
            // Not logged in centrally, or not without a prompt: the usual answers, not worth a log line.
            if (!in_array($error, self::SILENT_REFUSALS, true)) {
                error_log('Newsstand silent login: ' . ($error !== '' ? mb_substr($error, 0, 40) : 'no code'));
                $this->loginLog->record('', $req->ip, 'failed (silent): ' . ($error !== '' ? mb_substr($error, 0, 40) : 'no code'));
            }
            return $done($this->silentReturn($next));
        }
        if ($error !== '' || $code === '') {
            // The user cancelled, or the account may not use the website (the login service refuses those).
            $this->loginLog->record('', $req->ip, 'failed: ' . ($error !== '' ? mb_substr($error, 0, 40) : 'no code'));
            return $done($this->loginProblem('You were not signed in. If your account should have access to the website, ask the administrators.', 403, $next));
        }
        $wait = $this->throttle->take('login-callback:' . Throttle::ipKey($req->ip), [600 => 20]);
        if ($wait > 0) {
            $this->loginLog->record('', $req->ip, 'throttled');
            if ($silent) {
                return $done($this->silentReturn($next));
            }
            $r = $this->loginProblem('Too many login attempts. Please wait ' . self::minutes($wait) . ' before trying again.', 429, $next);
            $r->headers['Retry-After'] = (string) $wait;
            return $done($r);
        }
        $oidc = $this->oidc();
        try {
            if ($oidc === null) {
                throw new OidcException('central login is not configured');
            }
            $result = $oidc->finish($code, $flow['v'], $flow['n']);
            $user = $this->accountFrom($result['claims']);
        } catch (OidcException $e) {
            error_log('Newsstand login: ' . $e->getMessage());
            $this->loginLog->record('', $req->ip, ($silent ? 'failed (silent): ' : 'failed: ') . mb_substr($e->getMessage(), 0, 60));
            return $done($silent ? $this->silentReturn($next) : $this->loginProblem('Logging in did not work. Please try again.', 502, $next));
        }
        try {
            [$cookieValue] = $this->sessions->create($user, $result['id_token']);
        } catch (\RuntimeException $e) {
            error_log('Newsstand login: cannot create a session: ' . $e->getMessage());
            if ($silent) {
                return $done($this->silentReturn($next));
            }
            return $done($this->loginProblem('Logging in is not possible right now because of a problem on our side.', 500, $next));
        }
        $this->loginLog->record($user, $req->ip, $silent ? 'ok (silent)' : 'ok');
        $r = $done(Response::redirect($next, 303))->setCookie($this->sessionCookieName(), $cookieValue);
        if ($req->cookie($this->silentCookieName()) !== null) {
            $r->deleteCookie($this->silentCookieName()); // when this session ends, the next reading page tries again
        }
        return $r;
    }

    /**
     * The account address from verified ID-token claims. The login service only lets accounts with the
     * newsstand service through; when it also sends the service list, that is checked here as well.
     *
     * @param array<string, mixed> $claims
     */
    private function accountFrom(array $claims): string
    {
        $email = $claims['email'] ?? null;
        if (!is_string($email) || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            throw new OidcException('ID token has no usable email claim');
        }
        if (($claims['email_verified'] ?? true) !== true) {
            throw new OidcException('email is not verified');
        }
        // The login service always sends the service list (nx_services) and already refuses accounts
        // without newsstand; this is the second check. A configured claim that is missing counts as a refusal.
        $claim = $this->config->string('oidc_services_claim');
        if ($claim !== '' && (!is_array($claims[$claim] ?? null) || !in_array('newsstand', $claims[$claim], true))) {
            throw new OidcException('account lacks the newsstand service');
        }
        return mb_strtolower($email);
    }

    private function loginProblem(string $message, int $status, string $next = '/'): Response
    {
        $r = $this->page('login', [
            'title' => 'Sign in',
            'description' => 'Sign in with your NETWORK XXIII account.',
            'error' => $message,
            'next' => $next,
        ], $status);
        $r->headers['Cache-Control'] = 'no-store';
        $r->headers['X-Robots-Tag'] = 'noindex';
        return $r;
    }

    /** The central login client, or null when it is not configured (development without a login service). */
    private function oidc(): ?Oidc
    {
        $issuer = $this->config->string('oidc_issuer');
        $client = $this->config->string('oidc_client_id');
        if ($issuer === '' || $client === '') {
            return null;
        }
        return new Oidc(
            $issuer,
            $client,
            $this->config->string('oidc_client_secret'),
            rtrim($this->config->string('site_url'), '/') . '/login/callback',
            $this->config->string('var_dir') . '/oidc',
            $this->http,
        );
    }

    private function logout(): Response
    {
        $r = Response::redirect('/', 303);
        if ($this->session !== null && $this->request->sameOrigin() && $this->session->checkCsrf($this->request->field('csrf'))) {
            $idToken = $this->session->idToken();
            $this->sessions->destroy($this->sessionCookie);
            $this->session = null;
            // Also end the session at the central login service, which then sends the browser back here.
            try {
                $url = $this->oidc()?->logoutUrl($idToken, rtrim($this->config->string('site_url'), '/') . '/');
                if ($url !== null) {
                    $r = Response::redirect($url, 303);
                }
            } catch (OidcException $e) {
                error_log('Newsstand logout: ' . $e->getMessage());
            }
            $r->deleteCookie($this->sessionCookieName());
            $r->setCookie($this->silentCookieName(), 'out'); // no silent login again in this browser session
        }
        return $r;
    }

    private function loginRedirect(): Response
    {
        return Response::redirect('/login?next=' . rawurlencode($this->request->uri), 303);
    }

    /** Only local paths: "/x", never "//host" or "/\host". */
    private static function safeNext(string $next): string
    {
        return preg_match('#^/(?![/\\\\])[^\x00-\x20\x7F]*$#D', $next) ? $next : '/';
    }

    private static function minutes(int $seconds): string
    {
        $m = (int) ceil($seconds / 60);
        return $m === 1 ? 'a minute' : "$m minutes";
    }

    // ---- posting -----------------------------------------------------------------------------

    private function groupStatus(string $name): ?string
    {
        if (!$this->groups->exists()) {
            return GroupName::isValid($name) ? 'y' : null; // no cache yet: let INN decide
        }
        $record = $this->groups->group($name);
        return $record === null ? null : (string) $record[GroupCache::STATUS];
    }

    private function compose(string $group, string $reply): Response
    {
        if ($this->session === null) {
            return $this->loginRedirect();
        }
        if (!$this->groupMayExist($group)) {
            return $this->error(404, 'No such group', 'There is no newsgroup by that name on this server.');
        }
        $form = ['group' => $group, 'reply' => '', 'newsgroups' => $group, 'followup_to' => '', 'subject' => '', 'body' => "\n", 'name' => $this->session->name];
        $notes = [];
        if ($reply !== '') {
            if (!ctype_digit($reply) || strlen($reply) > 15) {
                return $this->error(404, 'No such article', 'That article is not (or no longer) on this server.');
            }
            $original = $this->replyContext($group, (int) $reply);
            if ($original instanceof Response) {
                return $original;
            }
            $form = array_merge($form, ['reply' => $reply, 'newsgroups' => implode(', ', $original['groups']), 'subject' => $original['subject'], 'body' => $original['quote']]);
            if ($original['poster']) {
                $notes[] = 'The author asked for replies by mail. Newsstand cannot send mail; this reply goes to the newsgroup.';
            }
        }
        return $this->composePage($form, [], $notes);
    }

    private function postSubmit(): Response
    {
        $req = $this->request;
        if ($this->session === null) {
            return $this->loginProblem('You were signed out, so nothing was posted. Please sign in again.', 403, '/post?group=' . rawurlencode($req->field('group')));
        }
        $form = [];
        foreach (['group', 'reply', 'newsgroups', 'followup_to', 'subject', 'body', 'name'] as $f) {
            $form[$f] = $req->field($f);
        }
        $form['name'] = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($form['name'], 'UTF-8')) ?? ''), 0, 64);
        if (!$req->sameOrigin() || !$this->session->checkCsrf($req->field('csrf'))) {
            return $this->composePage($form, ['form' => 'The form had expired, so nothing was posted. Please send it again.'], [], 403);
        }
        if ($form['name'] !== $this->session->name && $this->sessionCookie !== null) {
            $this->session->name = $form['name'];
            $this->sessions->save($this->sessionCookie, $this->session);
        }

        $groups = Composer::parseGroups($form['newsgroups']);
        $followup = Composer::parseGroups($form['followup_to']);
        $errors = Composer::validate($groups, $followup, $form['subject'], $form['body'], $this->config->int('max_crosspost'), $this->groupStatus(...));
        $references = [];
        if ($form['reply'] !== '' && !isset($errors['newsgroups'])) {
            $original = (ctype_digit($form['reply']) && strlen($form['reply']) <= 15 && GroupName::isValid($form['group']))
                ? $this->replyContext($form['group'], (int) $form['reply']) : null;
            if (!is_array($original)) {
                $errors['form'] = 'The article you are replying to is no longer available, so nothing was posted.';
            } else {
                $references = $original['references'];
            }
        }
        if ($errors !== []) {
            return $this->composePage($form, $errors, [], 422);
        }

        // Reserve a slot atomically before connecting; it is taken back if nothing reaches INN.
        $postKey = 'post:' . mb_strtolower($this->session->user);
        $perTen = $this->config->int('posts_per_10_minutes');
        $perDay = $this->config->int('posts_per_day');
        $reservedAt = time();
        $wait = $this->throttle->take($postKey, [600 => $perTen, 86400 => $perDay], $reservedAt);
        if ($wait > 0) {
            $which = $wait <= 600 ? "$perTen posts per 10 minutes" : "$perDay posts per day";
            $r = $this->composePage($form, ['form' => "You have reached the posting limit ($which). Please wait " . self::minutes($wait) . '; your text is still here.'], [], 429);
            $r->headers['Retry-After'] = (string) $wait;
            return $r;
        }
        $sent = false;
        $unreserve = function () use (&$sent, $postKey, $reservedAt): void {
            if (!$sent) {
                $this->throttle->release($postKey, $reservedAt);
            }
        };

        $host = (string) parse_url($this->config->string('site_url'), PHP_URL_HOST);
        $messageId = Composer::messageId($host !== '' ? $host : 'localhost');
        $lines = Composer::build($this->session->user, $form['name'], $groups, $form['subject'], $form['body'], $messageId, $references, $followup);

        try {
            $client = $this->client();
            $token = PostToken::sign($this->session->user, $this->config->string('post_token_key'));
            if (!$client->authinfo($this->session->user, $token)) {
                // INN checks the token and asks the central account check; a refusal means the account is
                // disabled or no longer has web access.
                $unreserve();
                $this->sessions->destroy($this->sessionCookie);
                $this->session = null;
                $r = $this->composePage($form, ['form' => 'The news server did not accept your login, so nothing was posted. Your account may no longer have access to the website. Copy your text, then sign in again.'], [], 403);
                return $r->deleteCookie($this->sessionCookieName());
            }
            // Written before sending: a post must never reach INN without a trace in the log.
            $this->postLog->record($this->session->user, $req->ip, $messageId, $groups, 'sending');
            $sent = true; // from here on the attempt counts, even if INN rejects it
            try {
                $client->post($lines);
            } catch (NntpException $e) {
                $this->logResult($messageId, $groups, 'rejected: ' . $e->getMessage());
                if ($e->status === 440 || $e->status === 480) {
                    // Refused at the POST command, before any article text was sent: the account is logged
                    // in but may not post (for example, no web posting permission). Nothing went out.
                    $sent = false;
                    $unreserve();
                    return $this->composePage($form, ['form' => 'Your account is not allowed to post from the website, so nothing was posted. If you think it should be, contact the administrators of the news server.'], [], 403);
                }
                if ($e->status >= 400 && $e->status < 500) {
                    return $this->composePage($form, ['form' => 'The news server did not accept the post: ' . self::serverText($e->getMessage())], [], 422);
                }
                throw $e;
            }
            $this->logResult($messageId, $groups, 'accepted');
        } catch (BudgetExhausted $e) {
            $unreserve();
            $r = $this->composePage($form, ['form' => 'The news server is busy right now. Please send again in a minute; your text is still here.'], [], 503);
            $r->headers['Retry-After'] = (string) max(1, $e->retryAfter);
            return $r;
        } catch (NntpException $e) {
            $unreserve();
            error_log('Newsstand post: NNTP error: ' . $e->getMessage());
            return $this->composePage($form, ['form' => 'The news server is not answering right now, so the post may not have been sent. Please check the group in a minute before sending again.'], [], 503);
        } catch (\RuntimeException $e) {
            $unreserve();
            error_log('Newsstand post: ' . $e->getMessage());
            return $this->composePage($form, ['form' => 'Posting is not possible right now because of a problem on our side. Nothing was posted.'], [], 500);
        }

        $moderated = array_values(array_filter($groups, fn (string $g): bool => $this->groupStatus($g) === 'm'));
        $r = $this->page('posted', [
            'title' => 'Posted',
            'description' => 'Your article was sent.',
            'groups' => $groups,
            'moderated' => $moderated,
            'replyTo' => $form['reply'] !== '' && ctype_digit($form['reply']) && GroupName::isValid($form['group'])
                ? Html::articleUrl($form['group'], (int) $form['reply']) : null,
        ]);
        $r->headers['Cache-Control'] = 'no-store';
        return $r;
    }

    /**
     * Logs the outcome after the "sending" line is safely written. A failure here must not turn an
     * accepted post into an error page (the user would post again), so it only goes to the error log.
     *
     * @param list<string> $groups
     */
    private function logResult(string $messageId, array $groups, string $result): void
    {
        try {
            $this->postLog->record((string) $this->session?->user, $this->request->ip, $messageId, $groups, $result);
        } catch (\RuntimeException $e) {
            error_log("Newsstand post log: {$e->getMessage()} ($messageId: $result)");
        }
    }
    /** The server's reason without the status code, e.g. "441 Too many groups" → "Too many groups". */
    private static function serverText(string $message): string
    {
        $text = trim(preg_replace('/^\d{3}\s*/', '', $message) ?? '');
        return $text !== '' ? mb_substr(mb_scrub($text, 'UTF-8'), 0, 300) : 'no reason given.';
    }

    /**
     * What a reply needs from the original article.
     *
     * @return array{groups: list<string>, poster: bool, subject: string, quote: string, references: list<string>}|Response
     */
    private function replyContext(string $group, int $number): array|Response
    {
        if (!$this->groupMayExist($group)) {
            return $this->error(404, 'No such group', 'There is no newsgroup by that name on this server.');
        }
        [$data] = $this->articleData($group, $number);
        if (isset($data['missing']) || isset($data['huge']) || ($data['tooLarge'] ?? false)) {
            return $this->error(404, 'No such article', 'That article is not (or no longer) available for replies.');
        }
        $article = Article::fromRaw((string) $data['raw']);
        $hd = $article->headers;
        $followup = Composer::parseGroups((string) $hd->get('Followup-To'));
        $poster = $followup === ['poster'];
        $groups = ($followup !== [] && !$poster) ? $followup : Composer::parseGroups((string) $hd->get('Newsgroups'));
        $groups = array_values(array_filter($groups, [GroupName::class, 'isValid']));
        if ($groups === []) {
            $groups = [$group];
        }
        $references = Composer::parseReferences((string) $hd->get('References'));
        $own = Composer::parseReferences((string) $hd->get('Message-ID'));
        if ($own !== []) {
            $references[] = $own[0];
        }
        $from = Mailbox::parse((string) $hd->decoded('From'));
        return [
            'groups' => $groups,
            'poster' => $poster,
            'subject' => Composer::replySubject($hd->decoded('Subject') ?? ''),
            'quote' => Composer::quote($article->text, $from->label()),
            'references' => array_values(array_unique($references)),
        ];
    }

    /**
     * @param array<string, string> $form
     * @param array<string, string> $errors
     * @param list<string> $notes
     */
    private function composePage(array $form, array $errors, array $notes, int $status = 200): Response
    {
        $groups = Composer::parseGroups($form['newsgroups'] ?? '');
        $moderated = array_values(array_filter($groups, fn (string $g): bool => GroupName::isValid($g) && $this->groupStatus($g) === 'm'));
        $r = $this->page('compose', [
            'title' => ($form['reply'] ?? '') !== '' ? 'Reply' : 'New thread',
            'description' => 'Write a Usenet article.',
            'form' => $form,
            'errors' => $errors,
            'notes' => $notes,
            'moderated' => $moderated,
            'maxGroups' => $this->config->int('max_crosspost'),
        ], $status);
        $r->headers['Cache-Control'] = 'no-store';
        $r->headers['X-Robots-Tag'] = 'noindex';
        return $r;
    }

    private function raw(string $group, int $number): Response
    {
        if ($this->session === null) {
            return $this->loginRedirect();
        }
        if (!$this->groupMayExist($group)) {
            return $this->error(404, 'No such group', 'There is no newsgroup by that name on this server.');
        }
        [$data] = $this->articleData($group, $number);
        if (isset($data['missing'])) {
            return $this->error(404, 'No such article', 'That article is not (or no longer) on this server.');
        }
        if (isset($data['huge'])) {
            return $this->error(413, 'Article too large', 'This article is too large to show here.');
        }
        $text = Charset::toUtf8((string) $data['raw'], null);
        if ($data['tooLarge'] ?? false) {
            $text .= "\n\n[The body is not shown: the article is too large.]\n";
        }
        return new Response(200, $text, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Robots-Tag' => 'noindex']);
    }

    /**
     * The front page: the public status page (status/index.html, maintained as a static page) with the
     * reader's entry section placed after its heading. The status files are read from status/ as they
     * are, so the same files keep working as a static site while the reader is offline.
     */
    private function home(): Response
    {
        $status = $this->statusParts();
        $r = $this->page('home', [
            'title' => 'Usenet: read, status and peering',
            'description' => 'Read Usenet in your browser, and see how the NETWORK XXIII news server is doing: feeds, traffic, spool, spam filter and peering.',
            'statusHead' => $status[0] ?? null,
            'statusRest' => $status[1] ?? null,
            'statusAssets' => $status !== null,
            'built' => $this->groups->exists(),
            'meta' => $this->groups->meta(),
            'top' => LevelPager::largest($this->groups->children(''), 30),
            'topCount' => count($this->groups->children('')),
            'active' => $this->groups->mostActive(12),
            'cache' => $this->groups,
        ]);
        if ($status !== null) {
            // This page runs status.js, which fetches /status/data/. Article pages run reader.js (see withScript()).
            $main = rtrim($this->config->string('main_site_url'), '/');
            $login = $this->config->string('oidc_issuer') !== '' ? ' ' . self::origin($this->config->string('oidc_issuer')) : '';
            $r->headers['Content-Security-Policy'] = "default-src 'none'; script-src 'self'; connect-src 'self'; style-src 'self' $main; "
                . "font-src $main; img-src 'self' $main; form-action 'self'$login; base-uri 'none'; frame-ancestors 'none'";
        }
        return $r;
    }

    /** Text in status/index.html that only fits while the reader is offline, and what replaces it here. */
    private const STATUS_OFFLINE_TEXT = 'The web reader is back in the shipyard for now.';
    private const STATUS_ONLINE_TEXT = 'Or read right here in your browser, no account needed.';

    /**
     * status/index.html split where the reader section goes: the page heading, and the rest of <main>.
     * Null (and an error log line) when the file or its markers are missing.
     *
     * @return array{0: string, 1: string}|null
     */
    private function statusParts(): ?array
    {
        $html = @file_get_contents(dirname(__DIR__, 2) . '/status/index.html');
        $open = '<main id="main">';
        $start = $html === false ? false : strpos($html, $open);
        $end = $start === false ? false : strpos($html, '</main>', $start);
        $split = $start === false ? false : strpos($html, '<section class="wrap console" id="status"', $start);
        if ($start === false || $end === false || $split === false || $split > $end) {
            error_log('Newsstand: status/index.html is missing or has changed shape; showing the front page without it');
            return null;
        }
        $from = $start + strlen($open);
        $head = str_replace(self::STATUS_OFFLINE_TEXT, self::STATUS_ONLINE_TEXT, substr($html, $from, $split - $from));
        return [trim($head), trim(substr($html, $split, $end - $split))];
    }

    private static function assetVersion(): string
    {
        $root = dirname(__DIR__, 2);
        $stamp = '';
        foreach (['public/app.css', 'public/reader.js', 'status/status.css', 'status/status.js', 'status/console.css'] as $file) {
            $stamp .= (string) @filemtime("$root/$file") . (string) @filesize("$root/$file") . ',';
        }
        return substr(hash('sha256', $stamp), 0, 10);
    }

    private const SITEMAP_MAX_URLS = 50000;
    /** Hierarchy pages in the sitemap: two levels deep (de, de.comp) and with at least this many groups. */
    private const SITEMAP_DEPTH = 2;
    private const SITEMAP_MIN_GROUPS = 5;
    // The cached file name carries a version ("sitemap-v2-<build>.xml"): bump it when the selection changes,
    // or the old list is served until the next group-cache build.

    /**
     * The pages worth indexing: the front page (with the status page), the group list and the larger
     * hierarchy pages near the top (the full tree has some 18,000 nodes, most with a group or two).
     * Group and article pages are left out: there are very many, each one costs a connection to the news
     * server when it is not cached, and crawlers still reach them through the hierarchy pages. Built from
     * the group cache, so it costs the news server nothing; kept per group-cache build.
     */
    private function sitemap(): Response
    {
        $base = rtrim($this->config->string('site_url'), '/');
        $meta = $this->groups->meta();
        $file = $meta === null ? null : $this->config->string('var_dir') . '/cache/sitemap-v2-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $meta['build']) . '.xml';
        if ($file !== null && is_file($file)) {
            $xml = (string) file_get_contents($file);
        } else {
            $lastmod = $meta === null ? null : gmdate('Y-m-d', (int) $meta['built']);
            $urls = [['/', null], ['/browse', $lastmod]];
            $queue = $meta === null ? [] : [''];
            while ($queue !== [] && count($urls) < self::SITEMAP_MAX_URLS) {
                $prefix = array_shift($queue);
                foreach ($this->groups->children($prefix) as $part => $node) {
                    $child = $prefix === '' ? (string) $part : $prefix . '.' . $part;
                    if ($node[GroupCache::N_HAS_CHILDREN] && $node[GroupCache::N_GROUPS] >= self::SITEMAP_MIN_GROUPS
                        && substr_count($child, '.') < self::SITEMAP_DEPTH && count($urls) < self::SITEMAP_MAX_URLS) {
                        $urls[] = [Html::browseUrl($child), $lastmod];
                        $queue[] = $child;
                    }
                }
            }
            $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
            foreach ($urls as [$path, $mod]) {
                $xml .= '  <url><loc>' . htmlspecialchars($base . $path, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>'
                    . ($mod !== null ? "<lastmod>$mod</lastmod>" : '') . "</url>\n";
            }
            $xml .= "</urlset>\n";
            if ($file !== null) {
                @mkdir(dirname($file), 0775, true);
                foreach (glob(dirname($file) . '/sitemap-*.xml') ?: [] as $old) {
                    @unlink($old); // earlier builds
                }
                @file_put_contents($file . '.tmp', $xml) !== false && @rename($file . '.tmp', $file);
            }
        }
        return new Response(200, $xml, ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    private function statusAsset(string $name): Response
    {
        $body = @file_get_contents(dirname(__DIR__, 2) . '/status/' . $name);
        if ($body === false) {
            return $this->error(404, 'Not found', '');
        }
        $type = str_ends_with($name, '.css') ? 'text/css' : 'text/javascript';
        return new Response(200, $body, ['Content-Type' => "$type; charset=utf-8", 'Cache-Control' => 'public, max-age=3600']);
    }

    /**
     * /status/data/ for development. On the server, Apache serves that path from the exporter's output
     * (an Alias, which wins over the fallback to index.php), so status_data_dir stays empty there.
     */
    private function statusData(string $name): Response
    {
        $dir = $this->config->string('status_data_dir');
        $file = $dir . '/' . $name;
        if ($dir === '' || !preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*\.(json|txt)$/D', $name) || !is_file($file)) {
            return $this->error(404, 'Not found', '');
        }
        $type = str_ends_with($name, '.json') ? 'application/json' : 'text/plain';
        return new Response(200, (string) file_get_contents($file), ['Content-Type' => "$type; charset=utf-8", 'Cache-Control' => 'no-store']);
    }

    /** @param array<string, mixed> $query */
    private function browse(string $prefix, array $query): Response
    {
        if ($prefix === '' && !$this->groups->exists()) {
            return Response::redirect('/', 302);
        }
        if ($prefix !== '' && (!GroupName::isValid($prefix) || !$this->groups->hasNode($prefix))) {
            if (GroupName::isValid($prefix) && $this->groups->group($prefix) !== null) {
                return Response::redirect(Html::groupUrl($prefix), 302);
            }
            return $this->error(404, 'No such hierarchy', 'There is no hierarchy by that name.');
        }
        return $this->page('browse', [
            'title' => $prefix === '' ? 'All hierarchies' : $prefix . '.*',
            'description' => $prefix === '' ? 'All Usenet hierarchies on this server.' : "Newsgroups in the $prefix hierarchy.",
            'prefix' => $prefix,
            'pager' => new LevelPager($this->groups->children($prefix), $query['letter'] ?? null, $query['page'] ?? null),
            'self' => $prefix === '' ? null : $this->groups->group($prefix),
            'cache' => $this->groups,
        ]);
    }

    private function search(string $q): Response
    {
        $q = mb_substr(trim($q), 0, 100);
        $found = $q === '' ? ['total' => 0, 'results' => []] : $this->groups->search($q);
        return $this->page('search', [
            'title' => $q === '' ? 'Search groups' : "Search: $q",
            'description' => 'Search newsgroup names and descriptions.',
            'q' => $q,
            'total' => $found['total'],
            'results' => $found['results'],
            'cache' => $this->groups,
            'built' => $this->groups->exists(),
        ]);
    }

    private function group(string $name, mixed $before): Response
    {
        if (!$this->groupMayExist($name)) {
            return $this->error(404, 'No such group', 'There is no newsgroup by that name on this server.');
        }
        $before = (is_string($before) && ctype_digit($before) && strlen($before) <= 15) ? (int) $before : null;
        $perPage = max(10, $this->config->int('articles_per_page'));

        [$data, $staleAge] = $this->cached("over\0$name\0$before", $this->fresh('overview'), function () use ($name, $before, $perPage): array {
            try {
                $info = $this->client()->group($name);
            } catch (NntpException $e) {
                if ($e->isNoSuchGroup()) {
                    return ['missing' => true];
                }
                throw $e;
            }
            $end = $before === null ? $info['high'] : min($info['high'], $before - 1);
            $start = max($info['low'], $end - $perPage + 1);
            $entries = ($info['count'] > 0 && $end >= $start) ? $this->client()->over($start, $end) : [];
            return ['info' => $info, 'start' => $start, 'end' => $end, 'entries' => array_map(static fn ($e) => $e->toArray(), $entries)];
        });
        if (isset($data['missing'])) {
            return $this->error(404, 'No such group', 'There is no newsgroup by that name on this server.');
        }

        $info = $data['info'];
        return $this->page('group', [
            'title' => $name,
            'description' => $this->groups->group($name)[GroupCache::DESC] ?? "Newsgroup $name",
            'name' => $name,
            'info' => $info,
            'cached' => $this->groups->group($name),
            'canPost' => in_array($this->groupStatus($name), ['y', 'm'], true),
            'threads' => Threader::build(array_map([OverviewEntry::class, 'fromArray'], $data['entries'])),
            'older' => $data['start'] > $info['low'] ? $data['start'] : null,
            'newer' => $data['end'] < $info['high'] ? min($info['high'] + 1, $data['end'] + $perPage + 1) : null,
            'staleAge' => $staleAge,
        ]);
    }

    private function article(string $group, int $number): Response
    {
        if (!$this->groupMayExist($group)) {
            return $this->error(404, 'No such group', 'There is no newsgroup by that name on this server.');
        }
        // Anonymous article pages are the same for everyone, and decoding plus hiding addresses in a big
        // article costs real time without PCRE JIT. So the rendered page is cached as long as the article.
        $anonymous = $this->session === null && !$this->obfuscator->reveals();
        $thread = $this->threadNav($group, $number);
        // The key carries the code version, so a deploy that changes the layout is not hidden behind old
        // pages, and the thread links, so a new reply shows up in them.
        $pageKey = "page\0article\0" . self::renderVersion() . "\0$group\0$number\0" . md5((string) json_encode($thread === null ? null : array_diff_key($thread, ['root' => 1])));
        if ($anonymous) {
            $hit = $this->cache->get($pageKey);
            if ($hit !== null && $hit[1] <= $this->fresh('article') && is_string($hit[0]['html'] ?? null)) {
                $this->count('hit');
                return $this->withScript(new Response(200, $hit[0]['html'], ['Content-Type' => 'text/html; charset=utf-8']));
            }
        }
        [$data, $staleAge] = $this->articleData($group, $number);
        if (isset($data['missing'])) {
            return $this->error(404, 'No such article', 'That article is not (or no longer) on this server.');
        }
        if (isset($data['huge'])) {
            return $this->error(413, 'Article too large', 'This article is too large to show here.');
        }

        $article = Article::fromRaw((string) $data['raw']);
        $subject = $article->headers->decoded('Subject') ?? '(no subject)';
        $status = $this->groupStatus($group);
        $response = $this->page('article', [
            'title' => $subject . ' · ' . $group,
            'description' => "Article in $group",
            'group' => $group,
            'number' => $number,
            'article' => $article,
            'subject' => $subject,
            'tooLarge' => (bool) $data['tooLarge'],
            'bytes' => (int) $data['bytes'],
            'moderated' => $status === 'm',
            'canPost' => in_array($status, ['y', 'm'], true),
            'staleAge' => $staleAge,
            'thread' => $thread,
            'readerScript' => true,
        ]);
        if ($anonymous && $staleAge === null && $response->status === 200) {
            $this->cache->put($pageKey, ['html' => $response->body]);
        }
        return $this->withScript($response);
    }

    /**
     * The raw article (or only its head when too large), cached. Shared by the article page, the raw
     * view and replies.
     *
     * @return array{0: array<mixed>, 1: int|null}
     */
    private function articleData(string $group, int $number): array
    {
        return $this->cached("article\0$group\0$number", $this->fresh('article'), function () use ($group, $number): array {
            $client = $this->client();
            try {
                $client->group($group);
                $over = $client->over($number, $number);
                if ($over === []) {
                    return ['missing' => true];
                }
                $max = $this->config->int('max_article_bytes');
                $tooLarge = $over[0]->bytes > $max;
                $raw = $tooLarge ? $client->head($number) : $client->article($number, $max * 2);
                return ['raw' => $raw, 'bytes' => $over[0]->bytes, 'tooLarge' => $tooLarge];
            } catch (NntpException $e) {
                if ($e->isNoSuchGroup() || $e->isNoSuchArticle()) {
                    return ['missing' => true];
                }
                if ($e->status === -1) {
                    $this->client = null; // unfinished response: drop the connection instead of QUIT
                    return ['huge' => true];
                }
                throw $e;
            }
        });
    }

    /** Article numbers per cached overview block for thread navigation. */
    private const THREAD_BLOCK = 200;

    /**
     * First, previous, next and last article in this article's thread (see Threads\ThreadNav), from the
     * overview of the block of 200 article numbers around it, the one before and the two after (replies
     * come later). Blocks are cached and shared by all articles in them; a block that can no longer grow
     * stays fresh as long as an article. Navigation is a convenience: when a block cannot be had (budget
     * empty, server down), it is left out, and the page is shown anyway. Never more than the page's one
     * connection.
     *
     * @return array{position: int, count: int, first: int, prev: ?int, next: ?int, last: int, complete: bool}|null
     */
    private function threadNav(string $group, int $number): ?array
    {
        $k = intdiv($number, self::THREAD_BLOCK);
        $entries = [];
        $offline = false;
        for ($b = max(0, $k - 1); $b <= $k + 2; $b++) {
            $key = "thread\0$group\0$b";
            $peek = $this->cache->get($key);
            $fresh = ($peek[0]['closed'] ?? false) === true ? $this->fresh('article') : $this->fresh('overview');
            if ($offline) {
                $data = $peek[0] ?? []; // no connection now: make do with the copies there are
            } else {
                try {
                    [$data] = $this->cached($key, $fresh, fn (): array => $this->overviewBlock($group, $b), false);
                } catch (BudgetExhausted | NntpException) {
                    $offline = true;
                    continue;
                }
            }
            foreach ($data['entries'] ?? [] as $e) {
                $entries[] = OverviewEntry::fromArray($e);
            }
        }
        return ThreadNav::find($entries, $number);
    }

    /** @return array<mixed> */
    private function overviewBlock(string $group, int $block): array
    {
        $client = $this->client();
        try {
            $info = $client->group($group);
        } catch (NntpException $e) {
            if ($e->isNoSuchGroup()) {
                return ['missing' => true];
            }
            throw $e;
        }
        $end = $block * self::THREAD_BLOCK + self::THREAD_BLOCK - 1;
        $low = max($block * self::THREAD_BLOCK, $info['low'], 1);
        $high = min($end, $info['high']);
        return [
            'entries' => $info['count'] > 0 && $low <= $high ? array_map(static fn ($e) => $e->toArray(), $client->over($low, $high)) : [],
            'closed' => $end < $info['high'], // numbers only grow: no new article can land in this block
        ];
    }

    /**
     * Valid name, and listed in the group cache when there is one. Unknown groups get a 404 without
     * spending an NNTP connection (groups created since the last refresh appear within 15 minutes).
     */
    private function groupMayExist(string $name): bool
    {
        return GroupName::isValid($name) && (!$this->groups->exists() || $this->groups->group($name) !== null);
    }

    /**
     * Returns a cached result while fresh; otherwise fetches it (spending at most one connection per page).
     * If fetching is impossible (budget empty, server down), a stale copy is served when there is one.
     * "Not found" results stay fresh for at most a minute.
     *
     * @param \Closure(): array<mixed> $fetch
     * @return array{0: array<mixed>, 1: int|null} the data, and its age when served stale
     */
    private function cached(string $key, int $fresh, \Closure $fetch, bool $countHit = true): array
    {
        $hit = $this->cache->get($key);
        if ($hit !== null && $hit[1] <= (isset($hit[0]['missing']) ? min($fresh, 60) : $fresh)) {
            if ($countHit) {
                $this->count('hit');
            }
            return [$hit[0], null];
        }
        try {
            $value = $fetch();
        } catch (BudgetExhausted | NntpException $e) {
            if ($hit !== null && !isset($hit[0]['missing'])) {
                if ($e instanceof NntpException) {
                    error_log('Newsstand NNTP error, serving a cached copy: ' . $e->getMessage());
                }
                if ($countHit) {
                    $this->count('stale');
                }
                return [$hit[0], $hit[1]];
            }
            throw $e;
        }
        $this->cache->put($key, $value);
        return [$value, null];
    }

    /** Hourly numbers for bin/budget-stats.php: signed in or not, and how the page was served. */
    private function count(string $kind): void
    {
        try {
            $this->stats->count($this->session !== null, $kind);
        } catch (\Throwable) {
            // counting never breaks a page
        }
    }

    /**
     * Seconds a cached thread list ('overview') or article counts as fresh for this reader. Readers who
     * are not signed in get the longer anonymous setting (never shorter than the general one).
     */
    private function fresh(string $kind): int
    {
        $fresh = $this->config->int("cache_fresh_$kind");
        return $this->session === null ? max($fresh, $this->config->int("cache_fresh_{$kind}_anonymous")) : $fresh;
    }

    /** Changes whenever a deploy changes templates or code (file times and sizes). */
    private static function renderVersion(): string
    {
        static $version = null;
        if ($version === null) {
            $root = dirname(__DIR__, 2);
            $stamp = self::assetVersion();
            foreach (array_merge(glob("$root/templates/*.php") ?: [], glob("$root/src/*/*.php") ?: []) as $file) {
                $stamp .= ',' . (string) @filemtime($file) . ':' . (string) @filesize($file);
            }
            $version = substr(hash('sha256', $stamp), 0, 10);
        }
        return $version;
    }

    /**
     * One connection per page, and only when the shared budget allows it. Readers who are not signed in
     * leave the reserved tokens for signed-in readers.
     */
    private function client(): Client
    {
        if ($this->client === null) {
            $keep = $this->session === null ? $this->config->int('nntp_budget_reserved') : 0;
            if (!$this->budget->take(null, $keep)) {
                throw new BudgetExhausted($this->budget->secondsUntilToken(null, $keep));
            }
            $this->count('taken');
            $this->client = ($this->connect)();
        }
        return $this->client;
    }

    /** @param array<string, mixed> $vars */
    private function page(string $template, array $vars, int $status = 200): Response
    {
        $vars += [
            'siteUrl' => $this->config->string('site_url'),
            'mainSite' => $this->config->string('main_site_url'),
            // The layout shows "Sign in", or the signed-in chip (short name, linking to the station account)
            // and "Sign out". The short name is the display name the user posts under, else the address
            // up to the @: the full address is never shown in the header.
            'currentUser' => $this->session?->user,
            'userName' => $this->session === null ? null
                : ($this->session->name !== '' ? $this->session->name : (strstr($this->session->user, '@', true) ?: $this->session->user)),
            'accountUrl' => $this->config->string('oidc_issuer') !== '' ? rtrim($this->config->string('oidc_issuer'), '/') . '/account' : '',
            'accountPortal' => $this->config->string('account_portal_url'),
            'csrf' => $this->session?->csrf,
            'loginNext' => self::safeNext((string) parse_url($this->request->uri, PHP_URL_PATH)),
            // Appended to stylesheet and script URLs so a deploy is not hidden behind an hour of caching.
            'assetVersion' => self::assetVersion(),
        ];
        $headers = ['Content-Type' => 'text/html; charset=utf-8'];
        if (isset($vars['staleAge'])) {
            $headers['Cache-Control'] = 'public, max-age=10'; // a saved copy: let caches retry soon
        }
        return new Response($status, $this->view->page($template, $vars), $headers);
    }

    /** The station's 404 (NetWorkXXIII DESIGN.md, section 11): one curse and one quote per visit. */
    private const CURSES = ['Frell.', 'Dren.', 'Yotz.', 'Hezmana.'];
    private const KOSH = [
        'The avalanche has already started. It is too late for the pebbles to vote.',
        'Understanding is a three-edged sword.',
        'And so it begins.',
        'You have always been here.',
        "If you go to Z'ha'dum, you will die.",
    ];

    /** An error page. A 404 gets the station's own look, with $message (if any) as the plain reason. */
    private function error(int $status, string $title, string $message): Response
    {
        // A way on from every error: try again (when the problem is temporary), back to the group the page
        // belongs to (when that group exists), the group list and the News front page.
        $uri = $this->request->uri;
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $retry = $status >= 500 && $this->request->method === 'GET' ? self::safeNext($uri) : null;
        $group = null;
        if (preg_match('#^/g/([^/]+)/\d{1,15}(?:/raw)?$#D', $path, $m)) {
            $group = $m[1];
        } elseif ($path === '/post') {
            parse_str((string) parse_url($uri, PHP_URL_QUERY), $q);
            $group = is_string($q['group'] ?? null) ? $q['group'] : null;
        }
        if ($group !== null && (!GroupName::isValid($group) || $this->groupStatus($group) === null)) {
            $group = null;
        }
        if ($status === 404) {
            $r = $this->page('notfound', ['title' => 'Not found', 'description' => 'Not found', 'reason' => $message !== '' ? $message : null,
                'group' => $group, 'curse' => self::CURSES[array_rand(self::CURSES)], 'kosh' => self::KOSH[array_rand(self::KOSH)]], 404);
            $r->headers['Cache-Control'] = 'no-store';
            return $r;
        }
        $r = $this->page('error', ['title' => $title, 'description' => $title, 'message' => $message, 'status' => $status,
            'retry' => $retry, 'group' => $group], $status);
        $r->headers['Cache-Control'] = 'no-store';
        return $r;
    }

    /** "https://login.example/" → "https://login.example" (for CSP source lists). */
    private static function origin(string $url): string
    {
        $parts = parse_url($url);
        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Article pages load reader.js (keyboard shortcuts) and nothing else: script-src 'self', no connect-src.
     * Everything on them works without it.
     */
    private function withScript(Response $r): Response
    {
        $main = rtrim($this->config->string('main_site_url'), '/');
        $login = $this->config->string('oidc_issuer') !== '' ? ' ' . self::origin($this->config->string('oidc_issuer')) : '';
        $r->headers['Content-Security-Policy'] = "default-src 'none'; script-src 'self'; style-src 'self' $main; font-src $main; img-src 'self' $main; "
            . "form-action 'self'$login; base-uri 'none'; frame-ancestors 'none'";
        return $r;
    }

    private function withHeaders(Response $r): Response
    {
        $main = rtrim($this->config->string('main_site_url'), '/');
        // The logout form ends with a redirect to the central login service; form-action covers that redirect.
        $login = $this->config->string('oidc_issuer') !== '' ? ' ' . self::origin($this->config->string('oidc_issuer')) : '';
        $r->headers += [
            'Content-Security-Policy' => "default-src 'none'; style-src 'self' $main; font-src $main; img-src 'self' $main; "
                . "form-action 'self'$login; base-uri 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'DENY',
            // Anonymous pages are identical for everyone and may be cached publicly.
            'Cache-Control' => 'public, max-age=60',
            'Vary' => 'Cookie',
        ];
        // Never let a shared cache keep a logged-in page (full addresses) or a response that sets a cookie.
        $cc = $r->headers['Cache-Control'];
        if ($r->cookies !== [] || $this->request->method === 'POST') {
            $r->headers['Cache-Control'] = 'no-store';
        } elseif (($this->session !== null || $this->obfuscator->reveals()) && !str_contains($cc, 'no-store')) {
            $r->headers['Cache-Control'] = 'private, no-cache';
        }
        return $r;
    }
}
