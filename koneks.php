<?php
// Koneksi basis data Dapurku (SRS D.12): mysqli ke MySQL/MariaDB XAMPP.
// File praktikum lama disimpan sebagai koneks_tiumy.php (DB tiumy).
$server   = "localhost";
$user     = "root";
$password = "";
$namadb   = "dapurku";

$conn = mysqli_connect($server, $user, $password, $namadb);
if (!$conn) {
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(array('success' => false, 'message' => 'Koneksi basis data gagal'));
    die();
}
mysqli_set_charset($conn, "utf8mb4");

// Secret JWT dari environment variable, atau config_local.php khusus
// mesin lokal ini (tidak ikut ke repository). Tanpa keduanya, API
// menolak jalan daripada memakai secret bawaan (SRS 5.3).
if (!defined('JWT_SECRET')) {
    $secret = getenv('DAPURKU_JWT_SECRET');
    if (($secret === false || $secret === '') && isset($_SERVER['DAPURKU_JWT_SECRET'])) {
        $secret = $_SERVER['DAPURKU_JWT_SECRET'];
    }
    if (($secret === false || $secret === '') && file_exists(__DIR__ . '/config_local.php')) {
        $jwt_secret_local = '';
        include __DIR__ . '/config_local.php';
        $secret = $jwt_secret_local;
    }
    if ($secret === false || $secret === '') {
        header('Content-Type: application/json');
        http_response_code(500);
        echo json_encode(array('success' => false, 'message' => 'Konfigurasi server belum lengkap'));
        die();
    }
    define('JWT_SECRET', $secret);
}
?>
