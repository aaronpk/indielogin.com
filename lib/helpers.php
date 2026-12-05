<?php
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Dotenv\Dotenv;

const LOCAL_FALLBACK_REDIS = 'tcp://127.0.0.1:6379';

date_default_timezone_set('UTC');

// Load .env file if exists
$dotenv = Dotenv::createImmutable(__DIR__.'/..');
if(file_exists(__DIR__.'/../.env')) {
  $dotenv->load();
}

function initdb() {
  if(!empty(getenv('DB_HOST'))) {
    ORM::configure('mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_NAME'));
    ORM::configure('username', getenv('DB_USER'));
    ORM::configure('password', getenv('DB_PASS'));
  }
}

// Session settings for every session_start() in the app, so they do not
// depend on the server's php.ini. Strict mode refuses a session ID the server
// never issued, so one cannot be planted in someone's browser ahead of their
// sign-in. HttpOnly keeps the cookie away from scripts, and Secure keeps it
// off plain HTTP wherever the site itself is served over https.
//
// SameSite is deliberately left unset: the sign-in flow and the FedCM
// endpoints are reached from other sites and need the cookie to come along.
function configure_session() {
  ini_set('session.use_strict_mode', '1');
  ini_set('session.use_only_cookies', '1');

  session_set_cookie_params([
    'path' => '/',
    'httponly' => true,
    'secure' => parse_url((string)getenv('BASE_URL'), PHP_URL_SCHEME) === 'https',
  ]);
}

function make_logger($channel) {
  $log = new Logger($channel);
  $log->pushHandler(new StreamHandler(dirname(__FILE__).'/../logs/app.log', Logger::DEBUG));
  $log->pushProcessor(new Monolog\Processor\WebProcessor);
  return $log;
}

function view($template, $data=[]) {
  global $templates;
  return $templates->render($template, $data);
}

// The URL of a file under public/, with its modification time appended so
// that a changed file gets a new URL. Nothing sends cache headers for these,
// so without it a browser can keep using an old copy after a deploy.
function asset($path) {
  $mtime = @filemtime(__DIR__.'/../public'.$path);
  return $mtime ? $path.'?v='.$mtime : $path;
}

// A random value made once for each request. A <script> written into a page
// only runs if it carries this as its nonce, so a script that got into the
// page some other way does not run.
function csp_nonce() {
  static $nonce = null;
  return $nonce ??= base64_encode(random_bytes(18));
}

// Headers sent with every response, to limit what a mistake elsewhere can do.
//
// The Content-Security-Policy means that markup which reaches a page unescaped
// still cannot run as script: scripts are allowed only from our own files,
// from the icon library the layout loads, and from inline blocks carrying
// this request's nonce. Inline event handlers and javascript: links do not run
// at all, so templates must not use them.
//
// Left out on purpose:
// - form-action. The sign-in forms post here and are then redirected to the
//   application, and browsers apply the directive to that redirect too.
// - A tight connect-src. FedCM fetches from whichever IndieAuth server the
//   visitor's browser has registered, which can be on any host.
// - style-src without 'unsafe-inline'. The templates and the icon library
//   both use inline styles.
function security_headers($response) {
  $csp = [
    "default-src 'self'",
    "script-src 'self' 'nonce-".csp_nonce()."' https://use.fontawesome.com",
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data:",
    "connect-src 'self' https:",
    "object-src 'none'",
    "base-uri 'none'",
    "frame-ancestors 'none'",
  ];

  return $response
    ->withHeader('Content-Security-Policy', implode('; ', $csp))
    // For browsers that do not know frame-ancestors
    ->withHeader('X-Frame-Options', 'DENY')
    ->withHeader('X-Content-Type-Options', 'nosniff')
    // The address of a sign-in page carries the application's state and the
    // codes of the sign-in in progress, and is nobody else's business
    ->withHeader('Referrer-Policy', 'same-origin');
}

function redirect_response($url, $code=302) {
  $response = new \Laminas\Diactoros\Response();
  return $response->withHeader('Location', $url)->withStatus($code);
}

