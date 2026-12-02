<?php
declare(strict_types=1);

const JSON_URL   = 'https://puntoplaytv.one/puntoplaytv/superadmin/paneltv/tv3.json';
const AES_KEY    = 'e72of82ke0gu2o2k';
const NPOINT_URL = 'https://api.npoint.io/684b23c7a005886a7792';

function logInfo(string $message): void
{
    echo '[' . date('Y-m-d H:i:s') . '] [INFO] ' . $message . PHP_EOL;
    flush();
}

function logError(string $message): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] [ERROR] ' . $message . PHP_EOL;
    if (defined('STDERR')) {
        fwrite(STDERR, $line);
    } else {
        error_log($line);
    }
    flush();
}

/**
 * Obtiene el JSON remoto y lo decodifica como array.
 */
function getJson(string $url): array
{
    logInfo("Obteniendo JSON desde {$url}");

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
        CURLOPT_ENCODING       => '',
    ]);

    $response = curl_exec($ch);

    if ($response === false) {
        $curlError = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('Error cURL al obtener JSON: ' . $curlError);
    }

    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    logInfo("Respuesta HTTP {$status}, " . strlen($response) . " bytes");

    if ($status !== 200) {
        throw new RuntimeException("HTTP {$status} al obtener el JSON");
    }

    $data = json_decode($response, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException('Error al decodificar JSON: ' . json_last_error_msg());
    }

    logInfo("JSON decodificado correctamente");

    return $data;
}

/**
 * Desencripta una cadena AES-128-ECB en Base64.
 */
function decryptAesEcb(string $encrypted, string $key): ?string
{
    $binary = base64_decode($encrypted, true);

    if ($binary === false) {
        logError("Base64 inválido: " . substr($encrypted, 0, 120));
        return null;
    }

    $decrypted = openssl_decrypt(
        $binary,
        'AES-128-ECB',
        $key,
        OPENSSL_RAW_DATA
    );

    if ($decrypted === false) {
        logError("Fallo al desencriptar: " . substr($encrypted, 0, 120));
        return null;
    }

    return $decrypted;
}

/**
 * Recorre el JSON por referencia y desencripta todos los campos "url".
 */
function decryptAllUrls(array &$data, string $key): void
{
    foreach ($data as $field => &$value) {
        if ($field === 'url' && is_string($value)) {
            $plain = decryptAesEcb($value, $key);

            if ($plain !== null) {
                $value = $plain;
            }
        } elseif (is_array($value)) {
            decryptAllUrls($value, $key);
        }
    }

    unset($value);
}

/**
 * Busca el primer token Flow con el formato:
 * https://edge-...cvattv.com.ar/tok_ey...
 * y lo recorta justo antes de "/live".
 */
function findFlowToken(array $data): ?string
{
    // Regex que captura todo el token (incluyendo slashes) hasta un espacio o fin
    $regex = '~https://edge-[^/\s]+?\.cvattv\.com\.ar/tok_ey\S+~';

    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $found = findFlowToken($value);
            if ($found !== null) {
                return $found;
            }
        } elseif (is_string($value)) {
            // Intentar con regex
            if (preg_match($regex, $value, $matches)) {
                $token = $matches[0];
                // Recortar en "/live" si existe
                if (($posLive = strpos($token, '/live')) !== false) {
                    $token = substr($token, 0, $posLive);
                }
                logInfo("Token Flow encontrado en campo '{$key}' (regex)");
                return $token;
            }

            // Respaldo: buscar 'tok_ey' y extraer URL manualmente
            $pos = strpos($value, 'tok_ey');
            if ($pos !== false) {
                // Buscar el inicio 'https://' antes de 'tok_ey'
                $start = strrpos(substr($value, 0, $pos), 'https://');
                if ($start !== false) {
                    $end = strpos($value, ' ', $pos);
                    if ($end === false) {
                        $end = strlen($value);
                    }
                    $candidate = substr($value, $start, $end - $start);
                    if (strpos($candidate, '.cvattv.com.ar') !== false) {
                        // Recortar en "/live" si existe
                        if (($posLive = strpos($candidate, '/live')) !== false) {
                            $candidate = substr($candidate, 0, $posLive);
                        }
                        logInfo("Token Flow encontrado en campo '{$key}' (manual)");
                        return $candidate;
                    }
                }
            }
        }
    }

    return null;
}

/**
 * Actualiza un bin de npoint.io enviando el JSON crudo por POST.
 */
function updateNpointBin(string $url, string $json): void
{
    logInfo("Actualizando bin en {$url}");

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)',
    ]);

    $response = curl_exec($ch);

    if ($response === false) {
        $curlError = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('Error cURL al actualizar npoint: ' . $curlError);
    }

    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    logInfo("npoint respondió HTTP {$status}, cuerpo: " . substr($response, 0, 200));

    if ($status === 404) {
        throw new RuntimeException('No existe ningún bin con ese token/link.');
    }

    if ($status === 401 || $status === 402) {
        throw new RuntimeException('El bin pertenece a una cuenta con login y no se puede editar de esta forma.');
    }

    if ($status < 200 || $status >= 300) {
        throw new RuntimeException("npoint.io respondió con código {$status}: {$response}");
    }

    logInfo("Bin actualizado correctamente");
}

try {
    // Limitar tiempo de ejecución a 60 segundos
    set_time_limit(60);

    logInfo("=== Inicio de ejecución ===");

    $data = getJson(JSON_URL);

    logInfo("Desencriptando URLs...");
    decryptAllUrls($data, AES_KEY);

    logInfo("Buscando token Flow...");
    $token = findFlowToken($data);

    if ($token === null) {
        logError("No se encontró ningún token Flow.");
        exit(1);
    }

    logInfo("Token Flow encontrado: " . $token);

    $payload = [
        'tokenFlow' => $token,
    ];

    $json = json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    if ($json === false) {
        throw new RuntimeException('Error al codificar JSON: ' . json_last_error_msg());
    }

    updateNpointBin(NPOINT_URL, $json);

    logInfo("JSON actualizado correctamente en npoint.io:");
    echo $json . PHP_EOL;

    logInfo("=== Fin de ejecución ===");
} catch (Throwable $e) {
    logError("Error: " . $e->getMessage() . " en " . $e->getFile() . ":" . $e->getLine());
    exit(1);
}
