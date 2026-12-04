<?php
namespace App;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response;

use Config;
use ORM;
use ATProto;

class Authenticate {

  use Provider\GitHub;
  use Provider\GitLab;
  use Provider\Codeberg;
  use Provider\IndieAuth;
  use Provider\FedCM;
  use Provider\Email;
  use Provider\PGP;
  use Provider\SSH;
  use Provider\ATProtoProvider;

  public function start(ServerRequestInterface $request): ResponseInterface {
    session_start();

    $devlog = make_logger('dev');
    $userlog = make_logger('user');

    $params = $request->getQueryParams();

    unset($_SESSION['github_expected_user']);
    unset($_SESSION['gitlab_expected_user']);
    unset($_SESSION['codeberg_expected_user']);
    unset($_SESSION['expected_me']);
    unset($_SESSION['me_entered']);
    unset($_SESSION['pgp_challenge']);
    unset($_SESSION['ssh_challenge']);
    unset($_SESSION['email_challenge']);

    [$login_request, $errors] = $this->_validateLoginRequest($params);

    $client_id = $login_request['client_id'];
    $redirect_uri = $login_request['redirect_uri'];
    $state = $login_request['state'];
    $code_challenge = $login_request['code_challenge'];

    if(count($errors)) {
      $devlog->info('Bad auth request', ['errors' => $errors, 'params' => $params]);

      return new HtmlResponse(view('auth/dev-error', [
        'title' => getenv('APP_NAME').' Error',
        'errors' => $errors
      ]));
    }

    if(!isset($params['me'])) {
      if(isset($params['action']) && $params['action'] == 'logout')
        unset($_SESSION['me']);

      if(isset($params['prompt']) && $params['prompt'] == 'login')
        unset($_SESSION['me']);

      if(isset($_SESSION['me']))
        $_SESSION['expected_me'] = $_SESSION['me'];

      // If the developer isn't expecting a particular user, use the session user if present
      return new HtmlResponse(view('auth/login-form', [
        'title' => 'Sign In using '.getenv('APP_NAME'),
        'me' => $_SESSION['me'] ?? '',
        'client_id' => $client_id,
        'redirect_uri' => $redirect_uri,
        'state' => $state,
        'code_challenge' => $code_challenge,
      ]));
    } else {

      // Verify the "me" parameter is a URL. Normalize it first, so that the
      // check sees the same canonical, A-label form we are about to fetch:
      // is_url() only recognizes an ASCII host, so an internationalized
      // domain has to be converted before it gets here.
      $me = normalize_me_url($params['me']);

      if($me === false || !\p3k\url\is_url($me)) {
        $userlog->info('Invalid "me" entered', ['me' => $params['me']]);
        return $this->_userError('You entered something that doesn\'t look like a URL. Please go back and try again.');
      }

      // Keep what was actually typed for the record
      $_SESSION['me_entered'] = $params['me'];

      // Fetch the user's home page now
      $profile = fetch_profile($me);

      // If the user-entered 'me' is the same as the one in the session, skip authentication and show a prompt
      // But don't show this prompt to people who have an authorization endpoint or if prompt=login
      if($profile['code'] == 200
        && empty($profile['rels']['authorization_endpoint'])
        && (($_GET['prompt'] ?? false) != 'login')
        && isset($_SESSION['me']) && $_SESSION['me'] == $profile['final_url']) {

        $switch_account = '/authorize?'.http_build_query([
          'action' => 'logout',
          'client_id' => $client_id,
          'redirect_uri' => $redirect_uri,
          'state' => $state,
          'code_challenge' => $code_challenge,
        ]);

        $code = random_string();
        $login_request['provider'] = 'session';
        redis()->setex('indielogin:select:'.$code, 120, json_encode($login_request));
        $_SESSION['expected_me'] = $_SESSION['me'];
        $_SESSION['me_entered'] = $_SESSION['me'];

        return new HtmlResponse(view('auth/prompt', [
          'title' => 'Sign In using '.getenv('APP_NAME'),
          'me' => $_SESSION['expected_me'] ?? '',
          'code' => $code,
          'client_id' => $client_id,
          'redirect_uri' => $redirect_uri,
          'state' => $state,
          'code_challenge' => $code_challenge,
          'switch_account' => $switch_account
        ]));
      }

      // Otherwise, drop the session 'me' and make the user authenticate again
      unset($_SESSION['me']);



      $errors = [];

      // Show an error to the user if there was a problem
      if($profile['code'] != 200) {
        $userlog->warning('Problem connecting to website', ['me' => $me, 'exception' => $profile['exception']]);

        return $this->_userError('There was a problem connecting to your website', [
          'me' => $me,
          'error_description' => $profile['exception'],
        ]);
      }

      // Store the canonical URL of the user
      $_SESSION['expected_me'] = $profile['final_url'];
      $login_request['me'] = $profile['final_url'];

      $rels = $profile['rels'];

      // The replacement for indieauth.com asks this service to prove that a
      // visitor owns a site that still names indieauth.com as its server. For
      // that one client, the endpoint is ignored and the site's rel=me links
      // are used, as they would be for a site with no endpoint at all.
      $prove_by_rel_me = replacement_client_id() !== null
        && $client_id === replacement_client_id()
        && count($rels['authorization_endpoint'])
        && is_indieauth_com_url($rels['authorization_endpoint'][0]);

      if($prove_by_rel_me) {
        $userlog->info('Proving ownership by rel=me for the replacement service', ['me' => $me, 'authorization_endpoint' => $rels['authorization_endpoint'][0]]);
      }

      // If there is an IndieAuth authorization_endpoint, redirect there now
      if(count($rels['authorization_endpoint']) && !$prove_by_rel_me) {
        $authorization_endpoint = $rels['authorization_endpoint'][0];

        // Check that it's a full URL and was not a relative URL.
        if(!\p3k\url\is_url($authorization_endpoint)) {
          $userlog->warning('Authorization endpoint does not look like a URL', ['me' => $me, 'authorization_endpoint' => $authorization_endpoint]);
          return $this->_userError('We found an authorization_endpoint but it does not look like a URL');
        }

        $login_request['authorization_endpoint'] = $authorization_endpoint;

        if(!empty($rels['token_endpoint'])) {
          $userlog->info('Found a token endpoint');
          $token_endpoint = $rels['token_endpoint'][0];

          if(!\p3k\url\is_url($token_endpoint)) {
            $userlog->warning('Token endpoint does not look like a URL', ['me' => $me, 'token_endpoint' => $token_endpoint]);
            return $this->_userError('We found a token_endpoint but it does not look like a URL');
          }

          $login_request['token_endpoint'] = $token_endpoint;
        }

        if(!empty($rels['indieauth-metadata'])) {
          $indieauth_method = 'indieauth-metadata';
          $login_request['indieauth_issuer'] = $profile['indieauth-issuer'];
        } elseif(!empty($rels['token_endpoint'])) {
          $indieauth_method = 'token-endpoint';
        } else {
          $indieauth_method = 'authorization-endpoint';
        }

        $details = [
          'provider' => 'indieauth',
          'indieauth_method' => $indieauth_method,
        ];

        // Everyone this service still delegates to indieauth.com is, by
        // definition, someone whose own site names it as their authorization
        // server — the audience that has to move before it shuts down. This is
        // the only place they can be told while they are actually doing it.
        if(indieauth_com_notice_enabled() && is_indieauth_com_url($authorization_endpoint)) {
          return $this->_showIndieAuthComNotice($login_request, $details);
        }

        return $this->_startAuthenticate($login_request, $details);
      }

      // If there are any rel=authn values defined, *only* search those for supported providers.
      // The user has said to only trust these specific providers, so don't fall back to rel=me
      if(count($rels['authn'])) {
        // Find which of the rels are supported providers
        $supported = $this->_getSupportedProviders($rels, 'authn');

        // If there are none, then error out now since the user explicitly said not to trust rel=mes
        if(count($supported) == 0) {
          $userlog->warning('No supported rel=authn URLs', ['me' => $me, 'relauthn' => $rels['authn']]);
          return $this->_userError('None of the rel=authn URLs found on your page were recognized as a supported provider', [
              'found' => $rels['authn']
            ]
          );
        }

        // If there is one rel=authn, redirect now
        if(count($supported) == 1) {
          return $this->_startAuthenticate($login_request, $supported[0]);
        }

        // If there is more than one rel=authn, show the chooser
        return $this->_showProviderChooser($login_request, $supported);
      }

      // Check for any rel=me or rel=atproto, or a key to sign with. A site
      // that publishes only a rel=pgpkey or rel=ssh-key link, and no rel=me
      // at all, can still sign in with that key.
      if(count($rels['me']) || count($rels['pgpkey']) || count($rels['ssh-key']) || $rels['atproto_did']) {
        $supported = $this->_getSupportedProviders($rels, 'me');

        // If there are no supported rel=me, then show an error
        if(count($supported) == 0) {
          $userlog->warning('No supported rel=me URLs', ['me' => $me, 'relme' => $rels['me']]);
          return $this->_userError('None of the rel=me URLs found on your page were recognized as a supported provider', [
              'found' => $rels['me']
            ]
          );
        }

        // If there is one rel=me, redirect now
        if(count($supported) == 1) {
          return $this->_startAuthenticate($login_request, $supported[0]);
        }

        // If there is more than one rel=me, show the chooser
        return $this->_showProviderChooser($login_request, $supported);
      }

      // Show an error
      $userlog->warning('No rel=me URLs found', ['me' => $me]);
      return $this->_userError('We couldn\'t find any way to authenticate you using your website.');
    }
  }

