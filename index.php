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
require_once __DIR__ . '/controllers/auth.php';
require_once __DIR__ . '/controllers/stasiun.php';
require_once __DIR__ . '/controllers/sepeda.php';
require_once __DIR__ . '/controllers/penyewaan.php';
require_once __DIR__ . '/controllers/laporan.php';

$method = $_SERVER['REQUEST_METHOD'];
$requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$baseDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
if ($baseDir !== '/' && str_starts_with($requestPath, $baseDir)) {
    $requestPath = substr($requestPath, strlen($baseDir));
}
$route = '/' . trim($requestPath, '/');

try {
    // Health check koneksi API dan database
    if ($route === '/' || $route === '/api/v1') {
        getDbConnection();
        sendSuccess('GowesKuy API v1 aktif dan terhubung ke database MySQL.');
    }

    // 1. Modul Autentikasi
    if ($route === '/api/v1/auth/register' && $method === 'POST') {
        handleRegister();
    }
    if ($route === '/api/v1/auth/login' && $method === 'POST') {
        handleLogin();
    }
    if ($route === '/api/v1/auth/refresh' && $method === 'POST') {
        handleRefreshToken();
    }
    if ($route === '/api/v1/auth/logout' && $method === 'POST') {
        handleLogout();
    }

    // 2. Modul Stasiun
    if ($route === '/api/v1/stasiun') {
        if ($method === 'GET') {
            handleGetSemuaStasiun();
        }
        if ($method === 'POST') {
            handleTambahStasiun();
        }
    }
    if (preg_match('#^/api/v1/stasiun/(\d+)$#', $route, $matches)) {
        $id = (int)$matches[1];
        if ($method === 'GET') {
            handleGetSatuStasiun($id);
        }
        if ($method === 'PUT') {
            handleEditStasiun($id);
        }
        if ($method === 'DELETE') {
            handleHapusStasiun($id);
        }
    }

    // 3. Modul Sepeda
    if ($route === '/api/v1/sepeda') {
        if ($method === 'GET') {
            handleGetSemuaSepeda();
        }
        if ($method === 'POST') {
            handleTambahSepeda();
        }
    }
    if (preg_match('#^/api/v1/sepeda/(\d+)/status$#', $route, $matches) && $method === 'PATCH') {
        handleUbahStatusSepeda((int)$matches[1]);
    }
    if (preg_match('#^/api/v1/sepeda/(\d+)$#', $route, $matches)) {
        $id = (int)$matches[1];
        if ($method === 'GET') {
            handleGetSatuSepeda($id);
        }
        if ($method === 'PUT') {
            handleEditSepeda($id);
        }
        if ($method === 'DELETE') {
            handleHapusSepeda($id);
        }
    }

    // 4. Modul Penyewaan
    if ($route === '/api/v1/penyewaan') {
        if ($method === 'GET') {
            handleGetSemuaPenyewaan();
        }
        if ($method === 'POST') {
            handlePesanSepeda();
        }
    }
    if ($route === '/api/v1/penyewaan/saya' && $method === 'GET') {
        handleGetPenyewaanSaya();
    }
    if (preg_match('#^/api/v1/penyewaan/(\d+)/batal$#', $route, $matches) && $method === 'PATCH') {
        handleBatalkanPesanan((int)$matches[1]);
    }
    if (preg_match('#^/api/v1/penyewaan/(\d+)/tolak$#', $route, $matches) && $method === 'PATCH') {
        handleTolakPesanan((int)$matches[1]);
    }
    if (preg_match('#^/api/v1/penyewaan/(\d+)/konfirmasi-ambil$#', $route, $matches) && $method === 'PATCH') {
        handleKonfirmasiPengambilan((int)$matches[1]);
    }
    if (preg_match('#^/api/v1/penyewaan/(\d+)/ajukan-kembali$#', $route, $matches) && $method === 'PATCH') {
        handleAjukanPengembalian((int)$matches[1]);
    }
    if (preg_match('#^/api/v1/penyewaan/(\d+)/selesai$#', $route, $matches) && $method === 'PATCH') {
        handleSelesaikanPenyewaan((int)$matches[1]);
    }
    if (preg_match('#^/api/v1/penyewaan/(\d+)$#', $route, $matches) && $method === 'GET') {
        handleGetSatuPenyewaan((int)$matches[1]);
    }

    // 5. Modul Laporan Kendala
    if ($route === '/api/v1/laporan') {
        if ($method === 'GET') {
            handleGetSemuaLaporan();
        }
        if ($method === 'POST') {
            handleBuatLaporan();
        }
    }
    if ($route === '/api/v1/laporan/saya' && $method === 'GET') {
        handleGetLaporanSaya();
    }
    if (preg_match('#^/api/v1/laporan/(\d+)/status$#', $route, $matches) && $method === 'PATCH') {
        handleUbahStatusLaporan((int)$matches[1]);
    }
    if (preg_match('#^/api/v1/laporan/(\d+)$#', $route, $matches) && $method === 'GET') {
        handleGetSatuLaporan((int)$matches[1]);
    }

    sendError('Endpoint tidak ditemukan: ' . $method . ' ' . $route, 404);
} catch (Throwable $e) {
    sendError('Terjadi kesalahan server: ' . $e->getMessage(), 500);
}