<?php

/**
 * Sign in with Apple Helper
 *
 * Provides:
 *  - Apple identity_token (JWT) verification against Apple's JWKS (RS256)
 *  - ES256 client_secret JWT generation from the .p8 private key
 *  - Authorization code -> refresh_token exchange (/auth/token)
 *  - Token revocation (/auth/revoke) for Guideline 5.1.1(v) account deletion
 */

function appleBase64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function appleBase64UrlDecode(string $data): string
{
    $remainder = strlen($data) % 4;
    if ($remainder > 0) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

function appleDerLength(int $length): string
{
    if ($length < 128) {
        return chr($length);
    }
    $temp = ltrim(pack('N', $length), "\x00");
    return chr(0x80 | strlen($temp)) . $temp;
}

function appleDerInteger(string $rawBytes): string
{
    $trimmed = ltrim($rawBytes, "\x00");
    if ($trimmed === '') {
        $trimmed = "\x00";
    }
    if ((ord($trimmed[0]) & 0x80) !== 0) {
        $trimmed = "\x00" . $trimmed;
    }
    return "\x02" . appleDerLength(strlen($trimmed)) . $trimmed;
}

/**
 * Convert an RSA JWK (modulus n, exponent e) to a PEM public key string.
 */
function appleJwkToPem(array $jwk): ?string
{
    if (($jwk['kty'] ?? '') !== 'RSA' || empty($jwk['n']) || empty($jwk['e'])) {
        return null;
    }

    $modulus = appleBase64UrlDecode((string) $jwk['n']);
    $exponent = appleBase64UrlDecode((string) $jwk['e']);
    if ($modulus === '' || $exponent === '') {
        return null;
    }

    $rsaPublicKey = appleDerInteger($modulus) . appleDerInteger($exponent);
    $rsaPublicKeySeq = "\x30" . appleDerLength(strlen($rsaPublicKey)) . $rsaPublicKey;

    // OID 1.2.840.113549.1.1.1 (rsaEncryption) + NULL
    $algorithmIdentifier = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
    $bitString = "\x03" . appleDerLength(strlen($rsaPublicKeySeq) + 1) . "\x00" . $rsaPublicKeySeq;
    $subjectPublicKeyInfo = "\x30" . appleDerLength(strlen($algorithmIdentifier . $bitString)) . $algorithmIdentifier . $bitString;

    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($subjectPublicKeyInfo), 64, "\n")
        . "-----END PUBLIC KEY-----\n";
}

/**
 * Fetch Apple's JWKS keys, cached locally for 1 hour.
 */
function fetchAppleJwks(bool $forceRefresh = false): array
{
    $cacheFile = rtrim(sys_get_temp_dir(), '/\\') . '/eventout_apple_jwks.json';

    if (!$forceRefresh && is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 3600) {
        $cached = @file_get_contents($cacheFile);
        $decoded = is_string($cached) ? json_decode($cached, true) : null;
        if (is_array($decoded) && !empty($decoded['keys'])) {
            return $decoded['keys'];
        }
    }

    $lastBody = null;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        if ($attempt > 0) {
            usleep(300000);
        }
        $ch = curl_init('https://appleid.apple.com/auth/keys');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        if (($_ENV['APP_ENV'] ?? '') === 'local' && !ini_get('curl.cainfo')) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        }
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (is_string($body) && $body !== '' && $code === 200) {
            $lastBody = $body;
            break;
        }
    }

    if (!is_string($lastBody)) {
        if (is_file($cacheFile)) {
            $stale = @file_get_contents($cacheFile);
            $decoded = is_string($stale) ? json_decode($stale, true) : null;
            if (is_array($decoded) && !empty($decoded['keys'])) {
                return $decoded['keys'];
            }
        }
        return [];
    }

    $decoded = json_decode($lastBody, true);
    if (!is_array($decoded) || empty($decoded['keys']) || !is_array($decoded['keys'])) {
        return [];
    }

    @file_put_contents($cacheFile, $lastBody);
    return $decoded['keys'];
}

