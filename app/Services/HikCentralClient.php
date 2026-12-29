<?php

namespace App\Services;

use App\Exceptions\HikCentralResponseException;
use App\Support\Settings;
use Generator;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class HikCentralClient
{
    public const MAX_PHOTO_BYTES = 5 * 1024 * 1024;

    public const MAX_PHOTO_RESPONSE_BYTES = 6990636;

    public const PIN_PATTERN = '~\Asha256//[A-Za-z0-9+/]{43}=\z~';

    public static function serverPin(string $url): string
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            throw new RuntimeException('Indique una URL https:// válida para HikCentral.');
        }
        $host = trim($parts['host'], '[]');
        $target = (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[$host]" : $host).':'.($parts['port'] ?? 443);
        $context = stream_context_create(['ssl' => [
            'verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true, 'SNI_enabled' => true, 'peer_name' => $host,
        ]]);
        $socket = @stream_socket_client("ssl://$target", $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if (! $socket) {
            throw new RuntimeException('No se pudo conectar con HikCentral para leer su certificado.');
        }
        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);

        return self::publicKeyPin($certificate) ?? throw new RuntimeException('HikCentral no presentó un certificado legible.');
    }

    public static function publicKeyPin(mixed $certificate): ?string
    {
        $key = $certificate ? @openssl_pkey_get_public($certificate) : false;
        $pem = $key ? openssl_pkey_get_details($key)['key'] ?? '' : '';
        if (! preg_match('~-----BEGIN PUBLIC KEY-----(.+)-----END PUBLIC KEY-----~s', $pem, $body)) {
            return null;
        }

        return 'sha256//'.base64_encode(hash('sha256', base64_decode($body[1]), true));
    }

    public function post(string $path, array $body): array
    {
        $data = $this->responseData($this->request($path, $body));
        if (! is_array($data)) {
            throw new HikCentralResponseException;
        }

        return $data;
    }

    /** For operations that answer without data. */
    public function command(string $path, array $body): void
    {
        $this->responseData($this->request($path, $body));
    }

    public function createPerson(array $body): string
    {
        $userId = trim((string) (Settings::hikcentral()['user_id'] ?? ''));
        if ($userId === '' || preg_match('/[\x00-\x1F\x7F]/', $userId)) {
            throw new RuntimeException('Configure el usuario de HikCentral (userId) en Configuración > HikCentral.');
        }
        $data = $this->responseData($this->request(config('hikvision.hikcentral.person_add_path'), $body, userId: $userId));
        if (! is_string($data) || trim($data) === '') {
            throw new HikCentralResponseException;
        }

        return $data;
    }

    private function responseData(Response $response): mixed
    {
        $data = $response->json();
        if (! is_array($data) || ! is_scalar($data['code'] ?? null) || (string) $data['code'] !== '0') {
            throw new HikCentralResponseException(
                is_array($data) && is_scalar($data['code'] ?? null) ? (string) $data['code'] : null,
                is_array($data) && is_string($data['msg'] ?? null) ? $data['msg'] : null,
            );
        }

        return $data['data'] ?? null;
    }

    public function rows(string $path, array $filters = []): Generator
    {
        $count = 0;
        $total = null;
        for ($page = 1; $page <= 10000; $page++) {
            $data = $this->post($path, [...$filters, 'pageNo' => $page, 'pageSize' => 100]);
            // Empty results come back as {"total": 0} without a list.
            if (($data['total'] ?? null) === 0 && ! array_key_exists('list', $data)) {
                $data['list'] = [];
            }
            Validator::make($data, ['total' => 'required|integer|min:0', 'list' => 'present|array|list', 'list.*' => 'array'])->validate();
            $total ??= (int) $data['total'];
            $count += count($data['list']);
            if ((int) $data['total'] !== $total || $count > $total || ($count < $total && $data['list'] === [])) {
                throw new RuntimeException('Paginación incompleta o inconsistente de HikCentral.');
            }
            yield from $data['list'];
            if ($count === $total) {
                return;
            }
        }

        throw new RuntimeException('Se alcanzó el límite de páginas de importación.');
    }

    public function photo(string $personId, string $uri): string
    {
        $response = $this->request(config('hikvision.hikcentral.photo_path'), ['personId' => $personId, 'picUri' => $uri], stream: true);
        $stream = $response->toPsrResponse()->getBody();
        try {
            $limit = self::MAX_PHOTO_RESPONSE_BYTES;
            $body = Utils::copyToString($stream, $limit + 1);
        } finally {
            $stream->close();
        }
        if (strlen($body) > $limit) {
            throw new RuntimeException('HikCentral devolvió una foto que supera el tamaño permitido.');
        }
        if (preg_match('~\Adata:image/(?:jpeg|png);base64,~i', $body, $prefix)) {
            $body = base64_decode(substr($body, strlen($prefix[0])), true);
        }
        if (! is_string($body) || $body === '' || strlen($body) > self::MAX_PHOTO_BYTES) {
            throw new RuntimeException('HikCentral devolvió una foto inválida o mayor de 5 MB.');
        }

        return $body;
    }

    private function request(string $path, array $body, bool $stream = false, ?string $userId = null): Response
    {
        $config = Settings::hikcentral();
        if (! $config['url'] || ! $config['key'] || ! $config['secret']) {
            throw new RuntimeException('Configure la URL, Key y Secret en Configuración > HikCentral o mediante HIKCENTRAL_URL, HIKCENTRAL_KEY y HIKCENTRAL_SECRET.');
        }
        if (! str_starts_with($config['url'], 'https://')) {
            throw new RuntimeException('HikCentral requiere HTTPS y un certificado de confianza.');
        }

        $canonical = "POST\n*/*\napplication/json\nx-ca-key:{$config['key']}\n/artemis{$path}";
        $signature = base64_encode(hash_hmac('sha256', $canonical, $config['secret'], true));
        $headers = [
            'Accept' => '*/*',
            'Content-Type' => 'application/json',
            'x-ca-key' => $config['key'],
            'x-ca-signature' => $signature,
            'x-ca-signature-headers' => 'x-ca-key',
        ];
        if ($userId !== null) {
            $headers['userId'] = $userId;
        }

        $tls = ['verify' => $config['ca_bundle'] ?: true];
        $pin = $config['tls_pin'] ?? null;
        if ($pin) {
            if (! preg_match(self::PIN_PATTERN, $pin)) {
                throw new RuntimeException('La huella SHA-256 del certificado de HikCentral no es válida.');
            }
            // Like TGuard, accept HikCentral's self-signed certificate, but only when its public key matches the pin.
            // The check runs after the TLS handshake and aborts before the signed request is sent.
            $tls = ['verify' => false, 'stream' => false, 'curl' => [
                CURLOPT_CERTINFO => true,
                CURLOPT_PREREQFUNCTION => fn ($handle) => hash_equals($pin, (string) self::publicKeyPin(curl_getinfo($handle, CURLINFO_CERTINFO)[0]['Cert'] ?? null))
                    ? CURL_PREREQFUNC_OK
                    : CURL_PREREQFUNC_ABORT,
            ]];
            if ($stream) {
                // Guzzle's stream handler cannot pin certificates, so cap the buffered cURL download instead.
                $tls['progress'] = function (int|float $total, int|float $downloaded): void {
                    if ($downloaded > self::MAX_PHOTO_RESPONSE_BYTES + 1) {
                        throw new RuntimeException('HikCentral devolvió una foto que supera el tamaño permitido.');
                    }
                };
            }
        }

        $response = Http::connectTimeout(5)->timeout(30)
            ->withOptions(['stream' => $stream, ...$tls, 'allow_redirects' => false, 'read_timeout' => 30])
            ->withHeaders($headers)
            ->post(rtrim($config['url'], '/').'/artemis'.$path, $body);
        if (! $response->successful()) {
            $response->toPsrResponse()->getBody()->close();
            throw new RuntimeException('HikCentral respondió con HTTP '.$response->status().'.');
        }

        return $response;
    }
}
