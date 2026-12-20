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

$idUser = (int) $_SESSION['id_user'];
$idTransaksi = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$idTransaksi || $idTransaksi < 1) {
    exit('Pesanan tidak ditemukan.');
}

$stmt = $koneksi->prepare(
    "SELECT t.*
     FROM transaksi t
     JOIN user u ON t.id_user = u.id_user
     WHERE t.id_transaksi = ?
     AND t.id_user = ?
     AND u.role = 'customer'"
);

$stmt->bind_param('ii', $idTransaksi, $idUser);
$stmt->execute();

$pesanan = $stmt->get_result()->fetch_assoc();

if (!$pesanan) {
    http_response_code(404);
    exit('Pesanan tidak ditemukan.');
}

$stmt = $koneksi->prepare(
    "SELECT status_pembayaran
     FROM pembayaran
     WHERE id_transaksi = ?
     ORDER BY id_pembayaran DESC
     LIMIT 1"
);

$stmt->bind_param('i', $idTransaksi);
$stmt->execute();

$pembayaran = $stmt->get_result()->fetch_assoc();
$status = $pembayaran['status_pembayaran'] ?? 'menunggu';

$bisaBayar =
    $pesanan['status_pesanan'] === 'menunggu_pembayaran'
    && in_array($status, ['menunggu', 'ditolak'], true);

$bank = $koneksi->query(
    "SELECT * FROM bank ORDER BY nama_bank"
);

$_SESSION['csrf_pembayaran'] ??= bin2hex(random_bytes(32));

function aman($nilai) {
    return htmlspecialchars((string) $nilai, ENT_QUOTES, 'UTF-8');
}

function rupiah($nilai) {
    return 'Rp ' . number_format($nilai, 0, ',', '.');
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">
    <title>Pembayaran - CL Collection</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="pesanan.css">
</head>

<body class="halaman-pesanan">

<header class="bar-pesanan">
    <div class="container">
        <a class="merek-pesanan" href="index.php">
            CL Collection
        </a>
        <a href="pesanan_saya.php">Pesanan Saya</a>
    </div>
</header>

<main class="container checkout">

    <h1>Pembayaran Pesanan</h1>

    <section>
        <h2>Ringkasan Pembayaran</h2>

        <p>
            Nomor invoice:
            <strong><?= aman($pesanan['no_invoice']) ?></strong>
        </p>

        <p>Subtotal: <?= rupiah($pesanan['subtotal']) ?></p>
        <p>Ongkir: <?= rupiah($pesanan['ongkir']) ?></p>

        <h2>Total: <?= rupiah($pesanan['total_bayar']) ?></h2>
    </section>

    <?php if ($bisaBayar): ?>

        <?php if ($status === 'ditolak'): ?>
            <p>Bukti pembayaran ditolak. Silakan unggah ulang.</p>
        <?php endif; ?>

        <section>
            <h2>Transfer Bank</h2>
            <p>Gunakan bukti pembayaran simulasi untuk pengujian.</p>

            <?php if ($bank->num_rows > 0): ?>

                <form action="proses_pembayaran.php"
                      method="POST"
                      enctype="multipart/form-data">

                    <input type="hidden"
                           name="id_transaksi"
                           value="<?= $idTransaksi ?>">

                    <input type="hidden"
                           name="csrf"
                           value="<?= aman($_SESSION['csrf_pembayaran']) ?>">

                    <p>Pilih rekening tujuan:</p>

                    <?php while ($b = $bank->fetch_assoc()): ?>
                        <label>
                            <input type="radio"
                                   name="id_bank"
                                   value="<?= (int) $b['id_bank'] ?>"
                                   required>
                            <?= aman($b['nama_bank']) ?>
                            - <?= aman($b['no_rekening']) ?>
                            (<?= aman($b['nama_pemilik']) ?>)
                        </label>
                        <br>
                    <?php endwhile; ?>

                    <p>Upload bukti pembayaran:</p>

                    <input type="file"
                           name="bukti_bayar"
                           accept=".jpg,.jpeg,.png"
                           required>

                    <p>Format JPG atau PNG, maksimal 2 MB.</p>

                    <button class="button" type="submit">
                        Kirim Bukti Pembayaran
                    </button>

                </form>

            <?php else: ?>
                <p>Rekening pembayaran belum tersedia.</p>
            <?php endif; ?>

        </section>

    <?php elseif ($status === 'menunggu_verifikasi'): ?>

        <section>
            <h2>Menunggu Verifikasi</h2>
            <p>Bukti pembayaran sedang diperiksa oleh admin.</p>
        </section>

    <?php elseif ($status === 'diterima'): ?>

        <section>
            <h2>Pembayaran Diterima</h2>
            <p>Pembayaran kamu telah dikonfirmasi.</p>
        </section>

    <?php else: ?>

        <p>Pesanan ini tidak dapat dibayar.</p>

    <?php endif; ?>

    <p>
        <a href="pesanan_saya.php">Kembali ke Pesanan Saya</a>
    </p>

</main>

</body>
</html>