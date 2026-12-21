<?php
require_once __DIR__ . '/sesi.php';
require_once __DIR__ . '/koneksi.php';

if (empty($_SESSION['id_user'])) {
    header('Location: login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'customer') {
    http_response_code(403);
    exit('Akses ditolak.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Metode tidak diizinkan.');
}

$token = $_POST['csrf_terima'] ?? '';

if (
    !is_string($token) ||
    empty($_SESSION['csrf_terima']) ||
    !hash_equals($_SESSION['csrf_terima'], $token)
) {
    http_response_code(403);
    exit('Token tidak valid.');
}

$idUser = (int) $_SESSION['id_user'];

$idTransaksi = filter_input(
    INPUT_POST,
    'id_transaksi',
    FILTER_VALIDATE_INT
);

if (!$idTransaksi || $idTransaksi < 1) {
    exit('Pesanan tidak valid.');
}

$koneksi->begin_transaction();

try {
    // Pastikan pesanan milik pelanggan yang sedang login.
    $stmt = $koneksi->prepare(
        "SELECT t.status_pesanan
         FROM transaksi t
         JOIN user u ON u.id_user = t.id_user
         WHERE t.id_transaksi = ?
         AND t.id_user = ?
         AND u.role = 'customer'
         FOR UPDATE"
    );

    $stmt->bind_param('ii', $idTransaksi, $idUser);
    $stmt->execute();

    $pesanan = $stmt->get_result()->fetch_assoc();

    if (!$pesanan) {
        throw new DomainException('Pesanan tidak ditemukan.');
    }

    if ($pesanan['status_pesanan'] !== 'dikirim') {
        throw new DomainException(
            'Pesanan belum dapat dikonfirmasi.'
        );
    }

    // Simpan tanggal pelanggan menerima barang.
    $stmt = $koneksi->prepare(
        "UPDATE pengiriman
         SET status_pengiriman = 'diterima',
             tgl_diterima = NOW()
         WHERE id_transaksi = ?
         AND status_pengiriman = 'dikirim'"
    );

    $stmt->bind_param('i', $idTransaksi);
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException(
            'Data pengiriman tidak valid.'
        );
    }

    // Selesaikan pesanan.
    $stmt = $koneksi->prepare(
        "UPDATE transaksi
         SET status_pesanan = 'selesai'
         WHERE id_transaksi = ?
         AND id_user = ?
         AND status_pesanan = 'dikirim'"
    );

    $stmt->bind_param('ii', $idTransaksi, $idUser);
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException(
            'Pesanan gagal diselesaikan.'
        );
    }

    $koneksi->commit();

    $_SESSION['pesan_pelanggan'] =
        'Pesanan berhasil diselesaikan. Terima kasih sudah berbelanja!';

    header(
        'Location: pesanan_saya.php?status=selesai',
        true,
        303
    );
    exit;

} catch (Throwable $e) {
    $koneksi->rollback();

    if ($e instanceof DomainException) {
        $_SESSION['pesan_pelanggan'] = $e->getMessage();
    } else {
        error_log($e->getMessage());
        $_SESSION['pesan_pelanggan'] =
            'Konfirmasi pesanan gagal diproses.';
    }

    header(
        'Location: pesanan_saya.php?status=dikirim',
        true,
        303
    );
    exit;
}