// Escape a value for printing in a page, as text or inside a quoted
// attribute. The flags are spelled out so that both kinds of quote are always
// escaped whatever the PHP version's defaults, and bytes that are not valid
// UTF-8 are replaced, where the default would return an empty string.
function e($text) {
  return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function j($json) {
  return htmlspecialchars(json_encode($json, JSON_PRETTY_PRINT+JSON_UNESCAPED_SLASHES));
}

function random_string() {
  return bin2hex(random_bytes(32));
}

function random_user_code() {
  $charset = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
  $code = '';
  for($i = 0; $i < 6; $i++) {
    $code .= substr($charset, random_int(0, strlen($charset)-1), 1);
  }
  $code = substr($code, 0, 3).'-'.substr($code, 3);
  return $code;
}

function get_redis_url() {
  return $redisURL = getenv('REDIS_URL') ?: LOCAL_FALLBACK_REDIS;
}
function redis() {
  static $client = false;
  if(!$client) {
    $client = new Predis\Client(get_redis_url());
  }
  return $client;
}

function pa($a) {
  echo '<pre>';
  print_r($a);
  echo '</pre>';
}

function generate_state($prefix=false) {
  $userlog = make_logger('user');
  $state = bin2hex(random_bytes(12));
  $key = $prefix ? $prefix . '.state' : 'state';
  $userlog->warning('Generating STATE parameter: ' . $key . '=' . $state);
  return $_SESSION[$key] = $state;
}

function generate_pkce_code_verifier() {
  return $_SESSION['code_verifier'] = bin2hex(random_bytes(28));
}

function pkce_code_challenge($verifier) {
  return base64_urlencode(hash('sha256', $verifier, true));
}

function base64_urlencode($string) {
  return rtrim(strtr(base64_encode($string), '+/', '-_'), '=');
}

function is_logged_in() {
  return isset($_SESSION) && array_key_exists('me', $_SESSION);
}

// Self-service client registration is on unless a deployment turns it off.
// Absent means enabled, so that existing installs keep working after an
// upgrade without having to add anything to their .env.
function client_registration_enabled() {
  $value = getenv('CLIENT_REGISTRATION');

  if($value === false || trim($value) === '')
    return true;

  return !in_array(strtolower(trim($value)), ['0', 'false', 'no', 'off', 'disabled'], true);
}

// Whether to warn people whose site still signs in through indieauth.com.
//
// indieauth.com is being replaced, and the people affected are exactly those
// this service delegates to it for, so this is the one place they can be told
// in context. It adds a step to a flow that works, so it stays off unless a
// deployment asks for it.
function indieauth_com_notice_enabled() {
  $value = getenv('INDIEAUTH_COM_NOTICE');

  if($value === false || trim($value) === '')
    return false;

  return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'enabled'], true);
}

// Where people whose site uses indieauth.com should move to, when a
// deployment names one. Left unset, the notice still explains the situation
// without recommending anywhere in particular.
function replacement_service() {
  $name = getenv('REPLACEMENT_NAME');
  $url  = getenv('REPLACEMENT_URL');

  if($name === false || trim($name) === '' || $url === false || trim($url) === '')
    return null;

  return ['name' => trim($name), 'url' => trim($url)];
}

// The replacement service's own client_id, when it uses this service to
// prove that someone owns a domain that still names indieauth.com as its
// authorization server. For that one client, a site whose endpoint is on
// indieauth.com is verified through its rel=me links instead of being sent
// to indieauth.com — which, once the replacement answers on that hostname,
// would only send the person back where they came from.
function replacement_client_id() {
  $value = getenv('REPLACEMENT_CLIENT_ID');

  if($value === false || trim($value) === '')
    return null;

  return trim($value);
}

// The hosts of the service being retired, whose users this notice is for.
function is_indieauth_com_url($url) {
  $host = strtolower((string)parse_url((string)$url, PHP_URL_HOST));

  return in_array($host, ['indieauth.com', 'www.indieauth.com', 'tokens.indieauth.com'], true);
}

