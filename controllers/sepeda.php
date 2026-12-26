<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../helpers/jwt.php';

function normalisasiStatusSepeda(?string $status): ?string
{
    if ($status === null) {
        return null;
    }
    return match (strtolower(trim($status))) {
        'tersedia' => 'Tersedia',
        'dipesan' => 'Dipesan',
        'dipinjam' => 'Dipinjam',
        'perbaikan' => 'Perbaikan',
        default => null,
    };
}

function cekSlotStasiunTersedia(PDO $pdo, int $stasiunId, ?int $kecualikanSepedaId = null): array
{
    $stmtStasiun = $pdo->prepare(
        'SELECT stasiun_id, nama_stasiun, kapasitas FROM stasiun WHERE stasiun_id = ? LIMIT 1'
    );
    $stmtStasiun->execute([$stasiunId]);
    $stasiun = $stmtStasiun->fetch();

    if (!$stasiun) {
        sendError('Stasiun penempatan tidak ditemukan.', 404);
    }

    if ($kecualikanSepedaId !== null) {
        $stmtHitung = $pdo->prepare(
            "SELECT COUNT(*) AS total FROM sepeda
             WHERE stasiun_id = ? AND status_sepeda != 'Dipinjam' AND sepeda_id != ?"
        );
        $stmtHitung->execute([$stasiunId, $kecualikanSepedaId]);
    } else {
        $stmtHitung = $pdo->prepare(
            "SELECT COUNT(*) AS total FROM sepeda
             WHERE stasiun_id = ? AND status_sepeda != 'Dipinjam'"
        );
        $stmtHitung->execute([$stasiunId]);
    }

    $terparkir = (int)($stmtHitung->fetch()['total'] ?? 0);
    $kapasitas = (int)$stasiun['kapasitas'];

    if ($terparkir >= $kapasitas) {
        sendError(
            "Slot parkir di {$stasiun['nama_stasiun']} sudah penuh ($terparkir/$kapasitas unit).",
            400
        );
    }

    return $stasiun;
}

function querySepedaDenganStasiun(PDO $pdo, string $whereClause = '', array $params = []): array
{
    $sql = "
        SELECT
            sp.sepeda_id,
            sp.kode_sepeda,
            sp.merk,
            sp.stasiun_id,
            s.nama_stasiun,
            sp.status_sepeda,
            sp.dibuat_pada
        FROM sepeda sp
        INNER JOIN stasiun s ON s.stasiun_id = sp.stasiun_id
        {$whereClause}
        ORDER BY sp.sepeda_id ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    return array_map(static function (array $row): array {
        $row['sepeda_id'] = (int)$row['sepeda_id'];
        $row['stasiun_id'] = (int)$row['stasiun_id'];
        return $row;
    }, $rows);
}

function handleGetSemuaSepeda(): void
{
    requireAuth();

    $stasiunId = isset($_GET['stasiun_id']) && $_GET['stasiun_id'] !== ''
        ? (int)$_GET['stasiun_id']
        : null;
    $statusRaw = $_GET['status'] ?? null;
    $search = trim((string)($_GET['search'] ?? ''));

    $conditions = [];
    $params = [];

    if ($stasiunId !== null && $stasiunId > 0) {
        $conditions[] = 'sp.stasiun_id = ?';
        $params[] = $stasiunId;
    }

    if ($statusRaw !== null && trim((string)$statusRaw) !== '') {
        $statusValid = normalisasiStatusSepeda((string)$statusRaw);
        if ($statusValid === null) {
            sendError('Filter status sepeda tidak valid.', 400);
        }
        $conditions[] = 'sp.status_sepeda = ?';
        $params[] = $statusValid;
    }

    if ($search !== '') {
        $conditions[] = '(sp.kode_sepeda LIKE ? OR sp.merk LIKE ? OR s.nama_stasiun LIKE ?)';
        $keyword = '%' . $search . '%';
        $params[] = $keyword;
        $params[] = $keyword;
        $params[] = $keyword;
    }

    $whereClause = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';
    $pdo = getDbConnection();
    $daftarSepeda = querySepedaDenganStasiun($pdo, $whereClause, $params);

    sendSuccess('Daftar sepeda berhasil dimuat.', $daftarSepeda, 200);
}

function handleGetSatuSepeda(int $id): void
{
    requireAuth();

    $pdo = getDbConnection();
    $hasil = querySepedaDenganStasiun($pdo, 'WHERE sp.sepeda_id = ?', [$id]);
    if (empty($hasil)) {
        sendError('Data sepeda tidak ditemukan.', 404);
    }

    sendSuccess('Detail sepeda berhasil dimuat.', $hasil[0], 200);
}

