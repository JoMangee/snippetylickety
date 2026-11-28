<?php
declare(strict_types=1);

/**
 * PocketSmith MCP Bridge Helpers
 */

function pocketsmith_load_env(string $path): array {
    if (!file_exists($path)) {
        return [];
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $config = [];

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (strpos($line, '=') === false) {
            continue;
        }

        [$name, $value] = explode('=', $line, 2);
        $name = strtolower(trim($name));
        $value = trim($value, " \t\n\r\0\x0B\"");

        // Store original normalized key and prefix-stripped key.
        $config[$name] = $value;
        $config[preg_replace('/^pocketsmith_/i', '', $name)] = $value;
    }

    return $config;
}

function pocketsmith_load_env_from_all_paths(): array {
    $paths = [
        __DIR__ . '/../.env',
        dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __DIR__)) . '/.env',
        __DIR__ . '/.env',
    ];

    foreach ($paths as $path) {
        if (file_exists($path)) {
            return pocketsmith_load_env($path);
        }
    }

    return [];
}

function pocketsmith_get_config(): array {
    $env = pocketsmith_load_env_from_all_paths();
    return [
        'developer_key' => $env['developer_key'] ?? '',
        'redirect_uri' => $env['redirect_uri'] ?? '',
        'bot_secret' => $env['bot_secret'] ?? '',
        'token_window' => (int)($env['token_window'] ?? 900),
        'session_dir' => $env['session_dir'] ?? __DIR__,
    ];
}

function pocketsmith_generate_pkce(): array {
    $verifier = bin2hex(random_bytes(32));
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    return ['verifier' => $verifier, 'challenge' => $challenge];
}

function pocketsmith_auth_url(?string $clientId = null, ?string $redirectUri = null, ?string $challenge = null, ?string $state = null): string {
    $config = pocketsmith_get_config();
    $pkce = pocketsmith_generate_pkce();

    $params = [
        'client_id' => $clientId ?? '',
        'redirect_uri' => $redirectUri ?? $config['redirect_uri'],
        'response_type' => 'code',
        'code_challenge' => $challenge ?? $pkce['challenge'],
        'code_challenge_method' => 'S256',
        'mode' => 'readonly',
        'state' => $state ?? bin2hex(random_bytes(16)),
    ];

    return 'https://mcp-readonly.pocketsmith.com/oauth/authorize?' . http_build_query($params);
}

function pocketsmith_register_client(string $redirectUri): array {
    if (!function_exists('curl_init')) {
        return ['error' => 'Client registration requires the PHP cURL extension.'];
    }
    $ch = curl_init('https://mcp-readonly.pocketsmith.com/oauth/register');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Accept: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'client_name' => 'PocketSmith MCP Bridge',
        'redirect_uris' => [$redirectUri],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ]));
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        return ['error' => 'Client registration request failed: ' . $error];
    }
    $result = json_decode($response, true);
    if ($status < 200 || $status >= 300 || !is_array($result) || empty($result['client_id']) || !is_string($result['client_id'])) {
        return ['error' => 'Client registration failed (HTTP ' . $status . ').'];
    }
    return ['client_id' => $result['client_id']];
}

function pocketsmith_exchange_token(string $code): array {
    if (!function_exists('curl_init')) {
        error_log('PocketSmith token exchange requires the PHP cURL extension');
        return ['error' => 'PHP cURL extension missing'];
    }
    $config = pocketsmith_get_config();
    $session = pocketsmith_load_session();

    $ch = curl_init('https://mcp-readonly.pocketsmith.com/oauth/token');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'grant_type' => 'authorization_code',
        'client_id' => $session['oauth_client_id'] ?? '',
        'code' => $code,
        'redirect_uri' => $config['redirect_uri'],
        'code_verifier' => $session['verifier'] ?? '',
    ]));
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        error_log('PocketSmith token exchange request failed: ' . $error);
        return ['error' => 'Token exchange request failed'];
    }
    $result = json_decode($response, true);
    if ($status < 200 || $status >= 300 || !is_array($result)) {
        error_log('PocketSmith token exchange failed with HTTP status ' . $status);
        return ['error' => 'Token exchange failed'];
    }
    return $result;
}

function pocketsmith_mcp_request(string $token, string $method, array $params = [], bool $raw = false): array {
    $send = function (array $body) use ($token): array {
        $payload = json_encode($body);
        $ch = curl_init('https://mcp-readonly.pocketsmith.com/mcp');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
            'Authorization: Bearer ' . $token,
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'status' => $httpCode,
            'response_raw' => $response,
            'response_json' => json_decode((string)$response, true),
            'payload' => $payload,
            'error' => $error,
        ];
    };

    // 1) Try direct tool method style: { method: "list_accounts", params: {...} }
    $direct = $send([
        'jsonrpc' => '2.0',
        'method' => $method,
        'params' => (object)$params,
        'id' => uniqid(),
    ]);

    if ($direct['response_raw'] === false) {
        return ['status' => 0, 'error' => $direct['error']];
    }

    $directErrorCode = $direct['response_json']['error']['code'] ?? null;
    $directErrorMsg = (string)($direct['response_json']['error']['message'] ?? '');
    $methodNotFound = ($directErrorCode === -32601) || stripos($directErrorMsg, 'method not found') !== false;

    // 2) Fallback to MCP tools/call style when method name is not found.
    if ($methodNotFound) {
        $fallback = $send([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => [
                'name' => $method,
                'arguments' => (object)$params,
            ],
            'id' => uniqid(),
        ]);

        if ($fallback['response_raw'] !== false) {
            if ($raw) {
                return [
                    'status' => $fallback['status'],
                    'response' => $fallback['response_raw'],
                    'payload' => $fallback['payload'],
                    'error' => $fallback['error'],
                ];
            }
            return ['status' => $fallback['status'], 'response' => $fallback['response_json']];
        }
    }

    if ($raw) {
        return [
            'status' => $direct['status'],
            'response' => $direct['response_raw'],
            'payload' => $direct['payload'],
            'error' => $direct['error'],
        ];
    }

    return ['status' => $direct['status'], 'response' => $direct['response_json']];
}

