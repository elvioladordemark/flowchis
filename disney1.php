<?php
/**
 * proxy_m3u8.php
 * Abre https://tvf90.com/5.php?stream=disney1 con los headers de un iframe real
 * y devuelve el m3u8 con token que usa el reproductor cdnpeer/clappr.
 *
 * Uso:  proxy_m3u8.php?stream=disney1   (o sin parámetro, por defecto "disney1")
 */

header('Content-Type: application/json; charset=utf-8');

$stream   = isset($_GET['stream']) && $_GET['stream'] !== '' ? $_GET['stream'] : 'disney1';
$pageUrl  = 'https://tvf90.com/5.php?stream=' . urlencode($stream);
$referer  = 'https://tvf90.com/1.php?stream=' . urlencode($stream);

$headers = [
    'accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
    'accept-encoding: gzip, deflate, br, zstd',
    'accept-language: es-419,es;q=0.9,zh-CN;q=0.8,zh;q=0.7',
    'cache-control: no-cache',
    'pragma: no-cache',
    'priority: u=0, i',
    'referer: ' . $referer,
    'sec-ch-ua: "Google Chrome";v="159", "Not/A)Brand";v="8", "Chromium";v="159"',
    'sec-ch-ua-mobile: ?0',
    'sec-ch-ua-platform: "Windows"',
    'sec-fetch-dest: iframe',
    'sec-fetch-mode: navigate',
    'sec-fetch-site: same-origin',
    'upgrade-insecure-requests: 1',
    'user-agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36',
];

$cookieFile = sys_get_temp_dir() . '/tvf90_cookie_' . md5($pageUrl) . '.txt';

$ch = curl_init($pageUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_HTTPHEADER     => $headers,
    CURLOPT_ENCODING       => '',      // deja que cURL decodifique gzip/br/zstd
    CURLOPT_TIMEOUT        => 25,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_COOKIEJAR      => $cookieFile,
    CURLOPT_COOKIEFILE     => $cookieFile,
]);

$body    = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
$err      = curl_error($ch);
curl_close($ch);

if ($body === false) {
    http_response_code(502);
    echo json_encode([
        'ok'    => false,
        'error' => 'cURL error: ' . $err,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---------- 1) Buscar el "src" dentro de cdnpeer.clappr({ ... }) ---------- */
$m3u8 = null;

if (preg_match('/"src"\s*:\s*"([^"]+?\.m3u8[^"]*)"/i', $body, $m)) {
    $m3u8 = $m[1];
}
/* ---------- 2) Fallback: cualquier URL .m3u8 con token ---------- */
elseif (preg_match('/https?:\/\/[^\s"\'<>\\\\]+\.m3u8(?:\?[^\s"\'<>\\\\]+)?/i', $body, $m)) {
    $m3u8 = $m[0];
}
/* ---------- 3) Fallback: src dentro de un <video> o source ---------- */
elseif (preg_match('/<(?:video|source)[^>]+src=["\']([^"\']+\.m3u8[^"\']*)["\']/i', $body, $m)) {
    $m3u8 = $m[1];
}

if (!$m3u8) {
    http_response_code(404);
    echo json_encode([
        'ok'        => false,
        'error'     => 'No se encontró el m3u8 en la respuesta.',
        'http_code' => $httpCode,
        'final_url' => $finalUrl,
        'snippet'   => substr(strip_tags($body), 0, 300),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---------- Convertir URL relativa a absoluta ---------- */
if (stripos($m3u8, 'http') !== 0) {
    $p = parse_url($finalUrl);
    $base = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');

    if (strpos($m3u8, '//') === 0) {
        $m3u8 = $p['scheme'] . ':' . $m3u8;
    } elseif (strpos($m3u8, '/') === 0) {
        $m3u8 = $base . $m3u8;
    } else {
        $dir  = rtrim(dirname($p['path'] ?? '/'), '/');
        $m3u8 = $base . $dir . '/' . $m3u8;
    }
}

/* ---------- Extra: parsear parámetros del token para devolver info útil ---------- */
$token = null;
if (preg_match('/[?&]token=([^&]+)/i', $m3u8, $tm)) {
    $token = urldecode($tm[1]);
}

echo json_encode([
    'ok'        => true,
    'stream'    => $stream,
    'm3u8'      => $m3u8,
    'token'     => $token,
    'http_code' => $httpCode,
    'final_url' => $finalUrl,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
