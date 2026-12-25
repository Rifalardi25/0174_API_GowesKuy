<?php

require_once dirname(__DIR__) . '/vendor/autoload.php';

// Membaca konfigurasi dari file .env
$dotenv = Dotenv\Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad();

// Zona waktu
date_default_timezone_set('Asia/Jakarta');

// Konfigurasi database
define('DB_HOST', $_ENV['DB_HOST'] ?? '127.0.0.1');
define('DB_PORT', $_ENV['DB_PORT'] ?? '3306');
define('DB_NAME', $_ENV['DB_NAME'] ?? 'goweskuy_db');
define('DB_USER', $_ENV['DB_USER'] ?? 'root');
define('DB_PASS', $_ENV['DB_PASS'] ?? '');

// Konfigurasi JWT
define('JWT_SECRET', $_ENV['JWT_SECRET'] ?? '');
define('JWT_ACCESS_EXP', (int) ($_ENV['JWT_ACCESS_EXP'] ?? 3600));
define('JWT_REFRESH_EXP', (int) ($_ENV['JWT_REFRESH_EXP'] ?? 604800));

// Pastikan JWT Secret tersedia
if (JWT_SECRET === '') {
    throw new RuntimeException('JWT_SECRET belum dikonfigurasi.');
}