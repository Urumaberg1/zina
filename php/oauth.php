<?php
require_once __DIR__ . '/config.php';
startAppSession();

header('Cache-Control: no-store');
header('Pragma: no-cache');

function oauthBaseUrl() {
    $base = getenv('HIVE_APP_URL');
    if (!$base) {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $directory = dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/php/oauth.php'));
        if ($directory !== '/' && $directory !== '.') $base .= $directory;
    }
    return rtrim(str_replace(' ', '%20', $base), '/');
}

function oauthRedirectUri($provider) {
    return oauthBaseUrl() . '/php/oauth.php?callback=' . rawurlencode($provider);
}

function oauthProviderConfig($provider) {
    if ($provider === 'apple') {
        return [
            'client_id' => getenv('HIVE_APPLE_CLIENT_ID') ?: '',
            'team_id' => getenv('HIVE_APPLE_TEAM_ID') ?: '',
            'key_id' => getenv('HIVE_APPLE_KEY_ID') ?: '',
            'private_key_path' => getenv('HIVE_APPLE_PRIVATE_KEY_PATH') ?: '',
            'private_key' => getenv('HIVE_APPLE_PRIVATE_KEY') ?: ''
        ];
    }
    if ($provider === 'x') {
        return [
            'client_id' => getenv('HIVE_X_CLIENT_ID') ?: '',
            'client_secret' => getenv('HIVE_X_CLIENT_SECRET') ?: ''
        ];
    }
    if ($provider === 'google' || $provider === 'facebook') {
        $prefix = $provider === 'google' ? 'HIVE_GOOGLE' : 'HIVE_FACEBOOK';
        return [
            'client_id' => getenv($prefix . '_CLIENT_ID') ?: '',
            'client_secret' => getenv($prefix . '_CLIENT_SECRET') ?: ''
        ];
    }
    throw new RuntimeException('Unsupported sign-in provider.');
}

function oauthProviderIsConfigured($provider, $config) {
    if ($provider === 'apple') {
        return $config['client_id'] !== '' && $config['team_id'] !== ''
            && $config['key_id'] !== ''
            && ($config['private_key'] !== '' || $config['private_key_path'] !== '');
    }
    return $config['client_id'] !== '' && $config['client_secret'] !== '';
}

function oauthBase64UrlEncode($value) {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function oauthBase64UrlDecode($value) {
    $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    if ($decoded === false) throw new RuntimeException('The identity provider returned an invalid token.');
    return $decoded;
}

function oauthRequest($url, $method = 'GET', $fields = null, $headers = [], $basicAuth = null) {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is required for provider sign-in.');
    }
    $curl = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => $method
    ];
    if ($fields !== null) {
        $options[CURLOPT_POSTFIELDS] = is_array($fields) ? http_build_query($fields) : $fields;
    }
    if ($basicAuth !== null) {
        $options[CURLOPT_USERPWD] = $basicAuth;
        $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
    }
    curl_setopt_array($curl, $options);
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);
    if ($body === false) throw new RuntimeException('Could not contact the identity provider: ' . $curlError);
    $result = json_decode($body, true);
    if ($status < 200 || $status >= 300 || !is_array($result)) {
        error_log('Hive OAuth provider request failed: ' . $status . ' ' . substr((string)$body, 0, 500));
        throw new RuntimeException('The identity provider could not complete sign-in.');
    }
    return $result;
}

function oauthApplePrivateKey($config) {
    $key = $config['private_key'];
    if ($key === '' && $config['private_key_path'] !== '') {
        $key = file_get_contents($config['private_key_path']);
        if ($key === false) throw new RuntimeException('The configured Apple private key could not be read.');
    }
    $key = str_replace('\\n', "\n", $key);
    if ($key === '') throw new RuntimeException('Apple sign-in is not configured.');
    return $key;
}

function oauthDerLength($length) {
    if ($length < 128) return chr($length);
    $bytes = '';
    while ($length > 0) {
        $bytes = chr($length & 255) . $bytes;
        $length >>= 8;
    }
    return chr(128 | strlen($bytes)) . $bytes;
}

function oauthDerInteger($value) {
    $value = ltrim($value, "\0");
    if ($value === '') $value = "\0";
    if ((ord($value[0]) & 128) !== 0) $value = "\0" . $value;
    return "\x02" . oauthDerLength(strlen($value)) . $value;
}

