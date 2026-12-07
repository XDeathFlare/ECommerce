<?php

function isiCheckout(mysqli $db, int $idUser, bool $kunci = false): array
{
    $sql = 'SELECT k.id_keranjang, k.id_varian, k.jumlah, v.stok, v.warna,
                   b.nama_barang, b.harga_jual, b.berat_gram, b.aktif, u.nama_ukuran
            FROM keranjang_belanja k
            JOIN varian_barang v ON v.id_varian = k.id_varian
            JOIN barang b ON b.id_barang = v.id_barang
            JOIN ukuran_barang u ON u.id_ukuran = v.id_ukuran
            WHERE k.id_user = ?
            ORDER BY k.id_varian';
    $stmt = $db->prepare($sql . ($kunci ? ' FOR UPDATE' : ''));
    $stmt->bind_param('i', $idUser);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function ringkasanCheckout(array $items): array
{
    if (!$items) {
        throw new DomainException('Keranjang kamu kosong.');
    }

    $subtotal = 0;
    $berat = 0;
    $isi = [];
    foreach ($items as $item) {
        $jumlah = (int) $item['jumlah'];
        if (!$item['aktif'] || $jumlah < 1 || $jumlah > (int) $item['stok']) {
            throw new DomainException('Ada produk yang tidak tersedia. Sesuaikan isi keranjang dulu.');
        }
        if ((int) $item['berat_gram'] < 1) {
            throw new DomainException('Berat produk ' . $item['nama_barang'] . ' belum diisi admin.');
        }
        $harga = (float) $item['harga_jual'];
        $subtotal += $harga * $jumlah;
        $berat += (int) $item['berat_gram'] * $jumlah;
        $isi[] = [(int) $item['id_varian'], $jumlah, $harga, (int) $item['berat_gram']];
    }

    return ['subtotal' => $subtotal, 'berat' => $berat, 'isi' => $isi];
}

function simpanPesanan(
    mysqli $db,
    int $idUser,
    array $ringkasan,
    array $layanan,
    array $tujuan,
    string $nama,
    string $telepon,
    string $alamat
): string {
    $db->begin_transaction();
    try {
        $items = isiCheckout($db, $idUser, true);
        if (ringkasanCheckout($items) !== $ringkasan) {
            throw new DomainException('Isi keranjang berubah. Hitung ulang ongkir sebelum memesan.');
        }

        $invoice = 'CL-' . strtoupper(bin2hex(random_bytes(12)));
        $subtotal = $ringkasan['subtotal'];
        $ongkir = $layanan['biaya'];
        $total = $subtotal + $ongkir;
        $stmt = $db->prepare(
            'INSERT INTO transaksi (id_user, no_invoice, subtotal, ongkir, total_bayar)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->bind_param('isddd', $idUser, $invoice, $subtotal, $ongkir, $total);
        $stmt->execute();
        $idTransaksi = $db->insert_id;

        $alamatLengkap = $alamat . "\n" . $tujuan['label'];
        $stmt = $db->prepare(
            'INSERT INTO pengiriman (id_transaksi, nama_penerima, no_telp, alamat, kode_pos, kurir, layanan)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->bind_param(
            'issssss',
            $idTransaksi,
            $nama,
            $telepon,
            $alamatLengkap,
            $tujuan['kode_pos'],
            $layanan['kurir'],
            $layanan['layanan']
        );
        $stmt->execute();

        $detail = $db->prepare(
            'INSERT INTO detail_transaksi
                (id_transaksi, id_varian, nama_barang_saat_beli, varian_saat_beli, harga_jual, qty)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stok = $db->prepare('UPDATE varian_barang SET stok = stok - ? WHERE id_varian = ? AND stok >= ?');
        $hapus = $db->prepare('DELETE FROM keranjang_belanja WHERE id_keranjang = ? AND id_user = ?');
        foreach ($items as $item) {
            $idVarian = (int) $item['id_varian'];
            $jumlah = (int) $item['jumlah'];
            $harga = (float) $item['harga_jual'];
            $varian = $item['nama_ukuran'] . ' / ' . $item['warna'];
            $detail->bind_param('iissdi', $idTransaksi, $idVarian, $item['nama_barang'], $varian, $harga, $jumlah);
            $detail->execute();

            $stok->bind_param('iii', $jumlah, $idVarian, $jumlah);
            $stok->execute();
            if ($stok->affected_rows !== 1) {
                throw new DomainException('Stok berubah. Periksa keranjang kamu.');
            }

            $hapus->bind_param('ii', $item['id_keranjang'], $idUser);
            $hapus->execute();
        }

        $db->commit();
        return $invoice;
    } catch (Throwable $error) {
        $db->rollback();
        throw $error;
    }
}
