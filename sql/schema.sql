-- Dapurku: skema basis data (SRS Appendix B.2/B.3 + D.12)
-- 6 entitas utama + 2 tabel bantu sesi (refresh_tokens, login_attempts).
-- Seluruh PK/FK bertipe INT. Atribut dinamis disimpan di kolom JSON.

CREATE DATABASE IF NOT EXISTS dapurku CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE dapurku;

-- ---------------------------------------------------------------- users
CREATE TABLE IF NOT EXISTS users (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    nama              VARCHAR(100) NOT NULL,
    email             VARCHAR(150) NOT NULL UNIQUE,
    password_hash     VARCHAR(255) NOT NULL,
    role              ENUM('admin') NOT NULL DEFAULT 'admin',
    atribut_tambahan  JSON NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE = InnoDB;

-- ----------------------------------------------------------- kategori_bahan
CREATE TABLE IF NOT EXISTS kategori_bahan (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    nama              VARCHAR(80) NOT NULL UNIQUE,
    deskripsi         TEXT NULL,
    warna             CHAR(7) NULL DEFAULT '#4CAF50',
    ikon              VARCHAR(40) NULL,
    urutan            INT NOT NULL DEFAULT 0,
    atribut_tambahan  JSON NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE = InnoDB;

-- ------------------------------------------------------------------- bahan
CREATE TABLE IF NOT EXISTS bahan (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    kategori_id       INT NOT NULL,
    nama              VARCHAR(120) NOT NULL,
    jumlah            DECIMAL(10,2) NOT NULL DEFAULT 0,
    satuan            VARCHAR(20) NOT NULL,
    stok_minimum      DECIMAL(10,2) NOT NULL DEFAULT 0,
    catatan           TEXT NULL,
    atribut_tambahan  JSON NULL,
    -- BR-01: status turunan dihitung otomatis di level basis data.
    status_stok       ENUM('aman','menipis','habis')
        GENERATED ALWAYS AS (
            CASE
                WHEN jumlah = 0 THEN 'habis'
                WHEN jumlah <= stok_minimum THEN 'menipis'
                ELSE 'aman'
            END
        ) STORED,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_bahan_kategori
        FOREIGN KEY (kategori_id) REFERENCES kategori_bahan(id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT chk_bahan_jumlah CHECK (jumlah >= 0),
    CONSTRAINT chk_bahan_minimum CHECK (stok_minimum >= 0)
) ENGINE = InnoDB;

-- ------------------------------------------------------------ daftar_belanja
CREATE TABLE IF NOT EXISTS daftar_belanja (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    dibuat_oleh       INT NOT NULL,
    nama              VARCHAR(120) NOT NULL,
    tanggal_rencana   DATE NULL,
    status            ENUM('draft','aktif','selesai') NOT NULL DEFAULT 'draft',
    sumber            ENUM('manual','otomatis') NOT NULL DEFAULT 'manual',
    catatan           TEXT NULL,
    atribut_tambahan  JSON NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_daftar_pembuat
        FOREIGN KEY (dibuat_oleh) REFERENCES users(id)
        ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE = InnoDB;

-- ------------------------------------------------------------- item_belanja
CREATE TABLE IF NOT EXISTS item_belanja (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    daftar_id         INT NOT NULL,
    bahan_id          INT NULL,
    nama_item         VARCHAR(120) NOT NULL,
    jumlah            DECIMAL(10,2) NOT NULL DEFAULT 1,
    satuan            VARCHAR(20) NOT NULL,
    harga_estimasi    DECIMAL(12,2) NULL,
    is_checked        TINYINT(1) NOT NULL DEFAULT 0,
    is_stok_diterapkan TINYINT(1) NOT NULL DEFAULT 0,
    catatan           TEXT NULL,
    atribut_tambahan  JSON NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_item_daftar
        FOREIGN KEY (daftar_id) REFERENCES daftar_belanja(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    -- BR-09/REQ-3.2.4: bahan terhapus hanya melepas referensi, item tetap ada.
    CONSTRAINT fk_item_bahan
        FOREIGN KEY (bahan_id) REFERENCES bahan(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT chk_item_jumlah CHECK (jumlah > 0),
    CONSTRAINT chk_item_harga CHECK (harga_estimasi IS NULL OR harga_estimasi >= 0)
) ENGINE = InnoDB;

-- ----------------------------------------------------------- riwayat_belanja
CREATE TABLE IF NOT EXISTS riwayat_belanja (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    daftar_id         INT NULL,
    tanggal_belanja   DATE NOT NULL,
    total_biaya       DECIMAL(12,2) NOT NULL DEFAULT 0,
    toko              VARCHAR(120) NULL,
    bukti_path        VARCHAR(255) NULL,
    catatan           TEXT NULL,
    atribut_tambahan  JSON NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_riwayat_daftar
        FOREIGN KEY (daftar_id) REFERENCES daftar_belanja(id)
        ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT chk_riwayat_total CHECK (total_biaya >= 0),
    -- ERD B.2: satu daftar memiliki 0..1 riwayat (NULL boleh banyak).
    UNIQUE KEY uq_riwayat_daftar (daftar_id)
) ENGINE = InnoDB;

-- ------------------------------------------------- tabel bantu (di luar 6 entitas)
-- Refresh token disimpan sebagai hash SHA-256 dan dapat dicabut saat logout (5.3).
CREATE TABLE IF NOT EXISTS refresh_tokens (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT NOT NULL,
    token_hash  CHAR(64) NOT NULL,
    expires_at  DATETIME NULL,
    revoked_at  DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_refresh_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    INDEX idx_refresh_hash (token_hash)
) ENGINE = InnoDB;

-- Pembatasan percobaan login: maks 5x gagal per menit per akun (REQ-3.0.3).
CREATE TABLE IF NOT EXISTS login_attempts (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    email       VARCHAR(150) NOT NULL,
    berhasil    TINYINT(1) NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attempt_email_waktu (email, created_at)
) ENGINE = InnoDB;

-- --------------------------------------------------------------- data awal
INSERT IGNORE INTO kategori_bahan (nama, deskripsi, warna, ikon, urutan) VALUES
    ('Sayur',       'Sayuran segar',        '#4CAF50', 'eco',          1),
    ('Buah',        'Buah-buahan',          '#8BC34A', 'apple',        2),
    ('Protein',     'Daging, telur, ikan',  '#EF6C00', 'protein',      3),
    ('Bumbu',       'Bumbu dapur',          '#FF9800', 'spice',        4),
    ('Karbohidrat', 'Nasi, mie, roti, dll', '#FFC107', 'wheat',        5),
    ('Dairy',       'Susu dan olahannya',   '#03A9F4', 'milk',         6),
    ('Lainnya',     'Kategori lain',        '#9E9E9E', 'category',     7);
