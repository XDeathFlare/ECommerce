<?php
require_once __DIR__ . '/sesi.php';
require_once __DIR__ . '/koneksi.php';

header('Cache-Control: no-store');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (empty($_SESSION['id_user'])) {
    header('Location: login_admin.php');
    exit;
}

$idUser = (int) $_SESSION['id_user'];

$stmt = $koneksi->prepare(
    "SELECT role FROM `user` WHERE id_user = ?"
);
$stmt->bind_param('i', $idUser);
$stmt->execute();
$akun = $stmt->get_result()->fetch_assoc();

if (!$akun || $akun['role'] !== 'admin') {
    http_response_code(403);
    exit('Akses ditolak.');
}

function hFoto($nilai) {
    return htmlspecialchars((string) $nilai, ENT_QUOTES, 'UTF-8');
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id || $id < 1) {
    exit('Barang tidak valid.');
}

$stmt = $koneksi->prepare(
    "SELECT nama_barang FROM barang WHERE id_barang = ?"
);
$stmt->bind_param('i', $id);
$stmt->execute();
$barang = $stmt->get_result()->fetch_assoc();

if (!$barang) {
    exit('Barang tidak ditemukan.');
}

if (empty($_SESSION['csrf_foto'])) {
    $_SESSION['csrf_foto'] = bin2hex(random_bytes(32));
}

$pesan = $_SESSION['pesan_foto'] ?? '';
unset($_SESSION['pesan_foto']);

$error = '';

