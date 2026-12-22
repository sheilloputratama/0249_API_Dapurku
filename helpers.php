<?php
// Fungsi bantu Dapurku: CORS, envelope JSON (SRS D.2), JWT HS256 manual,
// pagination, dan validasi atribut dinamis. Tetap pola praktikum:
// php://input untuk input, json_encode untuk output, tanpa framework.
// display_errors dimatikan agar warning tidak mengotori JSON (error tetap
// tercatat di log PHP XAMPP).
ini_set('display_errors', '0');
error_reporting(E_ALL);

function dapurku_cors() {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit();
    }
}

function json_ok($data, $message = 'OK', $code = 200, $meta = null) {
    http_response_code($code);
    header('Content-Type: application/json');
    $body = array('success' => true, 'message' => $message, 'data' => $data);
    if ($meta !== null) {
        $body['meta'] = $meta;
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit();
}

function json_error($message, $code = 400, $errors = null) {
    http_response_code($code);
    header('Content-Type: application/json');
    $body = array('success' => false, 'message' => $message);
    if ($errors !== null) {
        $body['errors'] = $errors;
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit();
}

function input_json() {
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return array();
    }
    $data = json_decode($raw, true);
    if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
        json_error('Body JSON tidak valid', 400, array('body' => 'Format JSON salah'));
    }
    return is_array($data) ? $data : array();
}

function base64url_encode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode($data) {
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode(strtr($data, '-_', '+/'));
}

function jwt_create($payload) {
    $header = base64url_encode(json_encode(array('alg' => 'HS256', 'typ' => 'JWT')));
    $body   = base64url_encode(json_encode($payload));
    $sign   = hash_hmac('sha256', $header . '.' . $body, JWT_SECRET, true);
    return $header . '.' . $body . '.' . base64url_encode($sign);
}

function jwt_verify($token) {
    if (!is_string($token) || $token === '') {
        return null;
    }
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    list($h, $p, $s) = $parts;
    $expected = base64url_encode(hash_hmac('sha256', $h . '.' . $p, JWT_SECRET, true));
    if (!hash_equals($expected, $s)) {
        return null;
    }
    $payload = json_decode(base64url_decode($p), true);
    if (!is_array($payload)) {
        return null;
    }
    if (isset($payload['exp']) && intval($payload['exp']) < time()) {
        return null;
    }
    return $payload;
}

function bearer_token() {
    $auth = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (stripos($auth, 'Bearer ') === 0) {
        return trim(substr($auth, 7));
    }
    return '';
}

// Wajib untuk endpoint bertanda Auth (SRS D.1): 401 tanpa/invalid token,
// 403 untuk peran yang tidak sah. Mengembalikan payload JWT.
function require_auth() {
    $payload = jwt_verify(bearer_token());
    if ($payload === null) {
        json_error('Token tidak ada, kedaluwarsa, atau tidak valid', 401);
    }
    if (!isset($payload['role']) || $payload['role'] !== 'admin') {
        json_error('Peran tidak memiliki akses ke sumber daya ini', 403);
    }
    return $payload;
}

function pagination_params() {
    $page  = isset($_GET['page']) ? intval($_GET['page']) : 1;
    $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 20;
    if ($page < 1) $page = 1;
    if ($limit < 1) $limit = 20;
    if ($limit > 100) $limit = 100;
    return array($page, $limit, ($page - 1) * $limit);
}

function pagination_meta($page, $limit, $total) {
    return array('page' => $page, 'limit' => $limit, 'total' => $total);
}

// Keputusan ISS-02: maks 10 atribut dinamis, tiap nilai maks 255 karakter.
// Mengembalikan array bersih string=>string, atau null + pesan di $error.
function validate_atribut_tambahan($value, &$error) {
    $error = null;
    if ($value === null) {
        return array();
    }
    if (!is_array($value)) {
        $error = 'atribut_tambahan harus berupa objek pasangan kunci-nilai';
        return null;
    }
    if (count($value) > 10) {
        $error = 'Atribut dinamis maksimal 10';
        return null;
    }
    $clean = array();
    foreach ($value as $k => $v) {
        $k = trim((string) $k);
        if ($k === '') {
            $error = 'Kunci atribut dinamis tidak boleh kosong';
            return null;
        }
        if (is_array($v) || is_object($v)) {
            $error = 'Nilai atribut dinamis harus berupa teks';
            return null;
        }
        $v = trim((string) $v);
        if (mb_strlen($v) > 255) {
            $error = 'Nilai atribut dinamis maksimal 255 karakter';
            return null;
        }
        $clean[$k] = $v;
    }
    return $clean;
}

function encode_atribut($clean) {
    if (!is_array($clean) || count($clean) === 0) {
        return '{}';
    }
    $enc = json_encode((object) $clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $enc === false ? '{}' : $enc;
}

// Bind parameter prepared statement dari array (untuk WHERE dinamis).
function bind_params($stmt, $types, $params) {
    if (count($params) === 0) {
        return;
    }
    $refs = array($types);
    foreach ($params as $i => $v) {
        $refs[] = &$params[$i];
    }
    call_user_func_array('mysqli_stmt_bind_param', array_merge(array($stmt), $refs));
}

// DECIMAL dari MySQL berupa string: ubah ke int bila bulat, float bila pecahan,
// supaya JSON-nya sama seperti contoh SRS (35000 bukan "35000").
function num_val($v) {
    if ($v === null) {
        return null;
    }
    $f = floatval($v);
    if (floor($f) === $f && abs($f) < 9007199254740991) {
        return intval($f);
    }
    return $f;
}

// Untuk output JSON: atribut kosong harus menjadi objek {} bukan array [].
function atribut_obj($raw) {
    $data = ($raw === null || $raw === '') ? null : json_decode($raw, true);
    return (object) (is_array($data) ? $data : array());
}

function decode_atribut($raw) {
    if ($raw === null || $raw === '') {
        return array();
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : array();
}
?>
