<?php
namespace App;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response;

use Config;
use ORM;

class Controller {

  public function index(ServerRequestInterface $request): ResponseInterface {
    return new HtmlResponse(view('index', [
      'title' => getenv('APP_NAME'),
    ]));
  }
  
  public function client_metadata(ServerRequestInterface $request): ResponseInterface {
    return new JsonResponse([
      'client_id' => getenv('BASE_URL').'id',
      'client_name' => getenv('APP_NAME'),
      'client_uri' => getenv('BASE_URL'),
      'logo_uri' => getenv('BASE_URL').'icons/apple-touch-icon.png',
      'redirect_uris' => [
        getenv('BASE_URL').'redirect/indieauth',
        getenv('BASE_URL').'redirect/atproto',
      ],

      # required by bluesky
      'grant_types' => ['authorization_code'],
      'scope' => 'atproto rpc:app.bsky.actor.getProfile?aud=did:web:api.bsky.app%23bsky_appview',
      'response_types' => ['code'],
      'token_endpoint_auth_method' => 'none',
      'dpop_bound_access_tokens' => true,
    ]);
  }

  public function demo_start(ServerRequestInterface $request): ResponseInterface {
    $query = $request->getQueryParams();

    $params = [
      'client_id' => getenv('BASE_URL'),
      'redirect_uri' => getenv('BASE_URL').'demo_redirect',
      'state' => generate_state('demo'),
      // A real S256 challenge. This used to send the verifier itself, which
      // only passed because the check on the challenge was a loose one.
      'code_challenge' => pkce_code_challenge(generate_pkce_code_verifier()),
      'code_challenge_method' => 'S256',
      'me' => $query['me'] ?? '',
    ];

    $authorize_url = '/authorize?'.http_build_query($params);

    return redirect_response($authorize_url, 302);
  }

  public function demo_redirect(ServerRequestInterface $request): ResponseInterface {
    $params = $request->getQueryParams();

    if(!isset($params['code'])) {
      $response = new Response();
      return $response->withHeader('Location', '/')->withStatus(302);
    }

    // We'll cheat and extract the user details directly instead of making a post request to ourselves here
    $login = redis()->get('indielogin:code:'.$params['code']);

    if(!$login) {
      $response = new Response();
      return $response->withHeader('Location', '/?error=code_expired')->withStatus(302);
    }

    $login = json_decode($login, true);

    // Only a code issued to the demo, to be sent back to this address
    if(($login['client_id'] ?? null) !== getenv('BASE_URL')
      || ($login['redirect_uri'] ?? null) !== getenv('BASE_URL').'demo_redirect') {
      $response = new Response();
      return $response->withHeader('Location', '/?error=code_expired')->withStatus(302);
    }

    $log = ORM::for_table('logins')->where('code', $params['code'])->find_one();

    if(!$log) {
      $response = new Response();
      return $response->withHeader('Location', '/?error=code_expired')->withStatus(302);
    }

    $log->complete = 1;
    $log->date_complete = date('Y-m-d H:i:s');
    $log->code = '';
    $log->save();

    return new HtmlResponse(view('demo', [
      'title' => getenv('APP_NAME'),
      'me' => $login['me'],
    ]));
  }

  // The setup docs, in sidebar order: slug => [title, sidebar group]. The
  // overview has no slug of its own and lives at /setup.
  const SETUP_PAGES = [
    'overview' => ['Overview', null],
    'indieauth' => ['IndieAuth', 'Your website'],
    'atproto' => ['Bluesky / ATProto', 'Your website'],
    'github' => ['GitHub', 'Link a profile'],
    'gitlab' => ['GitLab', 'Link a profile'],
    'codeberg' => ['Codeberg', 'Link a profile'],
    'email' => ['Email', 'Link a profile'],
    'ssh-key' => ['SSH key', 'Sign with a key'],
    'pgp' => ['PGP key', 'Sign with a key'],
    'advanced' => ['Advanced options', 'More'],
  ];

  public function setup_docs(ServerRequestInterface $request, array $args = []): ResponseInterface {
    $page = $args['page'] ?? 'overview';

    // /setup/overview would be the same page twice
    if(!isset(self::SETUP_PAGES[$page]) || ($page === 'overview' && isset($args['page']))) {
      return new HtmlResponse(view('http-error', [
        'title' => '404 Not Found',
        'status' => 404,
        'message' => 'Not Found',
      ]), 404);
    }

    $slugs = array_keys(self::SETUP_PAGES);
    $i = array_search($page, $slugs, true);

    return new HtmlResponse(view('docs/setup/'.$page, [
      'title' => $page === 'overview'
        ? 'How to Start Using '.getenv('APP_NAME')
        : self::SETUP_PAGES[$page][0].' · Setup · '.getenv('APP_NAME'),
      'page' => $page,
      'pages' => self::SETUP_PAGES,
      'previous' => $i > 0 ? $slugs[$i - 1] : null,
      'next' => $i < count($slugs) - 1 ? $slugs[$i + 1] : null,
    ]));
  }

  public function faq(ServerRequestInterface $request): ResponseInterface {
    return new HtmlResponse(view('docs/faq', [
      'title' => getenv('APP_NAME').' FAQ',
    ]));
  }

  /**
   * Sign-ins per month and by provider, for anyone. The figures come from
   * the same monthly counts as the admin activity page, but only these two
   * are shown here.
   */
  public function stats(ServerRequestInterface $request): ResponseInterface {
    $range = Activity::range($request->getQueryParams()['months'] ?? '');

    return new HtmlResponse(view('stats', array_merge(
      ['title' => getenv('APP_NAME').' Stats'],
      (new Activity)->report($range, false)
    )));
  }

  public function privacy(ServerRequestInterface $request): ResponseInterface {
    return new HtmlResponse(view('docs/privacy', [
      'title' => 'Privacy Policy',
    ]));
  }

}
