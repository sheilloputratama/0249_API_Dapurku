<?php
include_once __DIR__ . "/../../koneks.php";
include_once __DIR__ . "/../../helpers.php";

dapurku_cors();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Metode tidak diizinkan', 405);
}

$data = input_json();
$nama     = isset($data['nama']) ? trim((string) $data['nama']) : '';
$email    = isset($data['email']) ? trim((string) $data['email']) : '';
$password = isset($data['password']) ? (string) $data['password'] : '';
$confirm  = null;
if (isset($data['confirm_password'])) {
    $confirm = (string) $data['confirm_password'];
} elseif (isset($data['konfirmasi_password'])) {
    $confirm = (string) $data['konfirmasi_password'];
}

$errors = array();
if ($nama === '' || mb_strlen($nama) > 100) {
    $errors['nama'] = 'Nama wajib diisi (maksimal 100 karakter)';
}
if ($nama !== '' && preg_match('/[0-9]/', $nama)) {
    $errors['nama'] = 'Nama tidak boleh mengandung angka';
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
    $errors['email'] = 'Format email tidak valid';
}
if (strlen($password) < 8) {
    $errors['password'] = 'Minimal 8 karakter';
}
if ($confirm !== null && $confirm !== $password) {
    $errors['confirm_password'] = 'Konfirmasi password tidak sama';
}
if (count($errors) > 0) {
    json_error('Validasi gagal', 422, $errors);
}

// Email harus unik (REQ-3.0.1).
$stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "s", $email);
mysqli_stmt_execute($stmt);
$exists = mysqli_stmt_get_result($stmt);
if ($exists && mysqli_num_rows($exists) > 0) {
    mysqli_stmt_close($stmt);
    json_error('Email sudah terdaftar', 409, array('email' => 'Email sudah terdaftar'));
}
mysqli_stmt_close($stmt);

$hash = password_hash($password, PASSWORD_BCRYPT);
$stmt = mysqli_prepare($conn,
    "INSERT INTO users (nama, email, password_hash, role) VALUES (?, ?, ?, 'admin')");
mysqli_stmt_bind_param($stmt, "sss", $nama, $email, $hash);
if (!mysqli_stmt_execute($stmt)) {
    mysqli_stmt_close($stmt);
    json_error('Registrasi gagal', 500);
}
$id = mysqli_insert_id($conn);
mysqli_stmt_close($stmt);

json_ok(array(
    'id'    => (int) $id,
    'nama'  => $nama,
    'email' => $email,
    'role'  => 'admin',
), 'Registrasi berhasil', 201);
?>