  public function select(ServerRequestInterface $request): ResponseInterface {
    session_start();

    $userlog = make_logger('user');

    $params = $request->getQueryParams();

    if(!isset($params['code'])) {
      $userlog->info('No code was present in the select request');
      die('bad request');
    }

    $details = redis()->get('indielogin:select:'.$params['code']);
    if(!$details) {
      $userlog->warning('Select code expired');
      return $this->_userError('The session timed out. Please go back and try again.');
    }

    $details = json_decode($details, true);

    return $this->_startAuthenticate($details['login_request'], $details['provider']);
  }

  public function post_select(ServerRequestInterface $request): ResponseInterface {
    session_start();

    $userlog = make_logger('user');

    $params = $request->getParsedBody();

    if(!isset($params['code'])) {
      $userlog->info('No code was present in the select request');
      die('bad request');
    }

    $details = redis()->get('indielogin:select:'.$params['code']);

    if(!$details) {
      $userlog->warning('Select code expired');
      return $this->_userError('The session timed out. Please go back and try again.');
    }

    $details = json_decode($details, true);
    $_SESSION['login_request'] = $details;

    return $this->_finishAuthenticate();
  }

  public function verify(ServerRequestInterface $request): ResponseInterface {
    $params = $request->getParsedBody();

    $devlog = make_logger('dev');
    $userlog = make_logger('user');

    $errors = [];

    if(!isset($params['code'])) {
      $errors[] = 'Request is missing the "code" parameter';
    }

    if(!isset($params['client_id'])) {
      $errors[] = 'Request is missing the "client_id" parameter';
    }

    if(!isset($params['redirect_uri'])) {
      $errors[] = 'Request is missing the "redirect_uri" parameter';
    }

    if(count($errors)) {
      $devlog->info('verify request is missing one or more parameters', ['errors' => $errors, 'params' => $params]);
      return (new JsonResponse([
              'error' => 'invalid_request',
              'details' => $errors,
            ]))->withStatus(400);
    }

    $login = redis()->get('indielogin:code:'.$params['code']);

    if(!$login) {
      $devlog->info('authorization code expired', ['params' => $params]);
      return (new JsonResponse([
              'error' => 'invalid_request',
              'error_description' => 'The authorization code expired',
            ]))->withStatus(400);
    }

    $login = json_decode($login, true);

    // Verify client_id and redirect_uri match
    if($params['client_id'] != $login['client_id']) {
      $devlog->info('client_id mismatch', ['params' => $params, 'login' => $login]);
      return (new JsonResponse([
              'error' => 'invalid_grant',
              'error_description' => 'The client_id in the request did not match the client_id the code was issued to',
            ]))->withStatus(400);
    }

    if($params['redirect_uri'] != $login['redirect_uri']) {
      $devlog->info('redirect_uri mismatch', ['params' => $params, 'login' => $login]);
      return (new JsonResponse([
              'error' => 'invalid_grant',
              'error_description' => 'The redirect_uri in the request did not match the redirect_uri the code was issued to',
            ]))->withStatus(400);
    }

    // If a code_challenge was present in the authorization request, ensure the token request has a code verifier
    if($login['code_challenge'] && empty($params['code_verifier'])) {
      $devlog->info('missing code_verifier', ['params' => $params, 'login' => $login]);
      return (new JsonResponse([
              'error' => 'invalid_grant',
              'error_description' => 'The code_verifier is required because the authorization request contained a code_challenge',
            ]))->withStatus(400);
    }

    // If a code_challenge was *not* present in the authorization request, ensure the token request does not contain a code_verifier
    if($login['code_challenge'] == null && !empty($params['code_verifier'])) {
      $devlog->info('unexpected code_verifier', ['params' => $params, 'login' => $login]);
      return (new JsonResponse([
              'error' => 'invalid_grant',
              'error_description' => 'The authorization request did not contain a code_challenge, but the token request contained a code_verifier',
            ]))->withStatus(400);
    }

    // Verify the code_challenge matches the code_verifier
    if($login['code_challenge']) {
      $request_code_challenge = pkce_code_challenge($params['code_verifier']);
      if($login['code_challenge'] != $request_code_challenge) {
        $devlog->info('invalid code_verifier', ['params' => $params, 'login' => $login]);
        return (new JsonResponse([
                'error' => 'invalid_grant',
                'error_description' => 'The code_verifier in the token request did not match the code_challenge in the authorization request. You can use https://example-app.com/pkce to test your code verifier generation.',
              ]))->withStatus(400);
      }
    }

    $userlog->info('Completed login for user', ['me' => $login['me'], 'details' => $login]);

    redis()->del('indielogin:code:'.$params['code']);

    $log = ORM::for_table('logins')->where('code', $params['code'])->find_one();
    $log->complete = 1;
    $log->date_complete = date('Y-m-d H:i:s');
    $log->code = '';
    $log->save();

    $client = ORM::for_table('clients')->where('client_id', $login['client_id'])->find_one();
    if($client) {
      $client->date_last_used = date('Y-m-d H:i:s');
      $client->save();
    }

    return new JsonResponse([
      'me' => $login['me']
    ]);
  }