/**
 * Verify an Apple identity_token JWT and return its decoded claims.
 *
 * @throws RuntimeException on invalid/expired/unverified tokens
 */
function verifyAppleIdentityToken(string $jwt, array $allowedAudiences): array
{
    $parts = explode('.', trim($jwt));
    if (count($parts) !== 3) {
        throw new RuntimeException('Invalid Apple identity token format.');
    }

    [$headerB64, $payloadB64, $sigB64] = $parts;
    $header = json_decode(appleBase64UrlDecode($headerB64), true);
    $payload = json_decode(appleBase64UrlDecode($payloadB64), true);
    $signature = appleBase64UrlDecode($sigB64);

    if (!is_array($header) || !is_array($payload) || $signature === '') {
        throw new RuntimeException('Invalid Apple identity token payload.');
    }

    if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
        throw new RuntimeException('Unsupported Apple token algorithm.');
    }

    $kid = (string) $header['kid'];
    $keys = fetchAppleJwks(false);
    $matchingJwk = null;
    foreach ($keys as $jwk) {
        if (($jwk['kid'] ?? '') === $kid) {
            $matchingJwk = $jwk;
            break;
        }
    }

    if ($matchingJwk === null) {
        $keys = fetchAppleJwks(true);
        foreach ($keys as $jwk) {
            if (($jwk['kid'] ?? '') === $kid) {
                $matchingJwk = $jwk;
                break;
            }
        }
    }

    if ($matchingJwk === null) {
        throw new RuntimeException('Could not verify Apple signing key.');
    }

    $pem = appleJwkToPem($matchingJwk);
    if ($pem === null) {
        throw new RuntimeException('Invalid Apple public key.');
    }

    $publicKey = openssl_pkey_get_public($pem);
    if ($publicKey === false) {
        throw new RuntimeException('Failed to load Apple public key.');
    }

    $verified = openssl_verify($headerB64 . '.' . $payloadB64, $signature, $publicKey, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        throw new RuntimeException('Invalid Apple token signature.');
    }

    if (($payload['iss'] ?? '') !== 'https://appleid.apple.com') {
        throw new RuntimeException('Apple token issuer mismatch.');
    }

    $exp = (int) ($payload['exp'] ?? 0);
    if ($exp < time() - 60) {
        throw new RuntimeException('Apple identity token has expired.');
    }

    $aud = (string) ($payload['aud'] ?? '');
    if ($aud === '' || empty($allowedAudiences) || !in_array($aud, $allowedAudiences, true)) {
        throw new RuntimeException('Apple token audience mismatch.');
    }

    if (empty($payload['sub'])) {
        throw new RuntimeException('Apple user identifier is missing from token.');
    }

    return $payload;
}

/**
 * Read the Apple Sign-In configuration from
 * mobile/lib/users/services/apple_auth_service.dart (AppleAuthConfig).
 *
 * Values are stored there as Dart `static const String` fields and are filled
 * in manually. No .env values are used for Apple Sign-In.
 */
