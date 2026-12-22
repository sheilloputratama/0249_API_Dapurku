<?php
include_once __DIR__ . "/../koneks.php";
include_once __DIR__ . "/../helpers.php";

dapurku_cors();
require_auth();

function bentuk_item($row) {
    return array(
        'id'               => intval($row['id']),
        'daftar_id'        => intval($row['daftar_id']),
        'bahan_id'         => $row['bahan_id'] === null ? null : intval($row['bahan_id']),
        'nama_item'        => $row['nama_item'],
        'jumlah'           => num_val($row['jumlah']),
        'satuan'           => $row['satuan'],
        'harga_estimasi'   => num_val($row['harga_estimasi']),
        'is_checked'       => intval($row['is_checked']) === 1,
        'catatan'          => $row['catatan'],
        'atribut_tambahan' => atribut_obj($row['atribut_tambahan']),
        'subtotal'         => $row['harga_estimasi'] === null ? null
            : num_val(floatval($row['jumlah']) * floatval($row['harga_estimasi'])),
    );
}

function ambil_item($conn, $id) {
    $stmt = mysqli_prepare($conn, "SELECT * FROM item_belanja WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row;
}

function daftar_ada($conn, $id) {
    $stmt = mysqli_prepare($conn, "SELECT id FROM daftar_belanja WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $ada = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    mysqli_stmt_close($stmt);
    return $ada;
}

function bahan_ada($conn, $id) {
    $stmt = mysqli_prepare($conn, "SELECT id FROM bahan WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $ada = mysqli_num_rows(mysqli_stmt_get_result($stmt)) > 0;
    mysqli_stmt_close($stmt);
    return $ada;
}

// Validasi item. $basis = data lama (mode PUT), null untuk POST.
function validasi_item($conn, $data, $basis, &$errors) {
    $errors = array();
    $get = function ($k, $default) use ($data, $basis) {
        if (isset($data[$k])) return $data[$k];
        if ($basis !== null && isset($basis[$k])) return $basis[$k];
        return $default;
    };
    $v = array();
    $v['daftar_id'] = intval($get('daftar_id', 0));
    if ($v['daftar_id'] <= 0 || !daftar_ada($conn, $v['daftar_id'])) {
        $errors['daftar_id'] = 'Daftar belanja tidak ditemukan';
    }
    $bahan_raw = $get('bahan_id', null);
    $v['bahan_id'] = ($bahan_raw === null || $bahan_raw === '') ? null : intval($bahan_raw);
    if ($v['bahan_id'] !== null && ($v['bahan_id'] <= 0 || !bahan_ada($conn, $v['bahan_id']))) {
        $errors['bahan_id'] = 'Bahan tidak ditemukan';
    }
    $v['nama_item'] = trim((string) $get('nama_item', ''));
    if ($v['nama_item'] === '' || mb_strlen($v['nama_item']) > 120) {
        $errors['nama_item'] = 'Nama item wajib diisi (maksimal 120 karakter)';
    }
    if ($v['nama_item'] !== '' && preg_match('/[0-9]/', $v['nama_item'])) {
        $errors['nama_item'] = 'Nama item tidak boleh mengandung angka';
    }
    $v['jumlah'] = $get('jumlah', 0);
    if (!is_numeric($v['jumlah']) || floatval($v['jumlah']) <= 0) {
        $errors['jumlah'] = 'Jumlah harus lebih besar dari 0';
    } else {
        $v['jumlah'] = floatval($v['jumlah']);
    }
    $v['satuan'] = trim((string) $get('satuan', ''));
    if ($v['satuan'] === '' || mb_strlen($v['satuan']) > 20) {
        $errors['satuan'] = 'Satuan wajib diisi (maksimal 20 karakter)';
    }
    $harga_raw = $get('harga_estimasi', null);
    if ($harga_raw === null || $harga_raw === '') {
        $v['harga_estimasi'] = null;
    } elseif (!is_numeric($harga_raw) || floatval($harga_raw) < 0) {
        $errors['harga_estimasi'] = 'Harga estimasi tidak boleh negatif';
        $v['harga_estimasi'] = null;
    } else {
        $v['harga_estimasi'] = floatval($harga_raw);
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
$daftar_id = isset($_GET['daftar_id']) ? intval($_GET['daftar_id']) : 0;

// --------------------------------------------------------------- list per daftar
if ($method === 'GET' && $daftar_id > 0 && $id === 0) {
    if (!daftar_ada($conn, $daftar_id)) {
        json_error('Daftar belanja tidak ditemukan', 404);
    }
    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    $where = "WHERE i.daftar_id = ?";
    $types = "i";
    $params = array($daftar_id);
    if ($q !== '') {
        $where .= " AND (i.nama_item LIKE ? OR EXISTS (SELECT 1 FROM bahan b WHERE b.id = i.bahan_id AND b.nama LIKE ?))";
        $types .= "ss";
        $params[] = "%{$q}%";
        $params[] = "%{$q}%";
    }
    $stmt = mysqli_prepare($conn, "SELECT i.* FROM item_belanja i {$where} ORDER BY i.id ASC");
    bind_params($stmt, $types, $params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $data = array();
    $total = 0.0;
    $tercentang = 0;
    while ($row = mysqli_fetch_assoc($res)) {
        $b = bentuk_item($row);
        if ($b['subtotal'] !== null) {
            $total += floatval($b['subtotal']);
        }
        if ($b['is_checked']) {
            $tercentang++;
        }
        $data[] = $b;
    }
    mysqli_stmt_close($stmt);
    json_ok(array(
        'items'            => $data,
        'total_estimasi'   => num_val($total),
        'item_tercentang'  => $tercentang,
        'jumlah_item'      => count($data),
    ));
}

// --------------------------------------------------------------------- detail
if ($method === 'GET' && $id > 0) {
    $row = ambil_item($conn, $id);
    if (!$row) {
        json_error('Item belanja tidak ditemukan', 404);
    }
    json_ok(bentuk_item($row));
}

// --------------------------------------------------------------------- create
if ($method === 'POST') {
    $data = input_json();
    if (!isset($data['daftar_id']) && $daftar_id > 0) {
        $data['daftar_id'] = $daftar_id;
    }
    $v = validasi_item($conn, $data, null, $errors);
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    $enc = encode_atribut($v['atribut_tambahan']);
    $stmt = mysqli_prepare($conn,
        "INSERT INTO item_belanja (daftar_id, bahan_id, nama_item, jumlah, satuan, harga_estimasi, catatan, atribut_tambahan)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "iisdssss", $v['daftar_id'], $v['bahan_id'], $v['nama_item'], $v['jumlah'], $v['satuan'], $v['harga_estimasi'], $v['catatan'], $enc);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        json_error('Item belanja gagal disimpan', 500);
    }
    $new_id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_item(ambil_item($conn, $new_id)), 'Item belanja berhasil ditambahkan', 201);
}

// --------------------------------------------------------------------- update
if ($method === 'PUT') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_item($conn, $id);
    if (!$lama) {
        json_error('Item belanja tidak ditemukan', 404);
    }
    // BR-13 hanya melarang menghapus item tercentang. Mengubah item
    // tetap diizinkan sesuai REQ-3.4.3, termasuk yang sudah tercentang.
    $data = input_json();
    // Pengecualian penjaga stok (BR-07): bila stok item ini sudah diterapkan,
    // jumlah/bahan_id tidak boleh diubah sebelum centang dibatalkan,
    // supaya stok bahan tidak ganda atau hilang. Field lain tetap bebas.
    if (intval($lama['is_stok_diterapkan']) === 1) {
        $bahan_lama = $lama['bahan_id'] === null ? null : intval($lama['bahan_id']);
        $bahan_baru = $bahan_lama;
        if (array_key_exists('bahan_id', $data)) {
            $bahan_baru = ($data['bahan_id'] === null || $data['bahan_id'] === '') ? null : intval($data['bahan_id']);
        }
        $jumlah_baru = isset($data['jumlah']) ? floatval($data['jumlah']) : floatval($lama['jumlah']);
        if ($bahan_baru !== $bahan_lama || $jumlah_baru != floatval($lama['jumlah'])) {
            json_error('Jumlah atau bahan item yang stoknya sudah diterapkan tidak dapat diubah. Batalkan centang terlebih dahulu.', 409);
        }
    }
    $v = validasi_item($conn, $data, $lama, $errors);
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    $enc = encode_atribut($v['atribut_tambahan']);
    $stmt = mysqli_prepare($conn,
        "UPDATE item_belanja SET daftar_id=?, bahan_id=?, nama_item=?, jumlah=?, satuan=?, harga_estimasi=?, catatan=?, atribut_tambahan=?
         WHERE id=?");
    mysqli_stmt_bind_param($stmt, "iisdssssi", $v['daftar_id'], $v['bahan_id'], $v['nama_item'], $v['jumlah'], $v['satuan'], $v['harga_estimasi'], $v['catatan'], $enc, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_item(ambil_item($conn, $id)), 'Item belanja berhasil diubah');
}

// ---------------------------------------------------------------------- check
if ($method === 'PATCH' && $aksi === 'check') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_item($conn, $id);
    if (!$lama) {
        json_error('Item belanja tidak ditemukan', 404);
    }
    $data = input_json();
    if (!isset($data['is_checked'])) {
        json_error('Validasi gagal', 422, array('is_checked' => 'Status centang wajib diisi'));
    }
    $checked = ($data['is_checked'] === true || $data['is_checked'] === 1 || $data['is_checked'] === '1') ? 1 : 0;
    $terapkan = isset($_GET['terapkan_stok']) && $_GET['terapkan_stok'] === 'true';
    $sudah_diterapkan = intval($lama['is_stok_diterapkan']) === 1;
    $bahan_id = $lama['bahan_id'] === null ? null : intval($lama['bahan_id']);
    $delta_stok = ($checked === 1 && $bahan_id !== null) ? floatval($lama['jumlah']) : 0.0;

    mysqli_begin_transaction($conn);
    if ($checked === 1 && $terapkan && $bahan_id !== null && !$sudah_diterapkan) {
        // BR-07: penambahan stok atomik, hanya setelah dikonfirmasi klien.
        $stmt = mysqli_prepare($conn, "UPDATE bahan SET jumlah = jumlah + ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, "di", $delta_stok, $bahan_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $sudah_diterapkan = true;
    } elseif ($checked === 0 && $sudah_diterapkan && $bahan_id !== null) {
        // Centang dibatalkan: kembalikan stok yang pernah diterapkan.
        $stmt = mysqli_prepare($conn, "SELECT jumlah FROM bahan WHERE id = ? FOR UPDATE");
        mysqli_stmt_bind_param($stmt, "i", $bahan_id);
        mysqli_stmt_execute($stmt);
        $brow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if ($brow && floatval($brow['jumlah']) - floatval($lama['jumlah']) < 0) {
            mysqli_rollback($conn);
            json_error('Pembatalan centang ditolak: stok bahan sudah berkurang melebihi jumlah item', 422);
        }
        $stmt = mysqli_prepare($conn, "UPDATE bahan SET jumlah = jumlah - ? WHERE id = ?");
        $neg = floatval($lama['jumlah']);
        mysqli_stmt_bind_param($stmt, "di", $neg, $bahan_id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
        $sudah_diterapkan = false;
    }
    $stmt = mysqli_prepare($conn,
        "UPDATE item_belanja SET is_checked = ?, is_stok_diterapkan = ? WHERE id = ?");
    $flag = $sudah_diterapkan ? 1 : 0;
    mysqli_stmt_bind_param($stmt, "iii", $checked, $flag, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    mysqli_commit($conn);

    $out = bentuk_item(ambil_item($conn, $id));
    // REQ-3.4.7: bila belum diterapkan, server hanya memberikan saran.
    if ($checked === 1 && $bahan_id !== null && !$sudah_diterapkan) {
        $out['saran_penyesuaian_stok'] = array(
            'bahan_id' => $bahan_id,
            'delta'    => num_val($lama['jumlah']),
        );
    }
    $out['stok_diterapkan'] = $sudah_diterapkan;
    json_ok($out, 'Status item berhasil diubah');
}

// --------------------------------------------------------------------- delete
if ($method === 'DELETE') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_item($conn, $id);
    if (!$lama) {
        json_error('Item belanja tidak ditemukan', 404);
    }
    // BR-13: item tercentang harus dibatalkan centangnya sebelum dihapus.
    if (intval($lama['is_checked']) === 1) {
        json_error('Item yang sudah dicentang harus dibatalkan centangnya sebelum dihapus', 409);
    }
    $stmt = mysqli_prepare($conn, "DELETE FROM item_belanja WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    http_response_code(204);
    exit();
}

json_error('Metode tidak diizinkan', 405);
?>
