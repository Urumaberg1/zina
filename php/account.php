<?php
/**
 * Session-based account, friendship, and direct-message API.
 */
require_once __DIR__ . '/config.php';

startAppSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function accountResponse($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function requestData() {
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        return [];
    }
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

function canViewPersonalInfo($visibility, $viewerId, $profileUserId, $isFriend = false) {
    if ((int)$viewerId === (int)$profileUserId || $visibility === 'public') return true;
    return $visibility === 'friends' && $isFriend;
}

function publicUser($user, $canViewDetails = true) {
    return [
        'id' => (int)$user['id'],
        'username' => $user['username'],
        'display_name' => $user['display_name'],
        'bio' => $canViewDetails ? ($user['bio'] ?? '') : '',
        'avatar' => $user['avatar'] ?? '',
        'cover_photo' => $user['cover_photo'] ?? '',
        'profile_effect' => $user['profile_effect'] ?? 'none',
        'work' => $canViewDetails ? ($user['work'] ?? '') : '',
        'location' => $canViewDetails ? ($user['location'] ?? '') : ''
    ];
}

function requireUser() {
    if (empty($_SESSION['user_id']) && !restoreRememberedSession()) {
        accountResponse(['error' => 'Please sign in to continue.'], 401);
    }
    return (int)$_SESSION['user_id'];
}

function clearRememberCookie() {
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie('hive_remember', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

function revokeRememberToken($conn) {
    $cookie = $_COOKIE['hive_remember'] ?? '';
    if (is_string($cookie) && preg_match('/^([a-f0-9]{24})\./', $cookie, $parts)) {
        $conn->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$parts[1]]);
    }
    clearRememberCookie();
}

function issueRememberToken($conn, $userId) {
    revokeRememberToken($conn);
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + 10 * 365 * 24 * 60 * 60;
    $conn->prepare("
        INSERT INTO remember_tokens (selector, user_id, token_hash, expires_at)
        VALUES (?, ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL 10 YEAR))
    ")->execute([$selector, $userId, hash('sha256', $validator)]);
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    if (!setcookie('hive_remember', $selector . '.' . $validator, [
        'expires' => $expires,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ])) {
        throw new RuntimeException('Could not persist the device sign-in cookie.');
    }
}

function findFriendship($conn, $userId, $otherId) {
    $stmt = $conn->prepare('SELECT id, requester_id, addressee_id, status FROM friendships WHERE user_low = LEAST(?, ?) AND user_high = GREATEST(?, ?)');
    $stmt->execute([$userId, $otherId, $userId, $otherId]);
    return $stmt->fetch();
}

function requireFriendship($conn, $userId, $otherId) {
    if ($userId === $otherId) {
        accountResponse(['error' => 'You cannot message yourself.'], 400);
    }
    $friendship = findFriendship($conn, $userId, $otherId);
    if (!$friendship || $friendship['status'] !== 'accepted') {
        accountResponse(['error' => 'You can message users after they accept your friend request.'], 403);
    }
    return $friendship;
}

$method = $_SERVER['REQUEST_METHOD'];
$data = $method === 'POST' ? requestData() : [];
$action = $_GET['action'] ?? $data['action'] ?? '';

try {
    if ($action === 'register' && $method === 'POST') {
        $username = trim($data['username'] ?? '');
        $email = trim($data['email'] ?? '');
        $displayName = trim($data['display_name'] ?? '');
        $password = $data['password'] ?? '';

        if (!preg_match('/^[A-Za-z0-9_]{3,50}$/', $username)) {
            accountResponse(['error' => 'Username must be 3-50 characters using letters, numbers, or underscores.'], 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            accountResponse(['error' => 'Enter a valid email address.'], 400);
        }
        if ($displayName === '' || strlen($displayName) > 100) {
            accountResponse(['error' => 'Display name is required and must be under 100 characters.'], 400);
        }
        if (strlen($password) < 8) {
            accountResponse(['error' => 'Password must be at least 8 characters.'], 400);
        }

        $conn = initDatabase();
        $stmt = $conn->prepare('INSERT INTO users (username, email, password, display_name) VALUES (?, ?, ?, ?)');
        try {
            $stmt->execute([$username, $email, password_hash($password, PASSWORD_DEFAULT), $displayName]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                accountResponse(['error' => 'That username or email is already registered.'], 409);
            }
            throw $e;
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$conn->lastInsertId();
        issueRememberToken($conn, (int)$_SESSION['user_id']);
        accountResponse(['status' => 'success', 'user' => [
            'id' => $_SESSION['user_id'], 'username' => $username,
            'display_name' => $displayName, 'bio' => '', 'avatar' => '', 'cover_photo' => '',
            'work' => '', 'location' => ''
        ]], 201);
    }

    if ($action === 'login' && $method === 'POST') {
        $identifier = trim($data['identifier'] ?? '');
        $password = $data['password'] ?? '';
        $conn = initDatabase();
        $stmt = $conn->prepare('SELECT id, username, email, password, display_name, bio, avatar, cover_photo, profile_effect, work, location FROM users WHERE username = ? OR email = ? LIMIT 1');
        $stmt->execute([$identifier, $identifier]);
        $user = $stmt->fetch();
        if (!$user || !password_verify($password, $user['password'])) {
            accountResponse(['error' => 'Username/email or password is incorrect.'], 401);
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        issueRememberToken($conn, (int)$_SESSION['user_id']);
        accountResponse(['status' => 'success', 'user' => publicUser($user)]);
    }

    if ($action === 'logout' && $method === 'POST') {
        revokeRememberToken(initDatabase());
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        accountResponse(['status' => 'success']);
    }

    if ($action === 'me' && $method === 'GET') {
        if (empty($_SESSION['user_id']) && !restoreRememberedSession()) {
            accountResponse(['user' => null]);
        }
        $conn = initDatabase();
        $stmt = $conn->prepare('SELECT id, username, display_name, bio, avatar, cover_photo, profile_effect, work, location FROM users WHERE id = ?');
        $stmt->execute([(int)$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if (!$user) {
            $_SESSION = [];
            accountResponse(['user' => null]);
        }
        accountResponse(['user' => publicUser($user)]);
    }

    $userId = requireUser();
    $conn = initDatabase();

    if ($action === 'settings' && $method === 'GET') {
        $conn->prepare('INSERT IGNORE INTO account_preferences (user_id) VALUES (?)')->execute([$userId]);
        $stmt = $conn->prepare("
            SELECT u.email, p.discoverable, p.allow_friend_requests,
                p.notify_friend_requests, p.notify_messages, p.notify_reactions, p.notify_calls,
                p.notify_push, p.notify_email,
                p.default_post_visibility, p.personal_info_visibility
            FROM users u
            JOIN account_preferences p ON p.user_id = u.id
            WHERE u.id = ?
        ");
        $stmt->execute([$userId]);
        $settings = $stmt->fetch();
        if (!$settings) {
            accountResponse(['error' => 'Could not load account settings.'], 500);
        }
        $providerStmt = $conn->prepare('SELECT provider FROM oauth_identities WHERE user_id = ?');
        $providerStmt->execute([$userId]);
        $connectedProviders = $providerStmt->fetchAll(PDO::FETCH_COLUMN);
        accountResponse(['email' => $settings['email'], 'preferences' => [
            'discoverable' => (bool)$settings['discoverable'],
            'allow_friend_requests' => (bool)$settings['allow_friend_requests'],
            'notify_friend_requests' => (bool)$settings['notify_friend_requests'],
            'notify_messages' => (bool)$settings['notify_messages'],
            'notify_reactions' => (bool)$settings['notify_reactions'],
            'notify_calls' => (bool)$settings['notify_calls'],
            'notify_push' => (bool)$settings['notify_push'],
            'notify_email' => (bool)$settings['notify_email'],
            'default_post_visibility' => $settings['default_post_visibility'],
            'personal_info_visibility' => $settings['personal_info_visibility']
        ], 'providers' => [
            'available' => hiveOAuthProviderAvailability(),
            'connected' => array_fill_keys($connectedProviders, true)
        ]]);
    }

    if ($action === 'settings' && $method === 'POST') {
        $preferences = $data['preferences'] ?? null;
        $preferenceKeys = [
            'discoverable',
            'allow_friend_requests',
            'notify_friend_requests',
            'notify_messages',
            'notify_reactions',
            'notify_calls',
            'notify_push',
            'notify_email'
        ];
        if (!is_array($preferences)) {
            accountResponse(['error' => 'Settings preferences are required.'], 400);
        }
        $preferenceValues = [];
        foreach ($preferenceKeys as $key) {
            $value = $preferences[$key] ?? null;
            if (!is_bool($value) && !in_array($value, [0, 1, '0', '1'], true)) {
                accountResponse(['error' => 'One or more preference values are invalid.'], 400);
            }
            $preferenceValues[] = (int)(bool)$value;
        }
        $defaultPostVisibility = $preferences['default_post_visibility'] ?? null;
        $personalInfoVisibility = $preferences['personal_info_visibility'] ?? null;
        $visibilityOptions = ['public', 'friends', 'private'];
        if (!is_string($defaultPostVisibility) || !in_array($defaultPostVisibility, $visibilityOptions, true)
            || !is_string($personalInfoVisibility) || !in_array($personalInfoVisibility, $visibilityOptions, true)) {
            accountResponse(['error' => 'Choose valid post and personal information visibility options.'], 400);
        }

        $email = $data['email'] ?? null;
        $newPassword = $data['new_password'] ?? '';
        $currentPassword = $data['current_password'] ?? '';
        if (!is_string($email) || !is_string($newPassword) || !is_string($currentPassword)) {
            accountResponse(['error' => 'Account settings are invalid.'], 400);
        }
        $email = trim($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
            accountResponse(['error' => 'Enter a valid email address.'], 400);
        }
        if ($newPassword !== '' && strlen($newPassword) < 8) {
            accountResponse(['error' => 'The new password must be at least 8 characters.'], 400);
        }

        $stmt = $conn->prepare('SELECT email, password FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $account = $stmt->fetch();
        if (!$account) {
            accountResponse(['error' => 'Account not found.'], 404);
        }
        $changesCredentials = $email !== $account['email'] || $newPassword !== '';
        if ($changesCredentials && ($currentPassword === '' || !password_verify($currentPassword, $account['password']))) {
            accountResponse(['error' => 'Enter your current password to change account credentials.'], 403);
        }

        try {
            $conn->beginTransaction();
            $conn->prepare('INSERT IGNORE INTO account_preferences (user_id) VALUES (?)')->execute([$userId]);
            $conn->prepare("
                UPDATE account_preferences
                SET discoverable = ?, allow_friend_requests = ?,
                    notify_friend_requests = ?, notify_messages = ?, notify_reactions = ?, notify_calls = ?,
                    notify_push = ?, notify_email = ?, default_post_visibility = ?, personal_info_visibility = ?
                WHERE user_id = ?
            ")->execute(array_merge(
                $preferenceValues,
                [$defaultPostVisibility, $personalInfoVisibility, $userId]
            ));
            if ($email !== $account['email'] && $newPassword !== '') {
                $conn->prepare('UPDATE users SET email = ?, password = ? WHERE id = ?')
                    ->execute([$email, password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
            } elseif ($email !== $account['email']) {
                $conn->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$email, $userId]);
            } elseif ($newPassword !== '') {
                $conn->prepare('UPDATE users SET password = ? WHERE id = ?')
                    ->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
            }
            $conn->commit();
        } catch (PDOException $error) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            if ($error->getCode() === '23000') {
                accountResponse(['error' => 'That email address is already in use.'], 409);
            }
            throw $error;
        } catch (Throwable $error) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $error;
        }
        accountResponse(['status' => 'success', 'email' => $email]);
    }

    if ($action === 'upload_cover' && $method === 'POST') {
        $file = $_FILES['cover_photo'] ?? null;
        if (!$file || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            accountResponse(['error' => 'Choose a banner image to upload.'], 400);
        }
        if ($file['size'] > 5 * 1024 * 1024) {
            accountResponse(['error' => 'Banner images must be 5 MB or smaller.'], 400);
        }

        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->file($file['tmp_name']);
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif'
        ];
        if (!isset($extensions[$mimeType])) {
            accountResponse(['error' => 'Use a JPEG, PNG, WebP, or GIF banner image.'], 400);
        }

        $uploadDirectory = __DIR__ . '/uploads';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            throw new RuntimeException('Could not create the image upload directory.');
        }
        $filename = 'cover-' . $userId . '-' . bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
        $destination = $uploadDirectory . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException('Could not save the uploaded banner image.');
        }

        $coverPhoto = 'php/uploads/' . $filename;
        $stmt = $conn->prepare('SELECT cover_photo FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $oldCoverPhoto = $stmt->fetchColumn();
        $stmt = $conn->prepare('UPDATE users SET cover_photo = ? WHERE id = ?');
        $stmt->execute([$coverPhoto, $userId]);
        if ($oldCoverPhoto && strpos($oldCoverPhoto, 'php/uploads/cover-' . $userId . '-') === 0) {
            $oldPath = __DIR__ . '/uploads/' . basename($oldCoverPhoto);
            if (is_file($oldPath) && !unlink($oldPath)) {
                error_log('Could not remove replaced banner image: ' . $oldPath);
            }
        }
        accountResponse(['status' => 'success', 'cover_photo' => $coverPhoto]);
    }

    if ($action === 'upload_avatar' && $method === 'POST') {
        $file = $_FILES['avatar'] ?? null;
        if (!$file || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            accountResponse(['error' => 'Choose a profile photo to upload.'], 400);
        }
        if ($file['size'] > 5 * 1024 * 1024) {
            accountResponse(['error' => 'Profile photos must be 5 MB or smaller.'], 400);
        }

        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->file($file['tmp_name']);
        $extensions = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif'
        ];
        if (!isset($extensions[$mimeType])) {
            accountResponse(['error' => 'Use a JPEG, PNG, WebP, or GIF profile photo.'], 400);
        }

        $uploadDirectory = __DIR__ . '/uploads';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            throw new RuntimeException('Could not create the profile photo directory.');
        }
        $filename = 'avatar-' . $userId . '-' . bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
        $destination = $uploadDirectory . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException('Could not save the profile photo.');
        }

        $avatar = 'php/uploads/' . $filename;
        $stmt = $conn->prepare('SELECT avatar FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $oldAvatar = $stmt->fetchColumn();
        $stmt = $conn->prepare('UPDATE users SET avatar = ? WHERE id = ?');
        $stmt->execute([$avatar, $userId]);
        if ($oldAvatar && strpos($oldAvatar, 'php/uploads/avatar-' . $userId . '-') === 0) {
            $oldPath = __DIR__ . '/uploads/' . basename($oldAvatar);
            if (is_file($oldPath) && !unlink($oldPath)) {
                error_log('Could not remove replaced profile photo: ' . $oldPath);
            }
        }
        accountResponse(['status' => 'success', 'avatar' => $avatar]);
    }

    if ($action === 'search' && $method === 'GET') {
        $query = trim($_GET['q'] ?? '');
        if (strlen($query) < 2) accountResponse(['users' => []]);
        $like = '%' . $query . '%';
        $stmt = $conn->prepare("SELECT u.id, u.username, u.display_name, u.bio, u.avatar, u.work, u.location, u.password,
            f.id AS friendship_id, f.requester_id, f.status,
            COALESCE(p.personal_info_visibility, 'public') AS personal_info_visibility
            FROM users u
            LEFT JOIN friendships f ON f.user_low = LEAST(?, u.id) AND f.user_high = GREATEST(?, u.id)
            LEFT JOIN account_preferences p ON p.user_id = u.id
            WHERE u.id <> ? AND (COALESCE(p.discoverable, 1) = 1 OR f.status = 'accepted')
                AND (u.username LIKE ? OR u.display_name LIKE ?)
            ORDER BY u.username LIMIT 30");
        $stmt->execute([$userId, $userId, $userId, $like, $like]);
        $users = [];
        foreach ($stmt->fetchAll() as $row) {
            if (password_get_info($row['password'])['algoName'] === 'unknown') continue;
            $user = publicUser($row, canViewPersonalInfo(
                $row['personal_info_visibility'],
                $userId,
                $row['id'],
                $row['status'] === 'accepted'
            ));
            $user['friendship_status'] = $row['status'];
            $user['request_direction'] = $row['status'] ? ((int)$row['requester_id'] === $userId ? 'outgoing' : 'incoming') : null;
            $users[] = $user;
        }
        accountResponse(['users' => $users]);
    }

    if ($action === 'friends' && $method === 'GET') {
        $stmt = $conn->prepare("SELECT u.id, u.username, u.display_name, u.bio, u.avatar, u.work, u.location,
            f.id AS friendship_id, f.status, f.requester_id,
            COALESCE(p.personal_info_visibility, 'public') AS personal_info_visibility
            FROM friendships f
            JOIN users u ON u.id = IF(f.requester_id = ?, f.addressee_id, f.requester_id)
            LEFT JOIN account_preferences p ON p.user_id = u.id
            WHERE f.requester_id = ? OR f.addressee_id = ?
            ORDER BY f.status = 'pending' DESC, u.username");
        $stmt->execute([$userId, $userId, $userId]);
        $friends = [];
        foreach ($stmt->fetchAll() as $row) {
            $friend = publicUser($row, canViewPersonalInfo(
                $row['personal_info_visibility'],
                $userId,
                $row['id'],
                $row['status'] === 'accepted'
            ));
            $friend['friendship_id'] = (int)$row['friendship_id'];
            $friend['friendship_status'] = $row['status'];
            $friend['request_direction'] = (int)$row['requester_id'] === $userId ? 'outgoing' : 'incoming';
            $friends[] = $friend;
        }
        accountResponse(['friends' => $friends]);
    }

    if ($action === 'notifications' && $method === 'GET') {
        $notifications = [];
        $conn->prepare('INSERT IGNORE INTO account_preferences (user_id) VALUES (?)')->execute([$userId]);
        $stmt = $conn->prepare('SELECT notify_friend_requests, notify_messages FROM account_preferences WHERE user_id = ?');
        $stmt->execute([$userId]);
        $notificationPreferences = $stmt->fetch();
        if (!$notificationPreferences) {
            accountResponse(['error' => 'Could not load notification preferences.'], 500);
        }

        if ((bool)$notificationPreferences['notify_friend_requests']) {
            $stmt = $conn->prepare("SELECT u.id, u.username, u.display_name, u.avatar, f.created_at
                FROM friendships f JOIN users u ON u.id = f.requester_id
                WHERE f.addressee_id = ? AND f.status = 'pending' AND f.seen_at IS NULL
                ORDER BY f.created_at DESC LIMIT 20");
            $stmt->execute([$userId]);
            foreach ($stmt->fetchAll() as $row) {
                $notifications[] = [
                    'type' => 'friend', 'user_id' => (int)$row['id'],
                    'username' => $row['username'], 'display_name' => $row['display_name'],
                    'avatar' => $row['avatar'], 'text' => 'sent you a friend request',
                    'created_at' => $row['created_at']
                ];
            }
        }

        if ((bool)$notificationPreferences['notify_messages']) {
            $stmt = $conn->prepare("SELECT u.id, u.username, u.display_name, u.avatar,
                    unread.unread_count, latest.created_at,
                    CASE
                        WHEN latest.deleted_at IS NOT NULL THEN 'Message deleted'
                        WHEN latest.content <> '' THEN latest.content
                        WHEN latest.attachment_type IS NOT NULL THEN CONCAT('Sent a ', latest.attachment_type)
                        ELSE 'Sent an attachment'
                    END AS preview
                FROM (
                    SELECT sender_id, COUNT(*) AS unread_count, MAX(id) AS latest_id
                    FROM messages
                    WHERE receiver_id = ? AND read_at IS NULL
                    GROUP BY sender_id
                ) unread
                JOIN messages latest ON latest.id = unread.latest_id
                JOIN users u ON u.id = unread.sender_id
                ORDER BY latest.id DESC LIMIT 20");
            $stmt->execute([$userId]);
            foreach ($stmt->fetchAll() as $row) {
                $count = (int)$row['unread_count'];
                $notifications[] = [
                    'type' => 'message', 'user_id' => (int)$row['id'],
                    'username' => $row['username'], 'display_name' => $row['display_name'],
                    'avatar' => $row['avatar'],
                    'unread_count' => $count, 'preview' => $row['preview'],
                    'text' => 'sent you ' . $count . ' unread message' . ($count === 1 ? '' : 's'),
                    'created_at' => $row['created_at']
                ];
            }
        }
        usort($notifications, function ($left, $right) {
            return strtotime($right['created_at']) <=> strtotime($left['created_at']);
        });
        accountResponse(['notifications' => $notifications]);
    }

    if ($action === 'mark_read' && $method === 'POST') {
        $senderId = (int)($data['sender_id'] ?? 0);
        if ($senderId) {
            $stmt = $conn->prepare('UPDATE messages SET read_at = CURRENT_TIMESTAMP WHERE receiver_id = ? AND sender_id = ? AND read_at IS NULL');
            $stmt->execute([$userId, $senderId]);
            $stmt = $conn->prepare("UPDATE friendships SET seen_at = COALESCE(seen_at, CURRENT_TIMESTAMP) WHERE addressee_id = ? AND requester_id = ? AND status = 'pending'");
            $stmt->execute([$userId, $senderId]);
        } else {
            $stmt = $conn->prepare('UPDATE messages SET read_at = CURRENT_TIMESTAMP WHERE receiver_id = ? AND read_at IS NULL');
            $stmt->execute([$userId]);
            $stmt = $conn->prepare("UPDATE friendships SET seen_at = CURRENT_TIMESTAMP WHERE addressee_id = ? AND status = 'pending' AND seen_at IS NULL");
            $stmt->execute([$userId]);
        }
        accountResponse(['status' => 'success']);
    }

    if ($action === 'request' && $method === 'POST') {
        $otherId = (int)($data['user_id'] ?? 0);
        if (!$otherId || $otherId === $userId) accountResponse(['error' => 'Choose another user to add.'], 400);
        $stmt = $conn->prepare('SELECT id, password FROM users WHERE id = ?');
        $stmt->execute([$otherId]);
        $target = $stmt->fetch();
        if (!$target || password_get_info($target['password'])['algoName'] === 'unknown') {
            accountResponse(['error' => 'User not found.'], 404);
        }
        if (findFriendship($conn, $userId, $otherId)) accountResponse(['error' => 'A friend request or friendship already exists.'], 409);
        $conn->prepare('INSERT IGNORE INTO account_preferences (user_id) VALUES (?)')->execute([$otherId]);
        $stmt = $conn->prepare('SELECT allow_friend_requests FROM account_preferences WHERE user_id = ?');
        $stmt->execute([$otherId]);
        if (!(bool)$stmt->fetchColumn()) {
            accountResponse(['error' => 'This user is not accepting friend requests.'], 403);
        }
        $stmt = $conn->prepare("INSERT INTO friendships (user_low, user_high, requester_id, addressee_id, status) VALUES (LEAST(?, ?), GREATEST(?, ?), ?, ?, 'pending')");
        $stmt->execute([$userId, $otherId, $userId, $otherId, $userId, $otherId]);
        accountResponse(['status' => 'success', 'message' => 'Friend request sent.'], 201);
    }

    if ($action === 'accept' && $method === 'POST') {
        $otherId = (int)($data['user_id'] ?? 0);
        $stmt = $conn->prepare("UPDATE friendships SET status = 'accepted', seen_at = COALESCE(seen_at, CURRENT_TIMESTAMP) WHERE requester_id = ? AND addressee_id = ? AND status = 'pending'");
        $stmt->execute([$otherId, $userId]);
        if (!$stmt->rowCount()) accountResponse(['error' => 'Incoming friend request not found.'], 404);
        accountResponse(['status' => 'success', 'message' => 'Friend request accepted.']);
    }

    if ($action === 'messages' && $method === 'GET') {
        $otherId = (int)($_GET['user_id'] ?? 0);
        requireFriendship($conn, $userId, $otherId);
        $readStmt = $conn->prepare('UPDATE messages SET read_at = CURRENT_TIMESTAMP WHERE receiver_id = ? AND sender_id = ? AND read_at IS NULL');
        $readStmt->execute([$userId, $otherId]);
        $stmt = $conn->prepare("SELECT id, sender_id, receiver_id, content, created_at FROM messages
            WHERE (sender_id = ? AND receiver_id = ?) OR (sender_id = ? AND receiver_id = ?)
            ORDER BY id DESC LIMIT 200");
        $stmt->execute([$userId, $otherId, $otherId, $userId]);
        accountResponse(['messages' => array_reverse($stmt->fetchAll())]);
    }

    if ($action === 'message' && $method === 'POST') {
        $otherId = (int)($data['user_id'] ?? 0);
        $content = trim($data['content'] ?? '');
        requireFriendship($conn, $userId, $otherId);
        if ($content === '' || strlen($content) > 5000) accountResponse(['error' => 'Message must be between 1 and 5000 characters.'], 400);
        $stmt = $conn->prepare('INSERT INTO messages (sender_id, receiver_id, content) VALUES (?, ?, ?)');
        $stmt->execute([$userId, $otherId, $content]);
        accountResponse(['status' => 'success', 'message_id' => (int)$conn->lastInsertId()], 201);
    }

    accountResponse(['error' => 'Unknown action or method.'], 404);
} catch (Throwable $e) {
    error_log('Hive account API error: ' . $e->getMessage());
    accountResponse(['error' => 'The account service could not complete the request. Check the database configuration.'], 500);
}
