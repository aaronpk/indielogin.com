<?php
// Checks on the URLs and requests that applications send.
//
// Run with: php tests/validation.php

require __DIR__.'/../vendor/autoload.php';

use Laminas\Diactoros\ServerRequest;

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

echo "strict_url accepts\n";

foreach([
  'https://example.com/',
  'https://example.com',
  'http://localhost:8080/redirect',
  'https://sub.example.com/a/b?c=d&e=f#g',
  'https://example.com/path%20with%20spaces',
  'https://xn--bcher-kva.example/',
  'https://example.com/~user/(app)/callback;v=1',
] as $url) {
  ok($url, strict_url($url) === true);
}

echo "strict_url rejects\n";

foreach([
  'a backslash before the @, which a browser reads as a path' => 'https://evil.example\\@example.com/',
  'the same the other way round' => 'https://example.com\\@evil.example/',
  'a backslash in the path' => 'https://example.com/a\\b',
  'a username' => 'https://user@example.com/',
  'a username and password' => 'https://user:pass@example.com/',
  'an @ after the port' => 'https://example.com:443@evil.example/',
  'markup in the path' => 'https://example.com/"><script>',
  'a single quote is fine, a double quote is not' => 'https://example.com/"',
  'a space' => 'https://example.com/a b',
  'a tab' => "https://example.com/\ta",
  'a newline at the end' => "https://example.com/\n",
  'a control character' => "https://example.com/\x00",
  'a non-ASCII host' => 'https://bücher.example/',
  'javascript:' => 'javascript:alert(1)',
  'javascript: with slashes' => 'javascript://example.com/%0aalert(1)',
  'another scheme' => 'ftp://example.com/',
  'no host' => 'https:///path',
  'an empty string' => '',
  'an array' => ['https://example.com/'],
  'null' => null,
] as $label => $url) {
  ok($label, strict_url($url) === false);
}

echo "same_origin\n";

ok('same URL', same_origin('https://example.com/a', 'https://example.com/b'));
ok('default port spelled out', same_origin('https://example.com:443/', 'https://example.com/'));
ok('case of the host', same_origin('https://EXAMPLE.com/', 'https://example.com/'));
ok('different scheme', !same_origin('http://example.com/', 'https://example.com/'));
ok('different port', !same_origin('https://example.com:8443/', 'https://example.com/'));
ok('different host', !same_origin('https://a.example.com/', 'https://example.com/'));
ok('not a URL', !same_origin('example', 'example'));

echo "same_origin_request\n";

putenv('BASE_URL=https://login.example/');

function request(array $headers): ServerRequest {
  return new ServerRequest([], [], '/fedcm/start', 'POST', 'php://memory', $headers);
}

ok('Sec-Fetch-Site: same-origin', same_origin_request(request(['Sec-Fetch-Site' => 'same-origin'])));
ok('Sec-Fetch-Site: cross-site', !same_origin_request(request(['Sec-Fetch-Site' => 'cross-site'])));
ok('Sec-Fetch-Site: same-site', !same_origin_request(request(['Sec-Fetch-Site' => 'same-site'])));
ok('Sec-Fetch-Site: none', !same_origin_request(request(['Sec-Fetch-Site' => 'none'])));
ok('Sec-Fetch-Site wins over a matching Origin', !same_origin_request(request(['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://login.example'])));
ok('our Origin alone', same_origin_request(request(['Origin' => 'https://login.example'])));
ok('another Origin', !same_origin_request(request(['Origin' => 'https://evil.example'])));
ok('Origin: null', !same_origin_request(request(['Origin' => 'null'])));
ok('neither header', !same_origin_request(request([])));

printf("\n%d passed, %d failed\n", $passed, $failed);
exit($failed ? 1 : 0);
