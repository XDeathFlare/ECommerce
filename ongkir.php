<?php

function rajaOngkir(string $key, string $path, array $params, bool $post = false): array
{
    if ($key === '' || !function_exists('curl_init')) {
        throw new DomainException('Cek ongkir belum dikonfigurasi oleh toko.');
    }

    $url = 'https://rajaongkir.komerce.id/api/v1/' . $path;
    $query = http_build_query($params);
    $curl = curl_init($post ? $url : $url . '?' . $query);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
            'key: ' . $key,
        ],
    ]);
    if ($post) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $query);
    }

    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $body = is_string($response) ? json_decode($response, true) : null;

    if ((!$post && $status === 404) || ($post && $status === 400)) {
        return [];
    }
    if ($status !== 200 || !is_array($body['data'] ?? null)) {
        throw new DomainException('Layanan cek ongkir sedang tidak tersedia. Coba lagi nanti.');
    }
    return $body['data'];
}
