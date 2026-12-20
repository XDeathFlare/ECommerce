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

header('Cache-Control: no-store');

function aman($nilai) {
    return htmlspecialchars((string) $nilai, ENT_QUOTES, 'UTF-8');
}

function rupiah($nilai) {
    return 'Rp ' . number_format($nilai, 0, ',', '.');
}

function lokasiBukti($nama) {
    if (!preg_match('/^[a-f0-9]{40}\.(jpg|png)$/D', (string) $nama)) {
        return null;
    }

    return dirname(__DIR__, 2)
        . '/cl_collection_bukti_bayar/' . $nama;
}

/* Menampilkan bukti pembayaran khusus admin */

if (isset($_GET['bukti'])) {

    $id = filter_input(INPUT_GET, 'bukti', FILTER_VALIDATE_INT);

    $stmt = $koneksi->prepare(
        "SELECT bukti_bayar FROM pembayaran
         WHERE id_pembayaran = ?"
    );

    $stmt->bind_param('i', $id);
    $stmt->execute();

    $data = $stmt->get_result()->fetch_assoc();
    $file = lokasiBukti($data['bukti_bayar'] ?? '');

    if (!$file || !is_file($file)) {
        http_response_code(404);
        exit('Bukti pembayaran tidak ditemukan.');
    }

    $tipe = pathinfo($file, PATHINFO_EXTENSION) === 'png'
        ? 'image/png' : 'image/jpeg';

    header('Content-Type: ' . $tipe);
    header('X-Content-Type-Options: nosniff');

    readfile($file);
    exit;
}

/* Proses verifikasi */

$_SESSION['csrf_admin_bayar'] ??= bin2hex(random_bytes(32));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = $_POST['csrf'] ?? '';

    if (
        !is_string($csrf) ||
        !hash_equals($_SESSION['csrf_admin_bayar'], $csrf)
    ) {
        http_response_code(400);
        exit('Sesi tidak valid.');
    }

    $id = filter_input(
        INPUT_POST, 'id_pembayaran', FILTER_VALIDATE_INT
    );

    $aksi = $_POST['aksi'] ?? '';

    if (!$id || !in_array($aksi, ['terima', 'tolak'], true)) {
        exit('Data tidak valid.');
    }

    $koneksi->begin_transaction();

    try {

        $stmt = $koneksi->prepare(
            "SELECT id_transaksi FROM pembayaran
             WHERE id_pembayaran = ?"
        );

        $stmt->bind_param('i', $id);
        $stmt->execute();

        $data = $stmt->get_result()->fetch_assoc();

        if (!$data) {
            throw new DomainException('Pembayaran tidak ditemukan.');
        }

        $idTransaksi = (int) $data['id_transaksi'];

        $stmt = $koneksi->prepare(
            "SELECT status_pesanan, total_bayar
             FROM transaksi
             WHERE id_transaksi = ?
             FOR UPDATE"
        );

        $stmt->bind_param('i', $idTransaksi);
        $stmt->execute();

        $order = $stmt->get_result()->fetch_assoc();

        $stmt = $koneksi->prepare(
            "SELECT status_pembayaran,
                    jumlah_bayar, bukti_bayar
             FROM pembayaran
             WHERE id_pembayaran = ?
             AND id_transaksi = ?
             FOR UPDATE"
        );

        $stmt->bind_param('ii', $id, $idTransaksi);
        $stmt->execute();

        $bayar = $stmt->get_result()->fetch_assoc();

        if (
            !$order || !$bayar ||
            $order['status_pesanan'] !== 'menunggu_pembayaran' ||
            $bayar['status_pembayaran'] !== 'menunggu_verifikasi'
        ) {
            throw new DomainException('Pembayaran tidak dapat diverifikasi.');
        }

        if ($aksi === 'terima') {

            $file = lokasiBukti($bayar['bukti_bayar']);

            if (
                !$file || !is_file($file) ||
                abs($bayar['jumlah_bayar'] - $order['total_bayar']) > 0.01
            ) {
                throw new DomainException(
                    'Periksa bukti dan jumlah pembayaran.'
                );
            }
        }

        $status = $aksi === 'terima' ? 'diterima' : 'ditolak';

        $stmt = $koneksi->prepare(
            "UPDATE pembayaran
             SET status_pembayaran = ?
             WHERE id_pembayaran = ?"
        );

        $stmt->bind_param('si', $status, $id);
        $stmt->execute();

        if ($aksi === 'terima') {

            $stmt = $koneksi->prepare(
                "UPDATE transaksi
                 SET status_pesanan = 'diproses'
                 WHERE id_transaksi = ?"
            );

            $stmt->bind_param('i', $idTransaksi);
            $stmt->execute();
        }

        $koneksi->commit();

        $_SESSION['pesan_admin_bayar'] =
            'Pembayaran berhasil ' . $status . '.';

    } catch (Throwable $e) {

        $koneksi->rollback();
        error_log($e->getMessage());

        $_SESSION['pesan_admin_bayar'] =
            $e instanceof DomainException
            ? $e->getMessage()
            : 'Verifikasi gagal.';
    }

    header('Location: admin_pembayaran.php', true, 303);
    exit;
}

