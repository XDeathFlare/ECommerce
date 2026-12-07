# CL Collection

Website e-commerce pakaian untuk tugas proyek mata kuliah E-Commerce.

## Anggota Kelompok

| No. | Nama Lengkap | NIM |
| --- | --- | --- |
| 1 | Nada Sabila Nailatul Afifah | 2522105002 |
| 2 | Cahaya Putri Andriyati | 2522105081 |
| 3 | Estia Della Maretha | 2522105051 |
| 4 | Rizky Rafi | 2522105050 |
| 5 | Jihan Najla Kamila Musyafa | 2522105084 |

## Checkout dan ongkir otomatis

1. Untuk database baru, impor `database_cl_collection/toko_pakaian.sql`, lalu jalankan migrasi `001_tambah_favorit.sql` dan `002_tambah_berat_barang.sql` berurutan di database `toko_pakaian`. Jalankan migrasi yang belum terpasang saja untuk instalasi lama.
2. Aktifkan ekstensi PHP mysqli dan cURL. Salin `config_lokal.contoh.php` menjadi `config_lokal.php` dan isi Shipping Cost API key RajaOngkir/Komerce, ID asal pengiriman, serta kode kurir. Contoh kurirnya JNE. File konfigurasi aktif diabaikan Git.
3. Gunakan [pencarian tujuan RajaOngkir](https://rajaongkir.com/docs/shipping-cost/endpoint-rajaongkir-for-search-base/search-destination-rajaongkir) untuk mencari ID wilayah asal yang benar. Beranda menampilkan alamat toko di TangCity Mall, Tangerang. Pakai alamat tempat paket benar-benar dikirim.
4. Isi berat per potong dalam gram melalui Admin → Kelola Barang → Edit & Stok. Produk tanpa berat belum bisa checkout.
5. Login sebagai customer, tambahkan produk, buka keranjang, dan klik **Checkout**. Cari wilayah tujuan, pilih hasil pencarian, hitung ongkir, pilih layanan, lalu isi alamat penerima. Tarif berlaku 10 menit. Setelah **Buat Pesanan**, halaman menampilkan nomor invoice dan transaksi berstatus menunggu pembayaran.

Pesanan tersimpan di tabel `transaksi`, `detail_transaksi`, dan `pengiriman`. Riwayat customer bisa mengambil `transaksi` berdasarkan ID user. Data pembayaran dapat ditambahkan lewat tahap berikutnya.
