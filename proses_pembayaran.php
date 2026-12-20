<?php
require_once __DIR__ . '/sesi.php';
require_once __DIR__ . '/koneksi.php';

function gagal($pesan, $kode = 400) {
    http_response_code($kode);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($pesan);
}

if (empty($_SESSION['id_user'])) {
    header('Location: login.php');
    exit;
}

if (($_SESSION['role'] ?? '') !== 'customer') {
    gagal('Akses ditolak.', 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    gagal('Metode tidak diizinkan.', 405);
}

$csrf = $_POST['csrf'] ?? '';

if (
    !is_string($csrf) ||
    empty($_SESSION['csrf_pembayaran']) ||
    !hash_equals($_SESSION['csrf_pembayaran'], $csrf)
) {
    gagal('Sesi tidak valid.');
}

$idUser = (int) $_SESSION['id_user'];
$idTransaksi = filter_input(
    INPUT_POST, 'id_transaksi', FILTER_VALIDATE_INT
);
$idBank = filter_input(
    INPUT_POST, 'id_bank', FILTER_VALIDATE_INT
);

if (!$idTransaksi || !$idBank ||
    $idTransaksi < 1 || $idBank < 1) {
    gagal('Data pembayaran tidak valid.');
}

$file = $_FILES['bukti_bayar'] ?? null;

if (
    !$file ||
    $file['error'] !== UPLOAD_ERR_OK ||
    !is_uploaded_file($file['tmp_name'])
) {
    gagal('Upload bukti pembayaran gagal.');
}

if (filesize($file['tmp_name']) > 2 * 1024 * 1024) {
    gagal('Ukuran file maksimal 2 MB.');
}

$gambar = @getimagesize($file['tmp_name']);

$format = [
    IMAGETYPE_JPEG => 'jpg',
    IMAGETYPE_PNG => 'png'
];

if (!$gambar || !isset($format[$gambar[2]])) {
    gagal('File harus berupa gambar JPG atau PNG.');
}

$ekstensi = $format[$gambar[2]];

$folder = dirname(__DIR__, 2) . '/cl_collection_bukti_bayar';

if (!is_dir($folder) && !mkdir($folder, 0700, true)) {
    gagal('Folder penyimpanan tidak tersedia.', 500);
}

$namaFile = bin2hex(random_bytes(20)) . '.' . $ekstensi;
$tujuan = $folder . '/' . $namaFile;
$fileTersimpan = false;

$koneksi->begin_transaction();

try {

    $stmt = $koneksi->prepare(
        "SELECT t.total_bayar, t.status_pesanan
         FROM transaksi t
         JOIN user u ON t.id_user = u.id_user
         WHERE t.id_transaksi = ?
         AND t.id_user = ?
         AND u.role = 'customer'
         FOR UPDATE"
    );

    $stmt->bind_param('ii', $idTransaksi, $idUser);
    $stmt->execute();

    $pesanan = $stmt->get_result()->fetch_assoc();

    if (
        !$pesanan ||
        $pesanan['status_pesanan'] !== 'menunggu_pembayaran'
    ) {
        throw new DomainException('Pesanan tidak dapat dibayar.');
    }

    $stmt = $koneksi->prepare(
        "SELECT id_bank FROM bank WHERE id_bank = ?"
    );

    $stmt->bind_param('i', $idBank);
    $stmt->execute();

    if (!$stmt->get_result()->fetch_assoc()) {
        throw new DomainException('Bank tidak ditemukan.');
    }

    // Cegah pembayaran manual pada pesanan Midtrans
    $stmtMidtrans = $koneksi->prepare(
        "SELECT id_transaksi
        FROM pembayaran_midtrans
        WHERE id_transaksi = ?
        LIMIT 1 FOR UPDATE"
    );

    $stmtMidtrans->bind_param('i', $idTransaksi);
    $stmtMidtrans->execute();

    if ($stmtMidtrans->get_result()->fetch_assoc()) {
    $stmtMidtrans->close();
    $koneksi->rollback();

    header('Location: bayar_midtrans.php?id=' . $idTransaksi, true, 303);
    exit;
    }

    $stmtMidtrans->close();
    $stmt = $koneksi->prepare(
        "SELECT id_pembayaran, status_pembayaran
         FROM pembayaran
         WHERE id_transaksi = ?
         ORDER BY id_pembayaran DESC
         LIMIT 1
         FOR UPDATE"
    );

    $stmt->bind_param('i', $idTransaksi);
    $stmt->execute();

    $pembayaran = $stmt->get_result()->fetch_assoc();

    if (
        $pembayaran &&
        !in_array(
            $pembayaran['status_pembayaran'],
            ['menunggu', 'ditolak'],
            true
        )
    ) {
        throw new DomainException(
            'Pembayaran sudah dikirim atau diterima.'
        );
    }

    if (!move_uploaded_file($file['tmp_name'], $tujuan)) {
        throw new RuntimeException('File gagal disimpan.');
    }

    $fileTersimpan = true;
    $jumlahBayar = (float) $pesanan['total_bayar'];

    if ($pembayaran) {

        $idPembayaran = (int) $pembayaran['id_pembayaran'];

        $stmt = $koneksi->prepare(
            "UPDATE pembayaran
             SET id_bank = ?,
                 jumlah_bayar = ?,
                 tanggal_bayar = NOW(),
                 bukti_bayar = ?,
                 status_pembayaran = 'menunggu_verifikasi'
             WHERE id_pembayaran = ?"
        );

        $stmt->bind_param(
            'idsi',
            $idBank,
            $jumlahBayar,
            $namaFile,
            $idPembayaran
        );

    } else {

        $stmt = $koneksi->prepare(
            "INSERT INTO pembayaran
             (id_transaksi, id_bank, jumlah_bayar,
              tanggal_bayar, bukti_bayar, status_pembayaran)
             VALUES (?, ?, ?, NOW(), ?, 'menunggu_verifikasi')"
        );

        $stmt->bind_param(
            'iids',
            $idTransaksi,
            $idBank,
            $jumlahBayar,
            $namaFile
        );
    }

    $stmt->execute();
    $koneksi->commit();

} catch (Throwable $e) {

    $koneksi->rollback();

    if ($fileTersimpan && is_file($tujuan)) {
        unlink($tujuan);
    }

    if ($e instanceof DomainException) {
        gagal($e->getMessage());
    }

    error_log($e->getMessage());
    gagal('Pembayaran gagal diproses. Silakan coba lagi.', 500);
}

header(
    'Location: pembayaran.php?id=' . $idTransaksi,
    true,
    303
);
exit;