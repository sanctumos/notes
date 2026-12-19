<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/daily.php';
require_once __DIR__ . '/../includes/templates.php';
notesSendSecurityHeaders(true);

try {
    notesRequireMethod('POST');
    $user = notesRequireApiAuth();
    $in = notesRequestInput();
    if (!is_string($in['content'] ?? null)) {
        throw new NotesValidationException('content is required.', 'validation.invalid_content');
    }
    $str = static fn(string $k): ?string => isset($in[$k]) && is_string($in[$k]) && $in[$k] !== '' ? $in[$k] : null;
    $result = notesDailyQuickAppend(
        notesGetDb(),
        $user,
        $in['content'],
        $str('date'),
        array_key_exists('with_timestamp', $in) ? notesParseBool($in['with_timestamp'], 'with_timestamp') : true,
        $str('source_type'),
        $str('source_ref'),
        $str('source_url')
    );
    notesApiSuccess($result, [], 201);
} catch (Throwable $e) {
    notesApiHandleException($e);
}
