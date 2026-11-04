<?php
require_once __DIR__ . '/config.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

set_time_limit(0);
$listenAddress = getenv('HIVE_WS_ADDRESS') ?: 'tcp://0.0.0.0:8081';
$certificate = getenv('HIVE_WS_CERT');
$privateKey = getenv('HIVE_WS_KEY');
$contextOptions = [];
if ($certificate && $privateKey) {
    $contextOptions['ssl'] = [
        'local_cert' => $certificate,
        'local_pk' => $privateKey,
        'verify_peer' => false
    ];
    if (strpos($listenAddress, 'tcp://') === 0) {
        $listenAddress = 'tls://' . substr($listenAddress, 6);
    }
}
$context = stream_context_create($contextOptions);
$server = @stream_socket_server(
    $listenAddress,
    $errorNumber,
    $errorMessage,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context
);
if (!$server) {
    fwrite(STDERR, "Could not start the WebSocket server: $errorMessage ($errorNumber)\n");
    exit(1);
}
stream_set_blocking($server, false);

try {
    $conn = initDatabase();
    $cursor = (int)$conn->query('SELECT COALESCE(MAX(id), 0) FROM realtime_events')->fetchColumn();
} catch (Throwable $error) {
    fwrite(STDERR, "Could not initialize the WebSocket event store: {$error->getMessage()}\n");
    fclose($server);
    exit(1);
}

$clients = [];
$lastCleanup = time();
$events = $conn->prepare('
    SELECT id, user_id, event_type, payload
    FROM realtime_events
    WHERE id > ?
    ORDER BY id ASC
    LIMIT 250
');
fwrite(STDOUT, "Hive WebSocket server listening on $listenAddress\n");

while (true) {
    $read = [$server];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }
    $write = null;
    $except = null;
    $selected = @stream_select($read, $write, $except, 0, 200000);
    if ($selected === false) {
        usleep(100000);
        continue;
    }

    foreach ($read as $socket) {
        if ($socket === $server) {
            $connection = @stream_socket_accept($server, 0);
            if ($connection) {
                $client = connectRealtimeClient($connection);
                if ($client) {
                    $clients[(int)$connection] = $client;
                } else {
                    fclose($connection);
                }
            }
            continue;
        }

        $clientId = (int)$socket;
        $data = @fread($socket, 8192);
        if ($data === false || $data === '') {
            if (feof($socket)) {
                fclose($socket);
                unset($clients[$clientId]);
            }
        }
    }

    try {
        $events->execute([$cursor]);
        foreach ($events->fetchAll() as $event) {
            $cursor = (int)$event['id'];
            $frame = json_encode([
                'id' => $cursor,
                'type' => $event['event_type'],
                'data' => json_decode($event['payload'], true)
            ], JSON_UNESCAPED_UNICODE);
            if ($frame === false) {
                error_log('Could not encode a WebSocket event.');
                continue;
            }
            foreach ($clients as $clientId => $client) {
                if ($client['user_id'] !== (int)$event['user_id']) {
                    continue;
                }
                if (!writeWebSocketFrame($client['socket'], $frame)) {
                    fclose($client['socket']);
                    unset($clients[$clientId]);
                }
            }
        }
        if (time() - $lastCleanup >= 86400) {
            $conn->exec("DELETE FROM realtime_events WHERE created_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)");
            $lastCleanup = time();
        }
    } catch (Throwable $error) {
        error_log('WebSocket event delivery failed: ' . $error->getMessage());
        usleep(500000);
    }
}

function connectRealtimeClient($socket) {
    stream_set_timeout($socket, 2);
    $requestLine = fgets($socket, 2048);
    if (!$requestLine || !preg_match('/^GET \/\S* HTTP\/1\.[01]\r?\n$/', $requestLine)) {
        return null;
    }
    $headers = [];
    $headerBytes = strlen($requestLine);
    while (($line = fgets($socket, 8192)) !== false && $line !== "\r\n" && $line !== "\n") {
        $headerBytes += strlen($line);
        if ($headerBytes > 16384 || strpos($line, ':') === false) {
            return null;
        }
        [$name, $value] = explode(':', $line, 2);
        $headers[strtolower(trim($name))] = trim($value);
    }
    $webSocketKey = base64_decode($headers['sec-websocket-key'] ?? '', true);
    if ($webSocketKey === false || strlen($webSocketKey) !== 16 ||
        stripos($headers['upgrade'] ?? '', 'websocket') === false ||
        ($headers['sec-websocket-version'] ?? '') !== '13' ||
        empty($headers['host']) ||
        !realtimeOriginMatchesHost($headers['origin'] ?? '', $headers['host'])) {
        fwrite($socket, "HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n");
        return null;
    }

    $cookieName = preg_quote(session_name(), '/');
    if (!preg_match('/(?:^|;\s*)' . $cookieName . '=([^;]+)/', $headers['cookie'] ?? '', $match)) {
        fwrite($socket, "HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n");
        return null;
    }
    $sessionId = rawurldecode($match[1]);
    if (!preg_match('/^[A-Za-z0-9,-]{1,128}$/', $sessionId)) {
        fwrite($socket, "HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n");
        return null;
    }
    session_id($sessionId);
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    if (!session_start()) {
        fwrite($socket, "HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n");
        return null;
    }
    $userId = (int)($_SESSION['user_id'] ?? 0);
    session_write_close();
    if (!$userId) {
        fwrite($socket, "HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n");
        return null;
    }

    $accept = base64_encode(sha1(
        $headers['sec-websocket-key'] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11',
        true
    ));
    fwrite($socket, "HTTP/1.1 101 Switching Protocols\r\n");
    fwrite($socket, "Upgrade: websocket\r\nConnection: Upgrade\r\n");
    fwrite($socket, "Sec-WebSocket-Accept: $accept\r\n\r\n");
    stream_set_blocking($socket, false);
    return ['socket' => $socket, 'user_id' => $userId];
}

function realtimeOriginMatchesHost($origin, $host) {
    $originHost = parse_url($origin, PHP_URL_HOST);
    $requestHost = parse_url('http://' . $host, PHP_URL_HOST);
    return is_string($originHost) && is_string($requestHost) &&
        hash_equals(strtolower($requestHost), strtolower($originHost));
}

function writeWebSocketFrame($socket, $payload) {
    $length = strlen($payload);
    if ($length < 126) {
        $header = chr(0x81) . chr($length);
    } elseif ($length <= 65535) {
        $header = chr(0x81) . chr(126) . pack('n', $length);
    } else {
        $header = chr(0x81) . chr(127) . pack('NN', 0, $length);
    }
    $frame = $header . $payload;
    $written = 0;
    $frameLength = strlen($frame);
    while ($written < $frameLength) {
        $count = @fwrite($socket, substr($frame, $written));
        if ($count === false || $count === 0) {
            return false;
        }
        $written += $count;
    }
    return true;
}
