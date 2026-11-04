# Hive sign-in provider setup

Apple, X, Google, and Facebook sign-in are enabled only when the corresponding server environment variables are present. Do not put provider secrets in client-side code or commit them to the repository.

Set `HIVE_APP_URL` to the public base URL of the Hive installation, without a trailing slash. Register these exact callback URLs with each provider:

- Apple: `${HIVE_APP_URL}/php/oauth.php?callback=apple`
- X: `${HIVE_APP_URL}/php/oauth.php?callback=x`
- Google: `${HIVE_APP_URL}/php/oauth.php?callback=google`
- Facebook: `${HIVE_APP_URL}/php/oauth.php?callback=facebook`

For Apple, configure:

- `HIVE_APPLE_CLIENT_ID` — the Apple Services ID
- `HIVE_APPLE_TEAM_ID` — the Apple Developer team identifier
- `HIVE_APPLE_KEY_ID` — the Sign in with Apple key identifier
- `HIVE_APPLE_PRIVATE_KEY_PATH` — path to the `.p8` key, or `HIVE_APPLE_PRIVATE_KEY` — the PEM key contents

For X, configure:

- `HIVE_X_CLIENT_ID` — the OAuth 2.0 client ID
- `HIVE_X_CLIENT_SECRET` — the OAuth 2.0 client secret

For Google, configure:

- `HIVE_GOOGLE_CLIENT_ID` — the OAuth 2.0 client ID
- `HIVE_GOOGLE_CLIENT_SECRET` — the OAuth 2.0 client secret

The Google button on the sign-in form uses Google Identity Services to return an ID token to `php/verify_login.php`. That endpoint checks the token with Google, verifies its audience and expiry, and signs in only an identity already linked to a Hive account. Users must connect Google in Settings first; the endpoint does not create accounts or trust a token merely because it was submitted. Configure the authorized JavaScript origin for the site in the Google Cloud Console. The client ID is public and is returned to the sign-in page; keep the client secret server-side in the environment.

For Facebook, configure:

- `HIVE_FACEBOOK_CLIENT_ID` — the Facebook app ID
- `HIVE_FACEBOOK_CLIENT_SECRET` — the Facebook app secret

The PHP installation needs the cURL and OpenSSL extensions. The database creates or migrates the `oauth_identities` table on its next normal initialization. Users must first sign in to their existing Hive account and connect a provider in Settings; provider sign-in does not silently create or email-match accounts.

Browser alerts require the user to grant browser notification permission. They work while the site is open; background Web Push and outbound email delivery require additional server infrastructure and are not enabled by these preferences alone.
