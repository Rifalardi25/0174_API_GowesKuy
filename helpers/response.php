<?php
function sendJson(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function sendSuccess(string $message, mixed $data = null, int $statusCode = 200): void
{
    $response = [
        'success' => true,
        'message' => $message,
    ];
    if ($data !== null) {
        $response['data'] = $data;
    }
    sendJson($response, $statusCode);
}

function sendError(string $message, int $statusCode = 400): void
{
    sendJson([
        'success' => false,
        'message' => $message,
    ], $statusCode);
}

function getJsonInput(): array
{
    $raw = file_get_contents('php://input');
    if (empty($raw)) {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}