function getAppleAuthConfig(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $names = ['teamId', 'serviceId', 'bundleId', 'keyId'];
    $config = array_fill_keys($names, '');

    $file = dirname(__DIR__, 2) . '/mobile/lib/users/services/apple_auth_service.dart';
    $source = is_file($file) ? @file_get_contents($file) : false;
    if (!is_string($source) || $source === '') {
        return $config;
    }

    foreach ($names as $name) {
        $quoted = preg_quote($name, '/');
        $pattern = '/static\s+const\s+String\s+' . $quoted . '\s*=\s*(?:' . "'''(.*?)'''" . '|"""(.*?)"""' . "|'((?:\\\\.|[^'\\\\])*)'" . '|"((?:\\\\.|[^"\\\\])*)"' . ')\s*;/s';
        if (!preg_match($pattern, $source, $match)) {
            continue;
        }

        $raw = '';
        for ($i = 1; $i <= 4; $i++) {
            if (isset($match[$i]) && $match[$i] !== '') {
                $raw = $match[$i];
                break;
            }
        }

        // Decode Dart string escapes (e.g. \n in the private key PEM).
        $raw = str_replace(['\\r\\n', '\\n', '\\r', '\\t'], ["\n", "\n", "\n", "\t"], $raw);
        $raw = str_replace(["\\'", '\\"'], ["'", '"'], $raw);

        $config[$name] = trim($raw);
    }

    // Server environment values take precedence. Never embed Apple's .p8
    // private key in Flutter/Dart source: mobile application bundles can be
    // reverse engineered. Keep signing material in the server environment.
    $envMap = [
        'teamId' => 'EVENTOUT_APPLE_TEAM_ID',
        'serviceId' => 'EVENTOUT_APPLE_SERVICE_ID',
        'bundleId' => 'EVENTOUT_APPLE_BUNDLE_ID',
        'keyId' => 'EVENTOUT_APPLE_KEY_ID',
        'privateKey' => 'EVENTOUT_APPLE_PRIVATE_KEY',
        'privateKeyPath' => 'EVENTOUT_APPLE_PRIVATE_KEY_PATH',
    ];
    foreach ($envMap as $name => $envName) {
        $value = $_ENV[$envName] ?? getenv($envName);
        if (is_string($value) && trim($value) !== '') {
            $config[$name] = trim($value);
        }
    }

    return $config;
}

/**
 * Allowed Apple client IDs (Bundle ID for native iOS, Service ID for web).
 */
function getAllowedAppleClientIds(): array
{
    $config = getAppleAuthConfig();
    $bundleId = trim((string) ($config['bundleId'] ?? ''));
    if ($bundleId === '') {
        $bundleId = 'com.eventout.mobile';
    }
    $serviceId = trim((string) ($config['serviceId'] ?? ''));

    return array_values(array_unique(array_filter([$bundleId, $serviceId])));
}

/**
 * Load the Apple Sign-In private key PEM from server-only environment configuration.
 */
function getApplePrivateKeyPem(): string
{
    $config = getAppleAuthConfig();
    $rawKey = trim((string) ($config['privateKey'] ?? ''));
    if ($rawKey !== '') {
        return str_replace(['\\r\\n', '\\n', "\n"], "\n", $rawKey);
    }

    $path = trim((string) ($config['privateKeyPath'] ?? ''));
    if ($path !== '') {
        if (!str_starts_with($path, '/') && !preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
            $path = dirname(__DIR__, 2) . '/' . ltrim($path, '/');
        }
        if (is_file($path)) {
            $contents = @file_get_contents($path);
            if (is_string($contents)) {
                return trim($contents);
            }
        }
    }

    return '';
}

/**
 * Convert OpenSSL DER-encoded ECDSA signature to JOSE (R || S, 64 bytes) for ES256.
 */
function appleDerToJoseEs256(string $der): ?string
{
    if (strlen($der) < 8 || ord($der[0]) !== 0x30) {
        return null;
    }

    $pos = 2;
    if ((ord($der[1]) & 0x80) !== 0) {
        $lenBytes = ord($der[1]) & 0x7f;
        $pos = 2 + $lenBytes;
    }

    if (!isset($der[$pos]) || ord($der[$pos]) !== 0x02) {
        return null;
    }
    $rLen = ord($der[$pos + 1]);
    $r = substr($der, $pos + 2, $rLen);
    $pos += 2 + $rLen;

    if (!isset($der[$pos]) || ord($der[$pos]) !== 0x02) {
        return null;
    }
    $sLen = ord($der[$pos + 1]);
    $s = substr($der, $pos + 2, $sLen);

    $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
    $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);
    if (strlen($r) > 32) {
        $r = substr($r, -32);
    }
    if (strlen($s) > 32) {
        $s = substr($s, -32);
    }

    return $r . $s;
}

/**
 * Build an ES256 client_secret JWT for Apple's /auth/token and /auth/revoke endpoints.
 */
