CREATE DATABASE IF NOT EXISTS goweskuy_db
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE goweskuy_db;

-- 1. Tabel pengguna
CREATE TABLE IF NOT EXISTS pengguna (
    pengguna_id INT AUTO_INCREMENT PRIMARY KEY,
    nim VARCHAR(20) NOT NULL UNIQUE,
    nama_lengkap VARCHAR(100) NOT NULL,
    kata_sandi VARCHAR(255) NOT NULL,
    peran ENUM('mahasiswa', 'satpam') NOT NULL DEFAULT 'mahasiswa',
    dibuat_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. Tabel stasiun
CREATE TABLE IF NOT EXISTS stasiun (
    stasiun_id INT AUTO_INCREMENT PRIMARY KEY,
    nama_stasiun VARCHAR(100) NOT NULL UNIQUE,
    keterangan_lokasi VARCHAR(255) NOT NULL,
    kapasitas INT NOT NULL,
    status_stasiun ENUM('Buka', 'Tutup') NOT NULL DEFAULT 'Buka',
    dibuat_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 3. Tabel sepeda (+ kolom merk sesuai REQ-2.2 & REQ-2.4)
CREATE TABLE IF NOT EXISTS sepeda (
    sepeda_id INT AUTO_INCREMENT PRIMARY KEY,
    kode_sepeda VARCHAR(20) NOT NULL UNIQUE,
    merk VARCHAR(100) NOT NULL,
    stasiun_id INT NOT NULL,
    status_sepeda ENUM('Tersedia', 'Dipesan', 'Dipinjam', 'Perbaikan') NOT NULL DEFAULT 'Tersedia',
    dibuat_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_sepeda_stasiun
        FOREIGN KEY (stasiun_id) REFERENCES stasiun(stasiun_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 4. Tabel penyewaan
CREATE TABLE IF NOT EXISTS penyewaan (
    penyewaan_id INT AUTO_INCREMENT PRIMARY KEY,
    pengguna_id INT NOT NULL,
    sepeda_id INT NOT NULL,
    stasiun_asal_id INT NOT NULL,
    stasiun_tujuan_id INT NULL,
    status_penyewaan ENUM(
        'Menunggu Konfirmasi',
        'Aktif',
        'Menunggu Pengembalian',
        'Selesai',
        'Dibatalkan'
    ) NOT NULL DEFAULT 'Menunggu Konfirmasi',
    waktu_pengajuan TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    waktu_mulai TIMESTAMP NULL DEFAULT NULL,
    waktu_selesai TIMESTAMP NULL DEFAULT NULL,
    CONSTRAINT fk_penyewaan_pengguna
        FOREIGN KEY (pengguna_id) REFERENCES pengguna(pengguna_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_penyewaan_sepeda
        FOREIGN KEY (sepeda_id) REFERENCES sepeda(sepeda_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_penyewaan_stasiun_asal
        FOREIGN KEY (stasiun_asal_id) REFERENCES stasiun(stasiun_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_penyewaan_stasiun_tujuan
        FOREIGN KEY (stasiun_tujuan_id) REFERENCES stasiun(stasiun_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- 5. Tabel laporan
CREATE TABLE IF NOT EXISTS laporan (
    laporan_id INT AUTO_INCREMENT PRIMARY KEY,
    pengguna_id INT NOT NULL,
    sepeda_id INT NOT NULL,
    penyewaan_id INT NULL,
    deskripsi VARCHAR(300) NOT NULL,
    status_laporan ENUM('Baru', 'Ditindaklanjuti', 'Selesai') NOT NULL DEFAULT 'Baru',
    dibuat_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_laporan_pengguna
        FOREIGN KEY (pengguna_id) REFERENCES pengguna(pengguna_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_laporan_sepeda
        FOREIGN KEY (sepeda_id) REFERENCES sepeda(sepeda_id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_laporan_penyewaan
        FOREIGN KEY (penyewaan_id) REFERENCES penyewaan(penyewaan_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- ============================================================
-- DATA AWAL UJI COBA (SEED)
-- Password semua akun uji: 123456 (hash Bcrypt standar PHP)
-- ============================================================
INSERT INTO pengguna (nim, nama_lengkap, kata_sandi, peran) VALUES
('STP001', 'Budi Santoso (Satpam)', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'satpam'),
('20230140174', 'Muhammad Rifal Ardi Mustofa', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'mahasiswa');

INSERT INTO stasiun (nama_stasiun, keterangan_lokasi, kapasitas, status_stasiun) VALUES
('Stasiun Gerbang Utama', 'Sisi timur pos keamanan gerbang utama kampus', 10, 'Buka'),
('Stasiun Gedung Terpadu', 'Depan lobi selatan Gedung AR Fachruddin B', 8, 'Buka'),
('Stasiun Perpustakaan', 'Area parkir sepeda sisi barat Perpustakaan Pusat', 6, 'Buka'),
('Stasiun Masjid Kampus', 'Halaman utara Masjid KH Ahmad Dahlan', 5, 'Tutup');

INSERT INTO sepeda (kode_sepeda, merk, stasiun_id, status_sepeda) VALUES
('GK-001', 'Polygon Sierra', 1, 'Tersedia'),
('GK-002', 'Polygon Monarch', 1, 'Tersedia'),
('GK-003', 'United Detroit', 1, 'Perbaikan'),
('GK-004', 'Wimcycle Roadtech', 2, 'Tersedia'),
('GK-005', 'Polygon Sierra', 2, 'Tersedia'),
('GK-006', 'United Miami', 3, 'Tersedia');