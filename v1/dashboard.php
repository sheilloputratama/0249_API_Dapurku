<?php
include_once __DIR__ . "/../koneks.php";
include_once __DIR__ . "/../helpers.php";

dapurku_cors();
require_auth();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Metode tidak diizinkan', 405);
}

$aksi = isset($_GET['aksi']) ? $_GET['aksi'] : 'summary';

if ($aksi === 'bahan-menipis') {
    $stmt = mysqli_prepare($conn,
        "SELECT b.*, k.nama AS kategori_nama FROM bahan b
         JOIN kategori_bahan k ON k.id = b.kategori_id
         WHERE b.status_stok IN ('menipis','habis')
         ORDER BY CASE b.status_stok WHEN 'habis' THEN 0 ELSE 1 END, b.nama ASC");
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $data = array();
    while ($r = mysqli_fetch_assoc($res)) {
        $data[] = array(
            'id'           => intval($r['id']),
            'kategori_id'  => intval($r['kategori_id']),
            'nama'         => $r['nama'],
            'jumlah'       => num_val($r['jumlah']),
            'satuan'       => $r['satuan'],
            'stok_minimum' => num_val($r['stok_minimum']),
            'status_stok'  => $r['status_stok'],
            'kategori'     => array('id' => intval($r['kategori_id']), 'nama' => $r['kategori_nama']),
        );
    }
    mysqli_stmt_close($stmt);
    json_ok($data);
}

// Default: ringkasan untuk kartu Beranda (SRS D.9).
$stmt = mysqli_prepare($conn,
    "SELECT COUNT(*) AS total_bahan,
            COALESCE(SUM(status_stok = 'aman'),0) AS bahan_aman,
            COALESCE(SUM(status_stok = 'menipis'),0) AS bahan_menipis,
            COALESCE(SUM(status_stok = 'habis'),0) AS bahan_habis
     FROM bahan");
mysqli_stmt_execute($stmt);
$b = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

$stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS c FROM daftar_belanja WHERE status = 'aktif'");
mysqli_stmt_execute($stmt);
$daftar_aktif = intval(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['c']);
mysqli_stmt_close($stmt);

$stmt = mysqli_prepare($conn,
    "SELECT COUNT(*) AS c FROM item_belanja i
     JOIN daftar_belanja d ON d.id = i.daftar_id
     WHERE d.status = 'aktif' AND i.is_checked = 0");
mysqli_stmt_execute($stmt);
$item_belum = intval(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['c']);
mysqli_stmt_close($stmt);

$stmt = mysqli_prepare($conn,
    "SELECT COALESCE(SUM(total_biaya),0) AS total FROM riwayat_belanja
     WHERE YEAR(tanggal_belanja) = YEAR(CURDATE()) AND MONTH(tanggal_belanja) = MONTH(CURDATE())");
mysqli_stmt_execute($stmt);
$pengeluaran = floatval(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total']);
mysqli_stmt_close($stmt);

json_ok(array(
    'total_bahan'           => intval($b['total_bahan']),
    'bahan_aman'            => intval($b['bahan_aman']),
    'bahan_menipis'         => intval($b['bahan_menipis']),
    'bahan_habis'           => intval($b['bahan_habis']),
    'daftar_aktif'          => $daftar_aktif,
    'item_belum_dibeli'     => $item_belum,
    'pengeluaran_bulan_ini' => num_val($pengeluaran),
));
?>
