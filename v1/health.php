<?php
include_once __DIR__ . "/../koneks.php";
include_once __DIR__ . "/../helpers.php";

dapurku_cors();
json_ok(array(
    'status' => 'ok',
    'database' => 'dapurku',
    'php' => PHP_VERSION,
), 'Dapurku API berjalan');
?>
