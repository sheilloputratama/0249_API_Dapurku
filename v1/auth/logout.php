<?php
include_once __DIR__ . "/../../koneks.php";
include_once __DIR__ . "/../../helpers.php";

dapurku_cors();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Metode tidak diizinkan', 405);
}

$auth = require_auth();
$data = input_json();

// Cabut refresh token yang sedang aktif. Tanpa refresh_token di body,
// seluruh refresh token milik pengguna ini dicabut.
if (isset($data['refresh_token']) && trim((string) $data['refresh_token']) !== '') {
    $hash = hash('sha256', trim((string) $data['refresh_token']));
    $stmt = mysqli_prepare($conn,
        "UPDATE refresh_tokens SET revoked_at = NOW()
         WHERE token_hash = ? AND user_id = ? AND revoked_at IS NULL");
    $uid = intval($auth['sub']);
    mysqli_stmt_bind_param($stmt, "si", $hash, $uid);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
} else {
    $stmt = mysqli_prepare($conn,
        "UPDATE refresh_tokens SET revoked_at = NOW()
         WHERE user_id = ? AND revoked_at IS NULL");
    $uid = intval($auth['sub']);
    mysqli_stmt_bind_param($stmt, "i", $uid);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

json_ok(null, 'Logout berhasil');
?>
