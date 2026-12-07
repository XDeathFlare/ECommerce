<?php
require_once __DIR__ . '/sesi.php';

if (empty($_SESSION['id_user'])) {
    header('Location: login.php');
    exit;
}

require __DIR__ . '/koneksi.php';
require __DIR__ . '/checkout_pesanan.php';
require __DIR__ . '/ongkir.php';

header('Cache-Control: no-store');

$idUser = (int) $_SESSION['id_user'];
$stmt = $koneksi->prepare("SELECT id_user FROM user WHERE id_user = ? AND role = 'customer'");
$stmt->bind_param('i', $idUser);
$stmt->execute();
if (!$stmt->get_result()->fetch_assoc()) {
    http_response_code(403);
    exit('Checkout hanya tersedia untuk akun customer.');
}

function hCheckout($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function rupiahCheckout(float $value): string
{
    return 'Rp' . number_format($value, 0, ',', '.');
}

function inputCheckout(string $name): string
{
    return is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
}

$csrf = $_SESSION['csrf_checkout'] ??= bin2hex(random_bytes(32));
if (($_SESSION['checkout']['id_user'] ?? null) !== $idUser) {
    $_SESSION['checkout'] = ['id_user' => $idUser];
}
$state = &$_SESSION['checkout'];

$config = is_file(__DIR__ . '/config_lokal.php') ? require __DIR__ . '/config_lokal.php' : [];
$key = trim((string) ($config['rajaongkir_key'] ?? ''));
$asal = (int) ($config['rajaongkir_origin'] ?? 0);
$kurir = (string) ($config['rajaongkir_courier'] ?? 'jne');

$error = '';
$ringkasan = null;
$invoice = '';
$nama = $telepon = $alamat = '';
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($csrf, inputCheckout('csrf'))) {
        http_response_code(400);
        throw new DomainException('Sesi checkout tidak valid. Muat ulang halaman.');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['berhasil'], $state['invoice'])) {
        $invoice = $state['invoice'];
    } else {
        $items = isiCheckout($koneksi, $idUser);
        $ringkasan = ringkasanCheckout($items);

        if (isset($state['tarif']) && (
            $state['tarif']['ringkasan'] !== $ringkasan
            || $state['tarif']['asal'] !== $asal
            || $state['tarif']['kurir'] !== $kurir
            || $state['tarif']['kedaluwarsa'] <= time()
        )) {
            unset($state['tarif']);
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        switch (inputCheckout('aksi')) {
            case 'cari':
                unset($state['tujuan'], $state['tarif']);
                $kata = inputCheckout('kata');
                if (strlen($kata) < 3 || strlen($kata) > 100) {
                    throw new DomainException('Masukkan nama wilayah atau kode pos tujuan.');
                }
                $state['kata'] = $kata;
                $hasil = rajaOngkir($key, 'destination/domestic-destination', [
                    'search' => $kata,
                    'limit' => 30,
                    'offset' => 0,
                ]);
                foreach ($hasil as $lokasi) {
                    if ((int) ($lokasi['id'] ?? 0) > 0
                        && !empty($lokasi['label'])
                        && preg_match('/^[0-9]{5}$/', (string) ($lokasi['zip_code'] ?? ''))
                    ) {
                        $state['tujuan'][(int) $lokasi['id']] = [
                            'label' => (string) $lokasi['label'],
                            'kode_pos' => (string) $lokasi['zip_code'],
                        ];
                    }
                }
                if (empty($state['tujuan'])) {
                    throw new DomainException('Tujuan tidak ditemukan. Coba cari dengan kode pos atau kelurahan.');
                }
                break;

            case 'ongkir':
                unset($state['tarif']);
                $idTujuan = (int) inputCheckout('tujuan');
                $tujuan = $state['tujuan'][$idTujuan] ?? null;
                if (!$tujuan || $asal < 1) {
                    throw new DomainException('Pilih tujuan yang valid. Asal pengiriman juga harus diatur oleh toko.');
                }
                $hasil = rajaOngkir($key, 'calculate/domestic-cost', [
                    'origin' => $asal,
                    'destination' => $idTujuan,
                    'weight' => $ringkasan['berat'],
                    'courier' => $kurir,
                ], true);
                $tarif = [];
                foreach ($hasil as $opsi) {
                    $biaya = filter_var($opsi['cost'] ?? null, FILTER_VALIDATE_INT);
                    if ($biaya !== false && $biaya > 0 && !empty($opsi['code']) && !empty($opsi['service'])) {
                        $tarif[] = [
                            'biaya' => $biaya,
                            'kurir' => (string) $opsi['code'],
                            'layanan' => (string) $opsi['service'],
                            'estimasi' => (string) ($opsi['etd'] ?? ''),
                        ];
                    }
                }
                if (!$tarif) {
                    throw new DomainException('Kurir belum menyediakan tarif untuk tujuan itu.');
                }
                $state['tarif'] = [
                    'token' => bin2hex(random_bytes(16)),
                    'kedaluwarsa' => time() + 600,
                    'id_tujuan' => $idTujuan,
                    'tujuan' => $tujuan,
                    'ringkasan' => $ringkasan,
                    'asal' => $asal,
                    'kurir' => $kurir,
                    'opsi' => $tarif,
                ];
                break;

            case 'pesan':
                $tarif = $state['tarif'] ?? null;
                $indeks = inputCheckout('layanan');
                $opsi = $tarif['opsi'][$indeks] ?? null;
                $nama = inputCheckout('nama');
                $telepon = inputCheckout('telepon');
                $alamat = inputCheckout('alamat');
                if (!$tarif || !hash_equals($tarif['token'], inputCheckout('token')) || !$opsi) {
                    throw new DomainException('Hitung ulang ongkir dan pilih layanan sebelum memesan.');
                }
                if ($nama === '' || strlen($nama) > 100 || $alamat === '' || strlen($alamat) > 500
                    || !preg_match('/^\+?[0-9][0-9 -]{6,18}[0-9]$/', $telepon)
                ) {
                    throw new DomainException('Periksa nama penerima, nomor telepon, dan alamat lengkap.');
                }
                $state['invoice'] = simpanPesanan(
                    $koneksi, $idUser, $tarif['ringkasan'], $opsi, $tarif['tujuan'], $nama, $telepon, $alamat
                );
                unset($state['tarif'], $state['tujuan'], $state['kata']);
                header('Location: checkout.php?berhasil=1', true, 303);
                exit;

            default:
                http_response_code(400);
                throw new DomainException('Aksi checkout tidak valid.');
        }
    }
} catch (DomainException $e) {
    $error = $e->getMessage();
} catch (Throwable $e) {
    error_log($e->getMessage());
    $error = 'Checkout belum dapat diproses. Coba lagi atau hubungi toko.';
}

