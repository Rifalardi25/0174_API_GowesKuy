<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/jwt.php';

function normalisasiStatusPenyewaan(?string $status): ?string
{
    if ($status === null) {
        return null;
    }
    return match (strtolower(trim($status))) {
        'menunggu konfirmasi' => 'Menunggu Konfirmasi',
        'aktif' => 'Aktif',
        'menunggu pengembalian' => 'Menunggu Pengembalian',
        'selesai' => 'Selesai',
        'dibatalkan' => 'Dibatalkan',
        default => null,
    };
}

function queryPenyewaanLengkap(PDO $pdo, string $whereClause = '', array $params = []): array
{
    $sql = "
        SELECT
            p.penyewaan_id,
            p.pengguna_id,
            p.sepeda_id,
            p.stasiun_asal_id,
            p.stasiun_tujuan_id,
            p.waktu_pengajuan,
            p.waktu_mulai,
            p.waktu_selesai,
            CASE
                WHEN p.waktu_mulai IS NOT NULL AND p.waktu_selesai IS NOT NULL
                THEN TIMESTAMPDIFF(MINUTE, p.waktu_mulai, p.waktu_selesai)
                ELSE NULL
            END AS durasi_menit,
            p.status_penyewaan,
            u.nim,
            u.nama_lengkap,
            sp.kode_sepeda,
            sp.merk AS merk_sepeda,
            sa.nama_stasiun AS nama_stasiun_asal,
            st.nama_stasiun AS nama_stasiun_tujuan
        FROM penyewaan p
        INNER JOIN pengguna u ON u.pengguna_id = p.pengguna_id
        INNER JOIN sepeda sp ON sp.sepeda_id = p.sepeda_id
        INNER JOIN stasiun sa ON sa.stasiun_id = p.stasiun_asal_id
        LEFT JOIN stasiun st ON st.stasiun_id = p.stasiun_tujuan_id
        {$whereClause}
        ORDER BY p.penyewaan_id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    return array_map(static function (array $row): array {
        $row['penyewaan_id'] = (int)$row['penyewaan_id'];
        $row['pengguna_id'] = (int)$row['pengguna_id'];
        $row['sepeda_id'] = (int)$row['sepeda_id'];
        $row['stasiun_asal_id'] = (int)$row['stasiun_asal_id'];
        $row['stasiun_tujuan_id'] = $row['stasiun_tujuan_id'] !== null ? (int)$row['stasiun_tujuan_id'] : null;
        $row['durasi_menit'] = $row['durasi_menit'] !== null ? (int)$row['durasi_menit'] : null;
        return $row;
    }, $rows);
}

function handleGetSemuaPenyewaan(): void
{
    requireAuth('satpam');

    $statusRaw = $_GET['status'] ?? null;
    $search = trim((string)($_GET['search'] ?? ''));

    $conditions = [];
    $params = [];

    if ($statusRaw !== null && trim((string)$statusRaw) !== '') {
        $statusValid = normalisasiStatusPenyewaan((string)$statusRaw);
        if ($statusValid === null) {
            sendError('Filter status penyewaan tidak valid.', 400);
        }
        $conditions[] = 'p.status_penyewaan = ?';
        $params[] = $statusValid;
    }

    if ($search !== '') {
        $conditions[] = '(u.nim LIKE ? OR u.nama_lengkap LIKE ? OR sp.kode_sepeda LIKE ? OR sa.nama_stasiun LIKE ? OR st.nama_stasiun LIKE ?)';
        $keyword = '%' . $search . '%';
        $params[] = $keyword;
        $params[] = $keyword;
        $params[] = $keyword;
        $params[] = $keyword;
        $params[] = $keyword;
    }

    $whereClause = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';
    $pdo = getDbConnection();
    $daftar = queryPenyewaanLengkap($pdo, $whereClause, $params);

    sendSuccess('Daftar transaksi penyewaan berhasil dimuat.', $daftar, 200);
}

