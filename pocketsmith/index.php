<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

$includePath = __DIR__ . '/includes/pocketsmith.php';
if (!file_exists($includePath)) {
    die("Missing includes");
}
require_once $includePath;

if (($_GET['output_format'] ?? '') === 'html') {
    ob_start(function (string $body): string {
        if ($body === '') {
            return $body;
        }
        header('Content-Type: text/html; charset=utf-8');
        return pocketsmith_format_html($body);
    });
}

$config = pocketsmith_get_config();
$action = $_GET['action'] ?? '';
$secret = $_GET['secret'] ?? '';
$botToken = $_GET['bot_token'] ?? '';
$botSecret = $config['bot_secret'] ?? '';
$tokenWindow = (int)($config['token_window'] ?? 900);

function pocketsmith_generate_bot_token(string $botSecret, int $window): string {
    $slot = (int)floor(time() / $window);
    return substr(hash_hmac('sha256', (string)$slot, $botSecret), 0, 24);
}

function pocketsmith_validate_bot_token(string $token, string $botSecret, int $window): bool {
    if ($token === '' || $botSecret === '') {
        return false;
    }
    $slot = (int)floor(time() / $window);
    foreach ([$slot, $slot - 1] as $s) {
        $expected = substr(hash_hmac('sha256', (string)$s, $botSecret), 0, 24);
        if (hash_equals($expected, $token)) {
            return true;
        }
    }
    return false;
}

function pocketsmith_is_authorized(string $secret, string $botToken, string $botSecret, int $tokenWindow): bool {
    if ($secret !== '' && hash_equals($botSecret, $secret)) {
        return true;
    }
    return pocketsmith_validate_bot_token($botToken, $botSecret, $tokenWindow);
}

if ($action === 'health') {
    header('Content-Type: application/json');
    echo json_encode(['status' => 'operational', 'env_loaded' => !empty($config)]);
    exit;
}

// Issue short-lived bot token (requires full secret)
if ($action === 'bot_token') {
    if ($botSecret === '' || !hash_equals($botSecret, $secret)) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized - Invalid secret']);
        exit;
    }
    $slot = (int)floor(time() / $tokenWindow);
    $expiresAt = ($slot + 1) * $tokenWindow;
    header('Content-Type: application/json');
    echo json_encode([
        'bot_token' => pocketsmith_generate_bot_token($botSecret, $tokenWindow),
        'expires_in' => max(0, $expiresAt - time()),
        'expires_at' => date('c', $expiresAt),
        'window_seconds' => $tokenWindow,
    ]);
    exit;
}

// Session status for users/agents (supports secret or bot_token)
if ($action === 'session_status') {
    if (!pocketsmith_is_authorized($secret, $botToken, $botSecret, $tokenWindow)) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized - Invalid secret or bot_token']);
        exit;
    }

    $session = pocketsmith_load_session();
    $token = $session['access_token'] ?? null;
    $created = $session['created_at'] ?? null;
    $expires = $session['expires_in'] ?? null;

    header('Content-Type: application/json');
    if ($token && $created && $expires) {
        $expiry = (int)$created + (int)$expires;
        echo json_encode([
            'status' => 'authenticated',
            'token_expires_at' => date('c', $expiry),
            'token_valid' => time() < $expiry,
        ]);
    } else {
        echo json_encode(['status' => 'not_authenticated']);
    }
    exit;
}

// Session path and health diagnostics (no token values exposed)
if ($action === 'session_debug') {
    if (!pocketsmith_is_authorized($secret, $botToken, $botSecret, $tokenWindow)) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized - Invalid secret or bot_token']);
        exit;
    }

    $sessionDir = $config['session_dir'] ?? __DIR__;
    $sessionFile = rtrim($sessionDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'ps_session.json';
    $session = pocketsmith_load_session();

    header('Content-Type: application/json');
    echo json_encode([
        'session_file_path' => $sessionFile,
        'session_file_exists' => file_exists($sessionFile),
        'session_file_readable' => is_readable($sessionFile),
        'session_dir_writable' => is_writable($sessionDir),
        'has_access_token' => !empty($session['access_token']),
        'has_verifier' => !empty($session['verifier']),
        'has_created_at' => isset($session['created_at']),
        'has_expires_in' => isset($session['expires_in']),
        'token_expired' => isset($session['created_at'], $session['expires_in'])
            ? time() > ((int)$session['created_at'] + (int)$session['expires_in'] - 60)
            : null,
        'php_include_dir' => __DIR__,
    ]);
    exit;
}

// SECURITY: Check secret for non-callback requests with empty action
if ($action !== 'health' && empty($action) && !isset($_GET['code'])) {
    if (!pocketsmith_is_authorized($secret, $botToken, $botSecret, $tokenWindow)) {
        header('Content-Type: application/json');
        die(json_encode([
            'error' => 'Unauthorized - Invalid secret',
            'keys_found' => array_keys($config),
            'secret_provided_length' => strlen($secret),
            'config_secret_length' => strlen($config['bot_secret'] ?? '')
        ]));
    }
}

