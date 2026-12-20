<?php

function midtransRequest(string $url, ?array $payload = null): array
{
    $config = require __DIR__ . '/config_lokal.php';
    $serverKey = trim($config['midtrans_server_key'] ?? '');

    if ($serverKey === '') {
        throw new RuntimeException('Server Key Midtrans belum diisi.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('Ekstensi cURL belum aktif.');
    }

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => $serverKey . ':',
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json'
        ]
    ]);

    if ($payload !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt(
            $curl,
            CURLOPT_POSTFIELDS,
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    $response = curl_exec($curl);
    $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if ($response === false) {
        error_log('Midtrans cURL: ' . curl_error($curl));
        curl_close($curl);

        throw new RuntimeException('Gagal terhubung ke Midtrans.');
    }

    curl_close($curl);

    return [
        'http_code' => $httpCode,
        'data' => json_decode(
            $response,
            true,
            512,
            JSON_THROW_ON_ERROR
        )
    ];
}

function buatSnapMidtrans(array $data): array
{
    $hasil = midtransRequest(
        'https://app.sandbox.midtrans.com/snap/v1/transactions',
        $data
    );

    $response = $hasil['data'];

    if (
        $hasil['http_code'] < 200 ||
        $hasil['http_code'] >= 300 ||
        empty($response['token']) ||
        empty($response['redirect_url'])
    ) {
        throw new RuntimeException('Gagal membuat transaksi Midtrans.');
    }

    return $response;
}

function cekStatusMidtrans(string $orderId): ?array
{
    $hasil = midtransRequest(
        'https://api.sandbox.midtrans.com/v2/'
        . rawurlencode($orderId)
        . '/status'
    );

    if (
        $hasil['http_code'] === 404 ||
        (string) ($hasil['data']['status_code'] ?? '') === '404'
    ) {
        return null;
    }

    if (
        $hasil['http_code'] < 200 ||
        $hasil['http_code'] >= 300 ||
        empty($hasil['data']['transaction_status'])
    ) {
        throw new RuntimeException('Gagal memeriksa status pembayaran.');
    }

    return $hasil['data'];
}