function handleGetPenyewaanSaya(): void
{
    $user = requireAuth();
    $penggunaId = (int)$user['pengguna_id'];
    $statusRaw = $_GET['status'] ?? null;

    $conditions = ['p.pengguna_id = ?'];
    $params = [$penggunaId];

    if ($statusRaw !== null && trim((string)$statusRaw) !== '') {
        $statusValid = normalisasiStatusPenyewaan((string)$statusRaw);
        if ($statusValid === null) {
            sendError('Filter status penyewaan tidak valid.', 400);
        }
        $conditions[] = 'p.status_penyewaan = ?';
        $params[] = $statusValid;
    }

    $whereClause = 'WHERE ' . implode(' AND ', $conditions);
    $pdo = getDbConnection();
    $daftar = queryPenyewaanLengkap($pdo, $whereClause, $params);

    sendSuccess('Riwayat penyewaan Anda berhasil dimuat.', $daftar, 200);
}

function handleGetSatuPenyewaan(int $id): void
{
    $user = requireAuth();
    $pdo = getDbConnection();$hasil = queryPenyewaanLengkap($pdo, 'WHERE p.penyewaan_id = ?', [$id]);

    if (empty($hasil)) {
        sendError('Data penyewaan tidak ditemukan.', 404);
    }

    $penyewaan =$hasil[0];
    if (($user['peran'] ?? '') !== 'satpam' && $penyewaan['pengguna_id'] !== (int)$user['pengguna_id']) {
        sendError('Akses ditolak. Anda hanya dapat melihat transaksi milik akun Anda sendiri.', 403);
    }

    sendSuccess('Detail penyewaan berhasil dimuat.', $penyewaan, 200);
}

function handlePesanSepeda(): void
{
    $user = requireAuth('mahasiswa');
    $penggunaId = (int)$user['pengguna_id'];

    $input = getJsonInput();
    $sepedaId = (int)($input['sepeda_id'] ?? 0);
    if ($sepedaId <= 0) {
        sendError('Unit sepeda wajib dipilih.', 400);
    }

    $pdo = getDbConnection();$pdo->beginTransaction();

    try {
        // Validasi REQ-4.1: maksimal 1 transaksi aktif per mahasiswa
        $stmtAktif =$pdo->prepare(
            "SELECT penyewaan_id FROM penyewaan
             WHERE pengguna_id = ?
               AND status_penyewaan IN ('Menunggu Konfirmasi', 'Aktif', 'Menunggu Pengembalian')
             LIMIT 1 FOR UPDATE"
        );
        $stmtAktif->execute([$penggunaId]);
        if ($stmtAktif->fetch()) {$pdo->rollBack();
            sendError('Anda masih memiliki transaksi penyewaan yang sedang berlangsung.', 400);
        }

        // Kunci baris sepeda dan periksa kelayakan unit + status stasiun (NFR-SAFE-01 & NFR-SAFE-02)
        $stmtSepeda =$pdo->prepare(
            "SELECT sp.sepeda_id, sp.kode_sepeda, sp.stasiun_id, sp.status_sepeda,
                    s.nama_stasiun, s.status_stasiun
             FROM sepeda sp
             INNER JOIN stasiun s ON s.stasiun_id = sp.stasiun_id
             WHERE sp.sepeda_id = ?
             LIMIT 1 FOR UPDATE"
        );
        $stmtSepeda->execute([$sepedaId]);
        $sepeda =$stmtSepeda->fetch();

        if (!$sepeda) {$pdo->rollBack();
            sendError('Unit sepeda tidak ditemukan.', 404);
        }

        if ($sepeda['status_stasiun'] !== 'Buka') {$pdo->rollBack();
            sendError("Stasiun {$sepeda['nama_stasiun']} sedang ditutup sementara.", 400);
        }

        if ($sepeda['status_sepeda'] !== 'Tersedia') {$pdo->rollBack();
            sendError("Sepeda {$sepeda['kode_sepeda']} tidak tersedia (status: {$sepeda['status_sepeda']}).", 400);
        }

        $stmtInsert =$pdo->prepare(
            "INSERT INTO penyewaan (pengguna_id, sepeda_id, stasiun_asal_id, status_penyewaan)
             VALUES (?, ?, ?, 'Menunggu Konfirmasi')"
        );
        $stmtInsert->execute([$penggunaId, $sepedaId, (int)$sepeda['stasiun_id']]);
        $penyewaanId = (int)$pdo->lastInsertId();

        $stmtUpdateSepeda =$pdo->prepare(
            "UPDATE sepeda SET status_sepeda = 'Dipesan' WHERE sepeda_id = ?"
        );
        $stmtUpdateSepeda->execute([$sepedaId]);

        $pdo->commit();

        $hasil = queryPenyewaanLengkap($pdo, 'WHERE p.penyewaan_id = ?', [$penyewaanId]);
        sendSuccess(
            'Pengajuan peminjaman berhasil. Silakan temui petugas di stasiun asal untuk verifikasi pengambilan.',
            $hasil[0],
            201
        );
    } catch (Throwable$e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();
        }
        throw $e;
    }
}

