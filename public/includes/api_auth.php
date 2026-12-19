<?php
// Sanctum Notes - standard Sanctum API envelope + request authentication.

require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/audit.php';

/** Thrown instead of exit() when notesTestMode() is on. */
class NotesApiResponse extends RuntimeException
{
    public function __construct(public int $status, public mixed $body, public array $extraHeaders = [])
    {
        parent::__construct('API response ' . $status);
    }
}

function notesJsonResponse(mixed $data, int $status = 200, array $headers = []): void
{
    if (notesTestMode()) {
        throw new NotesApiResponse($status, $data, $headers);
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }
    echo json_encode($data);
    exit();
}

function notesApiSuccess(array $payload = [], array $meta = [], int $status = 200): void
{
    $response = array_merge($payload, ['success' => true]);
    $response['data'] = $payload;
    if (!empty($meta)) {
        $response['meta'] = $meta;
    }
    notesJsonResponse($response, $status);
}

function notesApiError(string $code, string $message, int $status = 400, array $details = [], array $extra = []): void
{
    notesJsonResponse(array_merge([
        'success' => false,
        'error' => $message,
        'error_object' => ['code' => $code, 'message' => $message, 'details' => $details],
    ], $extra), $status);
}

/** Decoded JSON object body; [] when empty; null when malformed. */
function notesReadJsonBody(): ?array
{
    $raw = $GLOBALS['__notes_raw_body'] ?? file_get_contents('php://input');
    if ($raw === false || trim((string)$raw) === '') {
        return [];
    }
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    return !empty($_POST) ? [] : null;
}

/** JSON body (or form fields when there is no JSON body). Responds 400 on malformed JSON. */
function notesRequestInput(): array
{
    $body = notesReadJsonBody();
    if ($body === null) {
        notesApiError('request.invalid_json', 'Request body must be a JSON object.', 400);
    }
    return $body === [] ? $_POST : $body;
}

function notesRequireMethod(string ...$methods): void
{
    $m = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($m, $methods, true)) {
        notesApiError('request.method_not_allowed', 'Method not allowed.', 405);
    }
}

/** API key from X-API-Key or Authorization: Bearer only. Query-string keys are rejected. */
function notesGetApiKeyFromRequest(): ?string
{
    if (isset($_GET['api_key']) || isset($_GET['apikey'])) {
        notesApiError('auth.query_key_rejected', 'API keys in the query string are not accepted. Use the X-API-Key or Authorization: Bearer header.', 400);
    }
    if (isset($_SERVER['HTTP_X_API_KEY']) && trim((string)$_SERVER['HTTP_X_API_KEY']) !== '') {
        return trim((string)$_SERVER['HTTP_X_API_KEY']);
    }
    if (isset($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string)$_SERVER['HTTP_AUTHORIZATION'], $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Authenticate via API key or session. Session writes require CSRF.
 * Result includes auth_method ('api_key'|'session') and api_key_scopes.
 */
function notesRequireApiAuth(bool $requireCsrfForSessionWrite = true): array
{
    $key = notesGetApiKeyFromRequest();
    if ($key !== null) {
        $user = notesResolveApiKey($key);
        if ($user === null) {
            notesApiError('auth.invalid_api_key', 'Invalid or revoked API key.', 401);
        }
        $user['auth_method'] = 'api_key';
        return $user;
    }
    $user = notesCurrentUser();
    if ($user === null) {
        notesApiError('auth.required', 'Authentication required.', 401);
    }
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($requireCsrfForSessionWrite && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        notesRequireCsrf();
    }
    $user['auth_method'] = 'session';
    $user['api_key_scopes'] = [];
    return $user;
}

/** Admins are always human accounts. */
function notesRequireAdmin(array $user): void
{
    if (($user['role'] ?? '') !== 'admin' || ($user['account_type'] ?? '') !== 'human') {
        notesApiError('auth.forbidden', 'Administrator access required.', 403);
    }
}

function notesRequireHuman(array $user): void
{
    if (($user['account_type'] ?? '') !== 'human') {
        notesApiError('auth.human_required', 'This action requires a human account.', 403);
    }
}