/* Mengambil daftar pembayaran */

$daftar = $koneksi->query(
    "SELECT p.*, t.no_invoice, t.status_pesanan,
            t.total_bayar, u.nama_user, b.nama_bank
     FROM pembayaran p
     JOIN transaksi t ON p.id_transaksi = t.id_transaksi
     JOIN user u ON t.id_user = u.id_user
     JOIN bank b ON p.id_bank = b.id_bank
     ORDER BY p.id_pembayaran DESC"
);
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Pembayaran - CL Collection</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="pesanan.css">
</head>

<body class="halaman-pesanan">

<main class="container checkout">

    <a href="admin.php">Kembali ke Dashboard Admin</a>

    <h1>Verifikasi Pembayaran</h1>

    <?php if (isset($_SESSION['pesan_admin_bayar'])): ?>
        <p><?= aman($_SESSION['pesan_admin_bayar']) ?></p>
        <?php unset($_SESSION['pesan_admin_bayar']); ?>
    <?php endif; ?>

    <?php if ($daftar->num_rows === 0): ?>
        <section>
            <p>Belum ada pembayaran.</p>
        </section>
    <?php endif; ?>

    <?php while ($p = $daftar->fetch_assoc()): ?>

        <section>

            <h2><?= aman($p['no_invoice']) ?></h2>

            <p>Customer: <?= aman($p['nama_user']) ?></p>
            <p>Bank: <?= aman($p['nama_bank']) ?></p>
            <p>Total tagihan: <?= rupiah($p['total_bayar']) ?></p>
            <p>Jumlah pembayaran: <?= rupiah($p['jumlah_bayar']) ?></p>

            <p>
                Status:
                <?= aman(str_replace('_', ' ', $p['status_pembayaran'])) ?>
            </p>

            <?php if (!empty($p['bukti_bayar'])): ?>
                <p>
                    <a href="admin_pembayaran.php?bukti=<?= (int) $p['id_pembayaran'] ?>"
                       target="_blank"
                       rel="noopener">
                        Lihat Bukti Pembayaran
                    </a>
                </p>
            <?php endif; ?>

            <?php if (
                $p['status_pembayaran'] === 'menunggu_verifikasi'
                && $p['status_pesanan'] === 'menunggu_pembayaran'
            ): ?>

                <form method="POST" action="admin_pembayaran.php">

                    <input type="hidden"
                           name="id_pembayaran"
                           value="<?= (int) $p['id_pembayaran'] ?>">

                    <input type="hidden"
                           name="csrf"
                           value="<?= aman($_SESSION['csrf_admin_bayar']) ?>">

                    <button class="button"
                            name="aksi"
                            value="terima">
                        Terima Pembayaran
                    </button>

                    <button class="button"
                            name="aksi"
                            value="tolak">
                        Tolak Pembayaran
                    </button>

                </form>

            <?php endif; ?>

        </section>

    <?php endwhile; ?>

</main>
</body>
</html>