function handleBatalkanPesanan(int $id): void
{
    $user = requireAuth('mahasiswa');
    $penggunaId = (int)$user['pengguna_id'];

    $pdo = getDbConnection();$pdo->beginTransaction();

    try {
        $stmt =$pdo->prepare(
            'SELECT penyewaan_id, pengguna_id, sepeda_id, status_penyewaan
             FROM penyewaan WHERE penyewaan_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$id]);
        $sewa =$stmt->fetch();

        if (!$sewa) {$pdo->rollBack();
            sendError('Data penyewaan tidak ditemukan.', 404);
        }

        if ((int)$sewa['pengguna_id'] !== $penggunaId) {$pdo->rollBack();
            sendError('Akses ditolak. Anda tidak dapat membatalkan pesanan milik pengguna lain.', 403);
        }

        if ($sewa['status_penyewaan'] !== 'Menunggu Konfirmasi') {$pdo->rollBack();
            sendError('Hanya pengajuan berstatus Menunggu Konfirmasi yang dapat dibatalkan.', 400);
        }

        $pdo->prepare("UPDATE penyewaan SET status_penyewaan = 'Dibatalkan' WHERE penyewaan_id = ?")
            ->execute([$id]);$pdo->prepare("UPDATE sepeda SET status_sepeda = 'Tersedia' WHERE sepeda_id = ?")
            ->execute([(int)$sewa['sepeda_id']]);

        $pdo->commit();

        $hasil = queryPenyewaanLengkap($pdo, 'WHERE p.penyewaan_id = ?', [$id]);
        sendSuccess('Pengajuan peminjaman berhasil dibatalkan.', $hasil[0], 200);
    } catch (Throwable$e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();
        }
        throw $e;
    }
}

function handleTolakPesanan(int $id): void
{
    requireAuth('satpam');

    $pdo = getDbConnection();$pdo->beginTransaction();

    try {
        $stmt =$pdo->prepare(
            'SELECT penyewaan_id, sepeda_id, status_penyewaan
             FROM penyewaan WHERE penyewaan_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$id]);
        $sewa =$stmt->fetch();

        if (!$sewa) {$pdo->rollBack();
            sendError('Data penyewaan tidak ditemukan.', 404);
        }

        if ($sewa['status_penyewaan'] !== 'Menunggu Konfirmasi') {$pdo->rollBack();
            sendError('Hanya pengajuan berstatus Menunggu Konfirmasi yang dapat ditolak.', 400);
        }

        $pdo->prepare("UPDATE penyewaan SET status_penyewaan = 'Dibatalkan' WHERE penyewaan_id = ?")
            ->execute([$id]);$pdo->prepare("UPDATE sepeda SET status_sepeda = 'Tersedia' WHERE sepeda_id = ?")
            ->execute([(int)$sewa['sepeda_id']]);

        $pdo->commit();

        $hasil = queryPenyewaanLengkap($pdo, 'WHERE p.penyewaan_id = ?', [$id]);
        sendSuccess('Pengajuan peminjaman telah ditolak dan unit dikembalikan menjadi Tersedia.', $hasil[0], 200);
    } catch (Throwable$e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();
        }
        throw $e;
    }
}

