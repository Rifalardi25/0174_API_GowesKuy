<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/helpers/response.php';
require_once __DIR__ . '/config/database.php';

$requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$baseDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
if ($baseDir !== '/' && str_starts_with($requestPath, $baseDir)) {
    $requestPath = substr($requestPath, strlen($baseDir));
}
$route = '/' . trim($requestPath, '/');

if ($route === '/' || $route === '/api/v1' || $route === '/api/v1/') {
    try {
        getDbConnection();
        sendSuccess('GowesKuy API v1 aktif dan terhubung ke database MySQL.');
    } catch (Throwable $e) {
        sendError('Gagal terhubung ke database: ' . $e->getMessage(), 500);
    }
}

sendError('Endpoint tidak ditemukan: ' . $route, 404);