if ($action === 'auth' || (empty($action) && !isset($_GET['code']))) {
    // OAuth initiation remains privileged: full secret only.
    if ($botSecret === '' || !hash_equals($botSecret, $secret)) {
        header('Content-Type: application/json');
        die(json_encode([
            'error' => 'Unauthorized - Invalid secret',
            'keys_found' => array_keys($config),
            'secret_provided_length' => strlen($secret),
            'config_secret_length' => strlen($config['bot_secret'] ?? '')
        ]));
    }
    if (empty($config['redirect_uri'])) {
        http_response_code(500);
        exit('OAuth configuration error: POCKETSMITH_REDIRECT_URI is required.');
    }
    $session = pocketsmith_load_session();
    if (empty($session['oauth_client_id']) || ($session['oauth_redirect_uri'] ?? '') !== $config['redirect_uri']) {
        $registration = pocketsmith_register_client($config['redirect_uri']);
        if (isset($registration['error'])) {
            http_response_code(502);
            exit($registration['error']);
        }
        $session['oauth_client_id'] = $registration['client_id'];
        $session['oauth_redirect_uri'] = $config['redirect_uri'];
    }
    $pkce = pocketsmith_generate_pkce();
    $auth_state = bin2hex(random_bytes(16));
    $session['verifier'] = $pkce['verifier'];
    $session['state'] = $auth_state;
    pocketsmith_save_session($session);
    header('Location: ' . pocketsmith_auth_url($session['oauth_client_id'], $config['redirect_uri'], $pkce['challenge'], $auth_state));
    exit;
}

if (isset($_GET['code'])) {
    $session = pocketsmith_load_session();
    if (!is_string($_GET['code']) || !isset($_GET['state']) || !is_string($_GET['state'])
        || empty($session['state']) || !hash_equals($session['state'], $_GET['state'])
        || empty($session['verifier']) || empty($session['oauth_client_id'])
        || ($session['oauth_redirect_uri'] ?? '') !== $config['redirect_uri']) {
        http_response_code(400);
        exit('OAuth callback invalid or expired. Start authentication again.');
    }
    $result = pocketsmith_exchange_token($_GET['code']);
    $token = $result['session']['access_token'] ?? $result['access_token'] ?? null;
    if ($token) {
        $session['access_token'] = $token;
        $session['expires_in'] = $result['session']['expires_in'] ?? $result['expires_in'] ?? 3600;
        $session['created_at'] = time();
        unset($session['state'], $session['verifier']);
        pocketsmith_save_session($session);
        echo "Authenticated!";
    } else {
        http_response_code(502);
        echo "OAuth token exchange failed. Start authentication again and check server logs.";
    }
    exit;
}

if (!empty($action)) {
    if (!pocketsmith_is_authorized($secret, $botToken, $botSecret, $tokenWindow)) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['error' => 'Unauthorized - Invalid secret or bot_token']);
        exit;
    }

    // Validate action format so callers get a clear message instead of MCP method errors.
    $localActions = ['health', 'bot_token', 'session_status', 'session_debug', 'auth', 'debug', 'list_tools'];
    $isLocalAction = in_array($action, $localActions, true);
    $isToolStyle = (bool)preg_match('/^[a-z][a-z0-9_]*$/', $action);
    if (!$isLocalAction && !$isToolStyle) {
        header('Content-Type: application/json');
        http_response_code(400);
        echo json_encode([
            'error' => 'Invalid action format',
            'message' => 'Use local actions (health, bot_token, session_status, session_debug, auth, debug, list_tools) or PocketSmith tool names like list_accounts and get_current_user.',
            'received' => $action,
            'example_tool' => 'list_accounts',
        ]);
        exit;
    }

    $session = pocketsmith_load_session();
    if (empty($session['access_token'])) {
        die("Unauthorized - No access token. Please visit the auth link: https://ps.tinypeople.mesh.net.nz/index.php?action=auth");
    }

    header('Content-Type: application/json');
    
    // Debug mode: return raw response
    $raw_mode = ($action === 'debug');
    if ($raw_mode) $action = 'list_accounts';
    
    // Handle tools list for discovery locally (PocketSmith MCP does not expose tools.list)
    if (!$raw_mode) {
        if ($action === 'list_tools' || $action === 'tools.list') {
            echo json_encode([
                'status' => 200,
                'response' => [
                    'ok' => true,
                    'tools' => [
                        'list_accounts',
                        'get_current_user',
                        'list_transactions',
                        'get_transaction',
                        'create_transaction',
                        'update_transaction',
                        'delete_transaction',
                        'list_categories',
                        'get_category',
                        'create_category',
                        'update_category',
                        'delete_category',
                        'list_events',
                        'get_event',
                        'create_event',
                        'update_event',
                        'delete_event',
                        'list_labels',
                        'list_saved_searches',
                        'get_budget',
                        'get_budget_summary',
                        'get_trend_analysis',
                        'financial_health_snapshot',
                        'month_end_review',
                        'spending_comparison',
                        'find_recurring_expenses',
                        'cash_flow_forecast'
                    ]
                ]
            ]);
            exit;
        } else {
            // Use PocketSmith MCP tool names directly (e.g. list_accounts, get_current_user).
            $method = $action;
            $args = pocketsmith_build_tool_args($_GET);
        }

        $mcpResult = pocketsmith_mcp_request($session['access_token'], $method, $args);

        // list_transaction_accounts has no server-side filters, so filter/paginate the fetched list here.
        if (!$raw_mode && $method === 'list_transaction_accounts') {
            $accounts = pocketsmith_filter_transaction_accounts(pocketsmith_extract_mcp_items($mcpResult['response'] ?? []), $_GET);
            echo json_encode(['status' => $mcpResult['status'], 'count' => count($accounts), 'transaction_accounts' => $accounts]);
        } else {
            echo json_encode($mcpResult);
        }
    } else {
        echo json_encode(pocketsmith_mcp_request($session['access_token'], 'list_accounts', [], true));
    }
    exit;
}