function oauthRsaPublicKey($modulus, $exponent) {
    $rsa = "\x30" . oauthDerLength(strlen(oauthDerInteger($modulus) . oauthDerInteger($exponent)))
        . oauthDerInteger($modulus) . oauthDerInteger($exponent);
    $bitString = "\x03" . oauthDerLength(strlen($rsa) + 1) . "\0" . $rsa;
    $algorithm = hex2bin('300d06092a864886f70d0101010500');
    $sequence = $algorithm . $bitString;
    $der = "\x30" . oauthDerLength(strlen($sequence)) . $sequence;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

function oauthAppleClientSecret($config) {
    $now = time();
    $header = oauthBase64UrlEncode(json_encode(['alg' => 'ES256', 'kid' => $config['key_id']]));
    $claims = oauthBase64UrlEncode(json_encode([
        'iss' => $config['team_id'],
        'iat' => $now,
        'exp' => $now + 300,
        'aud' => 'https://appleid.apple.com',
        'sub' => $config['client_id']
    ]));
    $message = $header . '.' . $claims;
    $key = openssl_pkey_get_private(oauthApplePrivateKey($config));
    if ($key === false) throw new RuntimeException('The configured Apple private key is invalid.');
    $signed = openssl_sign($message, $derSignature, $key, OPENSSL_ALGO_SHA256);
    openssl_free_key($key);
    if (!$signed) throw new RuntimeException('Could not sign the Apple authorization request.');
    if (!preg_match('/^\x30([\x00-\xff]+)$/s', $derSignature, $sequence)) {
        throw new RuntimeException('Apple authorization signing failed.');
    }
    $offset = 1;
    $length = ord($derSignature[$offset++]);
    if ($length & 128) $offset += ($length & 127);
    if (ord($derSignature[$offset++]) !== 2) throw new RuntimeException('Apple authorization signing failed.');
    $rLength = ord($derSignature[$offset++]);
    $r = substr($derSignature, $offset, $rLength);
    $offset += $rLength;
    if (ord($derSignature[$offset++]) !== 2) throw new RuntimeException('Apple authorization signing failed.');
    $sLength = ord($derSignature[$offset++]);
    $s = substr($derSignature, $offset, $sLength);
    $signature = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT)
        . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    return $message . '.' . oauthBase64UrlEncode($signature);
}

function oauthVerifyAppleIdentityToken($token, $expectedNonce, $clientId) {
    $parts = explode('.', $token);
    if (count($parts) !== 3) throw new RuntimeException('Apple returned an invalid identity token.');
    $header = json_decode(oauthBase64UrlDecode($parts[0]), true);
    $claims = json_decode(oauthBase64UrlDecode($parts[1]), true);
    if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? '') !== 'RS256') {
        throw new RuntimeException('Apple returned an invalid identity token.');
    }
    $keys = oauthRequest('https://appleid.apple.com/auth/keys');
    $publicKey = null;
    foreach (($keys['keys'] ?? []) as $key) {
        if (($key['kid'] ?? '') === ($header['kid'] ?? '') && ($key['kty'] ?? '') === 'RSA') {
            $publicKey = oauthRsaPublicKey(
                oauthBase64UrlDecode($key['n']),
                oauthBase64UrlDecode($key['e'])
            );
            break;
        }
    }
    if (!$publicKey || openssl_verify(
        $parts[0] . '.' . $parts[1],
        oauthBase64UrlDecode($parts[2]),
        $publicKey,
        OPENSSL_ALGO_SHA256
    ) !== 1) {
        throw new RuntimeException('Apple identity verification failed.');
    }
    if (($claims['iss'] ?? '') !== 'https://appleid.apple.com'
        || ($claims['aud'] ?? '') !== $clientId
        || (int)($claims['exp'] ?? 0) < time()
        || !hash_equals((string)($claims['nonce'] ?? ''), $expectedNonce)
        || empty($claims['sub'])) {
        throw new RuntimeException('Apple identity verification failed.');
    }
    return ['subject' => (string)$claims['sub'], 'email' => (string)($claims['email'] ?? '')];
}