function buildAppleClientSecret(?string $clientId = null): ?string
{
    $config = getAppleAuthConfig();
    $teamId = trim((string) ($config['teamId'] ?? ''));
    $keyId = trim((string) ($config['keyId'] ?? ''));
    $pem = getApplePrivateKeyPem();

    if ($clientId === null || $clientId === '') {
        $bundleId = trim((string) ($config['bundleId'] ?? ''));
        $serviceId = trim((string) ($config['serviceId'] ?? ''));
        $clientId = $bundleId !== '' ? $bundleId : ($serviceId !== '' ? $serviceId : 'com.eventout.mobile');
    }

    if ($teamId === '' || $keyId === '' || $pem === '') {
        return null;
    }

    $privateKey = openssl_pkey_get_private($pem);
    if ($privateKey === false) {
        error_log('[Apple Auth] Invalid Apple private key PEM.');
        return null;
    }

    $now = time();
    $header = appleBase64UrlEncode(json_encode(['alg' => 'ES256', 'kid' => $keyId]));
    $claims = appleBase64UrlEncode(json_encode([
        'iss' => $teamId,
        'iat' => $now,
        'exp' => $now + 300,
        'aud' => 'https://appleid.apple.com',
        'sub' => $clientId,
    ]));

    $signingInput = $header . '.' . $claims;
    $derSig = '';
    if (!openssl_sign($signingInput, $derSig, $privateKey, OPENSSL_ALGO_SHA256)) {
        error_log('[Apple Auth] Failed to sign client_secret JWT.');
        return null;
    }

    $joseSig = appleDerToJoseEs256($derSig);
    if ($joseSig === null) {
        error_log('[Apple Auth] Failed to encode ES256 signature.');
        return null;
    }

    return $signingInput . '.' . appleBase64UrlEncode($joseSig);
}

/**
 * Exchange an Apple authorization_code for refresh_token / access_token.
 * Returns null gracefully when Apple server-to-server credentials are not yet configured.
 */
function exchangeAppleAuthorizationCode(string $code, ?string $clientId = null): ?array
{
    if ($code === '') {
        return null;
    }

    if ($clientId === null || $clientId === '') {
        $bundleId = trim((string) (getAppleAuthConfig()['bundleId'] ?? ''));
        $clientId = $bundleId !== '' ? $bundleId : 'com.eventout.mobile';
    }

    $clientSecret = buildAppleClientSecret($clientId);
    if ($clientSecret === null) {
        return null;
    }

    $ch = curl_init('https://appleid.apple.com/auth/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'grant_type' => 'authorization_code',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    if (($_ENV['APP_ENV'] ?? '') === 'local' && !ini_get('curl.cainfo')) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($httpCode !== 200 || !is_string($body)) {
        error_log('[Apple Auth] Token exchange failed (http=' . $httpCode . '): ' . substr((string) $body, 0, 300));
        return null;
    }

    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Revoke an Apple refresh_token or access_token via Apple's /auth/revoke endpoint.
 * Required by App Store Guideline 5.1.1(v) on account deletion.
 */
function revokeAppleToken(string $token, string $tokenTypeHint = 'refresh_token', ?string $clientId = null): bool
{
    if ($token === '') {
        return false;
    }

    if ($clientId === null || $clientId === '') {
        $bundleId = trim((string) (getAppleAuthConfig()['bundleId'] ?? ''));
        $clientId = $bundleId !== '' ? $bundleId : 'com.eventout.mobile';
    }

    $clientSecret = buildAppleClientSecret($clientId);
    if ($clientSecret === null) {
        error_log('[Apple Auth] Cannot revoke Apple token: teamId, keyId, or privateKey is missing in apple_auth_service.dart.');
        return false;
    }

    $ch = curl_init('https://appleid.apple.com/auth/revoke');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'token' => $token,
            'token_type_hint' => $tokenTypeHint,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    if (($_ENV['APP_ENV'] ?? '') === 'local' && !ini_get('curl.cainfo')) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    }

    $body = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($httpCode !== 200) {
        error_log('[Apple Auth] Token revocation failed (http=' . $httpCode . '): ' . substr((string) $body, 0, 300));
        return false;
    }

    return true;
}