function handleKonfirmasiPengambilan(int $id): void
{
    requireAuth('satpam');

    $pdo = getDbConnection();$pdo->beginTransaction();

    try {
        $stmt =$pdo->prepare(
            'SELECT penyewaan_id, sepeda_id, status_penyewaan
             FROM penyewaan WHERE penyewaan_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$id]);
        $sewa =$stmt->fetch();

        if (!$sewa) {$pdo->rollBack();
            sendError('Data penyewaan tidak ditemukan.', 404);
        }

        if ($sewa['status_penyewaan'] !== 'Menunggu Konfirmasi') {$pdo->rollBack();
            sendError('Hanya pengajuan berstatus Menunggu Konfirmasi yang dapat disetujui.', 400);
        }

        $pdo->prepare(
            "UPDATE penyewaan
             SET status_penyewaan = 'Aktif', waktu_mulai = CURRENT_TIMESTAMP
             WHERE penyewaan_id = ?"
        )->execute([$id]);

        $pdo->prepare("UPDATE sepeda SET status_sepeda = 'Dipinjam' WHERE sepeda_id = ?")
            ->execute([(int)$sewa['sepeda_id']]);

        $pdo->commit();

        $hasil = queryPenyewaanLengkap($pdo, 'WHERE p.penyewaan_id = ?', [$id]);
        sendSuccess('Pengambilan sepeda berhasil dikonfirmasi. Status transaksi kini Aktif.', $hasil[0], 200);
    } catch (Throwable$e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();
        }
        throw $e;
    }
}

function handleAjukanPengembalian(int $id): void
{
    $user = requireAuth('mahasiswa');
    $penggunaId = (int)$user['pengguna_id'];

    $input = getJsonInput();
    $stasiunTujuanId = (int)($input['stasiun_tujuan_id'] ?? 0);
    if ($stasiunTujuanId <= 0) {
        sendError('Stasiun tujuan pengembalian wajib dipilih.', 400);
    }

    $pdo = getDbConnection();$pdo->beginTransaction();

    try {
        $stmt =$pdo->prepare(
            'SELECT penyewaan_id, pengguna_id, status_penyewaan
             FROM penyewaan WHERE penyewaan_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$id]);
        $sewa =$stmt->fetch();

        if (!$sewa) {$pdo->rollBack();
            sendError('Data penyewaan tidak ditemukan.', 404);
        }

        if ((int)$sewa['pengguna_id'] !== $penggunaId) {$pdo->rollBack();
            sendError('Akses ditolak. Anda hanya dapat mengajukan pengembalian untuk transaksi Anda sendiri.', 403);
        }

        if ($sewa['status_penyewaan'] !== 'Aktif') {$pdo->rollBack();
            sendError('Pengajuan pengembalian hanya dapat dilakukan pada transaksi berstatus Aktif.', 400);
        }

        // Validasi REQ-4.4 & NFR-SAFE-02: stasiun tujuan harus Buka dan masih memiliki slot parkir kosong
        $stmtStasiun =$pdo->prepare(
            'SELECT stasiun_id, nama_stasiun, kapasitas, status_stasiun
             FROM stasiun WHERE stasiun_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmtStasiun->execute([$stasiunTujuanId]);
        $stasiun =$stmtStasiun->fetch();

        if (!$stasiun) {$pdo->rollBack();
            sendError('Stasiun tujuan tidak ditemukan.', 404);
        }

        if ($stasiun['status_stasiun'] !== 'Buka') {$pdo->rollBack();
            sendError("Stasiun {$stasiun['nama_stasiun']} sedang ditutup sehingga tidak dapat menerima pengembalian.", 400);
        }

        $stmtTerparkir =$pdo->prepare(
            "SELECT COUNT(*) AS total FROM sepeda WHERE stasiun_id = ? AND status_sepeda != 'Dipinjam'"
        );
        $stmtTerparkir->execute([$stasiunTujuanId]);
        $terparkir = (int)($stmtTerparkir->fetch()['total'] ?? 0);

        if ($terparkir >= (int)$stasiun['kapasitas']) {$pdo->rollBack();
            sendError("Slot parkir di {$stasiun['nama_stasiun']} sedang penuh. Pilih stasiun lain.", 400);
        }

        $pdo->prepare(
            "UPDATE penyewaan
             SET stasiun_tujuan_id = ?, status_penyewaan = 'Menunggu Pengembalian'
             WHERE penyewaan_id = ?"
        )->execute([$stasiunTujuanId,$id]);

        $pdo->commit();

        $hasil = queryPenyewaanLengkap($pdo, 'WHERE p.penyewaan_id = ?', [$id]);
        sendSuccess(
            'Pengajuan pengembalian dikirim. Serahkan sepeda dan kunci kepada petugas di stasiun tujuan.',
            $hasil[0],
            200
        );
    } catch (Throwable$e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();
        }
        throw $e;
    }
}