function oauthIssueRememberToken($conn, $userId) {
    $cookie = $_COOKIE['hive_remember'] ?? '';
    if (is_string($cookie) && preg_match('/^([a-f0-9]{24})\./', $cookie, $parts)) {
        $conn->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$parts[1]]);
    }
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $conn->prepare("
        INSERT INTO remember_tokens (selector, user_id, token_hash, expires_at)
        VALUES (?, ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 10 YEAR))
    ")->execute([$selector, $userId, hash('sha256', $validator)]);
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie('hive_remember', $selector . '.' . $validator, [
        'expires' => time() + 10 * 365 * 24 * 60 * 60,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

function oauthRedirectWithResult($provider, $result, $message = '') {
    $base = oauthBaseUrl();
    if ($result === 'login' || $result === 'auth_required') {
        $query = $result === 'auth_required' ? '?auth=1' : '';
        if ($message !== '') $query .= ($query === '' ? '?' : '&') . 'oauth_error=' . rawurlencode($message);
        header('Location: ' . $base . '/index.html' . $query);
    } else {
        $query = $result === 'error'
            ? '?oauth_error=' . rawurlencode($message) . '&provider=' . rawurlencode($provider)
            : '?oauth_' . rawurlencode($result) . '=' . rawurlencode($provider);
        if ($message !== '' && $result !== 'error') $query .= '&oauth_error=' . rawurlencode($message);
        header('Location: ' . $base . '/settings.html' . $query);
    }
    exit;
}

function oauthComplete($provider, $subject, $email, $flow, $conn) {
    if ($flow['action'] === 'link') {
        $userId = (int)$flow['user_id'];
        if (empty($_SESSION['user_id']) || (int)$_SESSION['user_id'] !== $userId) {
            throw new RuntimeException('Your sign-in session expired. Please try again.');
        }
        $existing = $conn->prepare('SELECT user_id FROM oauth_identities WHERE provider = ? AND provider_subject = ?');
        $existing->execute([$provider, $subject]);
        $linkedUser = $existing->fetchColumn();
        if ($linkedUser && (int)$linkedUser !== $userId) {
            throw new RuntimeException('That provider account is already connected to another Hive account.');
        }
        $userProvider = $conn->prepare('SELECT provider_subject FROM oauth_identities WHERE user_id = ? AND provider = ?');
        $userProvider->execute([$userId, $provider]);
        $linkedSubject = $userProvider->fetchColumn();
        if ($linkedSubject && !hash_equals((string)$linkedSubject, $subject)) {
            throw new RuntimeException('Disconnect the existing provider account before connecting a different one.');
        }
        $conn->prepare("
            INSERT INTO oauth_identities (user_id, provider, provider_subject, provider_email)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE provider_email = VALUES(provider_email)
        ")->execute([$userId, $provider, $subject, $email !== '' ? $email : null]);
        oauthRedirectWithResult($provider, 'linked');
    }

    $stmt = $conn->prepare('SELECT user_id FROM oauth_identities WHERE provider = ? AND provider_subject = ?');
    $stmt->execute([$provider, $subject]);
    $userId = (int)$stmt->fetchColumn();
    if (!$userId) {
        oauthRedirectWithResult($provider, 'login', 'Sign in with your Hive password first, then connect this provider in Settings.');
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    oauthIssueRememberToken($conn, $userId);
    oauthRedirectWithResult($provider, 'login');
}

$provider = $_GET['provider'] ?? '';
$callbackProvider = $_GET['callback'] ?? '';
$action = $_GET['action'] ?? 'link';

if (isset($_GET['action']) && $_GET['action'] === 'providers') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'providers' => hiveOAuthProviderAvailability(),
        'google_client_id' => getenv('HIVE_GOOGLE_CLIENT_ID') ?: ''
    ]);
    exit;
}

try {
    if ($callbackProvider !== '') {
        if (!in_array($callbackProvider, ['apple', 'x', 'google', 'facebook'], true)) {
            throw new RuntimeException('Unsupported sign-in provider.');
        }
        $flowKey = 'hive_oauth_' . $callbackProvider;
        $flow = $_SESSION[$flowKey] ?? null;
        unset($_SESSION[$flowKey]);
        if (!is_array($flow) || (int)($flow['created_at'] ?? 0) < time() - 600
            || !isset($_GET['state']) || !hash_equals($flow['state'], (string)$_GET['state'])) {
            throw new RuntimeException('The sign-in request expired. Please try again.');
        }
        if (!empty($_GET['error'])) throw new RuntimeException('The provider sign-in was cancelled or denied.');
        $config = oauthProviderConfig($callbackProvider);
        $code = $_GET['code'] ?? '';
        if (!is_string($code) || $code === '') throw new RuntimeException('The provider did not return an authorization code.');
        if ($callbackProvider === 'apple') {
            $token = oauthRequest('https://appleid.apple.com/auth/token', 'POST', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => oauthRedirectUri('apple'),
                'client_id' => $config['client_id'],
                'client_secret' => oauthAppleClientSecret($config)
            ], ['Content-Type: application/x-www-form-urlencoded']);
            $identity = oauthVerifyAppleIdentityToken(
                $token['id_token'] ?? '',
                $flow['nonce'],
                $config['client_id']
            );
        } elseif ($callbackProvider === 'x') {
            $token = oauthRequest('https://api.x.com/2/oauth2/token', 'POST', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => oauthRedirectUri('x'),
                'code_verifier' => $flow['verifier']
            ], ['Content-Type: application/x-www-form-urlencoded'], $config['client_id'] . ':' . $config['client_secret']);
            $profile = oauthRequest('https://api.x.com/2/users/me?user.fields=id,username', 'GET', null, [
                'Authorization: Bearer ' . ($token['access_token'] ?? '')
            ]);
            $identity = [
                'subject' => (string)($profile['data']['id'] ?? ''),
                'email' => ''
            ];
            if ($identity['subject'] === '') throw new RuntimeException('X did not return an account identifier.');
        } elseif ($callbackProvider === 'google') {
            $token = oauthRequest('https://oauth2.googleapis.com/token', 'POST', [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => oauthRedirectUri('google'),
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret']
            ], ['Content-Type: application/x-www-form-urlencoded']);
            $profile = oauthRequest('https://openidconnect.googleapis.com/v1/userinfo', 'GET', null, [
                'Authorization: Bearer ' . ($token['access_token'] ?? '')
            ]);
            $identity = [
                'subject' => (string)($profile['sub'] ?? ''),
                'email' => (string)($profile['email'] ?? '')
            ];
            if ($identity['subject'] === '' || empty($profile['email_verified'])) {
                throw new RuntimeException('Google did not return a verified account identity.');
            }
        } else {
            $tokenUrl = 'https://graph.facebook.com/oauth/access_token?' . http_build_query([
                'client_id' => $config['client_id'],
                'client_secret' => $config['client_secret'],
                'redirect_uri' => oauthRedirectUri('facebook'),
                'code' => $code
            ]);
            $token = oauthRequest($tokenUrl);
            $profile = oauthRequest('https://graph.facebook.com/me?' . http_build_query([
                'fields' => 'id,email',
                'access_token' => $token['access_token'] ?? ''
            ]));
            $identity = [
                'subject' => (string)($profile['id'] ?? ''),
                'email' => (string)($profile['email'] ?? '')
            ];
            if ($identity['subject'] === '') throw new RuntimeException('Facebook did not return an account identifier.');
        }
        oauthComplete($callbackProvider, $identity['subject'], $identity['email'], $flow, initDatabase());
    }

    if (!in_array($provider, ['apple', 'x', 'google', 'facebook'], true) || !in_array($action, ['link', 'login'], true)) {
        throw new RuntimeException('Unsupported sign-in provider.');
    }
    if ($action === 'link' && empty($_SESSION['user_id']) && !restoreRememberedSession()) {
        oauthRedirectWithResult($provider, 'auth_required', 'Please sign in before connecting a provider.');
    }
    $config = oauthProviderConfig($provider);
    if (!oauthProviderIsConfigured($provider, $config)) {
        $message = 'This sign-in provider is not configured on the server yet.';
        oauthRedirectWithResult($provider, $action === 'login' ? 'login' : 'error', $message);
    }
    $state = bin2hex(random_bytes(32));
    $flow = [
        'state' => $state,
        'action' => $action,
        'created_at' => time(),
        'user_id' => $action === 'link' ? (int)$_SESSION['user_id'] : null
    ];
    if ($provider === 'apple') {
        $flow['nonce'] = bin2hex(random_bytes(32));
        $_SESSION['hive_oauth_apple'] = $flow;
        $query = [
            'client_id' => $config['client_id'],
            'redirect_uri' => oauthRedirectUri('apple'),
            'response_type' => 'code',
            'response_mode' => 'query',
            'scope' => 'name email',
            'state' => $state,
            'nonce' => $flow['nonce']
        ];
        header('Location: https://appleid.apple.com/auth/authorize?' . http_build_query($query));
    } elseif ($provider === 'x') {
        $flow['verifier'] = oauthBase64UrlEncode(random_bytes(48));
        $_SESSION['hive_oauth_x'] = $flow;
        $query = [
            'response_type' => 'code',
            'client_id' => $config['client_id'],
            'redirect_uri' => oauthRedirectUri('x'),
            'scope' => 'users.read',
            'state' => $state,
            'code_challenge' => oauthBase64UrlEncode(hash('sha256', $flow['verifier'], true)),
            'code_challenge_method' => 'S256'
        ];
        header('Location: https://x.com/i/oauth2/authorize?' . http_build_query($query));
    } elseif ($provider === 'google') {
        $_SESSION['hive_oauth_google'] = $flow;
        $query = [
            'client_id' => $config['client_id'],
            'redirect_uri' => oauthRedirectUri('google'),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account'
        ];
        header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($query));
    } else {
        $_SESSION['hive_oauth_facebook'] = $flow;
        $query = [
            'client_id' => $config['client_id'],
            'redirect_uri' => oauthRedirectUri('facebook'),
            'response_type' => 'code',
            'scope' => 'email,public_profile',
            'state' => $state
        ];
        header('Location: https://www.facebook.com/dialog/oauth?' . http_build_query($query));
    }
    exit;
} catch (Throwable $error) {
    error_log('Hive OAuth error: ' . $error->getMessage());
    if ($callbackProvider !== '') {
        $flow = $flow ?? [];
        oauthRedirectWithResult($callbackProvider, $flow['action'] ?? 'login', $error->getMessage());
    }
    oauthRedirectWithResult($provider, $action, $error->getMessage());
}