// The profile URLs that may see the admin section, from ADMIN_USERS, a
// comma-separated list. Each is normalized the way a sign-in is, so
// aaronparecki.com and https://aaronparecki.com/ name the same person.
// Unset or empty means nobody.
function admin_urls() {
  $value = getenv('ADMIN_USERS');

  if($value === false)
    return [];

  $urls = [];
  foreach(explode(',', $value) as $url) {
    $url = normalize_me_url($url);
    if($url !== false)
      $urls[] = $url;
  }

  return array_values(array_unique($urls));
}

// The host is compared without regard to case, but the scheme has to match:
// signing in as http://example.com/ is a weaker proof than https, and should
// not open the admin section to someone who can tamper with plain HTTP.
function is_admin_url($url) {
  $url = normalize_me_url($url);

  if($url === false)
    return false;

  foreach(admin_urls() as $admin) {
    if(urls_are_equivalent($url, $admin))
      return true;
  }

  return false;
}

// Whoever is signed in to the developer area, or false. Requires
// session_start().
function current_developer() {
  if(empty($_SESSION['developer_user_id']))
    return false;

  return ORM::for_table('users')->where('id', $_SESSION['developer_user_id'])->find_one();
}

// What an SSH signature has to be made for to count as signing in here: this
// site's own hostname, as OpenSSH recommends for a namespace. A signature
// made for git commits, or for some other site, cannot be replayed here.
function ssh_signature_namespace() {
  $host = parse_url((string)getenv('BASE_URL'), PHP_URL_HOST);
  return $host ? strtolower($host) : 'indielogin';
}

// Where the SSH sign-in server is, if there is one: a separate program (in
// ssh-server/) that people can ssh to instead of pasting a signature. Null
// when SSH_SERVER_HOST is not set, and the sign-in page then only offers the
// signature.
function ssh_server() {
  $host = trim((string)getenv('SSH_SERVER_HOST'));
  if($host === '')
    return null;

  $port = (int)(getenv('SSH_SERVER_PORT') ?: 22);

  return [
    'host' => $host,
    'port' => $port > 0 ? $port : 22,
    'fingerprint' => trim((string)getenv('SSH_SERVER_FINGERPRINT')) ?: null,
  ];
}

// A CSRF token for the developer area, the only place on this site with
// session-authenticated forms that change something. Requires session_start().
function csrf_token() {
  if(empty($_SESSION['csrf_token']))
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

  return $_SESSION['csrf_token'];
}

function csrf_valid($token) {
  return !empty($_SESSION['csrf_token'])
    && is_string($token)
    && hash_equals($_SESSION['csrf_token'], $token);
}

function display_date($format, $date) {
  try {
    $d = new DateTime($date);
    return $d->format($format);
  } catch(Exception $e) {
    return false;
  }
}

// Hostnames, addresses or CIDR ranges that outgoing requests may reach even
// though they are private, from ALLOW_PRIVATE_NETWORK, comma separated. Empty
// in production: the URLs this service fetches are chosen by whoever is
// signing in, and must not be able to reach this machine or its network.
function private_network_allow() {
  $value = getenv('ALLOW_PRIVATE_NETWORK');

  if($value === false)
    return [];

  return array_values(array_filter(array_map('trim', explode(',', $value)), 'strlen'));
}

// The HTTP client for every outgoing request. Safe mode refuses anything but
// http and https to public addresses, pins the connection to the addresses
// it checked, and checks every redirect the same way.
function http_client() {
  static $http;
  if(!isset($http)) {
    $http = new \p3k\HTTP(getenv('HTTPCLIENT_USER_AGENT'));
    $http->set_safe_mode(true, private_network_allow());
  }
  $http->set_timeout(10);
  return $http;
}

// For link-rel-parser
function get_absolute_uri($href, $url) {
  return \Mf2\resolveUrl($url, $href);
}

