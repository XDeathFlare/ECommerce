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

header('Cache-Control: no-store');
if (empty($_SESSION['csrf_batal'])) {
    $_SESSION['csrf_batal'] = bin2hex(random_bytes(32));
}
if (empty($_SESSION['csrf_kirim'])) {
    $_SESSION['csrf_kirim'] = bin2hex(random_bytes(32));
}

function aman($nilai) {
    return htmlspecialchars((string) $nilai, ENT_QUOTES, 'UTF-8');
}

function rupiah($nilai) {
    return 'Rp ' . number_format($nilai, 0, ',', '.');
}

$labelStatus = [
    'menunggu_pembayaran' => 'Menunggu Pembayaran',
    'diproses' => 'Diproses',
    'dikirim' => 'Dikirim',
    'selesai' => 'Selesai',
    'dibatalkan' => 'Dibatalkan'
];

$pesanan = $koneksi->query(
    "SELECT t.*, u.nama_user,
            g.nama_penerima, g.no_telp, g.alamat,
            g.kode_pos, g.kurir, g.layanan,
            g.no_resi, g.status_pengiriman,
            m.status_midtrans, m.paid_at,
            p.status_pembayaran AS status_manual
     FROM transaksi t
     JOIN user u ON t.id_user = u.id_user
     LEFT JOIN pengiriman g
        ON g.id_transaksi = t.id_transaksi
     LEFT JOIN pembayaran_midtrans m
        ON m.id_transaksi = t.id_transaksi
     LEFT JOIN pembayaran p
        ON p.id_pembayaran = (
            SELECT MAX(p2.id_pembayaran)
            FROM pembayaran p2
            WHERE p2.id_transaksi = t.id_transaksi
        )
     ORDER BY t.id_transaksi DESC"
);

$detail = [];

$hasilDetail = $koneksi->query(
    "SELECT id_transaksi, nama_barang_saat_beli,
            varian_saat_beli, harga_jual, qty
     FROM detail_transaksi"
);