function handleTambahSepeda(): void
{
    requireAuth('satpam');

    $input = getJsonInput();
    $kodeSepeda = strtoupper(trim((string)($input['kode_sepeda'] ?? '')));
    $merk = trim((string)($input['merk'] ?? ''));
    $stasiunId = (int)($input['stasiun_id'] ?? 0);
    $statusRaw = (string)($input['status_sepeda'] ?? 'Tersedia');
    $statusSepeda = normalisasiStatusSepeda($statusRaw);

    if (strlen($kodeSepeda) < 3) {
        sendError('Kode sepeda minimal terdiri dari 3 karakter.', 400);
    }
    if (strlen($merk) < 2) {
        sendError('Merk atau tipe sepeda minimal terdiri dari 2 karakter.', 400);
    }
    if ($stasiunId <= 0) {
        sendError('Stasiun penempatan wajib dipilih.', 400);
    }
    if (!in_array($statusSepeda, ['Tersedia', 'Perbaikan'], true)) {
        sendError('Status awal sepeda hanya diperbolehkan Tersedia atau Perbaikan.', 400);
    }

    $pdo = getDbConnection();

    $stmtCek = $pdo->prepare('SELECT sepeda_id FROM sepeda WHERE kode_sepeda = ? LIMIT 1');
    $stmtCek->execute([$kodeSepeda]);
    if ($stmtCek->fetch()) {
        sendError('Kode sepeda sudah terdaftar. Gunakan kode unik lain.', 409);
    }

    cekSlotStasiunTersedia($pdo, $stasiunId);

    $stmtInsert = $pdo->prepare(
        'INSERT INTO sepeda (kode_sepeda, merk, stasiun_id, status_sepeda) VALUES (?, ?, ?, ?)'
    );
    $stmtInsert->execute([$kodeSepeda, $merk, $stasiunId, $statusSepeda]);

    $sepedaId = (int)$pdo->lastInsertId();
    $hasil = querySepedaDenganStasiun($pdo, 'WHERE sp.sepeda_id = ?', [$sepedaId]);

    sendSuccess('Unit sepeda baru berhasil ditambahkan.', $hasil[0], 201);
}

function handleEditSepeda(int $id): void
{
    requireAuth('satpam');

    $pdo = getDbConnection();
    $stmtAda = $pdo->prepare(
        'SELECT sepeda_id, stasiun_id, status_sepeda FROM sepeda WHERE sepeda_id = ? LIMIT 1'
    );
    $stmtAda->execute([$id]);
    $sepedaLama = $stmtAda->fetch();

    if (!$sepedaLama) {
        sendError('Data sepeda tidak ditemukan.', 404);
    }

    $input = getJsonInput();
    $kodeSepeda = strtoupper(trim((string)($input['kode_sepeda'] ?? '')));
    $merk = trim((string)($input['merk'] ?? ''));
    $stasiunId = (int)($input['stasiun_id'] ?? 0);
    $statusRaw = (string)($input['status_sepeda'] ?? $sepedaLama['status_sepeda']);
    $statusBaru = normalisasiStatusSepeda($statusRaw);

    if (strlen($kodeSepeda) < 3) {
        sendError('Kode sepeda minimal terdiri dari 3 karakter.', 400);
    }
    if (strlen($merk) < 2) {
        sendError('Merk atau tipe sepeda minimal terdiri dari 2 karakter.', 400);
    }
    if ($stasiunId <= 0) {
        sendError('Stasiun penempatan wajib dipilih.', 400);
    }
    if ($statusBaru === null) {
        sendError('Status sepeda tidak valid.', 400);
    }

    $stmtCekKode = $pdo->prepare(
        'SELECT sepeda_id FROM sepeda WHERE kode_sepeda = ? AND sepeda_id != ? LIMIT 1'
    );
    $stmtCekKode->execute([$kodeSepeda, $id]);
    if ($stmtCekKode->fetch()) {
        sendError('Kode sepeda sudah digunakan oleh unit lain.', 409);
    }

    $statusLama = $sepedaLama['status_sepeda'];
    $sedangTransaksi = in_array($statusLama, ['Dipesan', 'Dipinjam'], true);

    if ($sedangTransaksi) {
        if ($statusBaru !== $statusLama) {
            sendError(
                "Status sepeda yang sedang {$statusLama} tidak dapat diubah secara manual.",
                400
            );
        }
        if ($stasiunId !== (int)$sepedaLama['stasiun_id']) {
            sendError(
                "Lokasi stasiun sepeda yang sedang {$statusLama} tidak dapat dipindahkan secara manual.",
                400
            );
        }
    } else {
        if (!in_array($statusBaru, ['Tersedia', 'Perbaikan'], true)) {
            sendError('Status manual sepeda hanya diperbolehkan Tersedia atau Perbaikan.', 400);
        }
        if ($stasiunId !== (int)$sepedaLama['stasiun_id']) {
            cekSlotStasiunTersedia($pdo, $stasiunId, $id);
        }
    }

    $stmtUpdate = $pdo->prepare(
        'UPDATE sepeda SET kode_sepeda = ?, merk = ?, stasiun_id = ?, status_sepeda = ? WHERE sepeda_id = ?'
    );
    $stmtUpdate->execute([$kodeSepeda, $merk, $stasiunId, $statusBaru, $id]);

    $hasil = querySepedaDenganStasiun($pdo, 'WHERE sp.sepeda_id = ?', [$id]);
    sendSuccess('Data sepeda berhasil diperbarui.', $hasil[0], 200);
}