// The A-label ("xn--") spelling of a host name. That is the ASCII form that
// DNS, Guzzle's request host validation, and a byte-for-byte comparison
// against whatever a provider has on file can all agree on, so it is the
// spelling everything below the user interface works in. A host that is
// already ASCII comes back untouched, which leaves IP literals, existing
// A-labels and every ordinary domain exactly as they are.
function idn_host($host) {
  if($host === null || $host === '' || preg_match('/\A[\x21-\x7E]*\z/D', $host))
    return $host;

  return idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) ?: $host;
}

// Split a URL into the part before the host, the host itself, and everything
// from the port onwards.
//
// This exists because parse_url() cannot be trusted with an internationalized
// host: it replaces every byte in the C1 range with an underscore, which
// quietly corrupts the UTF-8 of most non-Latin domains -- all of CJK, most of
// Cyrillic, and the "o" with a macron in the domain from issue #122. So the
// host is cut out of the raw string here, and parse_url() only ever sees a
// URL whose host has already been reduced to ASCII.
//
// Returns false if there is no host to be found.
function split_url_host($url) {
  if(!is_string($url))
    return false;

  if(!preg_match('~\A([a-z][a-z0-9+.\-]*://)([^/?#]*)(.*)\z~is', $url, $match))
    return false;

  list(, $scheme, $authority, $rest) = $match;

  // Userinfo can itself contain an "@", so the host starts after the last one
  $at = strrpos($authority, '@');
  if($at !== false) {
    $scheme .= substr($authority, 0, $at + 1);
    $authority = substr($authority, $at + 1);
  }

  // A colon only introduces a port if it comes after the brackets around an
  // IPv6 literal, which are full of colons themselves
  $colon = strrpos($authority, ':');
  $bracket = strrpos($authority, ']');
  if($colon !== false && ($bracket === false || $colon > $bracket)) {
    $rest = substr($authority, $colon).$rest;
    $authority = substr($authority, 0, $colon);
  }

  if($authority === '')
    return false;

  return [$scheme, $authority, $rest];
}

// Rewrite a URL so that its host is an A-label, leaving the rest of it alone.
// Returns false if there is no host, or if the host is still not ASCII
// afterwards -- a URL like that is one nothing downstream can handle.
function idn_normalize_url_host($url) {
  $parts = split_url_host($url);

  if($parts === false)
    return false;

  $host = idn_host($parts[1]);

  if(!preg_match('/\A[\x21-\x7E]*\z/D', $host))
    return false;

  return $parts[0].$host.$parts[2];
}

