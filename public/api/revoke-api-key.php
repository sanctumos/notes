<?php
require_once __DIR__ . '/../includes/api_auth.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $actor = notesRequireApiAuth();
    $in = notesRequestInput();
    $keyId = (int)($in['key_id'] ?? $in['id'] ?? 0);
    $row = null;
    if ($keyId > 0) {
        $stmt = notesGetDb()->prepare("SELECT user_id FROM api_keys WHERE id = :id AND key_kind = 'standard'");
        $stmt->execute([':id' => $keyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if ($row === false || $row === null) {
        notesApiError('api_key.not_found', 'API key not found.', 404);
    }
    $isAdmin = $actor['role'] === 'admin' && $actor['account_type'] === 'human';
    if ((int)$row['user_id'] !== $actor['id'] && !$isAdmin) {
        notesApiError('auth.forbidden', 'You may only revoke your own API keys.', 403);
    }
    if (!notesRevokeApiKey($keyId, $actor['id'])) {
        notesApiError('api_key.already_revoked', 'API key is already revoked.', 409);
    }
    notesAuditLog($actor['id'], 'api_key.revoke', 'api_key', $keyId, ['user_id' => (int)$row['user_id']]);
    notesApiSuccess(['revoked' => true, 'key_id' => $keyId]);
} catch (NotesApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    notesApiError('server.error', 'Internal server error.', 500);
}
