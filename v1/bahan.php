<?php
include_once __DIR__ . "/../koneks.php";
include_once __DIR__ . "/../helpers.php";

dapurku_cors();
require_auth();

function bentuk_bahan($row) {
    $out = array(
        'id'               => intval($row['id']),
        'kategori_id'      => intval($row['kategori_id']),
        'nama'             => $row['nama'],
        'jumlah'           => num_val($row['jumlah']),
        'satuan'           => $row['satuan'],
        'stok_minimum'     => num_val($row['stok_minimum']),
        'status_stok'      => $row['status_stok'],
        'catatan'          => $row['catatan'],
        'atribut_tambahan' => atribut_obj($row['atribut_tambahan']),
    );
    if (isset($row['kategori_nama'])) {
        $out['kategori'] = array('id' => intval($row['kategori_id']), 'nama' => $row['kategori_nama']);
    }
    return $out;
}

function ambil_bahan($conn, $id) {
    $stmt = mysqli_prepare($conn,
        "SELECT b.*, k.nama AS kategori_nama FROM bahan b
         JOIN kategori_bahan k ON k.id = b.kategori_id WHERE b.id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row;
}

function kategori_ada($conn, $id) {
    $stmt = mysqli_prepare($conn, "SELECT id FROM kategori_bahan WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $ada = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    mysqli_stmt_close($stmt);
    return $ada;
}

// Validasi field bahan dari body JSON. $basis = data lama (mode PUT), atau null (POST).
function validasi_bahan($conn, $data, $basis, &$errors) {
    $errors = array();
    $get = function ($k, $default) use ($data, $basis) {
        if (isset($data[$k])) return $data[$k];
        if ($basis !== null && isset($basis[$k])) return $basis[$k];
        return $default;
    };
    $v = array();
    $v['kategori_id'] = intval($get('kategori_id', 0));
    if ($v['kategori_id'] <= 0 || !kategori_ada($conn, $v['kategori_id'])) {
        $errors['kategori_id'] = 'Kategori tidak ditemukan';
    }
    $v['nama'] = trim((string) $get('nama', ''));
    if ($v['nama'] === '' || mb_strlen($v['nama']) > 120) {
        $errors['nama'] = 'Nama bahan wajib diisi (maksimal 120 karakter)';
    }
    if ($v['nama'] !== '' && preg_match('/[0-9]/', $v['nama'])) {
        $errors['nama'] = 'Nama bahan tidak boleh mengandung angka';
    }
    $v['jumlah'] = $get('jumlah', 0);
    if (!is_numeric($v['jumlah']) || floatval($v['jumlah']) < 0) {
        $errors['jumlah'] = 'Jumlah tidak boleh negatif';
    } else {
        $v['jumlah'] = floatval($v['jumlah']);
    }
    $v['satuan'] = trim((string) $get('satuan', ''));
    if ($v['satuan'] === '' || mb_strlen($v['satuan']) > 20) {
        $errors['satuan'] = 'Satuan wajib diisi (maksimal 20 karakter)';
    }
    $v['stok_minimum'] = $get('stok_minimum', 0);
    if (!is_numeric($v['stok_minimum']) || floatval($v['stok_minimum']) < 0) {
        $errors['stok_minimum'] = 'Stok minimum tidak boleh negatif';
    } else {
        $v['stok_minimum'] = floatval($v['stok_minimum']);
    }
    $catatan = $get('catatan', null);
    $v['catatan'] = $catatan === null ? null : (string) $catatan;
    if (isset($data['atribut_tambahan'])) {
        $v['atribut_tambahan'] = validate_atribut_tambahan($data['atribut_tambahan'], $err);
        if ($err !== null) {
            $errors['atribut_tambahan'] = $err;
        }
    } elseif ($basis !== null) {
        $v['atribut_tambahan'] = decode_atribut($basis['atribut_tambahan']);
    } else {
        $v['atribut_tambahan'] = array();
    }
    return $v;
}

$method = $_SERVER['REQUEST_METHOD'];
$aksi = isset($_GET['aksi']) ? $_GET['aksi'] : '';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

if ($method === 'GET' && $id > 0) {
    $row = ambil_bahan($conn, $id);
    if (!$row) {
        json_error('Bahan tidak ditemukan', 404);
    }
    json_ok(bentuk_bahan($row));
}

if ($method === 'GET') {
    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    $kategori_id = isset($_GET['kategori_id']) ? intval($_GET['kategori_id']) : 0;
    $status = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
    if ($status !== '' && !in_array($status, array('aman', 'menipis', 'habis'), true)) {
        json_error('Validasi gagal', 422, array('status' => 'Status harus aman, menipis, atau habis'));
    }
    $sortMap = array('nama' => 'b.nama', 'jumlah' => 'b.jumlah', 'created_at' => 'b.created_at');
    $sortKey = isset($_GET['sort']) ? $_GET['sort'] : 'nama';
    $sort = isset($sortMap[$sortKey]) ? $sortMap[$sortKey] : 'b.nama';
    $order = (isset($_GET['order']) && strtolower($_GET['order']) === 'desc') ? 'DESC' : 'ASC';
    list($page, $limit, $offset) = pagination_params();

    $conds = array();
    $types = '';
    $params = array();
    if ($q !== '') {
        $conds[] = "(b.nama LIKE ? OR k.nama LIKE ?)";
        $types .= "ss";
        $params[] = "%{$q}%";
        $params[] = "%{$q}%";
    }
    if ($kategori_id > 0) {
        $conds[] = "b.kategori_id = ?";
        $types .= "i";
        $params[] = $kategori_id;
    }
    if ($status !== '') {
        $conds[] = "b.status_stok = ?";
        $types .= "s";
        $params[] = $status;
    }
    $where = count($conds) > 0 ? "WHERE " . implode(" AND ", $conds) : "";
    $from = "FROM bahan b JOIN kategori_bahan k ON k.id = b.kategori_id {$where}";

    $stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS total {$from}");
    if ($types !== '') {
        bind_params($stmt, $types, $params);
    }
    mysqli_stmt_execute($stmt);
    $total = intval(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total']);
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($conn,
        "SELECT b.*, k.nama AS kategori_nama {$from} ORDER BY {$sort} {$order}, b.nama ASC LIMIT ? OFFSET ?");
    $params2 = $params;
    $params2[] = $limit;
    $params2[] = $offset;
    bind_params($stmt, $types . "ii", $params2);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $data = array();
    while ($row = mysqli_fetch_assoc($res)) {
        $data[] = bentuk_bahan($row);
    }
    mysqli_stmt_close($stmt);
    json_ok($data, 'OK', 200, pagination_meta($page, $limit, $total));
}

if ($method === 'POST') {
    $data = input_json();
    $v = validasi_bahan($conn, $data, null, $errors);
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    $enc = encode_atribut($v['atribut_tambahan']);
    $stmt = mysqli_prepare($conn,
        "INSERT INTO bahan (kategori_id, nama, jumlah, satuan, stok_minimum, catatan, atribut_tambahan)
         VALUES (?, ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "isdssss", $v['kategori_id'], $v['nama'], $v['jumlah'], $v['satuan'], $v['stok_minimum'], $v['catatan'], $enc);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        json_error('Bahan gagal disimpan', 500);
    }
    $new_id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_bahan(ambil_bahan($conn, $new_id)), 'Bahan berhasil ditambahkan', 201);
}

if ($method === 'PUT') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_bahan($conn, $id);
    if (!$lama) {
        json_error('Bahan tidak ditemukan', 404);
    }
    $data = input_json();
    $v = validasi_bahan($conn, $data, $lama, $errors);
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    $enc = encode_atribut($v['atribut_tambahan']);
    $stmt = mysqli_prepare($conn,
        "UPDATE bahan SET kategori_id=?, nama=?, jumlah=?, satuan=?, stok_minimum=?, catatan=?, atribut_tambahan=?
         WHERE id=?");
    mysqli_stmt_bind_param($stmt, "isdssssi", $v['kategori_id'], $v['nama'], $v['jumlah'], $v['satuan'], $v['stok_minimum'], $v['catatan'], $enc, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_bahan(ambil_bahan($conn, $id)), 'Bahan berhasil diubah');
}

if ($method === 'PATCH' && $aksi === 'stok') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $data = input_json();
    $mode = null;
    $nilai = null;
    if (isset($data['delta']) && is_numeric($data['delta'])) {
        $mode = 'delta';
        $nilai = floatval($data['delta']);
    } elseif (isset($data['jumlah']) && is_numeric($data['jumlah'])) {
        $mode = 'set';
        $nilai = floatval($data['jumlah']);
    } else {
        json_error('Validasi gagal', 422, array('delta' => 'Delta perubahan stok wajib berupa angka'));
    }
    mysqli_begin_transaction($conn);
    $stmt = mysqli_prepare($conn, "SELECT jumlah FROM bahan WHERE id = ? FOR UPDATE");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if (!$row) {
        mysqli_rollback($conn);
        json_error('Bahan tidak ditemukan', 404);
    }
    $baru = ($mode === 'delta') ? floatval($row['jumlah']) + $nilai : $nilai;
    // BR-04: stok tidak boleh menjadi negatif.
    if ($baru < 0) {
        mysqli_rollback($conn);
        json_error('Penyesuaian stok ditolak: jumlah tidak boleh negatif', 422,
            array('delta' => 'Hasil stok menjadi negatif'));
    }
    $stmt = mysqli_prepare($conn, "UPDATE bahan SET jumlah = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "di", $baru, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_commit($conn);
    json_ok(bentuk_bahan(ambil_bahan($conn, $id)), 'Stok berhasil disesuaikan');
}

if ($method === 'DELETE') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_bahan($conn, $id);
    if (!$lama) {
        json_error('Bahan tidak ditemukan', 404);
    }
    // BR-11: bahan hanya boleh dihapus bila stoknya 0.
    // Referensi item belanja dilepas otomatis oleh FK ON DELETE SET NULL.
    if (floatval($lama['jumlah']) > 0) {
        json_error('Bahan hanya dapat dihapus apabila stoknya 0. Sesuaikan stok terlebih dahulu.', 409);
    }
    $stmt = mysqli_prepare($conn, "DELETE FROM bahan WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    http_response_code(204);
    exit();
}

json_error('Metode tidak diizinkan', 405);
?>
