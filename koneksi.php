<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $configKoneksi = is_file(__DIR__ . '/config_lokal.php')
    ? require __DIR__ . '/config_lokal.php'
    : [];

$namaDatabase = $configKoneksi['db_name'] ?? 'toko_pakaian';
    $koneksi = new mysqli(
        "localhost",
        "root",
        "",
        $namaDatabase,
        3306
    );

    $koneksi->set_charset("utf8mb4");
} catch (mysqli_sql_exception $e) {
    error_log($e->getMessage());
    exit("Koneksi database gagal. Periksa pengaturan database.");
}