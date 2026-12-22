<?php
include_once __DIR__ . "/../koneks.php";
include_once __DIR__ . "/../helpers.php";

dapurku_cors();
require_auth();

function bentuk_riwayat($row) {
    return array(
        'id'               => intval($row['id']),
        'daftar_id'        => $row['daftar_id'] === null ? null : intval($row['daftar_id']),
        'tanggal_belanja'  => $row['tanggal_belanja'],
        'total_biaya'      => num_val($row['total_biaya']),
        'toko'             => $row['toko'],
        'bukti_path'       => $row['bukti_path'],
        'catatan'          => $row['catatan'],
        'atribut_tambahan' => atribut_obj($row['atribut_tambahan']),
    );
}

function ambil_riwayat($conn, $id) {
    $stmt = mysqli_prepare($conn, "SELECT * FROM riwayat_belanja WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row;
}

function validasi_tanggal($nilai, $field, &$errors, $label) {
    $dt = DateTime::createFromFormat('Y-m-d', (string) $nilai);
    if ($dt === false || $dt->format('Y-m-d') !== (string) $nilai) {
        $errors[$field] = $label . ' harus berformat YYYY-MM-DD';
        return null;
    }
    return (string) $nilai;
}

// Total dari daftar asal: utamakan item tercentang, bila belum ada yang
// tercentang pakai seluruh item (dipakai saat daftar ditandai Selesai).
function total_dari_daftar($conn, $daftar_id) {
    $stmt = mysqli_prepare($conn,
        "SELECT COALESCE(SUM(jumlah * COALESCE(harga_estimasi,0)),0) AS total
         FROM item_belanja WHERE daftar_id = ? AND is_checked = 1");
    mysqli_stmt_bind_param($stmt, "i", $daftar_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    if ($row && floatval($row['total']) > 0) {
        return floatval($row['total']);
    }
    $stmt = mysqli_prepare($conn,
        "SELECT COALESCE(SUM(jumlah * COALESCE(harga_estimasi,0)),0) AS total
         FROM item_belanja WHERE daftar_id = ?");
    mysqli_stmt_bind_param($stmt, "i", $daftar_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row ? floatval($row['total']) : 0.0;
}

function hapus_berkas_bukti_lama($row) {
    if (!empty($row['bukti_path']) && strpos($row['bukti_path'], 'uploads/bukti/') === 0) {
        $path = __DIR__ . '/../' . $row['bukti_path'];
        if (is_file($path)) {
            unlink($path);
        }
    }
}

$method = $_SERVER['REQUEST_METHOD'];
$aksi = isset($_GET['aksi']) ? $_GET['aksi'] : '';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// ------------------------------------------------------------------ ringkasan
if ($method === 'GET' && $aksi === 'ringkasan') {
    $stmt = mysqli_prepare($conn,
        "SELECT COALESCE(SUM(total_biaya),0) AS total, COUNT(*) AS jumlah
         FROM riwayat_belanja
         WHERE YEAR(tanggal_belanja) = YEAR(CURDATE()) AND MONTH(tanggal_belanja) = MONTH(CURDATE())");
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    $bulan_ini = $row ? floatval($row['total']) : 0.0;
    $jumlah = $row ? intval($row['jumlah']) : 0;

    $stmt = mysqli_prepare($conn,
        "SELECT DATE_FORMAT(tanggal_belanja, '%Y-%m') AS bulan,
                COALESCE(SUM(total_biaya),0) AS total
         FROM riwayat_belanja
         WHERE tanggal_belanja >= DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01')
         GROUP BY bulan ORDER BY bulan ASC");
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $tren = array();
    while ($t = mysqli_fetch_assoc($res)) {
        $tren[] = array('bulan' => $t['bulan'], 'total' => num_val($t['total']));
    }
    mysqli_stmt_close($stmt);

    json_ok(array(
        'bulan_ini'                => num_val($bulan_ini),
        'jumlah_belanja_bulan_ini' => $jumlah,
        'rata_rata_per_belanja'    => $jumlah > 0 ? num_val($bulan_ini / $jumlah) : 0,
        'tren'                     => $tren,
    ));
}

// --------------------------------------------------------------------- detail
if ($method === 'GET' && $id > 0) {
    $row = ambil_riwayat($conn, $id);
    if (!$row) {
        json_error('Riwayat belanja tidak ditemukan', 404);
    }
    $out = bentuk_riwayat($row);
    $items = array();
    if ($row['daftar_id'] !== null) {
        $stmt = mysqli_prepare($conn,
            "SELECT * FROM item_belanja WHERE daftar_id = ? ORDER BY id ASC");
        $did = intval($row['daftar_id']);
        mysqli_stmt_bind_param($stmt, "i", $did);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $semua = array();
        $ada_tercentang = false;
        while ($r = mysqli_fetch_assoc($res)) {
            if (intval($r['is_checked']) === 1) {
                $ada_tercentang = true;
            }
            $semua[] = $r;
        }
        mysqli_stmt_close($stmt);
        foreach ($semua as $r) {
            if ($ada_tercentang && intval($r['is_checked']) !== 1) {
                continue;
            }
            $items[] = array(
                'id'             => intval($r['id']),
                'nama_item'      => $r['nama_item'],
                'jumlah'         => num_val($r['jumlah']),
                'satuan'         => $r['satuan'],
                'harga_estimasi' => num_val($r['harga_estimasi']),
                'subtotal'       => $r['harga_estimasi'] === null ? null
                    : num_val(floatval($r['jumlah']) * floatval($r['harga_estimasi'])),
            );
        }
    }
    $out['items'] = $items;
    json_ok($out);
}

// ----------------------------------------------------------------------- list
if ($method === 'GET') {
    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    $toko = isset($_GET['toko']) ? trim((string) $_GET['toko']) : '';
    $conds = array();
    $types = '';
    $params = array();
    if ($q !== '') {
        $conds[] = "(toko LIKE ? OR catatan LIKE ?)";
        $types .= "ss";
        $params[] = "%{$q}%";
        $params[] = "%{$q}%";
    }
    if ($toko !== '') {
        $conds[] = "toko LIKE ?";
        $types .= "s";
        $params[] = "%{$toko}%";
    }
    if (isset($_GET['from']) && trim($_GET['from']) !== '') {
        $conds[] = "tanggal_belanja >= ?";
        $types .= "s";
        $params[] = trim($_GET['from']);
    }
    if (isset($_GET['to']) && trim($_GET['to']) !== '') {
        $conds[] = "tanggal_belanja <= ?";
        $types .= "s";
        $params[] = trim($_GET['to']);
    }
    // REQ-3.5.6: filter rentang nominal total biaya.
    $total_min = null;
    $total_max = null;
    if (isset($_GET['total_min']) && trim($_GET['total_min']) !== '') {
        if (!is_numeric($_GET['total_min']) || floatval($_GET['total_min']) < 0) {
            json_error('Validasi gagal', 422, array('total_min' => 'Total minimum tidak valid'));
        }
        $total_min = floatval($_GET['total_min']);
        $conds[] = "total_biaya >= ?";
        $types .= "d";
        $params[] = $total_min;
    }
    if (isset($_GET['total_max']) && trim($_GET['total_max']) !== '') {
        if (!is_numeric($_GET['total_max']) || floatval($_GET['total_max']) < 0) {
            json_error('Validasi gagal', 422, array('total_max' => 'Total maksimum tidak valid'));
        }
        $total_max = floatval($_GET['total_max']);
        $conds[] = "total_biaya <= ?";
        $types .= "d";
        $params[] = $total_max;
    }
    if ($total_min !== null && $total_max !== null && $total_min > $total_max) {
        json_error('Validasi gagal', 422, array('total_min' => 'Total minimum tidak boleh lebih besar dari total maksimum'));
    }
    $where = count($conds) > 0 ? "WHERE " . implode(" AND ", $conds) : "";
    list($page, $limit, $offset) = pagination_params();

    $stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM riwayat_belanja {$where}");
    if ($types !== '') {
        bind_params($stmt, $types, $params);
    }
    mysqli_stmt_execute($stmt);
    $total = intval(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total']);
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($conn,
        "SELECT * FROM riwayat_belanja {$where} ORDER BY tanggal_belanja DESC, id DESC LIMIT ? OFFSET ?");
    $params2 = $params;
    $params2[] = $limit;
    $params2[] = $offset;
    bind_params($stmt, $types . "ii", $params2);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $data = array();
    while ($row = mysqli_fetch_assoc($res)) {
        $data[] = bentuk_riwayat($row);
    }
    mysqli_stmt_close($stmt);
    json_ok($data, 'OK', 200, pagination_meta($page, $limit, $total));
}

// --------------------------------------------------------------------- create
if ($method === 'POST' && $aksi === '') {
    $data = input_json();
    $errors = array();
    $daftar_id = null;
    if (isset($data['daftar_id']) && $data['daftar_id'] !== null && $data['daftar_id'] !== '') {
        $daftar_id = intval($data['daftar_id']);
        $stmt = mysqli_prepare($conn, "SELECT status FROM daftar_belanja WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($stmt, "i", $daftar_id);
        mysqli_stmt_execute($stmt);
        $drow = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$drow) {
            $errors['daftar_id'] = 'Daftar belanja tidak ditemukan';
        } elseif ($drow['status'] !== 'selesai') {
            // REQ-3.5.1: riwayat dibuat dari daftar yang sudah Selesai.
            $errors['daftar_id'] = 'Riwayat hanya dapat dibuat dari daftar berstatus selesai';
        } else {
            // ERD B.2: satu daftar memiliki 0..1 riwayat.
            $stmt2 = mysqli_prepare($conn, "SELECT id FROM riwayat_belanja WHERE daftar_id = ? LIMIT 1");
            mysqli_stmt_bind_param($stmt2, "i", $daftar_id);
            mysqli_stmt_execute($stmt2);
            if (mysqli_num_rows(mysqli_stmt_get_result($stmt2)) > 0) {
                mysqli_stmt_close($stmt2);
                json_error('Daftar ini sudah memiliki riwayat belanja', 409,
                    array('daftar_id' => 'Daftar ini sudah memiliki riwayat belanja'));
            }
            mysqli_stmt_close($stmt2);
        }
    }
    if (isset($data['tanggal_belanja']) && trim((string) $data['tanggal_belanja']) !== '') {
        $tanggal = validasi_tanggal($data['tanggal_belanja'], 'tanggal_belanja', $errors, 'Tanggal belanja');
    } else {
        $tanggal = date('Y-m-d');
    }
    if ($tanggal !== null && $tanggal > date('Y-m-d')) {
        $errors['tanggal_belanja'] = 'Tanggal belanja tidak boleh melebihi hari ini';
    }
    if (isset($data['total_biaya']) && $data['total_biaya'] !== null && $data['total_biaya'] !== '') {
        if (!is_numeric($data['total_biaya']) || floatval($data['total_biaya']) < 0) {
            $errors['total_biaya'] = 'Total biaya tidak boleh negatif';
            $total_biaya = 0.0;
        } else {
            $total_biaya = floatval($data['total_biaya']);
        }
    } elseif ($daftar_id !== null) {
        $total_biaya = total_dari_daftar($conn, $daftar_id);
    } else {
        $errors['total_biaya'] = 'Total biaya wajib diisi untuk riwayat manual';
        $total_biaya = 0.0;
    }
    $toko = isset($data['toko']) ? trim((string) $data['toko']) : null;
    if ($toko !== null && mb_strlen($toko) > 120) {
        $errors['toko'] = 'Toko maksimal 120 karakter';
    }
    if ($toko !== null && $toko !== '' && preg_match('/[0-9]/', $toko)) {
        $errors['toko'] = 'Nama toko tidak boleh mengandung angka';
    }
    $atribut = validate_atribut_tambahan(isset($data['atribut_tambahan']) ? $data['atribut_tambahan'] : null, $err);
    if ($err !== null) {
        $errors['atribut_tambahan'] = $err;
    }
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    $catatan = isset($data['catatan']) ? (string) $data['catatan'] : null;
    $bukti_path = isset($data['bukti_path']) ? trim((string) $data['bukti_path']) : null;
    if ($bukti_path === '') {
        $bukti_path = null;
    }
    if ($bukti_path !== null && (strpos($bukti_path, 'uploads/bukti/') !== 0 || strpos($bukti_path, '..') !== false)) {
        json_error('Validasi gagal', 422, array('bukti_path' => 'Path bukti harus berada di uploads/bukti/'));
    }
    $enc = encode_atribut($atribut);
    $stmt = mysqli_prepare($conn,
        "INSERT INTO riwayat_belanja (daftar_id, tanggal_belanja, total_biaya, toko, bukti_path, catatan, atribut_tambahan)
         VALUES (?, ?, ?, ?, ?, ?, ?)");
    mysqli_stmt_bind_param($stmt, "isdssss", $daftar_id, $tanggal, $total_biaya, $toko, $bukti_path, $catatan, $enc);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        json_error('Riwayat belanja gagal disimpan', 500);
    }
    $new_id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_riwayat(ambil_riwayat($conn, $new_id)), 'Riwayat belanja berhasil disimpan', 201);
}

// --------------------------------------------------------------------- update
if ($method === 'PUT') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_riwayat($conn, $id);
    if (!$lama) {
        json_error('Riwayat belanja tidak ditemukan', 404);
    }
    $data = input_json();
    $errors = array();
    $tanggal = $lama['tanggal_belanja'];
    if (isset($data['tanggal_belanja'])) {
        $tanggal = validasi_tanggal($data['tanggal_belanja'], 'tanggal_belanja', $errors, 'Tanggal belanja');
        if ($tanggal !== null && $tanggal > date('Y-m-d')) {
            $errors['tanggal_belanja'] = 'Tanggal belanja tidak boleh melebihi hari ini';
        }
    }
    $total_biaya = floatval($lama['total_biaya']);
    if (isset($data['total_biaya'])) {
        if (!is_numeric($data['total_biaya']) || floatval($data['total_biaya']) < 0) {
            $errors['total_biaya'] = 'Total biaya tidak boleh negatif';
        } else {
            $total_biaya = floatval($data['total_biaya']);
        }
    }
    $toko = isset($data['toko']) ? trim((string) $data['toko']) : $lama['toko'];
    if ($toko !== null && mb_strlen($toko) > 120) {
        $errors['toko'] = 'Toko maksimal 120 karakter';
    }
    if ($toko !== null && $toko !== '' && preg_match('/[0-9]/', $toko)) {
        $errors['toko'] = 'Nama toko tidak boleh mengandung angka';
    }
    $catatan = isset($data['catatan']) ? (string) $data['catatan'] : $lama['catatan'];
    $bukti_path = isset($data['bukti_path']) ? trim((string) $data['bukti_path']) : $lama['bukti_path'];
    if ($bukti_path === '') {
        $bukti_path = null;
    }
    if ($bukti_path !== null && (strpos($bukti_path, 'uploads/bukti/') !== 0 || strpos($bukti_path, '..') !== false)) {
        $errors['bukti_path'] = 'Path bukti harus berada di uploads/bukti/';
    }
    $atribut = decode_atribut($lama['atribut_tambahan']);
    if (isset($data['atribut_tambahan'])) {
        $atribut = validate_atribut_tambahan($data['atribut_tambahan'], $err);
        if ($err !== null) {
            $errors['atribut_tambahan'] = $err;
        }
    }
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    $enc = encode_atribut($atribut);
    $stmt = mysqli_prepare($conn,
        "UPDATE riwayat_belanja SET tanggal_belanja=?, total_biaya=?, toko=?, bukti_path=?, catatan=?, atribut_tambahan=?
         WHERE id=?");
    mysqli_stmt_bind_param($stmt, "sdssssi", $tanggal, $total_biaya, $toko, $bukti_path, $catatan, $enc, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_riwayat(ambil_riwayat($conn, $id)), 'Riwayat belanja berhasil diubah');
}

// ----------------------------------------------------------------- upload bukti
if ($method === 'POST' && $aksi === 'bukti') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_riwayat($conn, $id);
    if (!$lama) {
        json_error('Riwayat belanja tidak ditemukan', 404);
    }
    $field = null;
    foreach (array('bukti', 'file', 'bukti_transaksi') as $f) {
        if (isset($_FILES[$f]) && is_uploaded_file($_FILES[$f]['tmp_name'])) {
            $field = $f;
            break;
        }
    }
    if ($field === null) {
        json_error('Validasi gagal', 422, array('bukti' => 'File bukti transaksi wajib diunggah (multipart)'));
    }
    $file = $_FILES[$field];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_error('Unggahan berkas gagal', 422, array('bukti' => 'Berkas tidak berhasil diunggah'));
    }
    if ($file['size'] > 2 * 1024 * 1024) {
        json_error('Validasi gagal', 422, array('bukti' => 'Ukuran berkas maksimal 2 MB'));
    }
    $mimeAsli = function_exists('mime_content_type') ? mime_content_type($file['tmp_name']) : '';
    $petaMime = array(
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    );
    if (!isset($petaMime[$mimeAsli])) {
        json_error('Validasi gagal', 422, array('bukti' => 'Format berkas harus JPG, PNG, WebP, atau PDF'));
    }
    $dir = __DIR__ . '/../uploads/bukti';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $nama_baru = date('YmdHis') . '-' . bin2hex(random_bytes(8)) . '.' . $petaMime[$mimeAsli];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $nama_baru)) {
        json_error('Berkas gagal disimpan di server', 500);
    }
    hapus_berkas_bukti_lama($lama);
    $path = 'uploads/bukti/' . $nama_baru;
    $stmt = mysqli_prepare($conn, "UPDATE riwayat_belanja SET bukti_path = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "si", $path, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_riwayat(ambil_riwayat($conn, $id)), 'Bukti transaksi berhasil diunggah');
}

// --------------------------------------------------------------------- delete
if ($method === 'DELETE') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_riwayat($conn, $id);
    if (!$lama) {
        json_error('Riwayat belanja tidak ditemukan', 404);
    }
    $stmt = mysqli_prepare($conn, "DELETE FROM riwayat_belanja WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    hapus_berkas_bukti_lama($lama);
    http_response_code(204);
    exit();
}

json_error('Metode tidak diizinkan', 405);
?>
