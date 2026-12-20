<?php
require_once __DIR__ . '/sesi.php';
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/midtrans_api.php';

if (empty($_SESSION['id_user'])) {
    header('Location: login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'customer') {
    http_response_code(403);
    exit('Akses ditolak.');
}

header('Cache-Control: no-store');

$idUser = (int) $_SESSION['id_user'];
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    exit('Pesanan tidak ditemukan.');
}

function ambilPesanan($db, $id, $user, $kunci = false)
{
    $sql = "SELECT t.*, u.nama_user, u.email
            FROM transaksi t
            JOIN user u ON t.id_user = u.id_user
            WHERE t.id_transaksi = ?
            AND t.id_user = ?
            AND u.role = 'customer'";

    if ($kunci) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $db->prepare($sql);
    $stmt->bind_param('ii', $id, $user);
    $stmt->execute();

    return $stmt->get_result()->fetch_assoc();
}

function ambilMidtrans($db, $id)
{
    $stmt = $db->prepare(
        "SELECT * FROM pembayaran_midtrans
         WHERE id_transaksi = ?"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();

    return $stmt->get_result()->fetch_assoc();
}

function adaPembayaranManual($db, $id)
{
    $stmt = $db->prepare(
        "SELECT id_pembayaran FROM pembayaran
         WHERE id_transaksi = ?
         AND status_pembayaran IN
         ('menunggu_verifikasi', 'diterima')
         LIMIT 1"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();

    return (bool) $stmt->get_result()->fetch_assoc();
}

function aman($nilai)
{
    return htmlspecialchars(
        (string) $nilai,
        ENT_QUOTES,
        'UTF-8'
    );
}

function rupiah($nilai)
{
    return 'Rp ' . number_format($nilai, 0, ',', '.');
}

$pesanan = ambilPesanan($koneksi, $id, $idUser);

if (!$pesanan) {
    http_response_code(404);
    exit('Pesanan tidak ditemukan.');
}

$_SESSION['csrf_midtrans'] ??= bin2hex(random_bytes(32));

$pesan = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = $_POST['csrf'] ?? '';

    if (
        !is_string($csrf) ||
        !hash_equals($_SESSION['csrf_midtrans'], $csrf)
    ) {
        http_response_code(400);
        exit('Sesi tidak valid.');
    }

    $aksi = $_POST['aksi'] ?? '';

    $koneksi->begin_transaction();

    try {

        $pesanan = ambilPesanan(
            $koneksi, $id, $idUser, true
        );

        if (
            !$pesanan ||
            $pesanan['status_pesanan'] !== 'menunggu_pembayaran'
        ) {
            throw new DomainException(
                'Pesanan tidak dapat dibayar.'
            );
        }

        if (adaPembayaranManual($koneksi, $id)) {
            throw new DomainException(
                'Pesanan sudah menggunakan pembayaran manual.'
            );
        }

        $bayar = ambilMidtrans($koneksi, $id);

        if ($aksi === 'buat') {

            $amount = (int) $pesanan['total_bayar'];

            if ($amount < 1 ||
                (float) $pesanan['total_bayar'] !== (float) $amount) {
                throw new DomainException(
                    'Total pembayaran tidak valid.'
                );
            }

            if (!$bayar) {

                $orderId = $pesanan['no_invoice'];

                $stmt = $koneksi->prepare(
                    "INSERT INTO pembayaran_midtrans
                     (id_transaksi, order_id, gross_amount)
                     VALUES (?, ?, ?)"
                );

                $stmt->bind_param(
                    'isi', $id, $orderId, $amount
                );

                $stmt->execute();

                $bayar = ambilMidtrans($koneksi, $id);
            }

            if (in_array(
                $bayar['status_midtrans'],
                ['expire', 'cancel', 'deny', 'failure'],
                true
            )) {
                throw new DomainException(
                    'Transaksi Midtrans tidak dapat dilanjutkan.'
                );
            }

            $redirect = $bayar['redirect_url'];

            if (!$redirect) {

                $hasil = buatSnapMidtrans([
                    'transaction_details' => [
                        'order_id' => $bayar['order_id'],
                        'gross_amount' => $amount
                    ],
                    'customer_details' => [
                        'first_name' => $pesanan['nama_user'],
                        'email' => $pesanan['email']
                    ],
                    'callbacks' => [
                        'finish' =>
                            'http://localhost/ecommerce_kelompok/'
                            . 'bayar_midtrans.php?id=' . $id
                    ]
                ]);

                $token = $hasil['token'];
                $redirect = $hasil['redirect_url'];

                $stmt = $koneksi->prepare(
                    "UPDATE pembayaran_midtrans
                     SET snap_token = ?, redirect_url = ?
                     WHERE id_transaksi = ?"
                );

                $stmt->bind_param(
                    'ssi', $token, $redirect, $id
                );

                $stmt->execute();
            }

            $url = parse_url($redirect);

            if (
                ($url['scheme'] ?? '') !== 'https' ||
                ($url['host'] ?? '') !== 'app.sandbox.midtrans.com'
            ) {
                throw new RuntimeException(
                    'URL pembayaran tidak valid.'
                );
            }

            $koneksi->commit();

            header('Location: ' . $redirect, true, 303);
            exit;
        }

        if ($aksi === 'cek') {

            if (!$bayar) {
                throw new DomainException(
                    'Belum ada transaksi Midtrans.'
                );
            }

            $hasil = cekStatusMidtrans($bayar['order_id']);

            if (!$hasil) {
                throw new DomainException(
                    'Pembayaran belum ditemukan di Midtrans.'
                );
            }

            $nominal = (string) ($hasil['gross_amount'] ?? '');

            if (
                ($hasil['order_id'] ?? '') !== $bayar['order_id'] ||
                !preg_match('/^\d+(\.0+)?$/D', $nominal) ||
                (int) $nominal !== (int) $bayar['gross_amount'] ||
                (int) $nominal !== (int) $pesanan['total_bayar'] ||
                ($hasil['currency'] ?? 'IDR') !== 'IDR'
            ) {
                throw new RuntimeException(
                    'Data pembayaran tidak sesuai.'
                );
            }

            $status = $hasil['transaction_status'];
            $fraud = $hasil['fraud_status'] ?? '';

            $berhasil =
                ($status === 'settlement' &&
                    in_array($fraud, ['', 'accept'], true))
                ||
                ($status === 'capture' && $fraud === 'accept');

            $transactionId = $hasil['transaction_id'] ?? null;
            $paymentType = $hasil['payment_type'] ?? null;
            $lunas = $berhasil ? 1 : 0;

            $stmt = $koneksi->prepare(
                "UPDATE pembayaran_midtrans
                 SET status_midtrans = ?,
                     transaction_id = ?,
                     payment_type = ?,
                     paid_at = IF(?, COALESCE(paid_at, NOW()), paid_at)
                 WHERE id_transaksi = ?"
            );

            $stmt->bind_param(
                'sssii',
                $status,
                $transactionId,
                $paymentType,
                $lunas,
                $id
            );

            $stmt->execute();

            if ($berhasil) {

                $stmt = $koneksi->prepare(
                    "UPDATE transaksi
                     SET status_pesanan = 'diproses'
                     WHERE id_transaksi = ?
                     AND status_pesanan = 'menunggu_pembayaran'"
                );

                $stmt->bind_param('i', $id);
                $stmt->execute();

                $pesan = 'Pembayaran berhasil! Pesanan diproses.';

            } else {
                $pesan = 'Status pembayaran: ' . $status;
            }

            $koneksi->commit();

        } else {
            throw new DomainException('Aksi tidak valid.');
        }

    } catch (Throwable $e) {

        $koneksi->rollback();
        error_log($e->getMessage());

        $pesan = $e instanceof DomainException
            ? $e->getMessage()
            : 'Terjadi kesalahan. Coba lagi.';
    }
}

$pesanan = ambilPesanan($koneksi, $id, $idUser);
$bayar = ambilMidtrans($koneksi, $id);
$manual = adaPembayaranManual($koneksi, $id);
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Pembayaran Midtrans - CL Collection</title>

    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="pesanan.css">
</head>

<body class="halaman-pesanan">

<header class="bar-pesanan">
    <div class="container">
        <a href="index.php" class="merek-pesanan">
            CL Collection
        </a>
        <a href="pesanan_saya.php">Pesanan Saya</a>
    </div>
</header>

<main class="container checkout">

    <h1>Pembayaran Pesanan</h1>

    <?php if ($pesan !== ''): ?>
        <p><?= aman($pesan) ?></p>
    <?php endif; ?>

    <section>
        <h2>Ringkasan Pembayaran</h2>

        <p>Invoice: <?= aman($pesanan['no_invoice']) ?></p>
        <p>Subtotal: <?= rupiah($pesanan['subtotal']) ?></p>
        <p>Ongkir: <?= rupiah($pesanan['ongkir']) ?></p>

        <h2>Total: <?= rupiah($pesanan['total_bayar']) ?></h2>

        <p>
            Status pembayaran:
            <?= aman($bayar['status_midtrans'] ?? 'Belum dibayar') ?>
        </p>
    </section>

    <section>

        <?php if ($manual): ?>

            <p>Pesanan menggunakan pembayaran manual.</p>

            <a href="pembayaran.php?id=<?= $id ?>">
                Lihat pembayaran manual
            </a>

        <?php elseif (!empty($bayar['paid_at'])): ?>

            <h2>Pembayaran Berhasil</h2>
            <p>Pesanan kamu sedang diproses oleh toko.</p>

        <?php elseif (
            $pesanan['status_pesanan'] === 'menunggu_pembayaran'
        ): ?>

            <h2>Midtrans Payment Gateway</h2>

            <p>Pembayaran menggunakan Sandbox untuk pengujian.</p>

            <form method="POST">

                <input type="hidden"
                       name="csrf"
                       value="<?= aman($_SESSION['csrf_midtrans']) ?>">

                <button class="button" name="aksi" value="buat">
                    Bayar dengan Midtrans
                </button>

                <?php if ($bayar): ?>

                    <button class="button" name="aksi" value="cek">
                        Cek Status Pembayaran
                    </button>

                <?php endif; ?>

            </form>

        <?php else: ?>

            <p>Pesanan tidak memerlukan pembayaran lagi.</p>

        <?php endif; ?>

    </section>

    <a href="pesanan_saya.php">Kembali ke Pesanan Saya</a>

</main>

</body>
</html>