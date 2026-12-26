<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/jwt.php';

function normalisasiStatusStasiun(?string $status): ?string
{
    if ($status === null) {
        return null;
    }
    return match (strtolower(trim($status))) {
        'buka' => 'Buka',
        'tutup' => 'Tutup',
        default => null,
    };
}

function queryStasiunDenganRingkasan(PDO $pdo, string $whereClause = '', array $params = []): array
{
    $sql = "
        SELECT
            s.stasiun_id,
            s.nama_stasiun,
            s.keterangan_lokasi,
            s.kapasitas,
            s.status_stasiun,
            s.dibuat_pada,
            COUNT(CASE WHEN sp.status_sepeda = 'Tersedia' THEN 1 END) AS jumlah_tersedia,
            GREATEST(
                0,
                s.kapasitas - COUNT(CASE WHEN sp.status_sepeda != 'Dipinjam' THEN 1 END)
            ) AS slot_kosong
        FROM stasiun s
        LEFT JOIN sepeda sp ON sp.stasiun_id = s.stasiun_id
        {$whereClause}
        GROUP BY
            s.stasiun_id,
            s.nama_stasiun,
            s.keterangan_lokasi,
            s.kapasitas,
            s.status_stasiun,
            s.dibuat_pada
        ORDER BY s.stasiun_id ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    return array_map(static function (array $row): array {
        $row['stasiun_id'] = (int)$row['stasiun_id'];
        $row['kapasitas'] = (int)$row['kapasitas'];
        $row['jumlah_tersedia'] = (int)$row['jumlah_tersedia'];
        $row['slot_kosong'] = (int)$row['slot_kosong'];
        return $row;
    }, $rows);
}

function handleGetSemuaStasiun(): void
{
    requireAuth();

    $search = trim((string)($_GET['search'] ?? ''));
    $statusRaw = $_GET['status'] ?? null;

    $conditions = [];
    $params = [];

    if ($search !== '') {
        $conditions[] = '(s.nama_stasiun LIKE ? OR s.keterangan_lokasi LIKE ?)';
        $keyword = '%' . $search . '%';
        $params[] = $keyword;
        $params[] = $keyword;
    }

    if ($statusRaw !== null && trim((string)$statusRaw) !== '') {
        $statusValid = normalisasiStatusStasiun((string)$statusRaw);
        if ($statusValid === null) {
            sendError('Filter status stasiun tidak valid. Gunakan Buka atau Tutup.', 400);
        }
        $conditions[] = 's.status_stasiun = ?';
        $params[] = $statusValid;
    }

    $whereClause = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';
    $pdo = getDbConnection();
    $daftarStasiun = queryStasiunDenganRingkasan($pdo, $whereClause, $params);

    sendSuccess('Daftar stasiun berhasil dimuat.', $daftarStasiun, 200);
}

function handleGetSatuStasiun(int $id): void
{
    requireAuth();

    $pdo = getDbConnection();
    $hasil = queryStasiunDenganRingkasan($pdo, 'WHERE s.stasiun_id = ?', [$id]);
    if (empty($hasil)) {
        sendError('Data stasiun tidak ditemukan.', 404);
    }

    sendSuccess('Detail stasiun berhasil dimuat.', $hasil[0], 200);
}

function handleTambahStasiun(): void
{
    requireAuth('satpam');

    $input = getJsonInput();
    $namaStasiun = trim((string)($input['nama_stasiun'] ?? ''));
    $keteranganLokasi = trim((string)($input['keterangan_lokasi'] ?? ''));
    $kapasitas = (int)($input['kapasitas'] ?? 0);
    $statusRaw = (string)($input['status_stasiun'] ?? 'Buka');
    $statusStasiun = normalisasiStatusStasiun($statusRaw);

    if (strlen($namaStasiun) < 3) {
        sendError('Nama stasiun minimal terdiri dari 3 karakter.', 400);
    }
    if (strlen($keteranganLokasi) < 3) {
        sendError('Keterangan lokasi stasiun minimal terdiri dari 3 karakter.', 400);
    }
    if ($kapasitas <= 0) {
        sendError('Kapasitas slot parkir harus lebih dari 0.', 400);
    }
    if ($statusStasiun === null) {
        sendError('Status stasiun harus bernilai Buka atau Tutup.', 400);
    }

    $pdo = getDbConnection();

    $stmtCek = $pdo->prepare('SELECT stasiun_id FROM stasiun WHERE nama_stasiun = ? LIMIT 1');
    $stmtCek->execute([$namaStasiun]);
    if ($stmtCek->fetch()) {
        sendError('Nama stasiun sudah terdaftar. Gunakan nama stasiun lain.', 409);
    }

    $stmtInsert = $pdo->prepare(
        'INSERT INTO stasiun (nama_stasiun, keterangan_lokasi, kapasitas, status_stasiun)
         VALUES (?, ?, ?, ?)'
    );
    $stmtInsert->execute([$namaStasiun, $keteranganLokasi, $kapasitas, $statusStasiun]);

    $stasiunId = (int)$pdo->lastInsertId();
    $hasil = queryStasiunDenganRingkasan($pdo, 'WHERE s.stasiun_id = ?', [$stasiunId]);

    sendSuccess('Stasiun baru berhasil ditambahkan.', $hasil[0], 201);
}

