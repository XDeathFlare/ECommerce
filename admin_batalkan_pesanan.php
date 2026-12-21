<?php
require_once __DIR__ . '/sesi.php';
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/midtrans_api.php';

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

$token = $_POST['csrf_batal'] ?? '';

if (
    !is_string($token) ||
    empty($_SESSION['csrf_batal']) ||
    !hash_equals($_SESSION['csrf_batal'], $token)
) {
    http_response_code(403);
    exit('Token tidak valid.');
}

$id = filter_input(INPUT_POST, 'id_transaksi', FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    exit('Pesanan tidak valid.');
}

if (($_POST['konfirmasi'] ?? '') !== '1') {
    exit('Konfirmasi pembatalan diperlukan.');
}

$koneksi->begin_transaction();

try {
    // Kunci pesanan agar tidak dibatalkan dua kali.
    $stmt = $koneksi->prepare(
        "SELECT status_pesanan
         FROM transaksi
         WHERE id_transaksi = ?
         FOR UPDATE"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();

    if (!$order) {
        throw new DomainException('Pesanan tidak ditemukan.');
    }

    if ($order['status_pesanan'] !== 'menunggu_pembayaran') {
        throw new DomainException(
            'Hanya pesanan yang belum dibayar yang dapat dibatalkan.'
        );
    }

    // Periksa seluruh catatan pembayaran manual.
    $stmt = $koneksi->prepare(
        "SELECT status_pembayaran
         FROM pembayaran
         WHERE id_transaksi = ?
         FOR UPDATE"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();
    $manual = $stmt->get_result();

    while ($bayar = $manual->fetch_assoc()) {
        if ($bayar['status_pembayaran'] === 'diterima') {
            throw new DomainException(
                'Pesanan sudah memiliki pembayaran yang diterima.'
            );
        }
    }

    // Periksa transaksi Midtrans.
    $stmt = $koneksi->prepare(
        "SELECT order_id, status_midtrans, paid_at,
                TIMESTAMPDIFF(HOUR, created_at, NOW()) AS umur_jam
         FROM pembayaran_midtrans
         WHERE id_transaksi = ?
         FOR UPDATE"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();
    $midtrans = $stmt->get_result()->fetch_assoc();

    if ($midtrans) {
        if (
            $midtrans['paid_at'] !== null ||
            in_array(
                $midtrans['status_midtrans'],
                ['settlement', 'capture'],
                true
            )
        ) {
            throw new DomainException(
                'Pembayaran Midtrans sudah diterima.'
            );
        }

        $hasil = cekStatusMidtrans($midtrans['order_id']);

        if (
            !$hasil ||
            ($hasil['order_id'] ?? '') !== $midtrans['order_id']
        ) {
            throw new DomainException(
                'Status Midtrans belum dapat dipastikan.'
            );
        }

        $statusMidtrans = $hasil['transaction_status'] ?? '';

        if (
            !in_array($statusMidtrans, ['expire', 'cancel'], true) ||
            (int) $midtrans['umur_jam'] < 25
        ) {
            throw new DomainException(
                'Sesi pembayaran Midtrans belum dipastikan berakhir.'
            );
        }

        $stmt = $koneksi->prepare(
            "UPDATE pembayaran_midtrans
             SET status_midtrans = ?
             WHERE id_transaksi = ?"
        );

        $stmt->bind_param('si', $statusMidtrans, $id);
        $stmt->execute();
    }

    // Ambil barang yang sebelumnya mengurangi stok.
    $stmt = $koneksi->prepare(
        "SELECT id_varian, qty
         FROM detail_transaksi
         WHERE id_transaksi = ?
         ORDER BY id_varian
         FOR UPDATE"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    if (!$items) {
        throw new DomainException('Detail barang tidak ditemukan.');
    }

    $stok = $koneksi->prepare(
        "UPDATE varian_barang
         SET stok = stok + ?
         WHERE id_varian = ?"
    );

    foreach ($items as $item) {
        $jumlah = (int) $item['qty'];
        $idVarian = (int) $item['id_varian'];

        if ($jumlah < 1) {
            throw new DomainException('Jumlah barang tidak valid.');
        }

        $stok->bind_param('ii', $jumlah, $idVarian);
        $stok->execute();

        if ($stok->affected_rows !== 1) {
            throw new DomainException('Stok gagal dikembalikan.');
        }
    }

    // Tolak bukti pembayaran manual yang belum diterima.
    $stmt = $koneksi->prepare(
        "UPDATE pembayaran
         SET status_pembayaran = 'ditolak'
         WHERE id_transaksi = ?
         AND status_pembayaran IN ('menunggu', 'menunggu_verifikasi')"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();

    // Ubah status pesanan.
    $stmt = $koneksi->prepare(
        "UPDATE transaksi
         SET status_pesanan = 'dibatalkan'
         WHERE id_transaksi = ?
         AND status_pesanan = 'menunggu_pembayaran'"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        throw new DomainException('Pesanan gagal dibatalkan.');
    }

    $koneksi->commit();

    $_SESSION['pesan_admin'] =
        'Pesanan berhasil dibatalkan dan stok dikembalikan.';

} catch (Throwable $e) {
    $koneksi->rollback();

    if ($e instanceof DomainException) {
        $_SESSION['pesan_admin'] = $e->getMessage();
    } else {
        error_log($e->getMessage());
        $_SESSION['pesan_admin'] = 'Pembatalan gagal diproses.';
    }
}

header('Location: admin_pesanan.php', true, 303);
exit;