function pocketsmith_save_session(array $session, ?string $sessionDir = null): void {
    $config = pocketsmith_get_config();
    $dir = $sessionDir ?? $config['session_dir'];

    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Unable to create session directory');
    }

    if (!isset($session['created_at'])) {
        $session['created_at'] = time();
    }

    $filename = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ps_session.json';
    $json = json_encode($session);
    if ($json === false || file_put_contents($filename, base64_encode($json), LOCK_EX) === false) {
        throw new RuntimeException('Unable to save session');
    }
}

function pocketsmith_load_session(?string $sessionDir = null): array {
    $config = pocketsmith_get_config();
    $dir = $sessionDir ?? $config['session_dir'];
    $filename = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ps_session.json';

    if (!file_exists($filename)) {
        return [];
    }

    $encoded = file_get_contents($filename);
    $decoded = base64_decode((string)$encoded, true);
    if ($decoded === false) {
        return [];
    }

    return json_decode($decoded, true) ?? [];
}

function pocketsmith_get_valid_token(): ?string {
    $session = pocketsmith_load_session();
    if (!isset($session['access_token'], $session['expires_in'], $session['created_at'])) {
        return null;
    }

    if (time() > ((int)$session['created_at'] + (int)$session['expires_in'] - 60)) {
        return null;
    }

    return (string)$session['access_token'];
}

function pocketsmith_format_html(string $body): string {
    return "<!doctype html>\n<html lang=\"en\">\n<head>\n"
        . "<meta charset=\"utf-8\">\n<title>PocketSmith bridge response</title>\n"
        . "</head>\n<body>\n<pre>"
        . htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . "</pre>\n</body>\n</html>\n";
}

// Forwards query params (minus bridge-control keys) as MCP tool arguments, so any tool's own filters just work.
function pocketsmith_build_tool_args(array $get): array {
    $reserved = ['action', 'secret', 'bot_token', 'output_format'];
    $intFields = [
        'user_id', 'page', 'interval', 'account_id', 'category_id',
        'transaction_account_id', 'uncategorised', 'needs_review',
        'since_id', 'per_page', 'limit',
    ];

    $args = [];
    foreach ($get as $key => $value) {
        if (in_array($key, $reserved, true) || !is_scalar($value)) {
            continue;
        }
        if (in_array($key, $intFields, true) && is_numeric($value)) {
            $args[$key] = (int)$value;
        } else {
            $args[$key] = trim((string)$value);
        }
    }

    return $args;
}

// Unwraps a decoded pocketsmith_mcp_request() response into a plain items array.
// The real MCP tools/call envelope nests JSON as result.content[0].text, prefixed with
// a "Page X of Y (N total)" header line before the actual JSON array/object.
function pocketsmith_extract_mcp_items(array $response): array {
    $result = $response['result'] ?? null;
    if (!is_array($result)) {
        return [];
    }

    // Direct JSON-RPC method style: result is already the plain list of items.
    if ($result === array_values($result)) {
        return $result;
    }

    $text = $result['content'][0]['text'] ?? null;
    if (!is_string($text)) {
        return [];
    }

    $jsonStart = strcspn($text, '[{');
    $decoded = json_decode(substr($text, $jsonStart), true);

    return is_array($decoded) ? $decoded : [];
}

// Client-side filtering for tools (like list_transaction_accounts) that don't support server-side filters.
function pocketsmith_filter_transaction_accounts(array $accounts, array $get): array {
    if (isset($get['account_id']) && is_numeric($get['account_id'])) {
        $accountId = (int)$get['account_id'];
        $accounts = array_values(array_filter($accounts, function ($account) use ($accountId) {
            return (int)($account['id'] ?? 0) === $accountId;
        }));
    }

    if (isset($get['search']) && $get['search'] !== '') {
        $search = strtolower(trim((string)$get['search']));
        $accounts = array_values(array_filter($accounts, function ($account) use ($search) {
            $haystack = strtolower(($account['name'] ?? '') . ' ' . ($account['institution']['title'] ?? ''));
            return strpos($haystack, $search) !== false;
        }));
    }

    if (isset($get['page']) && is_numeric($get['page'])) {
        $perPage = (isset($get['per_page']) && is_numeric($get['per_page'])) ? (int)$get['per_page'] : 25;
        $page = max(1, (int)$get['page']);
        $accounts = array_slice($accounts, ($page - 1) * $perPage, $perPage);
    }

    if (isset($get['limit']) && is_numeric($get['limit'])) {
        $accounts = array_slice($accounts, 0, (int)$get['limit']);
    }

    return array_values($accounts);
}