  private function _showProviderChooser($login_request, $providers) {
    $choices = [];

    // Generate a temporary code for each provider
    foreach($providers as $provider) {
      $code = random_string();
      $details = [
        'login_request' => $login_request,
        'provider' => $provider,
      ];
      $choices[] = [
        'code' => $code,
        'provider' => $provider,
      ];
      redis()->setex('indielogin:select:'.$code, 120, json_encode($details));
    }

    // Show the select form
    return new HtmlResponse(view('auth/select', [
      'title' => 'Authenticate',
      'me' => $login_request['me'],
      'client_id' => $login_request['client_id'],
      'redirect_uri' => $login_request['redirect_uri'],
      'choices' => $choices,
    ]));
  }

  private function _showIndieAuthComNotice($login_request, $details) {
    $code = random_string();

    redis()->setex('indielogin:moving:'.$code, 300, json_encode([
      'login_request' => $login_request,
      'details' => $details,
    ]));

    return new HtmlResponse(view('auth/indieauth-com-moving', [
      'title' => 'Signing in through indieauth.com',
      'me' => $login_request['me'],
      'client_id' => $login_request['client_id'],
      'redirect_uri' => $login_request['redirect_uri'],
      'code' => $code,
      'replacement' => replacement_service(),
    ]));
  }

