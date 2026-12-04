<?php
namespace App\SSH;

/**
 * The keys a website says are its own: the file its rel="ssh-key" link
 * points to. Each line can be a public key in the form of an authorized_keys
 * or .pub file, options and comment included, or a SHA256: fingerprint, so a
 * plain id_ed25519.pub, an authorized_keys file and https://github.com/USER.keys
 * all work as they are.
 *
 * Most authorized_keys options say what a login shell may do and mean nothing
 * here, so they are ignored. A few change who may use the key or what it is,
 * and those cannot be honored here, so a line carrying one is left out
 * rather than read as a plain key. See RESTRICTING_OPTIONS.
 */
class KeyList {

  const MAX_LINES = 1000;

  // authorized_keys options that make a line something other than "this key
  // may sign in":
  //
  // - cert-authority: the key is a certificate authority, to be trusted for
  //   the certificates it signs and not as a key in its own right
  // - from=: only from the listed addresses
  // - expiry-time=: only until a date
  // - verify-required: only with a security key that checked a PIN
  //
  // Matched anywhere in the options, including inside another option's quoted
  // value. That can only leave out a key that would have been fine.
  const RESTRICTING_OPTIONS = '/(?:^|[\s,"])(?:cert-authority|verify-required|from=|expiry-time=)/i';

  /** @var string[] key blobs */
  public array $keys = [];

  /** @var string[] SHA256: fingerprints, unpadded */
  public array $fingerprints = [];

  private function __construct() {}

  public static function parse(string $text): self {
    $list = new self();
    $restricted = 0;
    $lines = preg_split('/\r\n|\r|\n/', $text);

    if(count($lines) > self::MAX_LINES)
      throw new SSHException('The SSH key file has more than '.self::MAX_LINES.' lines');

    foreach($lines as $line) {
      $line = trim($line);
      if($line === '' || $line[0] === '#')
        continue;

      // A key: its type and then its base64 blob, wherever they are in the
      // line, so that authorized_keys options in front and a comment after
      // are both allowed. The blob has to begin with the type it is listed
      // under, which rules out anything that only looks like a key.
      if(preg_match_all('~(?:^|\s)((?:ssh|ecdsa|sk)-[A-Za-z0-9@.\-]+)\s+([A-Za-z0-9+/]+={0,2})(?=\s|$)~', $line, $matches, PREG_SET_ORDER)) {
        foreach($matches as $m) {
          $blob = base64_decode($m[2], true);
          if($blob !== false && strlen($blob) > 4 && substr($blob, 4, unpack('N', $blob)[1]) === $m[1]) {
            // Whatever comes before the key on its line is its options
            $options = substr($line, 0, strpos($line, $m[1].' '));
            if(preg_match(self::RESTRICTING_OPTIONS, $options))
              $restricted++;
            else
              $list->keys[] = $blob;
            continue 2;
          }
        }
      }

      // A fingerprint, alone or as ssh-keygen -l prints it
      if(preg_match('~(?:^|\s)SHA256:([A-Za-z0-9+/]{43})=?(?=\s|$)~', $line, $m)) {
        $list->fingerprints[] = 'SHA256:'.$m[1];
      }
    }

    if(!$list->keys && !$list->fingerprints && $restricted)
      throw new SSHException('Every key in the file has an option that limits where or when it may be used (from=, expiry-time=, verify-required or cert-authority), which can\'t be checked here. List the key without those options.');

    if(!$list->keys && !$list->fingerprints)
      throw new SSHException('No SSH public keys or SHA256 fingerprints were found in the file');

    return $list;
  }

  public function contains(PublicKey $key): bool {
    foreach($this->keys as $blob)
      if(hash_equals($blob, $key->blob))
        return true;

    return in_array($key->fingerprint(), $this->fingerprints, true);
  }

}
