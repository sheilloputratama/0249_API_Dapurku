<?php
include_once __DIR__ . "/../../koneks.php";
include_once __DIR__ . "/../../helpers.php";

dapurku_cors();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Metode tidak diizinkan', 405);
}

$data     = input_json();
$email    = isset($data['email']) ? trim((string) $data['email']) : '';
$password = isset($data['password']) ? (string) $data['password'] : '';

$errors = array();
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Format email tidak valid';
}
if ($password === '') {
    $errors['password'] = 'Password wajib diisi';
}
if (count($errors) > 0) {
    json_error('Validasi gagal', 422, $errors);
}

// REQ-3.0.3: maksimal 5 percobaan gagal per menit per akun (email).
$stmt = mysqli_prepare($conn,
    "SELECT COUNT(*) AS gagal FROM login_attempts
     WHERE email = ? AND berhasil = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)");
mysqli_stmt_bind_param($stmt, "s", $email);
mysqli_stmt_execute($stmt);
$row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);
if ($row && intval($row['gagal']) >= 5) {
    json_error('Terlalu banyak percobaan login. Coba lagi nanti.', 429);
}

$stmt = mysqli_prepare($conn,
    "SELECT id, nama, email, password_hash, role, atribut_tambahan, created_at FROM users WHERE email = ? LIMIT 1");
mysqli_stmt_bind_param($stmt, "s", $email);
mysqli_stmt_execute($stmt);
$user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
mysqli_stmt_close($stmt);

if (!$user || !password_verify($password, $user['password_hash'])) {
    $stmt = mysqli_prepare($conn, "INSERT INTO login_attempts (email, berhasil) VALUES (?, 0)");
    mysqli_stmt_bind_param($stmt, "s", $email);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    // Pesan generik: tidak membocorkan apakah email terdaftar atau tidak.
    json_error('Email atau kata sandi salah', 401);
}

$stmt = mysqli_prepare($conn, "INSERT INTO login_attempts (email, berhasil) VALUES (?, 1)");
mysqli_stmt_bind_param($stmt, "s", $email);
mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

// Refresh token: yang disimpan server hanya hash-nya (SRS 5.3).
// Berlaku per logout (ISS-06 teresolusi): tanpa masa kedaluwarsa waktu,
// hanya dicabut saat logout.
$refreshPlain = base64url_encode(random_bytes(32));
$refreshHash  = hash('sha256', $refreshPlain);
$stmt = mysqli_prepare($conn,
    "INSERT INTO refresh_tokens (user_id, token_hash, expires_at)
     VALUES (?, ?, NULL)");
$uid = intval($user['id']);
mysqli_stmt_bind_param($stmt, "is", $uid, $refreshHash);
mysqli_stmt_execute($stmt);
mysqli_stmt_close($stmt);

// Access token JWT HS256 tanpa masa kedaluwarsa (unlimited) sesuai
// keputusan ISS-06 dan teks SRS 3.0.1/5.3/D.3. Angka 900 pada contoh
// respons D.3 adalah satu-satunya bagian yang bertentangan, jadi
// expires_in dikirim null agar konsisten dengan isi tokennya.
$now = time();
$access = jwt_create(array(
    'sub'   => $uid,
    'email' => $user['email'],
    'role'  => $user['role'],
    'iat'   => $now,
));

json_ok(array(
    'access_token'  => $access,
    'refresh_token' => $refreshPlain,
    'token_type'    => 'Bearer',
    'expires_in'    => null,
    'user' => array(
        'id'    => $uid,
        'nama'  => $user['nama'],
        'email' => $user['email'],
        'role'  => $user['role'],
        'atribut_tambahan' => atribut_obj($user['atribut_tambahan']),
        'created_at' => $user['created_at'],
    ),
), 'Login berhasil');
?>