  public function post_continue(ServerRequestInterface $request): ResponseInterface {
    session_start();

    $params = $request->getParsedBody();

    if(!isset($params['code'])) {
      die('bad request');
    }

    $stored = redis()->get('indielogin:moving:'.$params['code']);

    if(!$stored) {
      make_logger('user')->warning('Notice continue code expired');
      return $this->_userError('The session timed out. Please go back and try again.');
    }

    $stored = json_decode($stored, true);

    return $this->_startAuthenticate($stored['login_request'], $stored['details']);
  }

  // Check the parameters an application starts a sign-in with. Everything that
  // begins a sign-in goes through here, so that there is one set of rules for
  // which client may ask and where the person may be sent afterwards.
  //
  // Returns the login request and a list of what is wrong with it. The request
  // is only fit to be stored or acted on when that list is empty.
  private function _validateLoginRequest(array $params): array {
    // Check that the application provided all the necessary parameters

    $errors = [];

    $client_id = false;
    $redirect_uri = false;
    $state = false;

    if(!isset($params['client_id'])) {
      $errors[] = 'The request is missing the client_id parameter';
    } else if(!is_string($params['client_id']) || !\p3k\url\is_url($params['client_id'])) {
      $errors[] = 'The client_id parameter provided is not a URL';
    } else if(strpos($params['client_id'], '.') === false && parse_url($params['client_id'],PHP_URL_HOST) != 'localhost') {
      $errors[] = 'The client_id parameter must be a full URL';
    } else {
      $client_id = $params['client_id'];
    }

    $client = false;
    if($client_id) {
      $client = ORM::for_table('clients')->where('client_id', $client_id)->find_one();
      if(!$client) {
        $errors[] = 'This client_id is not registered ('.htmlspecialchars($client_id).')'
          .(client_registration_enabled()
            ? '. The developer can register it at '.getenv('BASE_URL').'developers'
            : '');
      } elseif(!$client->active) {
        $errors[] = 'This client_id has been deactivated ('.htmlspecialchars($client_id).')';
      }
    }

    if(!isset($params['redirect_uri'])) {
      $errors[] = 'The request is missing the redirect_uri parameter';
    } else if(!is_string($params['redirect_uri']) || !\p3k\url\is_url($params['redirect_uri'])) {
      $errors[] = 'The redirect_uri parameter provided is not a complete URL';
    } else {
      $redirect_uri = $params['redirect_uri'];

      // check that the redirect uri is on the same domain as the client id,
      // or that the redirect uri is a subdomain of the client id
      if($client_id) {
        $client_host = parse_url($client_id, PHP_URL_HOST);
        $redirect_host = parse_url($redirect_uri, PHP_URL_HOST);
        // TODO: need to somehow prevent TLDs like .co.uk from being used as a client_id
        // The second test has to be a suffix match, not a substring match:
        // client_id example.com would otherwise accept a redirect_uri on
        // foo.example.com.evil.net, because that host contains ".example.com"
        if(
          ($client_host != $redirect_host)
          &&
          !str_ends_with($redirect_host, '.'.$client_host)
        ) {
          if($client) {
            // If the client_id and redirect_uri have a different domain, ensure it's registered
            $registered = ORM::for_table('redirect_uris')
              ->where('client_id', $client->id)
              ->where('redirect_uri', $redirect_uri)
              ->find_one();
          } else {
            $registered = false;
          }
          if(!$registered) {
            $errors[] = 'The client_id and redirect_uri must be on the same domain';
          }
        }
      }
    }

    // The state is the application's own and is handed back to it untouched,
    // so nothing is assumed about what is in it beyond being one string of a
    // sensible length. It is escaped wherever it is put into a page.
    if(!isset($params['state'])) {
      $errors[] = 'The request is missing the state parameter';
    } else if(!is_string($params['state']) || strlen($params['state']) > 2048) {
      $errors[] = 'The state parameter must be a single string of at most 2048 bytes';
    } else {
      $state = $params['state'];
    }

    $code_challenge = null;
    if(!empty($params['code_challenge']) && !is_string($params['code_challenge'])) {
      $errors[] = 'The PKCE code challenge value is not correct. Check that you are sending a sha256 url-encoded hash.';
    } else if(!empty($params['code_challenge'])) {
      // Check that the code challenge looks like a S256 hash to early detect common mistakes
      if(!preg_match('/^[a-zA-Z0-9_-]{43}$/D', $params['code_challenge'])) {
        $errors[] = 'The PKCE code challenge value is not correct. Check that you are sending a sha256 url-encoded hash.';
      }

      $code_challenge = $params['code_challenge'];
    }

    if(isset($params['code_challenge_method']) && $params['code_challenge_method'] != 'S256') {
      $errors[] = 'Unsupported code_challenge_method';
    }

    if($client && $client->pkce_required && empty($params['code_challenge'])) {
      $errors[] = 'PKCE code_challenge is required';
    }

    $login_request = [
      'client_id' => $client_id,
      'redirect_uri' => $redirect_uri,
      'state' => $state,
      'code_challenge' => $code_challenge,
    ];

    return [$login_request, $errors];
  }

