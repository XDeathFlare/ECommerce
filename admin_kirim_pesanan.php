<?php
require_once __DIR__ . '/sesi.php';
require_once __DIR__ . '/koneksi.php';

if (empty($_SESSION['id_user'])) {
    header('Location: login_admin.php');
    exit;
}

$idAdmin = (int) $_SESSION['id_user'];

$stmt = $koneksi->prepare(
    "SELECT id_user FROM user
     WHERE id_user = ? AND role = 'admin'"
);

$stmt->bind_param('i', $idAdmin);
$stmt->execute();

if (!$stmt->get_result()->fetch_assoc()) {
    http_response_code(403);
    exit('Akses ditolak.');
}

$stmt->close();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Metode tidak diizinkan.');
}

$token = $_POST['csrf_kirim'] ?? '';

if (
    !is_string($token) ||
    empty($_SESSION['csrf_kirim']) ||
    !hash_equals($_SESSION['csrf_kirim'], $token)
) {
    http_response_code(403);
    exit('Token tidak valid.');
}

$id = filter_input(
    INPUT_POST,
    'id_transaksi',
    FILTER_VALIDATE_INT
);

$resi = $_POST['no_resi'] ?? '';
$resi = is_string($resi) ? trim($resi) : '';

if (
    !$id || $id < 1 ||
    !preg_match('/^[A-Za-z0-9-]{5,100}$/D', $resi)
) {
    $_SESSION['pesan_admin'] = 'Nomor resi tidak valid.';
    header('Location: admin_pesanan.php', true, 303);
    exit;
}

$koneksi->begin_transaction();

try {
    // Kunci pesanan.
    $stmt = $koneksi->prepare(
        "SELECT status_pesanan
         FROM transaksi
         WHERE id_transaksi = ?
         FOR UPDATE"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();
    $pesanan = $stmt->get_result()->fetch_assoc();

    if (
        !$pesanan ||
        $pesanan['status_pesanan'] !== 'diproses'
    ) {
        throw new DomainException(
            'Pesanan belum siap dikirim.'
        );
    }

    // Pastikan pembayaran diterima.
    $stmt = $koneksi->prepare(
        "SELECT status_midtrans, paid_at
         FROM pembayaran_midtrans
         WHERE id_transaksi = ?
         FOR UPDATE"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();
    $midtrans = $stmt->get_result()->fetch_assoc();

    $lunas = false;

    if ($midtrans) {
        $lunas = $midtrans['paid_at'] !== null &&
            in_array(
                $midtrans['status_midtrans'],
                ['settlement', 'capture'],
                true
            );
    } else {
        $stmt = $koneksi->prepare(
            "SELECT id_pembayaran
             FROM pembayaran
             WHERE id_transaksi = ?
             AND status_pembayaran = 'diterima'
             LIMIT 1 FOR UPDATE"
        );

        $stmt->bind_param('i', $id);
        $stmt->execute();

        $lunas = (bool) $stmt->get_result()->fetch_assoc();
    }

    if (!$lunas) {
        throw new DomainException(
            'Pembayaran belum diterima.'
        );
    }

    // Simpan nomor resi dan tanggal pengiriman.
    $stmt = $koneksi->prepare(
        "UPDATE pengiriman
         SET no_resi = ?,
             status_pengiriman = 'dikirim',
             tgl_kirim = NOW()
         WHERE id_transaksi = ?
         AND status_pengiriman = 'belum_dikirim'"
    );

    $stmt->bind_param('si', $resi, $id);
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException(
            'Data pengiriman tidak tersedia atau sudah dikirim.'
        );
    }

    // Ubah status pesanan.
    $stmt = $koneksi->prepare(
        "UPDATE transaksi
         SET status_pesanan = 'dikirim'
         WHERE id_transaksi = ?
         AND status_pesanan = 'diproses'"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException(
            'Status pesanan gagal diperbarui.'
        );
    }

    $koneksi->commit();

    $_SESSION['pesan_admin'] =
        'Pesanan berhasil dikirim. Nomor resi: ' . $resi;

} catch (Throwable $e) {
    $koneksi->rollback();

    if ($e instanceof DomainException) {
        $_SESSION['pesan_admin'] = $e->getMessage();
    } else {
        error_log($e->getMessage());
        $_SESSION['pesan_admin'] = 'Pengiriman gagal diproses.';
    }
}

header('Location: admin_pesanan.php', true, 303);
exit;