$tarif = $state['tarif'] ?? null;
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Checkout — CL Collection</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .checkout { max-width: 760px; padding-block: 32px 64px; }
        .checkout section { margin-block: 20px; padding: 20px; border: 1px solid #efd2dd; border-radius: 14px; background: #fff; }
        .checkout form, .checkout label { display: grid; gap: 8px; }
        .checkout form { margin-top: 14px; }
        .checkout input, .checkout select, .checkout textarea { width: 100%; padding: 10px; font: inherit; border: 1px solid #a58a96; border-radius: 6px; }
        .checkout button { justify-self: start; border: 0; padding: 10px 16px; border-radius: 6px; color: white; background: #86274c; font: inherit; cursor: pointer; }
        .checkout a { text-decoration: underline; }
        .checkout ul { margin-left: 20px; }
        .checkout-error { color: #9b2135; margin-top: 12px; }
    </style>
</head>
<body>
<main class="container checkout">
    <p><a href="keranjang.php">Kembali ke keranjang</a></p>
    <h1>Checkout</h1>
    <?php if ($error !== ''): ?>
        <p class="checkout-error" role="alert"><?= hCheckout($error) ?></p>
    <?php endif; ?>

    <?php if ($invoice !== ''): ?>
        <section>
            <h2>Pesanan berhasil dibuat</h2>
            <p>Nomor invoice <strong><?= hCheckout($invoice) ?></strong></p>
            <p>Status pesanan <strong>Menunggu pembayaran</strong></p>
            <a href="katalog.php">Kembali ke katalog</a>
        </section>
    <?php elseif ($ringkasan !== null): ?>
        <section>
            <h2>Ringkasan belanja</h2>
            <ul>
                <?php foreach ($items as $item): ?>
                    <li><?= (int) $item['jumlah'] ?> × <?= hCheckout($item['nama_barang']) ?>
                        (<?= hCheckout($item['nama_ukuran'] . ' / ' . $item['warna']) ?>)</li>
                <?php endforeach; ?>
            </ul>
            <p>Subtotal <strong><?= rupiahCheckout($ringkasan['subtotal']) ?></strong></p>
            <p>Berat total <?= (int) $ringkasan['berat'] ?> g</p>
        </section>

        <section>
            <h2>Tujuan pengiriman</h2>
            <?php if ($key === '' || $asal < 1 || !function_exists('curl_init')): ?>
                <p>Cek ongkir belum dikonfigurasi oleh toko.</p>
            <?php else: ?>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= hCheckout($csrf) ?>">
                    <label>Kelurahan, kecamatan, atau kode pos
                        <input name="kata" required minlength="3" maxlength="100" value="<?= hCheckout($state['kata'] ?? '') ?>">
                    </label>
                    <button name="aksi" value="cari">Cari tujuan</button>
                </form>

                <?php if (!empty($state['tujuan'])): ?>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= hCheckout($csrf) ?>">
                        <label>Pilih wilayah
                            <select name="tujuan" required>
                                <option value="">Pilih tujuan</option>
                                <?php foreach ($state['tujuan'] as $id => $lokasi): ?>
                                    <option value="<?= (int) $id ?>" <?= ($tarif['id_tujuan'] ?? null) === $id ? 'selected' : '' ?>>
                                        <?= hCheckout($lokasi['label']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button name="aksi" value="ongkir">Hitung ongkir</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <?php if ($tarif): ?>
            <section>
                <h2>Alamat dan layanan pengiriman</h2>
                <p><?= hCheckout($tarif['tujuan']['label']) ?></p>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= hCheckout($csrf) ?>">
                    <input type="hidden" name="token" value="<?= hCheckout($tarif['token']) ?>">
                    <label>Nama penerima
                        <input name="nama" required maxlength="100" value="<?= hCheckout($nama) ?>">
                    </label>
                    <label>Nomor telepon
                        <input name="telepon" type="tel" required maxlength="20" value="<?= hCheckout($telepon) ?>">
                    </label>
                    <label>Alamat lengkap
                        <textarea name="alamat" required maxlength="500" rows="3"><?= hCheckout($alamat) ?></textarea>
                    </label>
                    <label>Layanan kurir
                        <select name="layanan" required>
                            <option value="">Pilih layanan</option>
                            <?php foreach ($tarif['opsi'] as $i => $opsi): ?>
                                <option value="<?= $i ?>" <?= inputCheckout('layanan') === (string) $i ? 'selected' : '' ?>>
                                    <?= hCheckout(strtoupper($opsi['kurir']) . ' ' . $opsi['layanan']) ?>
                                    · Ongkir <?= rupiahCheckout($opsi['biaya']) ?>
                                    · Total <?= rupiahCheckout($ringkasan['subtotal'] + $opsi['biaya']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button name="aksi" value="pesan">Buat Pesanan</button>
                </form>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</main>
</body>
</html>