  private function _startAuthenticate($login_request, $details) {
    $_SESSION['login_request'] = $login_request;
    $_SESSION['login_request']['provider'] = $details['provider'];

    $method = '_start_'.$details['provider'];
    return $this->{$method}($login_request, $details);
  }

  private function _finishAuthenticate() {
    $redirect = $this->_processFinishedAuthentication();
    return $this->_sendFinishRedirect($redirect);
  }

  private function _finishAuthenticateJSON() {
    $redirect = $this->_processFinishedAuthentication();
    return new JsonResponse([
      'redirect' => $redirect
    ]);
  }

  private function _processFinishedAuthentication() {
    if(!isset($_SESSION['login_request'])) {
      return '/';
    }

    // Generate a temporary authorization code to store the user details
    $code = random_string();

    $params = [
      'code' => $code,
      'state' => $_SESSION['login_request']['state'] ?? null,
      'iss' => getenv('BASE_URL'),
    ];

    $redirect = \p3k\url\add_query_params_to_url($_SESSION['login_request']['redirect_uri'], $params);

    $_SESSION['login_request']['me'] = $_SESSION['expected_me'];

    redis()->setex('indielogin:code:'.$code, 60, json_encode($_SESSION['login_request']));

    // The session is about to remember who this is, and that is enough to
    // sign in to other applications as them without authenticating again.
    // Give it a new ID first, so that anyone who knew the old one, by having
    // planted it in this browser, is left holding a session that is gone.
    if(session_status() === PHP_SESSION_ACTIVE)
      session_regenerate_id(true);

    $_SESSION['me'] = $_SESSION['expected_me'];
    unset($_SESSION['expected_me']);

    $login = ORM::for_table('logins')->create();
    $login->date = date('Y-m-d H:i:s');
    $login->client_id = $_SESSION['login_request']['client_id'];
    $login->redirect_uri = $_SESSION['login_request']['redirect_uri'];
    $login->me_resolved = $_SESSION['me'];
    $login->me_entered = $_SESSION['me_entered'];
    $login->authn_provider = $_SESSION['login_request']['provider'] ?? '';
    $login->authn_profile = $_SESSION['login_request']['profile'] ?? '';
    $login->code = $code;
    $login->save();

    unset($_SESSION['login_request']);
    
    return $redirect;
  }
  
