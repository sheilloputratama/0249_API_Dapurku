<?php
include_once __DIR__ . "/../../koneks.php";
include_once __DIR__ . "/../../helpers.php";

dapurku_cors();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Metode tidak diizinkan', 405);
}

$data = input_json();
$refresh = isset($data['refresh_token']) ? trim((string) $data['refresh_token']) : '';
if ($refresh === '') {
    json_error('Validasi gagal', 422, array('refresh_token' => 'Refresh token wajib diisi'));
}
$hash = hash('sha256', $refresh);

$stmt = mysqli_prepare($conn,
    "SELECT u.id, u.nama, u.email, u.role, u.atribut_tambahan, u.created_at FROM refresh_tokens r
     JOIN users u ON u.id = r.user_id
     WHERE r.token_hash = ? AND r.revoked_at IS NULL
       AND (r.expires_at IS NULL OR r.expires_at > NOW()) LIMIT 1");
mysqli_stmt_bind_param($stmt, "s", $hash);
mysqli_stmt_execute($stmt);
$user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$user) {
    json_error('Refresh token tidak valid atau sudah dicabut', 401);
}

// Access token baru juga tanpa masa kedaluwarsa (unlimited, ISS-06).
$now = time();
$access = jwt_create(array(
    'sub'   => intval($user['id']),
    'email' => $user['email'],
    'role'  => $user['role'],
    'iat'   => $now,
));

json_ok(array(
    'access_token' => $access,
    'token_type'   => 'Bearer',
    'expires_in'   => null,
    'user' => array(
        'id'    => intval($user['id']),
        'nama'  => $user['nama'],
        'email' => $user['email'],
        'role'  => $user['role'],
        'atribut_tambahan' => atribut_obj($user['atribut_tambahan']),
        'created_at' => $user['created_at'],
    ),
), 'Token diperbarui');
?>