// The Unicode spelling of a URL's host, for showing someone their own domain
// the way they wrote it. Display only: every request we make and every
// comparison we do uses the A-label. A spelling that does not convert
// straight back to the host we started with is not one we can vouch for, so
// it is left as it is.
function display_url_host($url) {
  $parts = split_url_host($url);

  if($parts === false || strpos($parts[1], 'xn--') === false)
    return $url;

  $host = idn_to_utf8($parts[1], IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

  if($host === false || idn_host($host) !== $parts[1])
    return $url;

  return $parts[0].$host.$parts[2];
}

// Input: anything someone might type into the sign-in form
// Output: the canonical URL we fetch, store, compare, and hand back to the
//         application, or false if it is not a URL we can use
function normalize_me_url($url) {
  if(!is_string($url))
    return false;

  $url = trim($url);

  if($url === '')
    return false;

  // No scheme, so assume https. That is what the sign-in form already assumes
  // in the browser and what the developer area assumes for a client ID; the
  // library call below would otherwise default it to http.
  if(!preg_match('/\A[a-z][a-z0-9+.\-]*:/i', $url))
    $url = 'https://'.$url;

  // Reduce the host to ASCII before handing the URL to anything built on
  // parse_url(), which normalizeMeURL() is
  $url = idn_normalize_url_host($url);

  if($url === false)
    return false;

  $url = \IndieAuth\Client::normalizeMeURL($url);

  return $url === false ? false : $url;
}

// Compare URLs for equality, with case-insensitive hostname checking.
// We should probably replace this with another library but I couldn't
// find a good one that I trust right now.
function urls_are_equivalent($a, $b) {
  // Both spellings of an internationalized domain have to compare equal. The
  // one on someone's provider profile and the one they signed in with are
  // typed separately, so there is no reason for them to match byte for byte.
  $a = idn_normalize_url_host($a) ?: $a;
  $b = idn_normalize_url_host($b) ?: $b;
  $a = parse_url($a);
  $b = parse_url($b);
  if(!empty($a['host'])) $a['host'] = strtolower($a['host']);
  if(!empty($b['host'])) $b['host'] = strtolower($b['host']);
  if(empty($a['path'])) $a['path'] = '/';
  if(empty($b['path'])) $b['path'] = '/';
  $a = p3k\url\build_url($a);
  $b = p3k\url\build_url($b);
  return $a == $b;
}

// Whether this is an http or https URL that every parser reads the same way.
//
// Used for the URLs of applications, client_id and redirect_uri, where what is
// checked here has to be what a browser later acts on. PHP's parse_url() and a
// browser disagree about some strings: https://evil.example\@app.example/ has
// the host app.example to PHP, with "evil.example\" as a username, while a
// browser treats the backslash as a slash and goes to evil.example. So only
// the characters a URL may contain are allowed, which leaves out the
// backslash, whitespace, quotes and angle brackets, and the part before the
// path has to be a hostname and an optional port and nothing else, which
// leaves out usernames.
function strict_url($url) {
  if(!is_string($url) || !\p3k\url\is_url($url))
    return false;

  if(!preg_match('/^[A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]+$/D', $url))
    return false;

  if(!preg_match('/^https?:\/\/([A-Za-z0-9.\-]+)(:[0-9]{1,5})?(?:[\/?#]|$)/', $url, $match))
    return false;

  // And PHP has to agree about which host that is, since the checks made on
  // these URLs afterwards go by parse_url()
  $parts = parse_url($url);

  return is_array($parts)
    && !isset($parts['user']) && !isset($parts['pass'])
    && strcasecmp($parts['host'] ?? '', $match[1]) === 0;
}

// Whether two URLs have the same scheme, host and port
function same_origin($a, $b) {
  $origin = function($url) {
    $url = idn_normalize_url_host($url) ?: $url;
    $parts = parse_url((string)$url);
    if(empty($parts['scheme']) || empty($parts['host']))
      return false;
    $scheme = strtolower($parts['scheme']);
    $port = $parts['port'] ?? ($scheme == 'https' ? 443 : 80);
    return $scheme.'://'.strtolower($parts['host']).':'.$port;
  };
  $a = $origin($a);
  return $a !== false && $a === $origin($b);
}

// Whether a request was made by a page of this site, rather than by another
// site using the visitor's browser. Browsers say so themselves in
// Sec-Fetch-Site, which a page cannot set or alter; older ones that do not
// send it still send Origin on a POST. A request carrying neither is refused.
//
// This is for endpoints only our own pages call. The sign-in pages are meant
// to be reached from other sites and must not use it.
function same_origin_request($request) {
  $site = $request->getHeaderLine('Sec-Fetch-Site');
  if($site !== '')
    return $site === 'same-origin';

  $origin = $request->getHeaderLine('Origin');
  return $origin !== '' && same_origin($origin, (string)getenv('BASE_URL'));
}

function same_host($a, $b) {
  $a = idn_normalize_url_host($a) ?: $a;
  $b = idn_normalize_url_host($b) ?: $b;
  return strtolower(''.parse_url($a, PHP_URL_HOST))
      == strtolower(''.parse_url($b, PHP_URL_HOST));
}

// Look for URL in string, ignoring the trailing slash on root domains.
function string_contains_url($str, $url) {
  if(!is_string($str))
    return false;

  $url = idn_normalize_url_host($url) ?: $url;

  // A bio is free text, so there is nothing to normalize it to the way there
  // is for a URL. Look for either spelling of an internationalized domain
  // instead, since someone may well have written the Unicode one.
  foreach(array_unique([$url, display_url_host($url)]) as $candidate) {
    $candidate = preg_replace('~\A([a-z][a-z0-9+.\-]*://[^/?#]+)/\z~i', '$1', $candidate);

    if($candidate !== '' && strpos($str, $candidate) !== false)
      return true;
  }

  return false;
}

// GET a URL that someone else chose: a profile page, a key file, a metadata
// document. Every request, and every redirect, goes through the same safe
// mode as http_client(), so it can only reach public addresses.
//
// Redirects are followed here, one hop at a time, rather than by the HTTP
// client, because fetch_profile() needs each hop's status code: a temporary
// redirect must not change which URL is someone's identity. $onRedirect is
// called with ['code', 'from', 'to'] for each hop.
//
// Returns the p3k response array (code, header, headers, body, url), or
// ['code' => ..., 'exception' => ...] for anything refused or failed, an
// error status included.
function safe_get($url, ?callable $onRedirect=null) {
  $http = new \p3k\HTTP(getenv('HTTPCLIENT_USER_AGENT') ?: null);
  $http->set_safe_mode(true, private_network_allow());
  $http->set_max_redirects(0);
  $http->set_timeout(10);

  $max_redirects = 10;

  for($hop = 0; ; $hop++) {
    // An internationalized domain has to be in A-label form to be resolved
    // and sent, whether it was typed or picked up from someone's page
    if($ascii = idn_normalize_url_host($url))
      $url = $ascii;

    $res = $http->get($url, ['Accept: text/html,*/*']);
    $code = (int)$res['code'];

    $location = in_array($code, [301, 302, 303, 307, 308], true) ? ($res['headers']['Location'] ?? null) : null;
    if(is_array($location))
      $location = end($location);

    if(is_string($location) && $location !== '') {
      if($hop >= $max_redirects) {
        return [
          'code' => 0,
          'exception' => 'Stopped after '.$max_redirects.' redirects',
        ];
      }

      $next = \Mf2\resolveUrl($url, $location);
      if($onRedirect)
        $onRedirect(['code' => $code, 'from' => $url, 'to' => $next]);
      $url = $next;
      continue;
    }

    // Refused, unresolvable, timed out, or nothing came back at all
    if($code === 0) {
      return [
        'code' => 0,
        'exception' => ($res['error_description'] ?? '') ?: ($res['error'] ?? 'The request failed'),
      ];
    }

    if($code >= 400) {
      return [
        'code' => $code,
        'exception' => 'GET '.$url.' returned HTTP '.$code,
      ];
    }

    $res['url'] = $url;
    return $res;
  }
}

function fetch_profile($me) {

  $userlog = make_logger('user');

  // Keep track of redirects in this array
  $redirects = [];

  $onRedirect = function(array $redirect) use(&$redirects) {
    $redirects[] = $redirect;
  };

  // Normalize before fetching rather than after, so that the URL we ask for
  // is the same one we go on to compare against
  $original_me = $me;
  $me = normalize_me_url($me);

  if($me === false) {
    return [
      'code' => 0,
      'exception' => 'That does not look like a URL we can fetch',
    ];
  }

  $res = safe_get($me, $onRedirect);

  $final_url = $me;
  $final_profile_url = $me;

  $indieauth_issuer = null;

  if(isset($res['exception'])) {

    $statusCode = -1;
    $error = $res;
    $userlog->error('Error fetching profile '.$me, [
      'error' => $error,
    ]);
    $exception = $res['exception']; // store the exception in case we need to return it
    $rels = [];

  } else {

    $statusCode = $res['code'];

    // Get the final URL
    if(count($redirects)) {
      foreach($redirects as $r) {
        if($r['code'] == 302 || $r['code'] == 307) {
          // Abort on temporary redirects
          break;
        } else {
          $final_profile_url = $r['to'];
        }
      }
      $final_url = $redirects[count($redirects)-1]['to'];
    }
    $final_url = normalize_me_url($final_url);
    $final_profile_url = normalize_me_url($final_profile_url);

    // Where we ended up has to be a URL we can canonicalize, because it is
    // the one we go on to treat as this person's identity
    if($final_url === false || $final_profile_url === false) {
      return [
        'code' => 0,
        'exception' => 'We were redirected to a URL we can\'t use',
      ];
    }

    // Parse the resulting body for rel me/authn/authorization_endpoint
    $body = (string)$res['body'];

    $parsed = \Mf2\parse($body, $final_url);
    $rels = $parsed['rels'];
    $relURLs = $parsed['rel-urls'];

    // If the header includes a rel=authorization_endpoint, use that instead of from the body
    // https://www.w3.org/TR/indieauth/#discovery-by-clients-p-3
    if(!empty($res['headers']['Link'])) {
      $link_rels = \IndieWeb\http_rels($res['header'], $final_url);
      if(isset($link_rels['authorization_endpoint'])) {
        $rels['authorization_endpoint'] = $link_rels['authorization_endpoint'];
      }
      if(isset($link_rels['indieauth-metadata'])) {
        $rels['indieauth-metadata'] = $link_rels['indieauth-metadata'];
      }
    }

    // If IndieAuth metadata was discovered, fetch it and populate the authorization and token endpoint from there
    if(isset($rels['indieauth-metadata'])) {

      $res = safe_get($rels['indieauth-metadata'][0]);
      if(isset($res['exception'])) {
        return $res;
      }

      $metadata = json_decode((string)$res['body'], true);

      if(empty($metadata)) {
        return [
          'code' => 0,
          'exception' => 'IndieAuth server metadata could not be parsed',
        ];
      }

      if(empty($metadata['issuer'])) {
        return [
          'code' => 0,
          'exception' => 'IndieAuth metadata is missing an issuer value',
        ];
      }

      if(empty($metadata['authorization_endpoint']) || empty($metadata['token_endpoint'])) {
        return [
          'code' => 0,
          'exception' => 'IndieAuth metadata was missing authorization endpoint and/or token endpoint',
        ];
      }

      $indieauth_issuer = $metadata['issuer'];
      $rels['authorization_endpoint'] = [$metadata['authorization_endpoint']];
      $rels['token_endpoint'] = [$metadata['token_endpoint']];

    }
  }

  // If no IndieAuth server was found, check for an ATProto DNS record
  if(empty($rels['authorization_endpoint'])) {
    // The normalized host, not the one that was typed: a DNS lookup needs the
    // A-label
    $handle = parse_url($me, PHP_URL_HOST);
    $did = ATProto::handle_to_did($handle);
    if($did) {
      $statusCode = 200;
      $rels['atproto_did'] = [
        'did' => $did,
        'handle' => $handle,
      ];
    }
  }

  // If we still haven't found anything, return an exception
  if($statusCode == -1) {
    return [
      'code' => -1,
      'exception' => $exception,
    ];
  }

  return [
    'code' => $statusCode,
    'me' => $me,
    'me_entered' => $original_me,
    'final_url' => $final_profile_url,
    'rels' => [
      'me' => $rels['me'] ?? [],
      'authn' => $rels['authn'] ?? [],
      'authorization_endpoint' => $rels['authorization_endpoint'] ?? [],
      'token_endpoint' => $rels['token_endpoint'] ?? [],
      'indieauth-metadata' => $rels['indieauth-metadata'] ?? [],
      'pgpkey' => $rels['pgpkey'] ?? [],
      'ssh-key' => $rels['ssh-key'] ?? [],
      'atproto_did' => $rels['atproto_did'] ?? null,
      'atproto' => $rels['atproto'] ?? [],
    ],
    'indieauth-issuer' => $indieauth_issuer,
    'redirects' => $redirects,
  ];
}

function discover_authorization_endpoint($url) {

  $profile = fetch_profile($url);

  if($profile['code'] != 200) {
    return null;
  }

  if(empty($profile['rels']['authorization_endpoint'])) {
    return null;
  }

  return $profile['rels']['authorization_endpoint'][0];
}
