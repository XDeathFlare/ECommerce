CREATE TABLE IF NOT EXISTS pembayaran_midtrans (
    id_pembayaran_midtrans INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_transaksi INT UNSIGNED NOT NULL,
    order_id VARCHAR(50) NOT NULL,
    gross_amount BIGINT UNSIGNED NOT NULL,
    snap_token VARCHAR(255) DEFAULT NULL,
    redirect_url VARCHAR(2048) DEFAULT NULL,
    transaction_id VARCHAR(100) DEFAULT NULL,
    payment_type VARCHAR(50) DEFAULT NULL,
    status_midtrans VARCHAR(30) NOT NULL DEFAULT 'created',
    paid_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY unik_order_midtrans (order_id),
    UNIQUE KEY unik_transaksi_midtrans (id_transaksi),

    FOREIGN KEY (id_transaksi)
        REFERENCES transaksi(id_transaksi)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;