function handleEditStasiun(int $id): void
{
    requireAuth('satpam');

    $pdo = getDbConnection();
    $stmtAda = $pdo->prepare('SELECT stasiun_id FROM stasiun WHERE stasiun_id = ? LIMIT 1');
    $stmtAda->execute([$id]);
    if (!$stmtAda->fetch()) {
        sendError('Data stasiun tidak ditemukan.', 404);
    }

    $input = getJsonInput();
    $namaStasiun = trim((string)($input['nama_stasiun'] ?? ''));
    $keteranganLokasi = trim((string)($input['keterangan_lokasi'] ?? ''));
    $kapasitas = (int)($input['kapasitas'] ?? 0);
    $statusRaw = (string)($input['status_stasiun'] ?? 'Buka');
    $statusStasiun = normalisasiStatusStasiun($statusRaw);

    if (strlen($namaStasiun) < 3) {
        sendError('Nama stasiun minimal terdiri dari 3 karakter.', 400);
    }
    if (strlen($keteranganLokasi) < 3) {
        sendError('Keterangan lokasi stasiun minimal terdiri dari 3 karakter.', 400);
    }
    if ($kapasitas <= 0) {
        sendError('Kapasitas slot parkir harus lebih dari 0.', 400);
    }
    if ($statusStasiun === null) {
        sendError('Status stasiun harus bernilai Buka atau Tutup.', 400);
    }

    $stmtCekNama = $pdo->prepare(
        'SELECT stasiun_id FROM stasiun WHERE nama_stasiun = ? AND stasiun_id != ? LIMIT 1'
    );
    $stmtCekNama->execute([$namaStasiun, $id]);
    if ($stmtCekNama->fetch()) {
        sendError('Nama stasiun sudah digunakan oleh stasiun lain.', 409);
    }

    // Validasi REQ-3.5: kapasitas baru tidak boleh lebih kecil dari jumlah unit yang sedang terparkir
    $stmtTerparkir = $pdo->prepare(
        "SELECT COUNT(*) AS total FROM sepeda WHERE stasiun_id = ? AND status_sepeda != 'Dipinjam'"
    );
    $stmtTerparkir->execute([$id]);
    $jumlahTerparkir = (int)($stmtTerparkir->fetch()['total'] ?? 0);

    if ($kapasitas < $jumlahTerparkir) {
        sendError(
            "Kapasitas tidak boleh lebih kecil dari jumlah sepeda yang sedang terparkir ($jumlahTerparkir unit).",
            400
        );
    }

    $stmtUpdate = $pdo->prepare(
        'UPDATE stasiun
         SET nama_stasiun = ?, keterangan_lokasi = ?, kapasitas = ?, status_stasiun = ?
         WHERE stasiun_id = ?'
    );
    $stmtUpdate->execute([$namaStasiun, $keteranganLokasi, $kapasitas, $statusStasiun, $id]);

    $hasil = queryStasiunDenganRingkasan($pdo, 'WHERE s.stasiun_id = ?', [$id]);
    sendSuccess('Data stasiun berhasil diperbarui.', $hasil[0], 200);
}

function handleHapusStasiun(int $id): void
{
    requireAuth('satpam');

    $pdo = getDbConnection();
    $stmtAda = $pdo->prepare('SELECT stasiun_id FROM stasiun WHERE stasiun_id = ? LIMIT 1');
    $stmtAda->execute([$id]);
    if (!$stmtAda->fetch()) {
        sendError('Data stasiun tidak ditemukan.', 404);
    }

    try {
        $stmtDelete = $pdo->prepare('DELETE FROM stasiun WHERE stasiun_id = ?');
        $stmtDelete->execute([$id]);
        sendSuccess('Data stasiun berhasil dihapus.', null, 200);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1451) {
            sendError(
                'Stasiun tidak dapat dihapus karena masih memiliki unit sepeda atau riwayat penyewaan terkait.',
                409
            );
        }
        throw $e;
    }
}