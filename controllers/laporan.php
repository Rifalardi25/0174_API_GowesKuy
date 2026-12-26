<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/jwt.php';

function normalisasiStatusLaporan(?string $status): ?string
{
    if ($status === null) {
        return null;
    }
    return match (strtolower(trim($status))) {
        'baru' => 'Baru',
        'ditindaklanjuti' => 'Ditindaklanjuti',
        'selesai' => 'Selesai',
        default => null,
    };
}

function queryLaporanLengkap(PDO $pdo, string $whereClause = '', array $params = []): array
{
    $sql = "
        SELECT
            l.laporan_id,
            l.pengguna_id,
            l.sepeda_id,
            l.penyewaan_id,
            l.deskripsi,
            l.status_laporan,
            l.dibuat_pada,
            u.nim,
            u.nama_lengkap,
            sp.kode_sepeda,
            sp.merk AS merk_sepeda,
            sp.status_sepeda,
            s.nama_stasiun
        FROM laporan l
        INNER JOIN pengguna u ON u.pengguna_id = l.pengguna_id
        INNER JOIN sepeda sp ON sp.sepeda_id = l.sepeda_id
        INNER JOIN stasiun s ON s.stasiun_id = sp.stasiun_id
        {$whereClause}
        ORDER BY l.laporan_id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    return array_map(static function (array $row): array {
        $row['laporan_id'] = (int)$row['laporan_id'];
        $row['pengguna_id'] = (int)$row['pengguna_id'];
        $row['sepeda_id'] = (int)$row['sepeda_id'];
        $row['penyewaan_id'] = $row['penyewaan_id'] !== null ? (int)$row['penyewaan_id'] : null;
        return $row;
    }, $rows);
}

function handleGetSemuaLaporan(): void
{
    requireAuth('satpam');

    $statusRaw = $_GET['status'] ?? null;
    $search = trim((string)($_GET['search'] ?? ''));

    $conditions = [];
    $params = [];

    if ($statusRaw !== null && trim((string)$statusRaw) !== '') {
        $statusValid = normalisasiStatusLaporan((string)$statusRaw);
        if ($statusValid === null) {
            sendError('Filter status laporan tidak valid. Gunakan Baru, Ditindaklanjuti, atau Selesai.', 400);
        }
        $conditions[] = 'l.status_laporan = ?';
        $params[] = $statusValid;
    }

    if ($search !== '') {
        $conditions[] = '(l.deskripsi LIKE ? OR u.nim LIKE ? OR u.nama_lengkap LIKE ? OR sp.kode_sepeda LIKE ? OR s.nama_stasiun LIKE ?)';
        $keyword = '%' . $search . '%';
        $params[] = $keyword;
        $params[] = $keyword;
        $params[] = $keyword;
        $params[] = $keyword;
        $params[] = $keyword;
    }

    $whereClause = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';
    $pdo = getDbConnection();
    $daftar = queryLaporanLengkap($pdo, $whereClause, $params);

    sendSuccess('Daftar laporan kendala berhasil dimuat.', $daftar, 200);
}

function handleGetLaporanSaya(): void
{
    $user = requireAuth();
    $penggunaId = (int)$user['pengguna_id'];
    $statusRaw = $_GET['status'] ?? null;

    $conditions = ['l.pengguna_id = ?'];
    $params = [$penggunaId];

    if ($statusRaw !== null && trim((string)$statusRaw) !== '') {
        $statusValid = normalisasiStatusLaporan((string)$statusRaw);
        if ($statusValid === null) {
            sendError('Filter status laporan tidak valid.', 400);
        }
        $conditions[] = 'l.status_laporan = ?';
        $params[] = $statusValid;
    }

    $whereClause = 'WHERE ' . implode(' AND ', $conditions);
    $pdo = getDbConnection();
    $daftar = queryLaporanLengkap($pdo, $whereClause, $params);

    sendSuccess('Daftar laporan kendala Anda berhasil dimuat.', $daftar, 200);
}

function handleGetSatuLaporan(int $id): void
{
    $user = requireAuth();
    $pdo = getDbConnection();
    $hasil = queryLaporanLengkap($pdo, 'WHERE l.laporan_id = ?', [$id]);

    if (empty($hasil)) {
        sendError('Data laporan tidak ditemukan.', 404);
    }

    $laporan = $hasil[0];
    if (($user['peran'] ?? '') !== 'satpam' && $laporan['pengguna_id'] !== (int)$user['pengguna_id']) {
        sendError('Akses ditolak. Anda hanya dapat melihat laporan milik Anda sendiri.', 403);
    }

    sendSuccess('Detail laporan berhasil dimuat.', $laporan, 200);
}