function handleSelesaikanPenyewaan(int $id): void
{
    requireAuth('satpam');

    $input = getJsonInput();$stasiunTujuanInput = isset($input['stasiun_tujuan_id']) ? (int)$input['stasiun_tujuan_id'] : 0;
    $kondisiRaw = strtolower(trim((string)($input['kondisi_sepeda'] ?? 'tersedia')));
    $statusSepedaAkhir =$kondisiRaw === 'perbaikan' ? 'Perbaikan' : 'Tersedia';

    $pdo = getDbConnection();$pdo->beginTransaction();

    try {
        $stmt =$pdo->prepare(
            'SELECT penyewaan_id, sepeda_id, stasiun_tujuan_id, status_penyewaan
             FROM penyewaan WHERE penyewaan_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$id]);
        $sewa =$stmt->fetch();

        if (!$sewa) {$pdo->rollBack();
            sendError('Data penyewaan tidak ditemukan.', 404);
        }

        if (!in_array($sewa['status_penyewaan'], ['Menunggu Pengembalian', 'Aktif'], true)) {$pdo->rollBack();
            sendError('Hanya transaksi berstatus Menunggu Pengembalian atau Aktif yang dapat diselesaikan.', 400);
        }

        $stasiunTujuanId =$stasiunTujuanInput > 0
            ? $stasiunTujuanInput
            : (int)($sewa['stasiun_tujuan_id'] ?? 0);

        if ($stasiunTujuanId <= 0) {$pdo->rollBack();
            sendError('Stasiun tujuan pengembalian wajib ditentukan.', 400);
        }

        $stmtStasiun =$pdo->prepare(
            'SELECT stasiun_id, nama_stasiun, kapasitas, status_stasiun
             FROM stasiun WHERE stasiun_id = ? LIMIT 1 FOR UPDATE'
        );
        $stmtStasiun->execute([$stasiunTujuanId]);
        $stasiun =$stmtStasiun->fetch();

        if (!$stasiun) {$pdo->rollBack();
            sendError('Stasiun tujuan tidak ditemukan.', 404);
        }

        if ($stasiun['status_stasiun'] !== 'Buka') {$pdo->rollBack();
            sendError("Stasiun {$stasiun['nama_stasiun']} sedang ditutup.", 400);
        }

        $stmtTerparkir =$pdo->prepare(
            "SELECT COUNT(*) AS total FROM sepeda
             WHERE stasiun_id = ? AND status_sepeda != 'Dipinjam' AND sepeda_id != ?"
        );
        $stmtTerparkir->execute([$stasiunTujuanId, (int)$sewa['sepeda_id']]);
        $terparkir = (int)($stmtTerparkir->fetch()['total'] ?? 0);

        if ($terparkir >= (int)$stasiun['kapasitas']) {$pdo->rollBack();
            sendError("Slot parkir di {$stasiun['nama_stasiun']} sudah penuh.", 400);
        }

        $pdo->prepare(
            "UPDATE penyewaan
             SET stasiun_tujuan_id = ?, waktu_selesai = CURRENT_TIMESTAMP, status_penyewaan = 'Selesai'
             WHERE penyewaan_id = ?"
        )->execute([$stasiunTujuanId,$id]);

        $pdo->prepare(
            'UPDATE sepeda SET stasiun_id = ?, status_sepeda = ? WHERE sepeda_id = ?'
        )->execute([$stasiunTujuanId, $statusSepedaAkhir, (int)$sewa['sepeda_id']]);

        $pdo->commit();

        $hasil = queryPenyewaanLengkap($pdo, 'WHERE p.penyewaan_id = ?', [$id]);
        $pesanAkhir =$statusSepedaAkhir === 'Perbaikan'
            ? 'Pengembalian selesai. Unit sepeda dipindahkan ke stasiun tujuan dengan status Perbaikan.'
            : 'Pengembalian selesai. Unit sepeda kini Tersedia di stasiun tujuan.';
        sendSuccess($pesanAkhir, $hasil[0], 200);
    } catch (Throwable$e) {
        if ($pdo->inTransaction()) {$pdo->rollBack();
        }
        throw $e;
    }
}