  private function _sendFinishRedirect($redirect) {
    $response = new Response();
    return $response->withHeader('Location', $redirect)->withStatus(302);
  }

  // $error is plain text and is escaped when it is shown, so it is safe to
  // build it out of anything: a URL, an exception message, a provider's reply
  private function _userError($error, $opts=[]): ResponseInterface {
    return new HtmlResponse(view('auth/user-error', [
      'title' => 'Error',
      'error' => $error,
      'opts' => $opts
    ]));
  }

  // For the few messages that carry markup of their own. Everything put into
  // $html that did not come from this file has to go through e() first.
  private function _userErrorHtml($html, $opts=[]): ResponseInterface {
    return new HtmlResponse(view('auth/user-error', [
      'title' => 'Error',
      'error' => $html,
      'error_is_html' => true,
      'opts' => $opts
    ]));
  }

  private function _getSupportedProviders($rels, $mode='me') {
    $supported = [];

    foreach($rels[$mode] as $url) {
      if(getenv('GITHUB_CLIENT_ID') && preg_match('~^https?://(?:www\.)?github\.com/([a-zA-Z0-9](?:[a-zA-Z0-9]|-(?=[a-zA-Z0-9])){0,38})/?$~', $url, $match)) {
        $supported[] = [
          'provider' => 'github',
          'username' => $match[1],
          'display' => 'github.com/'.$match[1],
          'icon' => 'fa-brands fa-github',
        ];
      } elseif(getenv('GITLAB_CLIENT_ID') && preg_match('~^https?://(?:www\.)?gitlab\.com/([a-zA-Z0-9](?:[a-zA-Z0-9]|-(?=[a-zA-Z0-9])){0,38})/?$~', $url, $match)) {
        $supported[] = [
          'provider' => 'gitlab',
          'username' => $match[1],
          'display' => 'gitlab.com/'.$match[1],
          'icon' => 'fa-brands fa-gitlab',
        ];
      } elseif(getenv('CODEBERG_CLIENT_ID') && preg_match('~^https?://(?:www\.)?codeberg\.org/([a-zA-Z0-9](?:[a-zA-Z0-9]|-(?=[a-zA-Z0-9])){0,38})/?$~', $url, $match)) {
        $supported[] = [
          'provider' => 'codeberg',
          'username' => $match[1],
          'display' => 'codeberg.org/'.$match[1],
          'icon' => 'fa-solid fa-mountain',
        ];
      } elseif(getenv('MAILGUN_KEY') && preg_match('~^mailto:(.+\@.+?)(\?.*)?$~', $url, $match)) {
        $supported[] = [
          'provider' => 'email',
          'email' => $match[1],
          'display' => $match[1],
          'icon' => 'fa-solid fa-envelope',
        ];
      } elseif(in_array($url, $rels['atproto'])) {
        $handle = parse_url($url, PHP_URL_HOST);
        $did = ATProto::handle_to_did($handle);
        if($did) {
          $supported[] = [
            'provider' => 'atproto',
            'atproto' => ['did' => $did, 'handle' => $handle],
            'display' => $handle,
            'icon' => 'fa-brands fa-bluesky',
          ];
        }
      }
    }

    foreach($rels['pgpkey'] as $url) {
      if($mode == 'me' || ($mode == 'authn' && in_array($url, $rels['authn']))) {
        $supported[] = [
          'provider' => 'pgp',
          'key' => $url,
          'display' => $url,
          'icon' => 'fa-solid fa-key',
        ];
      }
    }

    foreach($rels['ssh-key'] as $url) {
      if($mode == 'me' || ($mode == 'authn' && in_array($url, $rels['authn']))) {
        $supported[] = [
          'provider' => 'ssh',
          'key' => $url,
          'display' => $url,
          'icon' => 'fa-solid fa-terminal',
        ];
      }
    }

    // This is when they enter a domain that directly points to an ATProto PDS in DNS
    if(!empty($rels['atproto_did'])) {
      $supported[] = [
        'provider' => 'atproto',
        'atproto' => $rels['atproto_did'],
        'display' => $rels['atproto_did']['handle'],
        'icon' => 'fa-brands fa-bluesky',
      ];
    }

    return $supported;
  }


}