function handleBuatLaporan(): void
{
    $user = requireAuth('mahasiswa');
    $penggunaId = (int)$user['pengguna_id'];

    $input = getJsonInput();
    $sepedaId = (int)($input['sepeda_id'] ?? 0);
    $penyewaanId = isset($input['penyewaan_id']) && (int)$input['penyewaan_id'] > 0
        ? (int)$input['penyewaan_id']
        : null;
    $deskripsi = trim((string)($input['deskripsi'] ?? ''));

    if ($sepedaId <= 0) {
        sendError('Unit sepeda yang bermasalah wajib dipilih.', 400);
    }

    if (mb_strlen($deskripsi) < 10) {
        sendError('Deskripsi kendala minimal terdiri dari 10 karakter.', 400);
    }

    if (mb_strlen($deskripsi) > 300) {
        sendError('Deskripsi kendala maksimal 300 karakter.', 400);
    }

    $pdo = getDbConnection();

    $stmtSepeda = $pdo->prepare('SELECT sepeda_id FROM sepeda WHERE sepeda_id = ? LIMIT 1');
    $stmtSepeda->execute([$sepedaId]);
    if (!$stmtSepeda->fetch()) {
        sendError('Unit sepeda tidak ditemukan.', 404);
    }

    if ($penyewaanId !== null) {
        $stmtSewa = $pdo->prepare(
            'SELECT penyewaan_id, pengguna_id FROM penyewaan WHERE penyewaan_id = ? LIMIT 1'
        );
        $stmtSewa->execute([$penyewaanId]);
        $sewa = $stmtSewa->fetch();

        if (!$sewa) {
            sendError('Data penyewaan terkait tidak ditemukan.', 404);
        }
        if ((int)$sewa['pengguna_id'] !== $penggunaId) {
            sendError('Anda tidak dapat menautkan laporan ke transaksi milik akun lain.', 403);
        }
    }

    // Sesuai REQ-5.5: simpan dengan status awal Baru tanpa mengubah status sepeda secara langsung
    $stmtInsert = $pdo->prepare(
        "INSERT INTO laporan (pengguna_id, sepeda_id, penyewaan_id, deskripsi, status_laporan)
         VALUES (?, ?, ?, ?, 'Baru')"
    );
    $stmtInsert->execute([$penggunaId, $sepedaId, $penyewaanId, $deskripsi]);
    $laporanId = (int)$pdo->lastInsertId();

    $hasil = queryLaporanLengkap($pdo, 'WHERE l.laporan_id = ?', [$laporanId]);
    sendSuccess('Laporan kendala berhasil dikirim dan menunggu penanganan petugas.', $hasil[0], 201);
}

function handleUbahStatusLaporan(int $id): void
{
    requireAuth('satpam');

    $input = getJsonInput();
    $statusBaru = normalisasiStatusLaporan((string)($input['status_laporan'] ?? ''));
    if ($statusBaru === null) {
        sendError('Status laporan harus bernilai Baru, Ditindaklanjuti, atau Selesai.', 400);
    }

    $statusSepedaOpsional = null;
    if (isset($input['status_sepeda']) && trim((string)$input['status_sepeda']) !== '') {
        $kandidat = strtolower(trim((string)$input['status_sepeda']));
        if ($kandidat === 'tersedia') {
            $statusSepedaOpsional = 'Tersedia';
        } elseif ($kandidat === 'perbaikan') {
            $statusSepedaOpsional = 'Perbaikan';
        } else {
            sendError('Status sepeda pada tindak lanjut laporan hanya boleh Tersedia atau Perbaikan.', 400);
        }
    }

    $pdo = getDbConnection();
    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare(
            'SELECT l.laporan_id, l.sepeda_id, sp.status_sepeda
             FROM laporan l
             INNER JOIN sepeda sp ON sp.sepeda_id = l.sepeda_id
             WHERE l.laporan_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$id]);
        $laporan = $stmt->fetch();

        if (!$laporan) {
            $pdo->rollBack();
            sendError('Data laporan tidak ditemukan.', 404);
        }

        $pdo->prepare('UPDATE laporan SET status_laporan = ? WHERE laporan_id = ?')
            ->execute([$statusBaru, $id]);

        if (
            $statusSepedaOpsional !== null &&
            !in_array($laporan['status_sepeda'], ['Dipesan', 'Dipinjam'], true)
        ) {
            $pdo->prepare('UPDATE sepeda SET status_sepeda = ? WHERE sepeda_id = ?')
                ->execute([$statusSepedaOpsional, (int)$laporan['sepeda_id']]);
        }

        $pdo->commit();

        $hasil = queryLaporanLengkap($pdo, 'WHERE l.laporan_id = ?', [$id]);
        sendSuccess('Status laporan kendala berhasil diperbarui.', $hasil[0], 200);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}