function handleUbahStatusSepeda(int $id): void
{
    requireAuth('satpam');

    $pdo = getDbConnection();
    $stmtAda = $pdo->prepare(
        'SELECT sepeda_id, stasiun_id, status_sepeda FROM sepeda WHERE sepeda_id = ? LIMIT 1'
    );
    $stmtAda->execute([$id]);
    $sepedaLama = $stmtAda->fetch();

    if (!$sepedaLama) {
        sendError('Data sepeda tidak ditemukan.', 404);
    }

    if (in_array($sepedaLama['status_sepeda'], ['Dipesan', 'Dipinjam'], true)) {
        sendError(
            "Status sepeda yang sedang {$sepedaLama['status_sepeda']} tidak dapat diubah manual.",
            400
        );
    }

    $input = getJsonInput();
    $statusBaru = normalisasiStatusSepeda((string)($input['status_sepeda'] ?? ''));
    if (!in_array($statusBaru, ['Tersedia', 'Perbaikan'], true)) {
        sendError('Status sepeda hanya dapat diubah menjadi Tersedia atau Perbaikan.', 400);
    }

    $stasiunTujuan = isset($input['stasiun_id']) && (int)$input['stasiun_id'] > 0
        ? (int)$input['stasiun_id']
        : (int)$sepedaLama['stasiun_id'];

    if ($stasiunTujuan !== (int)$sepedaLama['stasiun_id']) {
        cekSlotStasiunTersedia($pdo, $stasiunTujuan, $id);
    }

    $stmtUpdate = $pdo->prepare(
        'UPDATE sepeda SET status_sepeda = ?, stasiun_id = ? WHERE sepeda_id = ?'
    );
    $stmtUpdate->execute([$statusBaru, $stasiunTujuan, $id]);

    $hasil = querySepedaDenganStasiun($pdo, 'WHERE sp.sepeda_id = ?', [$id]);
    sendSuccess('Status sepeda berhasil diperbarui.', $hasil[0], 200);
}

function handleHapusSepeda(int $id): void
{
    requireAuth('satpam');

    $pdo = getDbConnection();
    $stmtAda = $pdo->prepare('SELECT sepeda_id, status_sepeda FROM sepeda WHERE sepeda_id = ? LIMIT 1');
    $stmtAda->execute([$id]);
    $sepeda = $stmtAda->fetch();

    if (!$sepeda) {
        sendError('Data sepeda tidak ditemukan.', 404);
    }

    if (in_array($sepeda['status_sepeda'], ['Dipesan', 'Dipinjam'], true)) {
        sendError(
            "Unit sepeda tidak dapat dihapus karena sedang berstatus {$sepeda['status_sepeda']}.",
            400
        );
    }

    try {
        $stmtDelete = $pdo->prepare('DELETE FROM sepeda WHERE sepeda_id = ?');
        $stmtDelete->execute([$id]);
        sendSuccess('Data sepeda berhasil dihapus.', null, 200);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1451) {
            sendError(
                'Unit sepeda tidak dapat dihapus karena sudah tercatat dalam riwayat penyewaan atau laporan kendala. Ubah statusnya menjadi Perbaikan jika tidak dioperasikan.',
                409
            );
        }
        throw $e;
    }
}