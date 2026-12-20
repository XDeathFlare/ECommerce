<?php
require_once __DIR__ . '/sesi.php';

if (empty($_SESSION['id_user'])) {
    header('Location: login.php');
    exit;
}
if (($_SESSION['role'] ?? '') !== 'customer') {
    http_response_code(403);
    exit('Halaman ini tersedia untuk akun customer.');
}

require __DIR__ . '/koneksi.php';
header('Cache-Control: no-store');

$idUser = (int) $_SESSION['id_user'];
$stmt = $koneksi->prepare(
    'SELECT t.id_transaksi, t.no_invoice, t.tgl_transaksi, t.status_pesanan, t.subtotal,
            t.ongkir, t.total_bayar, p.kurir, p.layanan, d.id_detail,
            d.nama_barang_saat_beli, d.varian_saat_beli, d.qty, d.harga_jual
     FROM transaksi t
     LEFT JOIN pengiriman p ON p.id_transaksi = t.id_transaksi
     LEFT JOIN detail_transaksi d ON d.id_transaksi = t.id_transaksi
     WHERE t.id_user = ?
     ORDER BY t.tgl_transaksi DESC, t.id_transaksi DESC, d.id_detail'
);
$stmt->bind_param('i', $idUser);
$stmt->execute();
$result = $stmt->get_result();

$pesanan = [];
while ($baris = $result->fetch_assoc()) {
    $id = (int) $baris['id_transaksi'];
    if (!isset($pesanan[$id])) {
        $pesanan[$id] = $baris;
        $pesanan[$id]['barang'] = [];
    }
    if ($baris['id_detail'] !== null) {
        $pesanan[$id]['barang'][] = $baris;
    }
}

$status = [
    'menunggu_pembayaran' => 'Menunggu pembayaran',
    'diproses' => 'Diproses',
    'dikirim' => 'Dikirim',
    'selesai' => 'Selesai',
    'dibatalkan' => 'Dibatalkan',
];

function hPesanan($nilai): string
{
    return htmlspecialchars((string) $nilai, ENT_QUOTES, 'UTF-8');
}

function rupiahPesanan($nilai): string
{
    return 'Rp' . number_format((float) $nilai, 0, ',', '.');
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pesanan Saya — CL Collection</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="pesanan.css">
</head>
<body class="halaman-pesanan">
    <header class="bar-pesanan">
        <div class="container">
            <a class="merek-pesanan" href="index.php">CL Collection</a>
            <a href="katalog.php">Kembali ke katalog</a>
        </div>
    </header>
    <main class="container checkout">
        <h1>Pesanan Saya</h1>
        <?php if (!$pesanan): ?>
            <section>
                <h2>Belum ada pesanan</h2>
                <a href="katalog.php">Lihat katalog</a>
            </section>
        <?php endif; ?>
        <?php foreach ($pesanan as $order): ?>
            <section class="kartu-pesanan">
                <header>
                    <div>
                        <h2><?= hPesanan($order['no_invoice']) ?></h2>
                        <time><?= hPesanan(date('d/m/Y H:i', strtotime($order['tgl_transaksi']))) ?></time>
                    </div>
                    <span class="status-pesanan">
                        <?= hPesanan($status[$order['status_pesanan']] ?? $order['status_pesanan']) ?>
                    </span>
                </header>
                <ul>
                    <?php foreach ($order['barang'] as $barang): ?>
                        <li>
                            <?= (int) $barang['qty'] ?> × <?= hPesanan($barang['nama_barang_saat_beli']) ?>
                            (<?= hPesanan($barang['varian_saat_beli']) ?>)
                            <span><?= rupiahPesanan($barang['harga_jual']) ?>/pcs</span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <dl>
                    <dt>Subtotal</dt><dd><?= rupiahPesanan($order['subtotal']) ?></dd>
                    <dt>Ongkir
                        <?php if ($order['kurir']): ?>
                            (<?= hPesanan(strtoupper($order['kurir']) . ' ' . $order['layanan']) ?>)
                        <?php endif; ?>
                    </dt><dd><?= rupiahPesanan($order['ongkir']) ?></dd>
                    <dt>Total bayar</dt><dd><strong><?= rupiahPesanan($order['total_bayar']) ?></strong></dd>
                </dl>
                <?php if ($order['status_pesanan'] === 'menunggu_pembayaran'): ?>
    <a class="button"
       href="pembayaran.php?id=<?= (int) $order['id_transaksi'] ?>">
        Bayar / Lihat Pembayaran
    </a>
<?php endif; ?>
            </section>
        <?php endforeach; ?>
    </main>
</body>
</html>
