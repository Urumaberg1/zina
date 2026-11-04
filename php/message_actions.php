<?php
/**
 * Edit or delete a message authored by the signed-in conversation participant.
 */
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
startAppSession();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'Method not allowed.'], 405);
}
$userId = requireAuthenticatedUser();
$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    jsonResponse(['error' => 'Send a valid message action.'], 400);
}
$messageId = filter_var($data['message_id'] ?? null, FILTER_VALIDATE_INT);
$action = $data['action'] ?? '';
if (!$messageId || !in_array($action, ['edit', 'delete', 'react'], true)) {
    jsonResponse(['error' => 'Choose a valid message action.'], 400);
}

function publishMessageEvent($conn, $recipientIds, $eventType, $payload) {
    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($encoded === false) {
        throw new RuntimeException('Could not encode the real-time message event.');
    }
    $stmt = $conn->prepare('
        INSERT INTO realtime_events (user_id, event_type, payload)
        VALUES (?, ?, ?)
    ');
    foreach (array_unique(array_map('intval', $recipientIds)) as $recipientId) {
        if ($recipientId !== (int)$payload['actor_id']) {
            $stmt->execute([$recipientId, $eventType, $encoded]);
        }
    }
}

try {
    $conn = initDatabase();
    $stmt = $conn->prepare('
        SELECT id, sender_id, receiver_id, group_id, attachment_path, deleted_at
        FROM messages
        WHERE id = ?
    ');
    $stmt->execute([$messageId]);
    $message = $stmt->fetch();
    if (!$message) {
        jsonResponse(['error' => 'Message not found.'], 404);
    }
    if ($action !== 'react' && (int)$message['sender_id'] !== $userId) {
        jsonResponse(['error' => 'You can only edit or delete your own messages.'], 403);
    }
    if ($action !== 'react' && $message['deleted_at'] !== null) {
        jsonResponse(['error' => 'This message has already been deleted.'], 409);
    }

    if ($message['group_id'] !== null) {
        $groupId = (int)$message['group_id'];
        $memberStmt = $conn->prepare('SELECT 1 FROM group_members WHERE group_id = ? AND user_id = ?');
        $memberStmt->execute([$groupId, $userId]);
        $recipientStmt = $conn->prepare('SELECT user_id FROM group_members WHERE group_id = ? AND user_id <> ?');
        $recipientStmt->execute([$groupId, $userId]);
        $recipientIds = array_column($recipientStmt->fetchAll(), 'user_id');
        $chatId = 'group_' . $groupId;
    } else {
        $senderId = (int)$message['sender_id'];
        $receiverId = (int)$message['receiver_id'];
        if ($senderId === $userId) {
            $otherId = $receiverId;
        } elseif ($receiverId === $userId) {
            $otherId = $senderId;
        } else {
            jsonResponse(['error' => 'You are not a participant in this conversation.'], 403);
        }
        if ($otherId === $userId || !$otherId) {
            jsonResponse(['error' => 'Invalid direct conversation.'], 400);
        }
        $memberStmt = $conn->prepare("
            SELECT 1 FROM friendships
            WHERE user_low = LEAST(?, ?) AND user_high = GREATEST(?, ?)
                AND status = 'accepted'
        ");
        $memberStmt->execute([$userId, $otherId, $userId, $otherId]);
        $recipientIds = [$otherId];
        $chatId = 'user_' . $userId;
    }
    if (!$memberStmt->fetch()) {
        jsonResponse(['error' => 'You no longer have access to this conversation.'], 403);
    }
    $actorStmt = $conn->prepare('SELECT display_name FROM users WHERE id = ?');
    $actorStmt->execute([$userId]);
    $eventPayload = [
        'message_id' => (int)$messageId,
        'chat_id' => $chatId,
        'author_id' => (int)$message['sender_id'],
        'actor_id' => $userId,
        'actor_name' => (string)$actorStmt->fetchColumn()
    ];

    if ($action === 'react') {
        if ($message['deleted_at'] !== null) {
            jsonResponse(['error' => 'Deleted messages cannot be reacted to.'], 409);
        }
        $reaction = $data['reaction'] ?? null;
        $allowedReactions = [
            'like', 'love', 'haha', 'wow', 'sad', 'angry', 'celebrate', 'clap', 'fire',
            'think', 'smile', 'laugh', 'cry', 'cool', 'party', 'pray', 'hundred',
            'eyes', 'heart_eyes', 'wink', 'grin', 'hug', 'rocket', 'sparkles'
        ];
        if ($reaction !== null && $reaction !== '' &&
            (!is_string($reaction) || !in_array($reaction, $allowedReactions, true))) {
            jsonResponse(['error' => 'Choose a valid message reaction.'], 400);
        }
        $conn->beginTransaction();
        if ($reaction === null || $reaction === '') {
            $reactionStmt = $conn->prepare('DELETE FROM message_reactions WHERE message_id = ? AND user_id = ?');
            $reactionStmt->execute([$messageId, $userId]);
        } else {
            $reactionStmt = $conn->prepare('
                INSERT INTO message_reactions (message_id, user_id, reaction) VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE reaction = VALUES(reaction), created_at = CURRENT_TIMESTAMP
            ');
            $reactionStmt->execute([$messageId, $userId, $reaction]);
        }
        publishMessageEvent($conn, $recipientIds, 'message_reaction', array_merge($eventPayload, [
            'reaction' => $reaction ?: null
        ]));
        $conn->commit();
        jsonResponse(['status' => 'success', 'message_id' => $messageId, 'reaction' => $reaction ?: null]);
    }

    if ($action === 'edit') {
        $content = $data['content'] ?? null;
        if (!is_string($content)) {
            jsonResponse(['error' => 'Message content must be text.'], 400);
        }
        $content = trim($content);
        if ($content === '' || strlen($content) > 5000) {
            jsonResponse(['error' => 'Edited messages must be between 1 and 5000 characters.'], 400);
        }
        $conn->beginTransaction();
        $stmt = $conn->prepare('UPDATE messages SET content = ?, edited_at = CURRENT_TIMESTAMP WHERE id = ? AND sender_id = ? AND deleted_at IS NULL');
        $stmt->execute([$content, $messageId, $userId]);
        publishMessageEvent($conn, $recipientIds, 'message_updated', $eventPayload);
        $conn->commit();
        jsonResponse(['status' => 'success', 'message_id' => $messageId, 'content' => $content]);
    }

    $conn->beginTransaction();
    $stmt = $conn->prepare("
        UPDATE messages
        SET content = '', attachment_path = NULL, attachment_type = NULL,
            attachment_name = NULL, deleted_at = CURRENT_TIMESTAMP
        WHERE id = ? AND sender_id = ? AND deleted_at IS NULL
    ");
    $stmt->execute([$messageId, $userId]);
    $conn->prepare('DELETE FROM message_reactions WHERE message_id = ?')->execute([$messageId]);
    publishMessageEvent($conn, $recipientIds, 'message_deleted', $eventPayload);
    $conn->commit();
    if ($message['attachment_path']) {
        $filePath = __DIR__ . '/uploads/messages/' . basename($message['attachment_path']);
        if (is_file($filePath) && !unlink($filePath)) {
            error_log('Could not remove deleted message attachment: ' . $filePath);
        }
    }
    jsonResponse(['status' => 'success', 'message_id' => $messageId]);
} catch (Throwable $error) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('Message action API error: ' . $error->getMessage());
    jsonResponse(['error' => 'The message could not be updated.'], 500);
}
?>