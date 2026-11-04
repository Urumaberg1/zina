<?php
require_once __DIR__ . '/config.php';

startAppSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function googleLoginResponse($data, $statusCode) {
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function googleLoginVerifyToken($token) {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is required for Google sign-in.');
    }

    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($token);
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ]);
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    if ($body === false) {
        error_log('Google sign-in token verification request failed.');
        throw new RuntimeException('Google sign-in could not be verified right now.');
    }
    if ($status === 400 || $status === 401) {
        return null;
    }
    $claims = json_decode($body, true);
    if ($status < 200 || $status >= 300 || !is_array($claims)) {
        error_log('Google sign-in token verification returned an unexpected response: ' . $status);
        throw new RuntimeException('Google sign-in could not be verified right now.');
    }

    return $claims;
}

function googleLoginIssueRememberToken($conn, $userId) {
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
    if (!setcookie('hive_remember', $selector . '.' . $validator, [
        'expires' => time() + 10 * 365 * 24 * 60 * 60,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax'
    ])) {
        throw new RuntimeException('Could not persist the device sign-in cookie.');
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    googleLoginResponse(['status' => 'error', 'error' => 'Method not allowed.'], 405);
}
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
    googleLoginResponse(['status' => 'error', 'error' => 'Expected a JSON request.'], 415);
}
$requestBody = file_get_contents('php://input');
if ($requestBody === false || strlen($requestBody) > 16384) {
    googleLoginResponse(['status' => 'error', 'error' => 'Invalid sign-in request.'], 400);
}
$input = json_decode($requestBody, true);
$token = is_array($input) ? ($input['token'] ?? '') : '';
if (!is_string($token) || $token === '' || strlen($token) > 12000) {
    googleLoginResponse(['status' => 'error', 'error' => 'A valid Google credential is required.'], 400);
}

$clientId = getenv('HIVE_GOOGLE_CLIENT_ID') ?: '';
if ($clientId === '') {
    googleLoginResponse(['status' => 'error', 'error' => 'Google sign-in is not configured on the server.'], 503);
}

try {
    $claims = googleLoginVerifyToken($token);
    if (!is_array($claims)
        || !isset($claims['aud'], $claims['iss'], $claims['exp'], $claims['iat'], $claims['sub'])
        || !is_string($claims['aud'])
        || !hash_equals($clientId, $claims['aud'])
        || !is_string($claims['iss'])
        || !in_array($claims['iss'], ['accounts.google.com', 'https://accounts.google.com'], true)
        || !is_numeric($claims['exp'])
        || (int)$claims['exp'] <= time()
        || !is_numeric($claims['iat'])
        || (int)$claims['iat'] <= 0
        || (int)$claims['iat'] > time() + 60
        || !is_string($claims['sub'])
        || $claims['sub'] === ''
        || strlen($claims['sub']) > 255) {
        googleLoginResponse(['status' => 'error', 'error' => 'Google sign-in could not be verified.'], 401);
    }

    $conn = initDatabase();
    $identity = $conn->prepare(
        'SELECT user_id FROM oauth_identities WHERE provider = ? AND provider_subject = ?'
    );
    $identity->execute(['google', $claims['sub']]);
    $userId = (int)$identity->fetchColumn();
    if (!$userId) {
        googleLoginResponse([
            'status' => 'error',
            'error' => 'Sign in with your Hive password first, then connect Google in Settings.'
        ], 403);
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    googleLoginIssueRememberToken($conn, $userId);
    googleLoginResponse(['status' => 'success'], 200);
} catch (Throwable $error) {
    error_log('Hive Google sign-in error: ' . $error->getMessage());
    googleLoginResponse(['status' => 'error', 'error' => 'Google sign-in could not be completed.'], 500);
}
