<?php
include_once __DIR__ . "/../koneks.php";
include_once __DIR__ . "/../helpers.php";

dapurku_cors();
require_auth();

function bentuk_kategori($row) {
    return array(
        'id'               => intval($row['id']),
        'nama'             => $row['nama'],
        'deskripsi'        => $row['deskripsi'],
        'warna'            => $row['warna'],
        'ikon'             => $row['ikon'],
        'urutan'           => intval($row['urutan']),
        'jumlah_bahan'     => intval($row['jumlah_bahan']),
        'atribut_tambahan' => atribut_obj($row['atribut_tambahan']),
    );
}

function ambil_kategori($conn, $id) {
    $stmt = mysqli_prepare($conn,
        "SELECT k.*, (SELECT COUNT(*) FROM bahan b WHERE b.kategori_id = k.id) AS jumlah_bahan
         FROM kategori_bahan k WHERE k.id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row;
}

function nama_kategori_duplikat($conn, $nama, $kecuali_id) {
    $stmt = mysqli_prepare($conn, "SELECT id FROM kategori_bahan WHERE nama = ? AND id <> ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "si", $nama, $kecuali_id);
    mysqli_stmt_execute($stmt);
    $ada = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    mysqli_stmt_close($stmt);
    return $ada;
}

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($method === 'GET' && $id > 0) {
    $row = ambil_kategori($conn, $id);
    if (!$row) {
        json_error('Kategori tidak ditemukan', 404);
    }
    json_ok(bentuk_kategori($row));
}

if ($method === 'GET') {
    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    list($page, $limit, $offset) = pagination_params();
    $where = '';
    $types = '';
    $params = array();
    if ($q !== '') {
        $where = "WHERE k.nama LIKE ?";
        $types = "s";
        $params[] = "%{$q}%";
    }
    $stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM kategori_bahan k {$where}");
    if ($types !== '') {
        bind_params($stmt, $types, $params);
    }
    mysqli_stmt_execute($stmt);
    $total = intval(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total']);
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($conn,
        "SELECT k.*, (SELECT COUNT(*) FROM bahan b WHERE b.kategori_id = k.id) AS jumlah_bahan
         FROM kategori_bahan k {$where} ORDER BY k.urutan ASC, k.nama ASC LIMIT ? OFFSET ?");
    $types2 = $types . "ii";
    $params2 = $params;
    $params2[] = $limit;
    $params2[] = $offset;
    bind_params($stmt, $types2, $params2);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $data = array();
    while ($row = mysqli_fetch_assoc($res)) {
        $data[] = bentuk_kategori($row);
    }
    mysqli_stmt_close($stmt);
    json_ok($data, 'OK', 200, pagination_meta($page, $limit, $total));
}

if ($method === 'POST') {
    $data = input_json();
    $nama = isset($data['nama']) ? trim((string) $data['nama']) : '';
    $errors = array();
    if ($nama === '' || mb_strlen($nama) > 80) {
        $errors['nama'] = 'Nama kategori wajib diisi (maksimal 80 karakter)';
    }
    if ($nama !== '' && preg_match('/[0-9]/', $nama)) {
        $errors['nama'] = 'Nama kategori tidak boleh mengandung angka';
    }
    $warna = isset($data['warna']) && trim((string) $data['warna']) !== ''
        ? trim((string) $data['warna']) : '#4CAF50';
    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $warna)) {
        $errors['warna'] = 'Format warna harus seperti #4CAF50';
    }
    $atribut = validate_atribut_tambahan(isset($data['atribut_tambahan']) ? $data['atribut_tambahan'] : null, $errAtribut);
    if ($errAtribut !== null) {
        $errors['atribut_tambahan'] = $errAtribut;
    }
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    if (nama_kategori_duplikat($conn, $nama, 0)) {
        json_error('Nama kategori sudah dipakai', 409, array('nama' => 'Nama kategori sudah dipakai'));
    }
    $deskripsi = isset($data['deskripsi']) ? (string) $data['deskripsi'] : null;
    $ikon = isset($data['ikon']) ? trim((string) $data['ikon']) : null;
    $urutan = isset($data['urutan']) ? intval($data['urutan']) : 0;
    $enc = encode_atribut($atribut);
    $stmt = mysqli_prepare($conn,
        "INSERT INTO kategori_bahan (nama, deskripsi, warna, ikon, urutan, atribut_tambahan)
         VALUES (?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "ssssis", $nama, $deskripsi, $warna, $ikon, $urutan, $enc);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        json_error('Kategori gagal disimpan', 500);
    }
    $new_id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_kategori(ambil_kategori($conn, $new_id)), 'Kategori berhasil ditambahkan', 201);
}

if ($method === 'PUT') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_kategori($conn, $id);
    if (!$lama) {
        json_error('Kategori tidak ditemukan', 404);
    }
    $data = input_json();
    $nama = isset($data['nama']) ? trim((string) $data['nama']) : $lama['nama'];
    $errors = array();
    if ($nama === '' || mb_strlen($nama) > 80) {
        $errors['nama'] = 'Nama kategori wajib diisi (maksimal 80 karakter)';
    }
    if ($nama !== '' && preg_match('/[0-9]/', $nama)) {
        $errors['nama'] = 'Nama kategori tidak boleh mengandung angka';
    }
    $warna = isset($data['warna']) && trim((string) $data['warna']) !== ''
        ? trim((string) $data['warna']) : $lama['warna'];
    if ($warna !== null && !preg_match('/^#[0-9A-Fa-f]{6}$/', $warna)) {
        $errors['warna'] = 'Format warna harus seperti #4CAF50';
    }
    $atribut = $lama['atribut_tambahan'] !== null ? decode_atribut($lama['atribut_tambahan']) : array();
    if (isset($data['atribut_tambahan'])) {
        $atribut = validate_atribut_tambahan($data['atribut_tambahan'], $errAtribut);
        if ($errAtribut !== null) {
            $errors['atribut_tambahan'] = $errAtribut;
        }
    }
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    if (nama_kategori_duplikat($conn, $nama, $id)) {
        json_error('Nama kategori sudah dipakai', 409, array('nama' => 'Nama kategori sudah dipakai'));
    }
    $deskripsi = isset($data['deskripsi']) ? (string) $data['deskripsi'] : $lama['deskripsi'];
    $ikon = isset($data['ikon']) ? trim((string) $data['ikon']) : $lama['ikon'];
    $urutan = isset($data['urutan']) ? intval($data['urutan']) : intval($lama['urutan']);
    $enc = encode_atribut($atribut);
    $stmt = mysqli_prepare($conn,
        "UPDATE kategori_bahan SET nama=?, deskripsi=?, warna=?, ikon=?, urutan=?, atribut_tambahan=?
         WHERE id=?");
    mysqli_stmt_bind_param($stmt, "ssssisi", $nama, $deskripsi, $warna, $ikon, $urutan, $enc, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_kategori(ambil_kategori($conn, $id)), 'Kategori berhasil diubah');
}

if ($method === 'DELETE') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_kategori($conn, $id);
    if (!$lama) {
        json_error('Kategori tidak ditemukan', 404);
    }
    // BR-05: kategori yang masih memiliki bahan tidak boleh dihapus.
    if (intval($lama['jumlah_bahan']) > 0) {
        json_error('Kategori masih memiliki bahan. Pindahkan atau hapus bahannya terlebih dahulu.', 409);
    }
    $stmt = mysqli_prepare($conn, "DELETE FROM kategori_bahan WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    http_response_code(204);
    exit();
}

json_error('Metode tidak diizinkan', 405);
?>