while ($item = $hasilDetail->fetch_assoc()) {
    $detail[$item['id_transaksi']][] = $item;
}
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">
    <title>Kelola Pesanan - CL Collection</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: #fff5f8;
            color: #191519;
            font-family: Arial, sans-serif;
        }

        header {
            background: #191519;
            color: white;
            padding: 22px 6%;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        header a {
            color: white;
            text-decoration: none;
        }

        main {
            max-width: 1100px;
            margin: 35px auto;
            padding: 0 20px;
        }

        h1 {
            color: #a8315b;
        }

        .kartu {
            background: white;
            border: 1px solid #efcbd8;
            border-radius: 16px;
            padding: 24px;
            margin: 20px 0;
        }

        .kepala {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 10px;
        }

        .invoice {
            overflow-wrap: anywhere;
        }

        .status {
            padding: 8px 14px;
            border-radius: 20px;
            background: #fce5ef;
            color: #852447;
            font-size: 14px;
        }

        .diproses {
            background: #fff0d1;
            color: #805500;
        }

        .dikirim {
            background: #e3edff;
            color: #245ab0;
        }

        .selesai {
            background: #dcf5e4;
            color: #226a38;
        }

        .dibatalkan {
            background: #ffe2e2;
            color: #a12626;
        }

        .informasi {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 18px;
            margin-top: 20px;
        }

        .kotak {
            background: #fff7fa;
            border-radius: 12px;
            padding: 18px;
            overflow-wrap: anywhere;
        }

        .kotak h3 {
            margin-top: 0;
            color: #a8315b;
        }

        p, li {
            line-height: 1.6;
        }

        .total {
            font-size: 20px;
            font-weight: bold;
        }

        .tombol {
            display: inline-block;
            padding: 10px 16px;
            border-radius: 10px;
            background: #a8315b;
            color: white;
            text-decoration: none;
        }
    </style>
</head>

<body>

<header>
    <strong>CL COLLECTION — ADMIN</strong>
    <a href="admin.php">Kembali ke Dashboard</a>
</header>

<main>

    <h1>Kelola Pesanan</h1>
    <?php if (!empty($_SESSION['pesan_admin'])): ?>
    <div class="kartu">
        <?= aman($_SESSION['pesan_admin']) ?>
    </div>
    <?php unset($_SESSION['pesan_admin']); ?>
<?php endif; ?>

    <p>Total pesanan: <?= $pesanan->num_rows ?></p>

    <?php if ($pesanan->num_rows === 0): ?>
        <div class="kartu">
            Belum ada pesanan pelanggan.
        </div>
    <?php endif; ?>

    <?php while ($order = $pesanan->fetch_assoc()): ?>

        <?php
        $status = $order['status_pesanan'];
        $id = (int) $order['id_transaksi'];
        ?>

        <section class="kartu">

            <div class="kepala">
                <strong class="invoice">
                    <?= aman($order['no_invoice']) ?>
                </strong>

                <span class="status <?= aman($status) ?>">
                    <?= aman($labelStatus[$status] ?? $status) ?>
                </span>
            </div>

            <p>
                <?= aman($order['tgl_transaksi']) ?>
            </p>

            <div class="informasi">

                <div class="kotak">
                    <h3>Pelanggan</h3>

                    <p>
                        Nama: <?= aman($order['nama_user']) ?>
                    </p>

                    <p>
                        Penerima: <?= aman($order['nama_penerima'] ?? '-') ?>
                    </p>

                    <p>
                        No. HP: <?= aman($order['no_telp'] ?? '-') ?>
                    </p>
                </div>

                <div class="kotak">
                    <h3>Pembayaran</h3>

                    <p>
                        Subtotal: <?= rupiah($order['subtotal']) ?>
                    </p>

                    <p>
                        Ongkir: <?= rupiah($order['ongkir']) ?>
                    </p>

                    <p class="total">
                        <?= rupiah($order['total_bayar']) ?>
                    </p>

                    <?php if ($order['status_midtrans'] !== null): ?>

                        <p>Metode: Midtrans</p>

                        <p>
                            Status:
                            <?= $order['paid_at']
                                ? 'Lunas (Sandbox)'
                                : aman($order['status_midtrans']) ?>
                        </p>

                    <?php elseif ($order['status_manual'] !== null): ?>

                        <p>Metode: Transfer Manual</p>

                        <p>
                            Status:
                            <?= aman(str_replace('_', ' ', $order['status_manual'])) ?>
                        </p>

                        <?php if ($order['status_manual'] === 'menunggu_verifikasi'): ?>
                            <a class="tombol" href="admin_pembayaran.php">
                                Verifikasi Pembayaran
                            </a>
                        <?php endif; ?>

                    <?php else: ?>

                        <p>Belum dibayar</p>

                    <?php endif; ?>
                </div>

                <div class="kotak">
                    <h3>Pengiriman</h3>

                    <p>
                        <?= aman($order['alamat'] ?? '-') ?>
                    </p>

                    <p>
                        Kode pos: <?= aman($order['kode_pos'] ?? '-') ?>
                    </p>

                    <p>
                        Kurir:
                        <?= aman($order['kurir'] ?? '-') ?>
                        <?= aman($order['layanan'] ?? '') ?>
                    </p>

                    <p>
                        Resi: <?= aman($order['no_resi'] ?? '-') ?>
                    </p>
                </div>

            </div>

            <h3>Barang yang Dipesan</h3>

            <ul>
                <?php foreach ($detail[$id] ?? [] as $item): ?>
                    <li>
                        <?= (int) $item['qty'] ?> ×
                        <?= aman($item['nama_barang_saat_beli']) ?>
                        (<?= aman($item['varian_saat_beli']) ?>)
                        — <?= rupiah($item['harga_jual']) ?>/pcs
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (
    $status === 'diproses' &&
    $order['status_pengiriman'] === 'belum_dikirim'
): ?>

    <div class="kotak">
        <h3>Proses Pengiriman</h3>

        <form action="admin_kirim_pesanan.php"
              method="post"
              onsubmit="return confirm('Konfirmasi pengiriman pesanan?');">

            <input type="hidden"
                   name="id_transaksi"
                   value="<?= $id ?>">

            <input type="hidden"
                   name="csrf_kirim"
                   value="<?= aman($_SESSION['csrf_kirim']) ?>">

            <p>
                <label for="resi-<?= $id ?>">
                    Nomor Resi Pengiriman
                </label>
            </p>

            <input type="text"
                   name="no_resi"
                   id="resi-<?= $id ?>"
                   placeholder="Masukkan nomor resi"
                   minlength="5"
                   maxlength="100"
                   required
                   style="padding:12px;
                          border:1px solid #ddd;
                          border-radius:8px;
                          width:100%;">

            <p>
                <button type="submit"
                        style="background:#a8315b;
                               color:white;
                               border:0;
                               padding:12px 18px;
                               border-radius:10px;
                               cursor:pointer;">
                    Kirim Pesanan
                </button>
            </p>

        </form>
    </div>

<?php endif; ?>
<?php if ($status === 'menunggu_pembayaran'): ?>

    <form action="admin_batalkan_pesanan.php"
          method="post"
          onsubmit="return confirm('Yakin membatalkan pesanan ini?');">

        <input type="hidden"
               name="id_transaksi"
               value="<?= $id ?>">

        <input type="hidden"
               name="csrf_batal"
               value="<?= aman($_SESSION['csrf_batal']) ?>">

        <p>
            <label>
                <input type="checkbox"
                       name="konfirmasi"
                       value="1"
                       required>
                Saya memastikan pembayaran belum diterima.
            </label>
        </p>

        <button type="submit"
                style="background:#b52d45;
                       color:white;
                       border:0;
                       padding:12px 18px;
                       border-radius:10px;
                       cursor:pointer;">
            Batalkan Pesanan
        </button>

    </form>

<?php endif; ?>
        </section>

    <?php endwhile; ?>

</main>

</body>
</html>