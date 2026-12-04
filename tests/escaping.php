<?php
// Checks that the sign-in pages print what they are given as text.
//
// Every value these templates show comes from a request, from the website of
// the person signing in, or from a provider's reply, so each template is
// rendered with markup in every variable and must not let any of it through.
//
// Run with: php tests/escaping.php

require __DIR__.'/../vendor/autoload.php';

$templates = new League\Plates\Engine(__DIR__.'/../views');

$passed = 0;
$failed = 0;

function ok(string $label, bool $result, string $detail=''): void {
  global $passed, $failed;

  if($result) {
    $passed++;
    printf("  \033[32mok\033[0m   %s%s\n", $label, $detail ? "  ($detail)" : '');
  } else {
    $failed++;
    printf("  \033[31mFAIL\033[0m %s%s\n", $label, $detail ? "  ($detail)" : '');
  }
}

// Breaks out of an attribute in either kind of quote, and out of text
const PAYLOAD = '\'"><script>xss()</script><img src=x onerror=xss()>';

function escapes(string $label, string $template, array $data): void {
  $html = view($template, $data + ['title' => 'Test']);
  $clean = strpos($html, '<script>xss()') === false
    && strpos($html, '<img src=x') === false
    && strpos($html, PAYLOAD) === false;
  ok($label, $clean);
  // The value should still be there, as text
  ok($label.' still shows the value', strpos($html, htmlspecialchars(PAYLOAD, ENT_QUOTES)) !== false);
}

echo "auth/user-error\n";

escapes('error message', 'auth/user-error', ['error' => PAYLOAD, 'opts' => []]);
escapes('details', 'auth/user-error', ['error' => 'Failed', 'opts' => [
  'found' => [PAYLOAD],
  'response_code' => PAYLOAD,
  'response' => PAYLOAD,
  'error_description' => PAYLOAD,
]]);

$html = view('auth/user-error', [
  'title' => 'Test',
  'error' => 'Signed in as <b>'.e(PAYLOAD).'</b>',
  'error_is_html' => true,
  'opts' => [],
]);
ok('a message marked as HTML keeps its markup', strpos($html, 'Signed in as <b>') !== false);
ok('and nothing else', strpos($html, '<script>xss()') === false);

echo "auth/login-form\n";

foreach(['client_id', 'redirect_uri', 'state', 'code_challenge'] as $field) {
  escapes($field, 'auth/login-form', [
    'me' => '',
    'client_id' => 'https://app.example/',
    'redirect_uri' => 'https://app.example/redirect',
    'state' => 'state',
    'code_challenge' => 'challenge',
    $field => PAYLOAD,
  ]);
}

echo "auth/prompt\n";

foreach(['me', 'code', 'client_id', 'redirect_uri', 'switch_account'] as $field) {
  escapes($field, 'auth/prompt', [
    'me' => 'https://user.example/',
    'code' => 'code',
    'client_id' => 'https://app.example/',
    'redirect_uri' => 'https://app.example/redirect',
    'switch_account' => '/authorize?action=logout',
    $field => PAYLOAD,
  ]);
}

echo "auth/select\n";

foreach(['me', 'client_id', 'redirect_uri'] as $field) {
  escapes($field, 'auth/select', [
    'me' => 'https://user.example/',
    'client_id' => 'https://app.example/',
    'redirect_uri' => 'https://app.example/redirect',
    'choices' => [],
    $field => PAYLOAD,
  ]);
}

foreach(['code', 'icon', 'display'] as $field) {
  $choice = ['code' => 'code', 'provider' => ['icon' => 'fab fa-github', 'display' => 'github.com/user']];
  if($field == 'code')
    $choice['code'] = PAYLOAD;
  else
    $choice['provider'][$field] = PAYLOAD;

  escapes('choice '.$field, 'auth/select', [
    'me' => 'https://user.example/',
    'client_id' => 'https://app.example/',
    'redirect_uri' => 'https://app.example/redirect',
    'choices' => [$choice],
  ]);
}

echo "other pages\n";

escapes('demo: me', 'demo', ['me' => PAYLOAD]);
escapes('email code: error', 'auth/email-enter-code', ['error' => PAYLOAD, 'code' => 'code']);
escapes('email code: code', 'auth/email-enter-code', ['error' => '', 'code' => PAYLOAD]);
escapes('email error', 'auth/email-error', ['error' => PAYLOAD]);

echo "e()\n";

ok('escapes both kinds of quote', e('\'"') === '&#039;&quot;');
ok('accepts null', e(null) === '');
ok('keeps the rest of a string with invalid UTF-8', strpos(e("a\xffb<"), '&lt;') !== false);

echo "inline scripts\n";

// A value escaped for HTML is not safe inside a script in an attribute, where
// the browser undoes the escaping before running it. Confirmation messages go
// in data-confirm instead, which script.js reads as text.
$handlers = [];
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../views')) as $file) {
  if($file->isFile() && preg_match('/\son[a-z]+\s*=/i', file_get_contents($file->getPathname())))
    $handlers[] = $file->getFilename();
}
ok('no template has an inline event handler', $handlers === [], implode(', ', $handlers));

// The Content-Security-Policy only runs an inline script that carries the
// nonce, so one without it would silently stop working
$bare = [];
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../views')) as $file) {
  if($file->isFile() && preg_match('/<script(?![^>]*\b(src|nonce)=)[^>]*>/i', file_get_contents($file->getPathname())))
    $bare[] = $file->getFilename();
}
ok('every inline script carries the nonce', $bare === [], implode(', ', $bare));

echo "security headers\n";

$response = security_headers(new Laminas\Diactoros\Response\HtmlResponse('x'));
$csp = $response->getHeaderLine('Content-Security-Policy');
ok('the policy names this request\'s nonce', strpos($csp, "'nonce-".csp_nonce()."'") !== false);
ok('and does not allow inline scripts otherwise', !preg_match("/script-src[^;]*'unsafe-(inline|eval)'/", $csp));
ok('the nonce is the same throughout a request', csp_nonce() === csp_nonce());
ok('no framing', strpos($csp, "frame-ancestors 'none'") !== false && $response->getHeaderLine('X-Frame-Options') === 'DENY');
ok('no content sniffing', $response->getHeaderLine('X-Content-Type-Options') === 'nosniff');

printf("\n%d passed, %d failed\n", $passed, $failed);
exit($failed ? 1 : 0);
