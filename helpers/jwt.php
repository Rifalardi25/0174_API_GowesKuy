<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/response.php';

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string
{
    $remainder = strlen($data) % 4;
    if ($remainder) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    return base64_decode(strtr($data, '-_', '+/'));
}

function createJwt(array $claims, int $expiresInSeconds, string $type = 'access'): string
{
    $header = ['alg' => 'HS256', 'typ' => 'JWT'];
    $now = time();

    $payload = array_merge($claims, [
        'type' => $type,
        'iat' => $now,
        'exp' => $now + $expiresInSeconds,
    ]);

    $headerEncoded = base64UrlEncode(json_encode($header));
    $payloadEncoded = base64UrlEncode(json_encode($payload));
    $signature = hash_hmac('sha256', "$headerEncoded.$payloadEncoded", JWT_SECRET, true);
    $signatureEncoded = base64UrlEncode($signature);

    return "$headerEncoded.$payloadEncoded.$signatureEncoded";
}

function verifyJwt(string $token, string $expectedType = 'access'): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }

    [$headerEncoded, $payloadEncoded, $signatureEncoded] = $parts;
    $expectedSig = base64UrlEncode(
        hash_hmac('sha256', "$headerEncoded.$payloadEncoded", JWT_SECRET, true)
    );

    if (!hash_equals($expectedSig, $signatureEncoded)) {
        return null;
    }

    $payload = json_decode(base64UrlDecode($payloadEncoded), true);
    if (!is_array($payload)) {
        return null;
    }

    if (($payload['type'] ?? '') !== $expectedType) {
        return null;
    }

    if (($payload['exp'] ?? 0) < time()) {
        return null;
    }

    return $payload;
}

function getBearerToken(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    if (empty($header) && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        $header = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }

    if (preg_match('/Bearer\s+(\S+)/i', $header, $matches)) {
        return $matches[1];
    }

    return null;
}

function requireAuth(?string $requiredRole = null): array
{
    $token = getBearerToken();
    if (!$token) {
        sendError('Token autentikasi tidak ditemukan.', 401);
    }

    $payload = verifyJwt($token, 'access');
    if (!$payload) {
        sendError('Token tidak valid atau telah kedaluwarsa.', 401);
    }

    if ($requiredRole !== null && ($payload['peran'] ?? '') !== $requiredRole) {
        sendError('Akses ditolak. Anda tidak memiliki wewenang untuk fitur ini.', 403);
    }

    return $payload;
}