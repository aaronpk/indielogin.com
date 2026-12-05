IndieLogin
==========

IndieLogin enables users to sign in with their domain name by linking their domain name to existing authentication providers.

[Read more on the Wiki](https://indieweb.org/indielogin.com)


## Development

Needs PHP with the `intl` extension, which is what converts an
internationalized domain name to the punycode form everything else works in.

To run a local copy for development:

1. Copy `.env.example` to `.env` and fill out the details

2. Load `schema/schema.sql` into the database named in `.env`

3. Start a development webserver:

```sh
composer start
```

4. Open your web browser to `http://localhost:8080`


## Client registration

Applications have to have their `client_id` registered before they can sign
anyone in. Developers can do that themselves at `/developers` by signing in
with their own website.

To run an instance where only you can add applications, set
`CLIENT_REGISTRATION=false` in `.env`. The developer area then disappears and
client IDs have to be inserted into the `clients` table by hand. Set
`clients.active` to `0` to stop an application from signing anyone in.


## Admin

`ADMIN_USERS` in `.env` is a comma-separated list of profile URLs, such as
`ADMIN_USERS=https://aaronparecki.com/`. Sign in at `/developers` as one of
them and an Admin button appears there. Everyone else, signed in or not, gets
a 404 on every `/admin` path, so the section leaves no trace. Leave it empty
and nobody is an admin. The host is compared without regard to case, but the
scheme has to match, so an `http://` sign-in does not count for an `https://`
entry. The admin section uses the developer sign-in, so it is not available
when `CLIENT_REGISTRATION=false`.

Signing in to the developer area issues a new session ID and CSRF token, and
the session cookie is `HttpOnly`, refuses IDs the server did not issue, and is
`Secure` whenever `BASE_URL` is https. These are set in `configure_session()`
rather than left to the server's php.ini.

Run `schema/0006.sql` and `schema/0007.sql` before using it. The first adds
the indexes on `logins` that the admin pages query by, and the second the
tables the activity page counts into.

* `/admin`: sign-ins today and over 7 and 30 days, with the share that
  completed (the application exchanged the code). Also sign-ins per day,
  sign-ins by provider, the busiest clients, and counts of developers and
  clients. Recounted at most once a minute.
* `/admin/activity`: the service month by month, over 12, 24 or 60 months or
  everything since the first sign-in. It shows sign-ins and the share
  completed, active people (different URLs that signed in), new people
  (signing in for the first time on record), active clients, sign-ins by
  provider, and new developer accounts and clients. There are charts and a
  table of the same figures.
* `/admin/clients`: every client, searchable by client ID or owner. A client's
  page shows its owner and recent sign-ins. It is also where you deactivate or
  reactivate the client, turn its PKCE requirement on or off, and add or remove
  the registered redirect URIs it needs for a `redirect_uri` on another host.
* `/admin/users`: developer accounts, searchable by URL or email, each with
  their clients and their own recent sign-ins.
* `/admin/logins`: the sign-in log, filterable by client ID, the person's URL,
  provider, and whether it completed.

The activity figures count each month once, into two tables that
`schema/0007.sql` creates. A month that has ended gets a row in
`activity_months`, and its people go into `activity_people`, one row per person
ever seen. That table is how a later month knows who is new. Both happen in one
transaction, so a month is either counted completely or not at all. The month
in progress is recounted at most every ten minutes, and that count is cached
in Redis. The first time, every month back to the first sign-in has to be
counted. The page does up to 20 seconds of that per load and says how far it
has got. To count everything in one go, run this once after deploying:

```sh
php bin/count-activity
```

It is safe to run again at any time, or from cron. Everything in the two
tables comes from `logins`, so to start the counting over, empty them:

```sql
TRUNCATE activity_months; TRUNCATE activity_people;
```

Earlier versions kept these figures in Redis. Those
`indielogin:admin:activity:v1:*` and `v2:*` keys are no longer read and can be
deleted.

Every change made there is checked against the session's CSRF token and logged
to `logs/app.log` with the admin's URL.

Run its tests with:

```sh
php tests/admin.php
```


## Fetching other sites

Every URL this service fetches is chosen by whoever is signing in: their
profile page, the key files it links to, their IndieAuth, FedCM and ATProto
endpoints. So every outgoing request goes through p3k-http's safe mode
(`http_client()` and `safe_get()` in `lib/helpers.php`): only `http` and
`https`, only to hosts that resolve to public addresses, with the connection
pinned to the addresses that were checked, and the same checks on every
redirect. Loopback, private networks, link-local addresses (including cloud
metadata services) and other reserved ranges are refused.

To reach a private server on purpose, such as a development site on your
network, list it in `ALLOW_PRIVATE_NETWORK` in `.env`: hostnames, addresses or
CIDR ranges, comma separated. Leave it empty in production.

```
ALLOW_PRIVATE_NETWORK=10.11.11.0/24,127.0.0.1
```

Run its tests with:

```sh
php tests/fetch.php
```


## PGP

Signing in with a `rel="pgpkey"` link is handled entirely in PHP, in
`app/OpenPGP`. There is nothing external to install or run: OpenPGP packet
parsing is done here, and the signature checks themselves are handed to PHP's
`openssl` (RSA, DSA, ECDSA) and `sodium` (Ed25519) extensions.

Run its tests with:

```sh
php tests/openpgp.php
```


## SSH keys

A site links to its SSH public keys with `rel="ssh-key"`. The file it points
to can be a `.pub` file, an `authorized_keys` file, `https://github.com/USER.keys`,
or `SHA256:` fingerprints, one per line, in any mix. During sign-in the person
signs a one-time challenge with `ssh-keygen -Y sign` and pastes the result back.
The signature has to be made for this site's hostname as its namespace, so a
signature made for git, or for any other site, does not count here.

In an `authorized_keys` file, most options are ignored. A key whose line has
`from=`, `expiry-time=`, `verify-required` or `cert-authority` is left out,
since reading it as a plain key would drop a limit its owner set.

OpenSSH's signature format (SSHSIG) carries the key that made it, so a listed
fingerprint is enough: the signature is checked with the key it carries, and
that key is looked for in the list. Ed25519, ECDSA (P-256, P-384, P-521), RSA
(2048 bits and up, signed with SHA-256 or SHA-512) and FIDO security keys
(`sk-ssh-ed25519@openssh.com`, `sk-ecdsa-sha2-nistp256@openssh.com`) are
supported; certificates are not. It is all PHP, in `app/SSH`, with the
cryptography done by PHP's `openssl` and `sodium` extensions.

Run its tests with:

```sh
php tests/ssh.php
```


## SSH sign-in server

As well as pasting a signature, someone signing in with an SSH key can run
`ssh <their domain>@ssh.indielogin.com` and press Enter to confirm, while the
sign-in page waits and then finishes by itself. Their SSH client offers their
keys, and only a key their website lists is accepted.

That server is a small Go program in `ssh-server/`, meant for a machine of its
own. It does nothing but this: no shell, no commands, no forwarding, no files.
It has no access to Redis or the database, and asks indielogin.com about each
sign-in through a private API (`app/SSHServerApi.php`), which trusts it to
have done the SSH authentication. Anyone with `SSH_SERVER_API_KEY`, from an
address in `SSH_SERVER_API_IPS`, can therefore approve SSH sign-ins, so keep
the key secret.

The username is matched against the domain each waiting sign-in is for, from
whichever application. If more than one is waiting for that domain, the
server asks for the code the sign-in page shows rather than picking one,
which is also what stops a sign-in someone else started for your domain from
being confirmed by mistake. The prompt shows the application, the site, when
the sign-in started and from which address. The code works as the username
too.

To run it, on a fresh Debian or Ubuntu VPS:

1. Build it wherever you have Go 1.25 or newer, and copy it over with the
   setup script and the unit. The VPS needs no Go toolchain:

   ```sh
   cd ssh-server
   go test ./...
   CGO_ENABLED=0 GOOS=linux GOARCH=amd64 go build -trimpath -o indielogin-ssh
   scp indielogin-ssh indielogin-ssh.service setup-vps.sh root@<vps>:
   ssh root@<vps> ./setup-vps.sh --hostname ssh.indielogin.com
   ```

   `setup-vps.sh` moves the VPS's own sshd to port 2200 (`--admin-port`),
   handling sshd started by `ssh.socket` as well as by `ssh.service`. It does
   that in two steps so you cannot be locked out: sshd listens on both ports
   until you have logged in on the new one from a second terminal and said so.
   Then it installs the server under the sandboxed systemd unit, as an
   unprivileged user binding port 22 by capability, starts it, and prints the
   settings for indielogin.com, with a newly made API key. `--dry-run` shows
   every change without making any. Running it again upgrades the server and
   keeps its host key and API key.
2. Point `ssh.indielogin.com` at the VPS.
3. Put the printed `SSH_SERVER_HOST`, `SSH_SERVER_FINGERPRINT`,
   `SSH_SERVER_API_KEY` and `SSH_SERVER_API_IPS` in indielogin.com's `.env`.
   Until `SSH_SERVER_HOST` is set, the sign-in page only offers the
   signature, and until the API settings are, the API is a 404.

Run its tests with:

```sh
php tests/ssh_server_api.php
cd ssh-server && go test ./...
```


## Internationalized domain names

Someone can sign in with either spelling of an internationalized domain, the
Unicode `https://bücher.example/` or the punycode
`https://xn--bcher-kva.example/`. The punycode form is canonical: it is what
gets fetched, compared against the URL on someone's provider profile, stored,
and returned to the application as `me`. The Unicode form is what they are
shown. `lib/helpers.php` holds the conversion, in `normalize_me_url()` and the
`idn_*` helpers around it.

Note that PHP's `parse_url()` cannot be used to pull the host out of one of
these URLs -- it replaces every byte in the C1 range with an underscore, which
corrupts most non-Latin domains. Use `split_url_host()` instead.

Run its tests with:

```sh
php tests/idn.php
```

## Output escaping

The templates in `views/` do not escape anything by themselves: a value is
only safe to print once it has been through `e()`. Everything the sign-in
pages show comes from a request, from the website of the person signing in, or
from a provider's reply, so all of it goes through `e()`.

An error shown with `_userError()` is plain text and is escaped when it is
printed. The few messages that carry markup of their own use
`_userErrorHtml()`, and escape each value they put into it.

Run the tests with:

```sh
php tests/escaping.php
```

Every response also carries a Content-Security-Policy (`security_headers()` in
`lib/helpers.php`), so that markup which does reach a page unescaped still
cannot run as script. It has two consequences for templates:

- An inline `<script>` needs `nonce="<?= e(csp_nonce()) ?>"`, or it will not run.
- Inline event handlers (`onclick`, `onsubmit`) and `javascript:` links do not
  run at all. Put the behavior in `public/assets/script.js`; a form that needs
  confirming takes a `data-confirm` message.

`tests/escaping.php` checks both.

## Application URLs

A `client_id` or `redirect_uri` has to pass `strict_url()`: http or https, a
plain hostname with an optional port, and only the characters a URL may
contain. That leaves out usernames, backslashes, whitespace and quotes, which
PHP's `parse_url()` and a browser do not read the same way. A check made on
the host PHP sees is worth nothing if the browser then goes to a different one.

Run its tests with:

```sh
php tests/validation.php
```
