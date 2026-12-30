<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/jwt.php';

function handleRegister(): void
{
    $input = getJsonInput();
    $nim = trim((string)($input['nim'] ?? ''));
    $namaLengkap = trim((string)($input['nama_lengkap'] ?? ''));
    $kataSandi = (string)($input['kata_sandi'] ?? '');

    if ($nim === '' || $namaLengkap === '' || $kataSandi === '') {
        sendError('NIM, nama lengkap, dan kata sandi wajib diisi.', 400);
    }

    if (!preg_match('/^[0-9]+\z/', $nim)) {
        sendError('NIM mahasiswa hanya boleh berisi angka.', 400);
    }

    if (strlen($nim) < 5) {
        sendError('NIM minimal terdiri dari 5 digit angka.', 400);
    }

    if (strlen($kataSandi) < 6) {
        sendError('Kata sandi minimal terdiri dari 6 karakter.', 400);
    }

    $pdo = getDbConnection();

    // Cek keunikan NIM (REQ-1.2)
    $stmtCek = $pdo->prepare('SELECT pengguna_id FROM pengguna WHERE nim = ? LIMIT 1');
    $stmtCek->execute([$nim]);
    if ($stmtCek->fetch()) {
        sendError('NIM sudah terdaftar. Silakan gunakan NIM lain atau langsung masuk.', 409);
    }

    // Hash kata sandi menggunakan Bcrypt (NFR-SEC-01)
    $hashSandi = password_hash($kataSandi, PASSWORD_BCRYPT);

    $stmtInsert = $pdo->prepare(
        'INSERT INTO pengguna (nim, nama_lengkap, kata_sandi, peran) VALUES (?, ?, ?, ?)'
    );
    $stmtInsert->execute([$nim, $namaLengkap, $hashSandi, 'mahasiswa']);

    $penggunaId = (int)$pdo->lastInsertId();
    $stmtGet = $pdo->prepare(
        'SELECT pengguna_id, nim, nama_lengkap, peran, dibuat_pada FROM pengguna WHERE pengguna_id = ? LIMIT 1'
    );
    $stmtGet->execute([$penggunaId]);
    $pengguna = $stmtGet->fetch();

    sendSuccess('Registrasi akun mahasiswa berhasil.', $pengguna, 201);
}

function handleLogin(): void
{
    $input = getJsonInput();
    $nim = trim((string)($input['nim'] ?? ''));
    $kataSandi = (string)($input['kata_sandi'] ?? '');

    if ($nim === '' || $kataSandi === '') {
        sendError('NIM/Kode Petugas dan kata sandi wajib diisi.', 400);
    }

    $pdo = getDbConnection();
    $stmt = $pdo->prepare(
        'SELECT pengguna_id, nim, nama_lengkap, kata_sandi, peran, dibuat_pada
         FROM pengguna WHERE nim = ? LIMIT 1'
    );
    $stmt->execute([$nim]);
    $pengguna = $stmt->fetch();

    if (!$pengguna || !password_verify($kataSandi, $pengguna['kata_sandi'])) {
        sendError('NIM/Kode Petugas atau kata sandi salah.', 401);
    }

    $claims = [
        'pengguna_id' => (int)$pengguna['pengguna_id'],
        'nim' => $pengguna['nim'],
        'nama_lengkap' => $pengguna['nama_lengkap'],
        'peran' => $pengguna['peran'],
    ];

    $accessToken = createJwt($claims, JWT_ACCESS_EXP, 'access');
    $refreshToken = createJwt($claims, JWT_REFRESH_EXP, 'refresh');

    unset($pengguna['kata_sandi']);

    // Format sesuai ResponseLogin pada DataPengguna.kt
    sendJson([
        'success' => true,
        'message' => 'Login berhasil.',
        'access_token' => $accessToken,
        'refresh_token' => $refreshToken,
        'pengguna' => $pengguna,
    ], 200);
}

function handleRefreshToken(): void
{
    $input = getJsonInput();
    $refreshToken = trim((string)($input['refresh_token'] ?? ''));

    if ($refreshToken === '') {
        sendError('Refresh token wajib dikirim.', 400);
    }

    $payload = verifyJwt($refreshToken, 'refresh');
    if (!$payload) {
        sendError('Refresh token tidak valid atau telah kedaluwarsa. Silakan masuk kembali.', 401);
    }

    $claims = [
        'pengguna_id' => (int)$payload['pengguna_id'],
        'nim' => $payload['nim'],
        'nama_lengkap' => $payload['nama_lengkap'],
        'peran' => $payload['peran'],
    ];

    $accessTokenBaru = createJwt($claims, JWT_ACCESS_EXP, 'access');

    // Format sesuai ResponseRefreshToken pada DataPengguna.kt
    sendJson([
        'success' => true,
        'message' => 'Token akses berhasil diperbarui.',
        'access_token' => $accessTokenBaru,
    ], 200);
}

function handleLogout(): void
{
    // Karena menggunakan stateless JWT, logout menghapus sesi lokal di perangkat klien (REQ-1.7)
    sendSuccess('Logout berhasil. Sesi pada perangkat telah diakhiri.');
}