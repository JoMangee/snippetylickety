<?php
// Lightweight public test for PocketSmith MCP bridge
require_once __DIR__ . '/includes/pocketsmith.php';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}
$failures = 0;
function pass($msg) { echo "[PASS] $msg\n"; }
function fail($msg) { global $failures; $failures++; echo "[FAIL] $msg\n"; }

// 1. Environment Loader Test
$config = pocketsmith_get_config();
if (is_array($config)) {
    $required = ['redirect_uri', 'bot_secret'];
    $missing = array_filter($required, fn($k) => empty($config[$k]));
    if (empty($missing)) {
        pass("Environment loader: required keys present");
    } else {
        fail("Environment loader: missing keys: " . implode(', ', $missing));
    }
} else {
    fail("Environment loader: config not array");
}
if (filter_var($config['redirect_uri'], FILTER_VALIDATE_URL)
    && in_array(parse_url($config['redirect_uri'], PHP_URL_SCHEME), ['http', 'https'], true)) {
    pass("OAuth configuration: redirect URI is an HTTP(S) URL");
} else {
    fail("OAuth configuration: POCKETSMITH_REDIRECT_URI must be an HTTP(S) URL");
}
if (function_exists('curl_init')) {
    pass("OAuth and MCP requests: PHP cURL extension available");
} else {
    fail("OAuth and MCP requests: PHP cURL extension is missing");
}

// 2. PKCE Generation Test
$pkce = function_exists('pocketsmith_generate_pkce') ? pocketsmith_generate_pkce() : null;
if ($pkce && isset($pkce['verifier'], $pkce['challenge'])
    && preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $pkce['verifier'])
    && $pkce['challenge'] === rtrim(strtr(base64_encode(hash('sha256', $pkce['verifier'], true)), '+/', '-_'), '=')) {
    pass("PKCE generation: verifier and S256 challenge OK");
} else {
    fail("PKCE generation: structure missing");
}

// 3. OAuth URL Generation Test
if (function_exists('pocketsmith_auth_url')) {
    $url = pocketsmith_auth_url('dummy', 'https://example.com', 'challenge', 'state');
    $params = [];
    parse_str((string)parse_url($url, PHP_URL_QUERY), $params);
    if (strpos($url, 'https://mcp-readonly.pocketsmith.com/oauth/authorize?') === 0
        && ($params['client_id'] ?? null) === 'dummy'
        && ($params['redirect_uri'] ?? null) === 'https://example.com'
        && ($params['code_challenge'] ?? null) === 'challenge'
        && ($params['code_challenge_method'] ?? null) === 'S256'
        && ($params['response_type'] ?? null) === 'code'
        && ($params['state'] ?? null) === 'state') {
        pass("OAuth URL generation: client ID, redirect, PKCE and state OK");
    } else {
        fail("OAuth URL generation: format invalid");
    }
} else {
    fail("OAuth URL generation: function missing");
}

// 4. Session Management Test
$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pocketsmith-test-' . bin2hex(random_bytes(16));
try {
    pocketsmith_save_session(['test' => 'value'], $tempDir);
    $loaded = pocketsmith_load_session($tempDir);
    if (($loaded['test'] ?? null) === 'value') {
        pass("Session save/load: isolated round-trip OK");
    } else {
        fail("Session save/load: round-trip failed");
    }
} finally {
    $tempFile = $tempDir . DIRECTORY_SEPARATOR . 'ps_session.json';
    if (is_file($tempFile) && !unlink($tempFile)) {
        fail("Session test: temporary file cleanup failed");
    }
    if (is_dir($tempDir) && !rmdir($tempDir)) {
        fail("Session test: temporary directory cleanup failed");
    }
}

// 5. MCP Request Signature Test (no real API call)
if (function_exists('pocketsmith_mcp_request')) {
    $signature = new ReflectionFunction('pocketsmith_mcp_request');
    if ($signature->getNumberOfRequiredParameters() === 2 && $signature->getNumberOfParameters() === 4) {
        pass("MCP request: function signature OK (no API call)");
    } else {
        fail("MCP request: unexpected function signature");
    }
} else {
    fail("MCP request: function missing");
}

// HTML output must preserve the response as text, not executable markup.
$html = pocketsmith_format_html("{\"text\":\"<script>&\\\"\"}");
if (strpos($html, '<!doctype html>') === 0
    && strpos($html, '<pre>') !== false
    && strpos($html, '&lt;script&gt;&amp;') !== false
    && strpos($html, '<script>') === false
    && strpos($html, '</pre>') !== false) {
    pass("HTML output: complete document with escaped response in pre");
} else {
    fail("HTML output: missing wrapper or unsafe escaping");
}

// --- pocketsmith_build_tool_args() Unit Tests ---
$builtArgs = pocketsmith_build_tool_args([
    'action' => 'list_transactions',
    'secret' => 'topsecret',
    'bot_token' => 'abc123',
    'output_format' => 'html',
    'user_id' => '85571',
    'account_id' => '99',
    'limit' => '5',
    'start_date' => '2026-07-01',
    'search' => ' groceries ',
    'tags' => ['a', 'b'],
]);
if (!isset($builtArgs['action']) && !isset($builtArgs['secret']) && !isset($builtArgs['bot_token']) && !isset($builtArgs['output_format'])) {
    pass("build_tool_args: reserved keys excluded");
} else {
    fail("build_tool_args: reserved keys leaked through: " . json_encode($builtArgs));
}
if (($builtArgs['user_id'] ?? null) === 85571 && is_int($builtArgs['user_id']) && ($builtArgs['account_id'] ?? null) === 99 && ($builtArgs['limit'] ?? null) === 5) {
    pass("build_tool_args: known numeric fields cast to int");
} else {
    fail("build_tool_args: numeric casting wrong: " . json_encode($builtArgs));
}
if (($builtArgs['start_date'] ?? null) === '2026-07-01' && ($builtArgs['search'] ?? null) === 'groceries') {
    pass("build_tool_args: string fields passed through and trimmed");
} else {
    fail("build_tool_args: string handling wrong: " . json_encode($builtArgs));
}
if (!array_key_exists('tags', $builtArgs)) {
    pass("build_tool_args: array-valued GET params skipped");
} else {
    fail("build_tool_args: array value was not skipped: " . json_encode($builtArgs));
}

