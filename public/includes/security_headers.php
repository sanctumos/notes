<?php
// Sanctum Notes - security headers.

/** @return list<string> */
function notesSecurityHeaderList(bool $isApi = false): array
{
    $headers = [
        'X-Content-Type-Options: nosniff',
        'X-Frame-Options: SAMEORIGIN',
        'Referrer-Policy: same-origin',
    ];
    if ($isApi) {
        $headers[] = 'Cache-Control: no-store';
    }
    return $headers;
}

function notesSendSecurityHeaders(bool $isApi = false): void
{
    if (headers_sent()) {
        return;
    }
    foreach (notesSecurityHeaderList($isApi) as $h) {
        header($h);
    }
}
