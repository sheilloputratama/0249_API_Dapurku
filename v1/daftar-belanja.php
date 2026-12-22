<?php
include_once __DIR__ . "/../koneks.php";
include_once __DIR__ . "/../helpers.php";

dapurku_cors();
$auth = require_auth();

function bentuk_daftar($row) {
    return array(
        'id'              => intval($row['id']),
        'dibuat_oleh'     => intval($row['dibuat_oleh']),
        'nama'            => $row['nama'],
        'tanggal_rencana' => $row['tanggal_rencana'],
        'status'          => $row['status'],
        'sumber'          => $row['sumber'],
        'catatan'         => $row['catatan'],
        'atribut_tambahan' => atribut_obj($row['atribut_tambahan']),
        'jumlah_item'     => isset($row['jumlah_item']) ? intval($row['jumlah_item']) : 0,
        'item_tercentang' => isset($row['item_tercentang']) ? intval($row['item_tercentang']) : 0,
        'total_estimasi'  => isset($row['total_estimasi']) ? num_val($row['total_estimasi']) : 0,
    );
}

function ambil_daftar($conn, $id) {
    $stmt = mysqli_prepare($conn,
        "SELECT db.*,
            (SELECT COUNT(*) FROM item_belanja i WHERE i.daftar_id = db.id) AS jumlah_item,
            (SELECT COUNT(*) FROM item_belanja i WHERE i.daftar_id = db.id AND i.is_checked = 1) AS item_tercentang,
            (SELECT COALESCE(SUM(i.jumlah * COALESCE(i.harga_estimasi,0)),0) FROM item_belanja i WHERE i.daftar_id = db.id) AS total_estimasi
         FROM daftar_belanja db WHERE db.id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return $row;
}

function item_dari_daftar($conn, $daftar_id) {
    $stmt = mysqli_prepare($conn,
        "SELECT * FROM item_belanja WHERE daftar_id = ? ORDER BY id ASC");
    mysqli_stmt_bind_param($stmt, "i", $daftar_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $items = array();
    while ($r = mysqli_fetch_assoc($res)) {
        $items[] = array(
            'id'               => intval($r['id']),
            'daftar_id'        => intval($r['daftar_id']),
            'bahan_id'         => $r['bahan_id'] === null ? null : intval($r['bahan_id']),
            'nama_item'        => $r['nama_item'],
            'jumlah'           => num_val($r['jumlah']),
            'satuan'           => $r['satuan'],
            'harga_estimasi'   => num_val($r['harga_estimasi']),
            'is_checked'       => intval($r['is_checked']) === 1,
            'catatan'          => $r['catatan'],
            'atribut_tambahan' => atribut_obj($r['atribut_tambahan']),
            'subtotal'         => $r['harga_estimasi'] === null ? null : num_val(floatval($r['jumlah']) * floatval($r['harga_estimasi'])),
        );
    }
    mysqli_stmt_close($stmt);
    return $items;
}

function validasi_tanggal_rencana($nilai, $data, &$errors) {
    if ($nilai === null || trim((string) $nilai) === '') {
        return null;
    }
    $nilai = trim((string) $nilai);
    $dt = DateTime::createFromFormat('Y-m-d', $nilai);
    if ($dt === false || $dt->format('Y-m-d') !== $nilai) {
        $errors['tanggal_rencana'] = 'Format tanggal harus YYYY-MM-DD';
        return null;
    }
    // 5.2: tanggal rencana tidak boleh lebih awal dari hari ini,
    // kecuali pengguna secara eksplisit mencatat data historis.
    $historis = isset($data['catat_historis']) && $data['catat_historis'] === true;
    if (!$historis && $nilai < date('Y-m-d')) {
        $errors['tanggal_rencana'] = 'Tanggal rencana tidak boleh lebih awal dari hari ini';
    }
    return $nilai;
}

$method = $_SERVER['REQUEST_METHOD'];
$aksi = isset($_GET['aksi']) ? $_GET['aksi'] : '';
$id = isset($_GET['id']) ? intval($_GET['id']) : 0;

// ------------------------------------------------------------------ otomatis
if ($method === 'POST' && $aksi === 'otomatis') {
    $data = input_json();
    $errors = array();
    $tanggal = validasi_tanggal_rencana(isset($data['tanggal_rencana']) ? $data['tanggal_rencana'] : null, $data, $errors);
    $mode = isset($data['mode']) ? trim((string) $data['mode']) : 'pratinjau';
    if (!in_array($mode, array('pratinjau', 'simpan'), true)) {
        $errors['mode'] = 'Mode harus pratinjau atau simpan';
    }
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    // BR-02: hanya bahan menipis/habis, dan yang sudah ada pada daftar
    // draft/aktif tidak ditambahkan dua kali.
    // REQ-3.3.7: bahan yang sudah ada pada daftar draft/aktif tidak
    // ditambahkan dua kali. Pratinjau menandainya sudah_ada=true,
    // dan mode simpan memperbarui jumlah item yang sudah ada itu.
    $stmt = mysqli_prepare($conn,
        "SELECT b.id, b.nama, b.jumlah, b.satuan, b.stok_minimum, b.status_stok,
                i.id AS item_id_terdaftar, i.daftar_id AS daftar_id_terdaftar,
                d.id AS daftar_aktif_id
         FROM bahan b
         LEFT JOIN item_belanja i ON i.bahan_id = b.id
         LEFT JOIN daftar_belanja d ON d.id = i.daftar_id AND d.status IN ('draft','aktif')
         WHERE b.status_stok IN ('menipis','habis')
         ORDER BY b.nama ASC, (d.id IS NULL) ASC, d.id ASC");
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $items = array();
    $terlihat = array();
    while ($b = mysqli_fetch_assoc($res)) {
        if (isset($terlihat[$b['id']])) {
            continue;
        }
        $terlihat[$b['id']] = true;
        // BR-03: jumlah saran = stok minimum - jumlah saat ini, minimal 1.
        $saran = floatval($b['stok_minimum']) - floatval($b['jumlah']);
        if ($saran < 1) {
            $saran = 1;
        }
        $sudah_ada = $b['daftar_aktif_id'] !== null;
        $items[] = array(
            'bahan_id'            => intval($b['id']),
            'nama_item'           => $b['nama'],
            'jumlah'              => num_val($saran),
            'satuan'              => $b['satuan'],
            'alasan'              => $b['status_stok'],
            'sudah_ada'           => $sudah_ada,
            'item_id_terdaftar'   => $sudah_ada ? intval($b['item_id_terdaftar']) : null,
            'daftar_id_terdaftar' => $sudah_ada ? intval($b['daftar_id_terdaftar']) : null,
        );
    }
    mysqli_stmt_close($stmt);

    if ($mode === 'pratinjau') {
        json_ok(array(
            'sumber'     => 'otomatis',
            'total_item' => count($items),
            'items'      => $items,
        ), 'Pratinjau daftar otomatis');
    }

    if (count($items) === 0) {
        json_error('Tidak ada bahan berstatus menipis atau habis untuk daftar otomatis', 409);
    }
    $baru = array();
    $duplikat = array();
    foreach ($items as $it) {
        if ($it['sudah_ada']) {
            $duplikat[] = $it;
        } else {
            $baru[] = $it;
        }
    }
    $nama = isset($data['nama']) && trim((string) $data['nama']) !== ''
        ? trim((string) $data['nama']) : 'Daftar Belanja Otomatis';
    if (preg_match('/[0-9]/', $nama)) {
        json_error('Validasi gagal', 422, array('nama' => 'Nama daftar tidak boleh mengandung angka'));
    }
    $catatan = isset($data['catatan']) ? (string) $data['catatan'] : null;
    $atribut = validate_atribut_tambahan(isset($data['atribut_tambahan']) ? $data['atribut_tambahan'] : null, $err);
    if ($err !== null) {
        json_error('Validasi gagal', 422, array('atribut_tambahan' => $err));
    }
    $enc = encode_atribut($atribut);
    $uid = intval($auth['sub']);
    mysqli_begin_transaction($conn);
    $daftar_id = null;
    if (count($baru) > 0) {
        $stmt = mysqli_prepare($conn,
            "INSERT INTO daftar_belanja (dibuat_oleh, nama, tanggal_rencana, status, sumber, catatan, atribut_tambahan)
             VALUES (?, ?, ?, 'draft', 'otomatis', ?, ?)");
        mysqli_stmt_bind_param($stmt, "issss", $uid, $nama, $tanggal, $catatan, $enc);
        if (!mysqli_stmt_execute($stmt)) {
            mysqli_rollback($conn);
            mysqli_stmt_close($stmt);
            json_error('Daftar otomatis gagal disimpan', 500);
        }
        $daftar_id = mysqli_insert_id($conn);
        mysqli_stmt_close($stmt);
        $stmtIns = mysqli_prepare($conn,
            "INSERT INTO item_belanja (daftar_id, bahan_id, nama_item, jumlah, satuan)
             VALUES (?, ?, ?, ?, ?)");
        foreach ($baru as $it) {
            $jml = floatval($it['jumlah']);
            mysqli_stmt_bind_param($stmtIns, "iisds", $daftar_id, $it['bahan_id'], $it['nama_item'], $jml, $it['satuan']);
            mysqli_stmt_execute($stmtIns);
        }
        mysqli_stmt_close($stmtIns);
    }
    // REQ-3.3.7: jumlah item yang sudah terdaftar diperbarui ke saran terbaru.
    $diupdate = array();
    if (count($duplikat) > 0) {
        $stmtUpd = mysqli_prepare($conn, "UPDATE item_belanja SET jumlah = ? WHERE id = ?");
        foreach ($duplikat as $it) {
            $jml = floatval($it['jumlah']);
            mysqli_stmt_bind_param($stmtUpd, "di", $jml, $it['item_id_terdaftar']);
            mysqli_stmt_execute($stmtUpd);
            $diupdate[] = array(
                'bahan_id'  => $it['bahan_id'],
                'nama_item' => $it['nama_item'],
                'item_id'   => $it['item_id_terdaftar'],
                'jumlah_baru' => $it['jumlah'],
            );
        }
        mysqli_stmt_close($stmtUpd);
    }
    mysqli_commit($conn);
    if ($daftar_id !== null) {
        $out = bentuk_daftar(ambil_daftar($conn, $daftar_id));
        $out['items'] = item_dari_daftar($conn, $daftar_id);
        $out['items_diupdate'] = $diupdate;
        json_ok($out, 'Daftar otomatis berhasil disimpan', 201);
    }
    json_ok(array(
        'sumber'        => 'otomatis',
        'mode'          => 'simpan',
        'daftar_baru'   => null,
        'total_item'    => 0,
        'items'         => array(),
        'items_diupdate' => $diupdate,
    ), 'Jumlah item daftar yang sudah ada berhasil diperbarui');
}

// -------------------------------------------------------------------- detail
if ($method === 'GET' && $id > 0) {
    $row = ambil_daftar($conn, $id);
    if (!$row) {
        json_error('Daftar belanja tidak ditemukan', 404);
    }
    $out = bentuk_daftar($row);
    $out['items'] = item_dari_daftar($conn, $id);
    json_ok($out);
}

// ---------------------------------------------------------------------- list
if ($method === 'GET') {
    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
    $status = isset($_GET['status']) ? trim((string) $_GET['status']) : '';
    if ($status !== '' && !in_array($status, array('draft', 'aktif', 'selesai'), true)) {
        json_error('Validasi gagal', 422, array('status' => 'Status harus draft, aktif, atau selesai'));
    }
    $observasi = array();
    $conds = array();
    $types = '';
    $params = array();
    if ($q !== '') {
        $conds[] = "db.nama LIKE ?";
        $types .= "s";
        $params[] = "%{$q}%";
    }
    if ($status !== '') {
        $conds[] = "db.status = ?";
        $types .= "s";
        $params[] = $status;
    }
    if (isset($_GET['from']) && trim($_GET['from']) !== '') {
        $conds[] = "db.tanggal_rencana >= ?";
        $types .= "s";
        $params[] = trim($_GET['from']);
    }
    if (isset($_GET['to']) && trim($_GET['to']) !== '') {
        $conds[] = "db.tanggal_rencana <= ?";
        $types .= "s";
        $params[] = trim($_GET['to']);
    }
    $where = count($conds) > 0 ? "WHERE " . implode(" AND ", $conds) : "";
    list($page, $limit, $offset) = pagination_params();

    $stmt = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM daftar_belanja db {$where}");
    if ($types !== '') {
        bind_params($stmt, $types, $params);
    }
    mysqli_stmt_execute($stmt);
    $total = intval(mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['total']);
    mysqli_stmt_close($stmt);

    $stmt = mysqli_prepare($conn,
        "SELECT db.*,
            (SELECT COUNT(*) FROM item_belanja i WHERE i.daftar_id = db.id) AS jumlah_item,
            (SELECT COUNT(*) FROM item_belanja i WHERE i.daftar_id = db.id AND i.is_checked = 1) AS item_tercentang,
            (SELECT COALESCE(SUM(i.jumlah * COALESCE(i.harga_estimasi,0)),0) FROM item_belanja i WHERE i.daftar_id = db.id) AS total_estimasi
         FROM daftar_belanja db {$where}
         ORDER BY db.tanggal_rencana DESC, db.id DESC LIMIT ? OFFSET ?");
    $params2 = $params;
    $params2[] = $limit;
    $params2[] = $offset;
    bind_params($stmt, $types . "ii", $params2);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $data = array();
    while ($row = mysqli_fetch_assoc($res)) {
        $data[] = bentuk_daftar($row);
    }
    mysqli_stmt_close($stmt);
    json_ok($data, 'OK', 200, pagination_meta($page, $limit, $total));
}

// -------------------------------------------------------------------- create
if ($method === 'POST') {
    $data = input_json();
    $errors = array();
    $nama = isset($data['nama']) ? trim((string) $data['nama']) : '';
    if ($nama === '' || mb_strlen($nama) > 120) {
        $errors['nama'] = 'Nama daftar wajib diisi (maksimal 120 karakter)';
    }
    if ($nama !== '' && preg_match('/[0-9]/', $nama)) {
        $errors['nama'] = 'Nama daftar tidak boleh mengandung angka';
    }
    $tanggal = validasi_tanggal_rencana(isset($data['tanggal_rencana']) ? $data['tanggal_rencana'] : null, $data, $errors);
    $atribut = validate_atribut_tambahan(isset($data['atribut_tambahan']) ? $data['atribut_tambahan'] : null, $err);
    if ($err !== null) {
        $errors['atribut_tambahan'] = $err;
    }
    if (count($errors) > 0) {
        json_error('Validasi gagal', 422, $errors);
    }
    $catatan = isset($data['catatan']) ? (string) $data['catatan'] : null;
    $enc = encode_atribut($atribut);
    $uid = intval($auth['sub']);
    $stmt = mysqli_prepare($conn,
        "INSERT INTO daftar_belanja (dibuat_oleh, nama, tanggal_rencana, status, sumber, catatan, atribut_tambahan)
         VALUES (?, ?, ?, 'draft', 'manual', ?, ?)");
    mysqli_stmt_bind_param($stmt, "issss", $uid, $nama, $tanggal, $catatan, $enc);
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        json_error('Daftar belanja gagal disimpan', 500);
    }
    $new_id = mysqli_insert_id($conn);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_daftar(ambil_daftar($conn, $new_id)), 'Daftar belanja berhasil dibuat', 201);
}

// -------------------------------------------------------------------- update
if ($method === 'PUT') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_daftar($conn, $id);
    if (!$lama) {
        json_error('Daftar belanja tidak ditemukan', 404);
    }
    $data = input_json();
    $errors = array();
    $nama = isset($data['nama']) ? trim((string) $data['nama']) : $lama['nama'];
    if ($nama === '' || mb_strlen($nama) > 120) {
        $errors['nama'] = 'Nama daftar wajib diisi (maksimal 120 karakter)';
    }
    if ($nama !== '' && preg_match('/[0-9]/', $nama)) {
        $errors['nama'] = 'Nama daftar tidak boleh mengandung angka';
    }
    if (isset($data['tanggal_rencana'])) {
        $tanggal = validasi_tanggal_rencana($data['tanggal_rencana'], $data, $errors);
    } else {
        $tanggal = $lama['tanggal_rencana'];
    }
    $catatan = isset($data['catatan']) ? (string) $data['catatan'] : $lama['catatan'];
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
        "UPDATE daftar_belanja SET nama=?, tanggal_rencana=?, catatan=?, atribut_tambahan=? WHERE id=?");
    mysqli_stmt_bind_param($stmt, "ssssi", $nama, $tanggal, $catatan, $enc, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    json_ok(bentuk_daftar(ambil_daftar($conn, $id)), 'Daftar belanja berhasil diubah');
}

// ------------------------------------------------------------------ status
if ($method === 'PATCH' && $aksi === 'status') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_daftar($conn, $id);
    if (!$lama) {
        json_error('Daftar belanja tidak ditemukan', 404);
    }
    $data = input_json();
    $status = isset($data['status']) ? trim((string) $data['status']) : '';
    if (!in_array($status, array('draft', 'aktif', 'selesai'), true)) {
        json_error('Validasi gagal', 422, array('status' => 'Status harus draft, aktif, atau selesai'));
    }
    $stmt = mysqli_prepare($conn, "UPDATE daftar_belanja SET status = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "si", $status, $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    $out = bentuk_daftar(ambil_daftar($conn, $id));
    // REQ-3.3.8: saat Selesai, klien menawarkan pembuatan Riwayat Belanja.
    $out['bisa_dibuat_riwayat'] = ($status === 'selesai');
    json_ok($out, 'Status daftar belanja berhasil diubah');
}

// -------------------------------------------------------------------- delete
if ($method === 'DELETE') {
    if ($id <= 0) {
        json_error('ID tidak valid', 400);
    }
    $lama = ambil_daftar($conn, $id);
    if (!$lama) {
        json_error('Daftar belanja tidak ditemukan', 404);
    }
    // BR-12: daftar berstatus Aktif tidak dapat dihapus.
    if ($lama['status'] === 'aktif') {
        json_error('Daftar berstatus Aktif tidak dapat dihapus. Tandai Selesai atau kembalikan ke Draft terlebih dahulu.', 409);
    }
    // Item ikut terhapus (cascade); riwayat terkait menjadi NULL (BR-09).
    $stmt = mysqli_prepare($conn, "DELETE FROM daftar_belanja WHERE id = ?");
    mysqli_stmt_bind_param($stmt, "i", $id);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    http_response_code(204);
    exit();
}

json_error('Metode tidak diizinkan', 405);
?>