// --- pocketsmith_extract_mcp_items() Unit Tests ---
// Mirrors the real MCP tools/call envelope confirmed live: result.content[0].text =
// "Page X of Y (N total)\n\n<json>".
$toolsCallResponse = [
    'result' => [
        'content' => [
            ['type' => 'text', 'text' => "Page 1 of 1 (2 total)\n\n" . json_encode([
                ['id' => 1, 'name' => 'Everyday'],
                ['id' => 2, 'name' => 'Savings'],
            ])],
        ],
        'isError' => false,
    ],
];
$extracted = pocketsmith_extract_mcp_items($toolsCallResponse);
if (count($extracted) === 2 && $extracted[0]['name'] === 'Everyday') {
    pass("extract_mcp_items: unwraps 'Page X of Y' text envelope");
} else {
    fail("extract_mcp_items: tools/call unwrap failed: " . json_encode($extracted));
}

$directResponse = ['result' => [['id' => 1, 'name' => 'Everyday']]];
$extractedDirect = pocketsmith_extract_mcp_items($directResponse);
if (count($extractedDirect) === 1 && $extractedDirect[0]['name'] === 'Everyday') {
    pass("extract_mcp_items: direct method-style array result");
} else {
    fail("extract_mcp_items: direct-style unwrap failed: " . json_encode($extractedDirect));
}

// --- pocketsmith_filter_transaction_accounts() Unit Tests ---
$accounts = [
    ['id' => 1, 'name' => 'Everyday Visa', 'institution' => ['title' => 'BNZ']],
    ['id' => 2, 'name' => 'Savings', 'institution' => ['title' => 'BNZ']],
    ['id' => 3, 'name' => 'Credit Card', 'institution' => ['title' => 'Kiwibank']],
];
$byId = pocketsmith_filter_transaction_accounts($accounts, ['account_id' => '2']);
if (count($byId) === 1 && $byId[0]['id'] === 2) {
    pass("filter_transaction_accounts: account_id filter");
} else {
    fail("filter_transaction_accounts: account_id filter failed: " . json_encode($byId));
}

$bySearch = pocketsmith_filter_transaction_accounts($accounts, ['search' => 'kiwibank']);
if (count($bySearch) === 1 && $bySearch[0]['id'] === 3) {
    pass("filter_transaction_accounts: search filter");
} else {
    fail("filter_transaction_accounts: search filter failed: " . json_encode($bySearch));
}

$byLimit = pocketsmith_filter_transaction_accounts($accounts, ['limit' => '2']);
if (count($byLimit) === 2) {
    pass("filter_transaction_accounts: limit");
} else {
    fail("filter_transaction_accounts: limit failed: " . json_encode($byLimit));
}

$byPage = pocketsmith_filter_transaction_accounts($accounts, ['page' => '2', 'per_page' => '1']);
if (count($byPage) === 1 && $byPage[0]['id'] === 2) {
    pass("filter_transaction_accounts: page/per_page");
} else {
    fail("filter_transaction_accounts: page/per_page failed: " . json_encode($byPage));
}

// --- End-to-End MCP API Feature Test ---
// Supply a token/user_id directly to test against the live API without the OAuth flow:
//   php test_pocketsmith.php --token=YOUR_ACCESS_TOKEN --user_id=85571
$cliToken = null;
$cliUserId = null;
foreach (PHP_SAPI === 'cli' ? $argv : [] as $arg) {
    if (strpos($arg, '--token=') === 0) {
        $cliToken = substr($arg, 8);
    } elseif (strpos($arg, '--user_id=') === 0) {
        $cliUserId = substr($arg, 10);
    }
}

$token = $cliToken;
$userId = $cliUserId;

if (!empty($token)) {
    $today = date('Y-m-d');
    $monthAgo = date('Y-m-d', strtotime('-30 days'));

    $calls = [
        'list_accounts' => [],
        'get_current_user' => [],
        'list_categories' => [],
        'list_transaction_accounts' => [],
        'list_transactions' => array_filter([
            'user_id' => $userId,
            'start_date' => $monthAgo,
            'end_date' => $today,
        ]),
        'get_budget_summary' => array_filter([
            'user_id' => $userId,
            'period' => 'months',
            'interval' => 1,
            'start_date' => $monthAgo,
            'end_date' => $today,
        ]),
    ];

    foreach ($calls as $method => $args) {
        $result = pocketsmith_mcp_request($token, $method, $args);
        if (($result['status'] ?? 0) >= 200 && ($result['status'] ?? 0) < 300
            && isset($result['response']['result']) && empty($result['response']['result']['isError'])) {
            pass("MCP $method: response OK (args: " . json_encode($args) . ")");
        } else {
            fail("MCP $method: request failed (HTTP " . ($result['status'] ?? 0) . ")");
        }
    }
} else {
    echo "[INFO] No live MCP calls were made. For CLI tests supply --token=YOUR_POCKETSMITH_ACCESS_TOKEN [--user_id=ID]. A bridge bot token is not an OAuth access token.\n";
}

echo $failures ? "Tests complete: $failures failure(s).\n" : "All tests passed. No secrets were output.\n";
if ($failures && PHP_SAPI === 'cli') {
    exit(1);
}