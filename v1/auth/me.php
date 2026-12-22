<?php
include_once __DIR__ . "/../../koneks.php";
include_once __DIR__ . "/../../helpers.php";

dapurku_cors();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Metode tidak diizinkan', 405);
}

$auth = require_auth();
$stmt = mysqli_prepare($conn,
    "SELECT id, nama, email, role, atribut_tambahan, created_at
     FROM users WHERE id = ? LIMIT 1");
$uid = intval($auth['sub']);
mysqli_stmt_bind_param($stmt, "i", $uid);
mysqli_stmt_execute($stmt);
$user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$user) {
    json_error('Pengguna tidak ditemukan', 404);
}

json_ok(array(
    'id'               => intval($user['id']),
    'nama'             => $user['nama'],
    'email'            => $user['email'],
    'role'             => $user['role'],
    'atribut_tambahan' => atribut_obj($user['atribut_tambahan']),
    'created_at'       => $user['created_at'],
));
?>
