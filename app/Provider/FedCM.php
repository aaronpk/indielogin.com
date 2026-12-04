<?php
namespace App\Provider;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\Response;

use Config;

trait FedCM {

  public function fedcm_start(ServerRequestInterface $request): ResponseInterface {
    // Only the sign-in page calls this. Without the check, any other site
    // could use a visitor's browser to replace the sign-in they are part way
    // through with one of its own.
    if(!same_origin_request($request))
      return $this->_fedcmError('forbidden', 403);

    session_start();

    $params = (array)$request->getParsedBody();

    // The same rules as a request to /authorize, since what is stored here is
    // where the person is sent once they have signed in
    [$login_request, $errors] = $this->_validateLoginRequest($params);

    if(count($errors)) {
      make_logger('dev')->info('Bad FedCM request', ['errors' => $errors, 'params' => $params]);
      return $this->_fedcmError('invalid_request');
    }

    // A verifier of its own, apart from the one the other providers keep in
    // the session, so that starting here does not disturb a sign-in already
    // under way with one of them
    $code_verifier = $_SESSION['fedcm.code_verifier'] = bin2hex(random_bytes(28));
    $code_challenge = pkce_code_challenge($code_verifier);

    $_SESSION['login_request'] = $login_request;

    return new JsonResponse([
      'code_challenge' => $code_challenge,
      'client_id' => getenv('BASE_URL').'id',
    ]);
  }

  public function fedcm_login(ServerRequestInterface $request): ResponseInterface {
    if(!same_origin_request($request))
      return $this->_fedcmError('forbidden', 403);

    session_start();

    $userlog = make_logger('user');

    $http = http_client();
    $params = (array)$request->getParsedBody();

    // The verifier is spent on this one attempt whether or not it succeeds
    $code_verifier = $_SESSION['fedcm.code_verifier'] ?? null;
    unset($_SESSION['fedcm.code_verifier']);

    if(!$code_verifier || !isset($_SESSION['login_request']))
      return $this->_fedcmError('session_expired');

    if(!is_string($params['code'] ?? null) || !is_string($params['metadata_endpoint'] ?? null)
      || !\p3k\url\is_url($params['metadata_endpoint']))
      return $this->_fedcmError('invalid_request');

    // The verifier is about to be sent to whatever this document names, so on
    // a live site it has to be reached over https
    if(parse_url((string)getenv('BASE_URL'), PHP_URL_SCHEME) === 'https'
      && strtolower((string)parse_url($params['metadata_endpoint'], PHP_URL_SCHEME)) !== 'https')
      return $this->_fedcmError('invalid_request');

    // Fetch the IndieAuth metadata
    $res = $http->get($params['metadata_endpoint']);
    $metadata = json_decode($res['body'], true);

    if(!is_array($metadata) || !is_string($metadata['token_endpoint'] ?? null)
      || !\p3k\url\is_url($metadata['token_endpoint'])) {
      return (new JsonResponse([
              'error' => 'invalid_indieauth_response',
            ]))->withStatus(400);      
    }

    $res = $http->post($metadata['token_endpoint'], [
      'grant_type' => 'authorization_code',
      'client_id' => getenv('BASE_URL').'id',
      'code' => $params['code'],
      'code_verifier' => $code_verifier,
    ]);
    $userinfo = json_decode($res['body'], true);
    
    if(!is_array($userinfo) || !is_string($userinfo['me'] ?? null)) {
      $userlog->warning('IndieAuth code exchange failed', ['metadata_endpoint' => $params['metadata_endpoint']]);
      return (new JsonResponse([
              'error' => 'invalid_indieauth_response',
            ]))->withStatus(400);      
    }

    // Canonicalize before comparing or storing, so an internationalized
    // domain ends up in the same form here as everywhere else
    $userinfo['me'] = normalize_me_url($userinfo['me']);

    if($userinfo['me'] === false) {
      $userlog->warning('IndieAuth code exchange returned an unusable profile URL', ['metadata_endpoint' => $params['metadata_endpoint']]);
      return (new JsonResponse([
              'error' => 'invalid_indieauth_response',
            ]))->withStatus(400);
    }

    $verified = false;

    // If 'me' is on the same origin as the metadata endpoint, we're done. The
    // scheme and port count as well as the hostname: something listening on
    // another port of a host does not speak for the website on it.
    if(same_origin($userinfo['me'], $params['metadata_endpoint'])) {
      $userlog->info('FedCM verified with matching origin');
      $verified = true;
    }
    
    // Fetch the user's profile URL and confirm that this metadata endpoint is linked to from their HTTP headers
    if(!$verified) {
      $res = $http->get($userinfo['me']);
  
      if(isset($res['rels']['indieauth-metadata']) && in_array($params['metadata_endpoint'], $res['rels']['indieauth-metadata'])) {
        $userlog->info('FedCM verified by finding metadata endpoint in HTTP headers');
        $verified = true;
      }
    }
    
    // Fetch the user's profile URL and confirm that this metadata endpoint is linked to from their web page
    if(!$verified) {
      $mf2 = \mf2\Parse($res['body'], $res['url']);
      if(isset($mf2['rels']) && isset($mf2['rels']['indieauth-metadata'])) {
        if(in_array($params['metadata_endpoint'], $mf2['rels']['indieauth-metadata'])) {
          $userlog->info('FedCM verified by finding metadata endpoint in HTML rels');
          $verified = true;
        }
      }
    }
    
    if(!$verified) {
      $userlog->warning('IndieAuth verification failed', ['me' => $userinfo['me'], 'metadata_endpoint' => $params['metadata_endpoint']]);
      return (new JsonResponse([
              'error' => 'verification_failed',
            ]))->withStatus(400);      
    }
    
    $_SESSION['expected_me'] = $userinfo['me'];
    
    return $this->_finishAuthenticateJSON();
  }

  private function _fedcmError($error, $status=400): ResponseInterface {
    return (new JsonResponse(['error' => $error]))->withStatus($status);
  }
  
}
