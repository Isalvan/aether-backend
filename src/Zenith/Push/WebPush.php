<?php

namespace Zenith\Push;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Web Push estándar sin dependencias: cifrado aes128gcm (RFC 8291 y RFC 8188) y VAPID (RFC 8292),
 * igual que el Worker de la aplicación original. Con las mismas claves VAPID siguen valiendo
 * las suscripciones que ya tenían los dispositivos.
 */
class WebPush
{
    /** Cabecera DER de una clave pública P-256 sin comprimir (SubjectPublicKeyInfo). */
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public const MAX_PAYLOAD_BYTES = 3993;

    /**
     * Endpoint HTTPS de un servicio push admitido (zenith.push.allowed_hosts), en el puerto 443 y sin credenciales.
     * Así una suscripción no puede hacer que el servidor envíe peticiones a hosts internos o arbitrarios.
     */
    public static function allowedEndpoint(mixed $endpoint): bool
    {
        if (! is_string($endpoint) || strlen($endpoint) > 2000 || ! str_starts_with($endpoint, 'https://') || preg_match('/[\x00-\x20\\\\]/', $endpoint) === 1) {
            return false;
        }
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        foreach ((array) config('zenith.push.allowed_hosts', []) as $allowed) {
            $allowed = strtolower(trim((string) $allowed));
            if ($allowed === '') {
                continue;
            }
            if (str_starts_with($allowed, '*.') ? str_ends_with($host, substr($allowed, 1)) : $host === $allowed) {
                return true;
            }
        }

        return false;
    }

    public static function fromBase64url(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Base64url no válido.');
        }

        return $decoded;
    }

    public static function toBase64url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Cuerpo cifrado. La sal y la clave efímera solo se inyectan en las pruebas (vector del RFC 8291).
     *
     * @param  array{p256dh: string, auth: string}  $keys
     * @param  array{private: string, public: string}|null  $ephemeral  Claves en base64url (d de 32 bytes y punto de 65 bytes)
     */
    public static function encrypt(array $keys, string $plaintext, ?string $salt = null, ?array $ephemeral = null): string
    {
        if (strlen($plaintext) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Payload push demasiado grande.');
        }
        $salt ??= random_bytes(16);
        if (strlen($salt) !== 16) {
            throw new InvalidArgumentException('Sal push no válida.');
        }
        $receiverPublic = self::point($keys['p256dh']);
        $auth = self::fromBase64url($keys['auth']);
        if ($ephemeral === null) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            if ($key === false) {
                throw new RuntimeException('No se pudo generar la clave efímera.');
            }
            $details = openssl_pkey_get_details($key);
            if ($details === false) {
                throw new RuntimeException('No se pudo leer la clave efímera.');
            }
            $senderPublic = "\x04".str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT).str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        } else {
            $senderPublic = self::point($ephemeral['public']);
            $key = self::privateKey(self::fromBase64url($ephemeral['private']), $senderPublic);
        }
        $shared = openssl_pkey_derive(self::publicKey($receiverPublic), $key, 32);
        if ($shared === false) {
            throw new RuntimeException('No se pudo derivar el secreto compartido.');
        }
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0".$receiverPublic.$senderPublic, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) {
            throw new RuntimeException('No se pudo cifrar el payload push.');
        }

        return $salt.pack('N', 4096).chr(strlen($senderPublic)).$senderPublic.$ciphertext.$tag;
    }

    /** JWT ES256 de VAPID para el origen del endpoint, válido 12 horas. */
    public static function vapidJwt(string $endpoint, string $publicKey, string $privateKey, string $subject, int $now): string
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('Endpoint push no válido.');
        }
        $audience = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $data = self::toBase64url((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256'])).'.'
            .self::toBase64url((string) json_encode(['aud' => $audience, 'exp' => $now + 12 * 3600, 'sub' => $subject], JSON_UNESCAPED_SLASHES));
        $key = self::privateKey(self::fromBase64url($privateKey), self::point($publicKey));
        if (! openssl_sign($data, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('No se pudo firmar el JWT de VAPID.');
        }

        return $data.'.'.self::toBase64url(self::rawSignature($der));
    }

    /**
     * Envía una notificación y clasifica la respuesta; 404 y 410 significan que el dispositivo ya no existe.
     *
     * @param  array{endpoint: string, p256dh: string, auth: string}  $device
     * @param  array<string, string>  $payload
     * @return array{ok: bool, status: int, gone: bool}
     */
    public function send(array $device, array $payload, int $now): array
    {
        if (! self::allowedEndpoint($device['endpoint'])) {
            throw new InvalidArgumentException('Endpoint push no válido.');
        }
        $public = (string) config('zenith.push.vapid_public_key');
        $private = (string) config('zenith.push.vapid_private_key');
        $body = self::encrypt(['p256dh' => $device['p256dh'], 'auth' => $device['auth']], (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $jwt = self::vapidJwt($device['endpoint'], $public, $private, (string) config('zenith.push.vapid_subject'), $now);
        $response = Http::withHeaders([
            'Authorization' => 'vapid t='.$jwt.', k='.$public,
            'Content-Encoding' => 'aes128gcm', 'TTL' => '3600', 'Urgency' => 'high',
        ])->withOptions(['allow_redirects' => false])->connectTimeout(3)->timeout(5)->withBody($body, 'application/octet-stream')->post($device['endpoint']);
        $status = $response->status();

        return ['ok' => $response->successful(), 'status' => $status, 'gone' => in_array($status, [404, 410], true)];
    }

    public static function configured(): bool
    {
        return filled(config('zenith.push.vapid_public_key')) && filled(config('zenith.push.vapid_private_key')) && filled(config('zenith.push.vapid_subject'));
    }

    /** Punto P-256 sin comprimir (65 bytes) a partir de base64url. */
    public static function point(string $value): string
    {
        $point = self::fromBase64url($value);
        if (strlen($point) !== 65 || $point[0] !== "\x04") {
            throw new InvalidArgumentException('Clave pública P-256 no válida.');
        }

        return $point;
    }

    private static function publicKey(string $point): OpenSSLAsymmetricKey
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin(self::SPKI_PREFIX).$point), 64, "\n")."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new InvalidArgumentException('Clave pública P-256 no válida.');
        }

        return $key;
    }

    /** Clave privada EC (SEC1) a partir del escalar d y su punto público. */
    private static function privateKey(string $d, string $point): OpenSSLAsymmetricKey
    {
        if (strlen($d) !== 32) {
            throw new InvalidArgumentException('Clave privada P-256 no válida.');
        }
        $der = hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$point;
        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new InvalidArgumentException('Clave privada P-256 no válida.');
        }

        return $key;
    }

    /** Firma ECDSA DER → r||s de 64 bytes (formato JWS). */
    private static function rawSignature(string $der): string
    {
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7F;
        }
        $parts = [];
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $value = ltrim(substr($der, $offset + 2, $length), "\0");
            $parts[] = str_pad($value, 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $parts[0].$parts[1];
    }
}
