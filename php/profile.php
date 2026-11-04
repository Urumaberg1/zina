<?php
/**
 * Hive - User & Profile API
 * Handles user creation, listing, and updates
 */

require_once 'config.php';
setCorsHeaders();
startAppSession();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$method = $_SERVER['REQUEST_METHOD'];

function profileCanViewPersonalInfo($visibility, $viewerId, $profileUserId, $isFriend = false) {
    if ((int)$viewerId === (int)$profileUserId || $visibility === 'public') return true;
    return $visibility === 'friends' && $isFriend;
}

switch ($method) {
    case 'GET':
        handleGet();
        break;
    case 'POST':
        handleCreateOrUpdate();
        break;
    default:
        jsonResponse(['error' => 'Method not allowed'], 405);
}

function handleGet() {
    if (isset($_GET['user_id']) && !filter_var($_GET['user_id'], FILTER_VALIDATE_INT)) {
        jsonResponse(['error' => 'A valid profile ID is required.'], 400);
    }
    $requestedId = filter_var($_GET['user_id'] ?? null, FILTER_VALIDATE_INT);
    $userId = $requestedId ?: ($_SESSION['user_id'] ?? null);
    $conn = initDatabase();
    if ($userId) {
        $stmt = $conn->prepare("
            SELECT id, username, display_name, bio, avatar, cover_photo, profile_effect,
                work, education, location, relationship, created_at
            FROM users
            WHERE id = ?
        ");
        $stmt->execute([(int)$userId]);
        $user = $stmt->fetch();
        if (!$user) {
            jsonResponse(['error' => 'Profile not found.'], 404);
        }
        $conn->prepare('INSERT IGNORE INTO account_preferences (user_id) VALUES (?)')->execute([(int)$userId]);
        $visibilityStmt = $conn->prepare('SELECT personal_info_visibility FROM account_preferences WHERE user_id = ?');
        $visibilityStmt->execute([(int)$userId]);
        $personalInfoVisibility = $visibilityStmt->fetchColumn();
        $viewerId = (int)($_SESSION['user_id'] ?? 0);
        $canSeePersonalInfo = $viewerId === (int)$userId || $personalInfoVisibility === 'public';
        if (!$canSeePersonalInfo && $personalInfoVisibility === 'friends' && $viewerId > 0) {
            $friendship = $conn->prepare("
                SELECT 1 FROM friendships
                WHERE status = 'accepted'
                    AND user_low = LEAST(?, ?)
                    AND user_high = GREATEST(?, ?)
            ");
            $friendship->execute([$viewerId, (int)$userId, $viewerId, (int)$userId]);
            $canSeePersonalInfo = (bool)$friendship->fetchColumn();
        }
        if (!$canSeePersonalInfo) {
            foreach (['bio', 'work', 'education', 'location', 'relationship'] as $field) {
                $user[$field] = '';
            }
        }
        $friendCount = $conn->prepare("
            SELECT COUNT(*) FROM friendships
            WHERE status = 'accepted' AND (user_low = ? OR user_high = ?)
        ");
        $friendCount->execute([(int)$userId, (int)$userId]);
        $user['friends_count'] = (int)$friendCount->fetchColumn();
        $friendsStmt = $conn->prepare("
            SELECT u.id, u.username, u.display_name, u.avatar, u.work, u.location,
                COALESCE(friend_preferences.personal_info_visibility, 'public') AS personal_info_visibility,
                EXISTS(
                    SELECT 1 FROM friendships viewer_friendships
                    WHERE viewer_friendships.status = 'accepted'
                        AND viewer_friendships.user_low = LEAST(?, u.id)
                        AND viewer_friendships.user_high = GREATEST(?, u.id)
                ) AS viewer_is_friend
            FROM friendships f
            JOIN users u ON u.id = IF(f.user_low = ?, f.user_high, f.user_low)
            LEFT JOIN account_preferences friend_preferences ON friend_preferences.user_id = u.id
            WHERE f.status = 'accepted' AND (f.user_low = ? OR f.user_high = ?)
            ORDER BY u.display_name
        ");
        $friendsStmt->execute([$viewerId, $viewerId, (int)$userId, (int)$userId, (int)$userId]);
        $friends = $friendsStmt->fetchAll();
        foreach ($friends as &$friend) {
            if (!profileCanViewPersonalInfo(
                $friend['personal_info_visibility'],
                $viewerId,
                $friend['id'],
                (bool)$friend['viewer_is_friend']
            )) {
                $friend['work'] = '';
                $friend['location'] = '';
            }
            unset($friend['personal_info_visibility'], $friend['viewer_is_friend']);
        }
        unset($friend);
        jsonResponse([
            'status' => 'success',
            'user' => $user,
            'friends' => $friends,
            'is_owner' => !empty($_SESSION['user_id']) && (int)$_SESSION['user_id'] === (int)$userId
        ]);
    }

    $viewerId = (int)($_SESSION['user_id'] ?? 0);
    $viewerFriendCondition = $viewerId > 0
        ? "EXISTS(
            SELECT 1 FROM friendships viewer_friendships
            WHERE viewer_friendships.status = 'accepted'
                AND viewer_friendships.user_low = LEAST($viewerId, u.id)
                AND viewer_friendships.user_high = GREATEST($viewerId, u.id)
        )"
        : '0';
    $stmt = $conn->query("
        SELECT u.id, u.username, u.display_name, u.bio, u.avatar, u.work, u.location,
            COALESCE(p.personal_info_visibility, 'public') AS personal_info_visibility,
            $viewerFriendCondition AS viewer_is_friend
        FROM users u
        LEFT JOIN account_preferences p ON p.user_id = u.id
        ORDER BY u.id DESC LIMIT 50
    ");
    $users = $stmt->fetchAll();
    foreach ($users as &$user) {
        if (!profileCanViewPersonalInfo(
            $user['personal_info_visibility'],
            $viewerId,
            $user['id'],
            (bool)$user['viewer_is_friend']
        )) {
            foreach (['bio', 'work', 'location'] as $field) $user[$field] = '';
        }
        unset($user['personal_info_visibility'], $user['viewer_is_friend']);
    }
    unset($user);
    jsonResponse(['status' => 'success', 'users' => $users]);
}

function handleCreateOrUpdate() {
    $data = json_decode(file_get_contents('php://input'), true);

    if (empty($_SESSION['user_id'])) {
        jsonResponse(['error' => 'Please sign in to update your profile.'], 401);
    }
    if (!is_array($data) || empty($data['display_name']) || !is_string($data['display_name'])) {
        jsonResponse(['error' => 'Display name is required'], 400);
    }

    $name = trim($data['display_name']);
    $bio = is_string($data['bio'] ?? '') ? trim($data['bio'] ?? '') : '';
    $work = is_string($data['work'] ?? '') ? trim($data['work'] ?? '') : '';
    $education = is_string($data['education'] ?? '') ? trim($data['education'] ?? '') : '';
    $location = is_string($data['location'] ?? '') ? trim($data['location'] ?? '') : '';
    $relationship = is_string($data['relationship'] ?? '') ? trim($data['relationship'] ?? '') : '';
    $profileEffect = $data['profile_effect'] ?? 'none';
    $allowedEffects = ['none', 'aurora', 'neon', 'sunset', 'ocean', 'galaxy', 'emerald', 'rose', 'ember', 'prism', 'frost'];
    $allowedRelationships = ['', 'Single', 'In a relationship', 'Engaged', 'Married'];
    if ($name === '' || strlen($name) > 100) {
        jsonResponse(['error' => 'Display name must be between 1 and 100 characters.'], 400);
    }
    if (!is_string($profileEffect) || !in_array($profileEffect, $allowedEffects, true)) {
        jsonResponse(['error' => 'Choose a valid profile effect.'], 400);
    }
    if (!in_array($relationship, $allowedRelationships, true)) {
        jsonResponse(['error' => 'Choose a valid relationship status.'], 400);
    }

    $conn = initDatabase();
    $stmt = $conn->prepare('UPDATE users SET display_name = ?, bio = ?, work = ?, education = ?, location = ?, relationship = ?, profile_effect = ? WHERE id = ?');
    $stmt->execute([$name, $bio, $work, $education, $location, $relationship, $profileEffect, (int)$_SESSION['user_id']]);
    $savedUser = [
        'id' => (int)$_SESSION['user_id'],
        'display_name' => $name,
        'bio' => $bio,
        'work' => $work,
        'education' => $education,
        'location' => $location,
        'relationship' => $relationship,
        'profile_effect' => $profileEffect
    ];

    jsonResponse([
        'status' => 'success',
        'message' => 'Profile updated successfully.',
        'user' => $savedUser
    ]);
}
?>