function daftarFoto($koneksi, $id) {
    $stmt = $koneksi->prepare(
        "SELECT id_gambar, url_gambar, urutan
         FROM gambar_barang
         WHERE id_barang = ?
         ORDER BY urutan, id_gambar"
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();

    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function aturUrutan($koneksi, $id, $daftar) {
    $stmt = $koneksi->prepare(
        "UPDATE gambar_barang SET urutan = ?
         WHERE id_gambar = ? AND id_barang = ?"
    );

    foreach ($daftar as $i => $gambar) {
        $urutan = $i + 1;
        $idGambar = (int) $gambar['id_gambar'];
        $stmt->bind_param('iii', $urutan, $idGambar, $id);
        $stmt->execute();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fileBaru = [];
    $transaksi = false;

    try {
        $csrf = $_POST['csrf'] ?? '';

        if (!is_string($csrf) ||
            !hash_equals($_SESSION['csrf_foto'], $csrf)) {
            throw new DomainException(
                'Sesi tidak valid atau ukuran upload terlalu besar.'
            );
        }

        $aksi = $_POST['aksi'] ?? '';

        $koneksi->begin_transaction();
        $transaksi = true;

        $stmt = $koneksi->prepare(
            "SELECT id_barang FROM barang
             WHERE id_barang = ? FOR UPDATE"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();

        if (!$stmt->get_result()->fetch_assoc()) {
            throw new DomainException('Barang tidak ditemukan.');
        }

        $daftar = daftarFoto($koneksi, $id);

        if ($aksi === 'upload') {
            $foto = $_FILES['foto'] ?? [];

            if (!is_array($foto['tmp_name'] ?? null)) {
                throw new DomainException('Pilih foto produk.');
            }

            $jumlah = count($foto['tmp_name']);

            if ($jumlah < 1 || count($daftar) + $jumlah > 5) {
                throw new DomainException(
                    'Maksimal 5 foto untuk setiap produk.'
                );
            }

            $folder = __DIR__ . '/assets/images/produk';

            if (!is_dir($folder) &&
                !mkdir($folder, 0755, true) &&
                !is_dir($folder)) {
                throw new RuntimeException('Folder gagal dibuat.');
            }

            $format = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp'
            ];

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $urutan = $daftar
                ? max(array_column($daftar, 'urutan'))
                : 0;

            $totalUkuran = 0;

            $stmt = $koneksi->prepare(
                "INSERT INTO gambar_barang
                 (id_barang, url_gambar, urutan)
                 VALUES (?, ?, ?)"
            );

            foreach ($foto['tmp_name'] as $i => $tmp) {
                if (($foto['error'][$i] ?? null) !== UPLOAD_ERR_OK ||
                    !is_string($tmp) ||
                    !is_uploaded_file($tmp)) {
                    throw new DomainException('Ada foto yang tidak valid.');
                }

                $ukuran = filesize($tmp);

                if ($ukuran === false || $ukuran > 3 * 1024 * 1024) {
                    throw new DomainException(
                        'Maksimal 3 MB untuk setiap foto.'
                    );
                }

                $totalUkuran += $ukuran;

                if ($totalUkuran > 15 * 1024 * 1024) {
                    throw new DomainException(
                        'Total upload maksimal 15 MB. Upload secara bertahap.'
                    );
                }

                $mime = $finfo->file($tmp);
                $info = @getimagesize($tmp);

                if (!isset($format[$mime]) ||
                    !$info ||
                    $info['mime'] !== $mime ||
                    $info[0] > 4000 ||
                    $info[1] > 4000) {
                    throw new DomainException(
                        'Gunakan foto JPG, PNG, atau WEBP yang valid.'
                    );
                }

                $namaFile = bin2hex(random_bytes(16))
                    . '.' . $format[$mime];

                $path = 'assets/images/produk/' . $namaFile;
                $tujuan = __DIR__ . '/' . $path;

                if (!move_uploaded_file($tmp, $tujuan)) {
                    throw new RuntimeException('Foto gagal disimpan.');
                }

                $fileBaru[] = $tujuan;
                $urutan++;

                $stmt->bind_param('isi', $id, $path, $urutan);
                $stmt->execute();
            }

            $pesanBaru = 'Foto berhasil diunggah.';

        } elseif ($aksi === 'utama' || $aksi === 'hapus') {
            $idGambar = filter_input(
                INPUT_POST,
                'id_gambar',
                FILTER_VALIDATE_INT
            );

            $pilihan = null;
            $sisa = [];

            foreach ($daftar as $gambar) {
                if ((int) $gambar['id_gambar'] === $idGambar) {
                    $pilihan = $gambar;
                } else {
                    $sisa[] = $gambar;
                }
            }

            if (!$pilihan) {
                throw new DomainException('Foto tidak ditemukan.');
            }

            if ($aksi === 'utama') {
                array_unshift($sisa, $pilihan);
                $pesanBaru = 'Foto utama berhasil diubah.';
            } else {
                $stmt = $koneksi->prepare(
                    "DELETE FROM gambar_barang
                     WHERE id_gambar = ? AND id_barang = ?"
                );
                $stmt->bind_param('ii', $idGambar, $id);
                $stmt->execute();

                $pesanBaru = 'Foto berhasil dihapus dari produk.';
            }

            aturUrutan($koneksi, $id, $sisa);

        } else {
            throw new DomainException('Aksi tidak valid.');
        }

        $koneksi->commit();
        $transaksi = false;

        $_SESSION['pesan_foto'] = $pesanBaru;

        header(
            'Location: admin_foto_barang.php?id=' . $id,
            true,
            303
        );
        exit;

    } catch (Throwable $e) {
        if ($transaksi) {
            $koneksi->rollback();
        }

        foreach ($fileBaru as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $error = $e instanceof DomainException
            ? $e->getMessage()
            : 'Proses gagal. Silakan coba lagi.';

        error_log($e->getMessage());
    }
}

$daftar = daftarFoto($koneksi, $id);
$sisaSlot = max(0, 5 - count($daftar));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kelola Foto — CL Collection</title>

    <style>
        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 30px 20px;
            font-family: Arial, sans-serif;
            color: #292329;
            background:
                linear-gradient(#fff4f6dd, #fff4f6dd),
                url("assets/images/background_butik.png")
                center / cover fixed;
        }

        main {
            max-width: 1050px;
            margin: 20px auto;
            padding: 30px;
            border-radius: 18px;
            background: #fff;
            box-shadow: 0 8px 30px #57283c12;
        }

        h1 {
            color: #a8315b;
            font-family: Georgia, serif;
        }

        a { color: #a8315b; }

        .galeri {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
            gap: 18px;
            margin: 25px 0;
        }

        .kartu-foto {
            border: 1px solid #efd2dd;
            border-radius: 12px;
            overflow: hidden;
            background: #fff8fa;
        }

        .kartu-foto img {
            width: 100%;
            aspect-ratio: 1 / 1;
            object-fit: contain;
            display: block;
        }

        .aksi-foto {
            padding: 12px;
            display: grid;
            gap: 8px;
        }

        .label-utama {
            color: #a8315b;
            font-weight: bold;
            text-align: center;
        }

        button {
            border: none;
            border-radius: 8px;
            padding: 12px;
            background: #a8315b;
            color: white;
            cursor: pointer;
        }

        button:hover { background: #852447; }

        .hapus {
            background: #fde4e8;
            color: #9b2135;
        }

        .hapus:hover {
            background: #f5cbd3;
        }

        .upload {
            margin-top: 30px;
            padding: 24px;
            border: 2px dashed #d7a0b4;
            border-radius: 14px;
            background: #fff7fa;
        }

        input[type="file"] {
            width: 100%;
            margin: 15px 0;
            padding: 12px;
            border: 1px solid #e3bac9;
            border-radius: 8px;
            background: white;
        }

        .sukses { color: #226a38; }
        .error { color: #b42335; }

        @media (max-width: 600px) {
            main { padding: 18px; }
            .galeri {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
            .upload { padding: 15px; }
        }
    </style>
</head>
<body>
<main>
    <a href="admin_barang.php?id=<?= $id ?>">
        ← Kembali ke Edit Barang
    </a>

    <h1>Kelola Foto Produk</h1>
    <h2><?= hFoto($barang['nama_barang']) ?></h2>

    <p><?= count($daftar) ?> dari 5 foto</p>

    <?php if ($pesan): ?>
        <p class="sukses"><?= hFoto($pesan) ?></p>
    <?php endif; ?>

    <?php if ($error): ?>
        <p class="error"><?= hFoto($error) ?></p>
    <?php endif; ?>

    <?php if (!$daftar): ?>
        <p>Belum ada foto produk.</p>
    <?php endif; ?>

    <div class="galeri">
        <?php foreach ($daftar as $i => $gambar): ?>
            <div class="kartu-foto">
                <img src="<?= hFoto($gambar['url_gambar']) ?>"
                     alt="<?= hFoto($barang['nama_barang']) ?>">

                <form method="post" class="aksi-foto">
                    <input type="hidden" name="csrf"
                           value="<?= hFoto($_SESSION['csrf_foto']) ?>">

                    <input type="hidden" name="id_gambar"
                           value="<?= (int) $gambar['id_gambar'] ?>">

                    <?php if ($i === 0): ?>
                        <span class="label-utama">Foto Utama</span>
                    <?php else: ?>
                        <button name="aksi" value="utama">
                            Jadikan Utama
                        </button>
                    <?php endif; ?>

                    <button class="hapus" name="aksi" value="hapus"
                            onclick="return confirm('Hapus foto dari produk?')">
                        Hapus Foto
                    </button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($sisaSlot > 0): ?>
        <form method="post"
              enctype="multipart/form-data"
              class="upload">

            <input type="hidden" name="csrf"
                   value="<?= hFoto($_SESSION['csrf_foto']) ?>">

            <h3>Tambahkan Foto</h3>
            <p>Kamu dapat menambahkan <?= $sisaSlot ?> foto lagi.</p>

            <input type="file" name="foto[]"
                   accept="image/jpeg,image/png,image/webp"
                   multiple required>

            <p>JPG, PNG, WEBP. Maksimal 2 MB per foto.</p>
            <p>Total maksimal 7 MB dalam sekali upload.</p>

            <button name="aksi" value="upload">
                Upload Foto Produk
            </button>
        </form>
    <?php else: ?>
        <p>Jumlah foto sudah mencapai batas maksimal.</p>
    <?php endif; ?>
</main>
</body>
</html>