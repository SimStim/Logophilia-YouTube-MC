<?php

declare(strict_types=1);

/**
 * Google OAuth 2.0: login (OpenID Connect) and off-line YouTube API access.
 * Uses plain cURL so no Composer dependencies are needed.
 */

function google_auth_url(array $config, string $state): string
{
    $params = [
        'client_id' => $config['oauth_client_id'] ?? '',
        'redirect_uri' => $config['oauth_redirect_uri'] ?? '',
        'response_type' => 'code',
        'scope' => implode(' ', $config['oauth_scopes'] ?? []),
        'access_type' => 'offline',
        'prompt' => 'consent',
        'state' => $state,
    ];
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
}

/** @return array<string,mixed> Token response from Google. */
function google_exchange_code(array $config, string $code): array
{
    return google_post('https://oauth2.googleapis.com/token', [
        'code' => $code,
        'client_id' => $config['oauth_client_id'] ?? '',
        'client_secret' => $config['oauth_client_secret'] ?? '',
        'redirect_uri' => $config['oauth_redirect_uri'] ?? '',
        'grant_type' => 'authorization_code',
    ]);
}

/**
 * Check an ID token via Google's tokeninfo endpoint. Returns the claims on
 * success, throws RuntimeException on failure.
 *
 * @return array<string,mixed>
 */
function google_verify_id_token(array $config, string $idToken): array
{
    $url = 'https://oauth2.googleapis.com/tokeninfo?' . http_build_query(['id_token' => $idToken]);
    $claims = google_get($url);
    $clientId = $config['oauth_client_id'] ?? '';

    if (($claims['aud'] ?? '') !== $clientId) {
        throw new RuntimeException('ID token was issued for a different client');
    }
    if (!in_array($claims['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) {
        throw new RuntimeException('ID token has an unexpected issuer');
    }
    if ((int) ($claims['exp'] ?? 0) <= time()) {
        throw new RuntimeException('ID token has expired');
    }
    if (filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true) {
        throw new RuntimeException('Google email address is not verified');
    }
    if (empty($claims['email'])) {
        throw new RuntimeException('ID token contains no email address');
    }

    return $claims;
}

/** Persist the refresh token with restrictive permissions. */
function google_store_tokens(array $config, array $tokenResponse): void
{
    if (empty($tokenResponse['refresh_token'])) {
        // Google omits it when re-consenting unless prompt=consent is used.
        throw new RuntimeException('No refresh token returned by Google');
    }

    $file = $config['token_file'] ?? '';
    if ($file === '') {
        throw new RuntimeException('token_file is not configured');
    }
    $directory = dirname($file);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException("Cannot create token directory: $directory");
    }

    $data = [
        'refresh_token' => (string) $tokenResponse['refresh_token'],
        'scope' => (string) ($tokenResponse['scope'] ?? ''),
        'obtained_at' => gmdate('c'),
    ];
    $temporary = $file . '.tmp.' . getmypid();
    if (file_put_contents($temporary, json_encode($data), LOCK_EX) === false) {
        throw new RuntimeException('Cannot write token file');
    }
    chmod($temporary, 0600);
    if (!rename($temporary, $file)) {
        throw new RuntimeException('Cannot replace token file');
    }
}

function google_has_tokens(array $config): bool
{
    $file = $config['token_file'] ?? '';
    return $file !== '' && is_file($file);
}

/** True only if the stored grant actually includes the required scope. */
function google_has_scope(array $config, string $scope): bool
{
    if (!google_has_tokens($config)) {
        return false;
    }
    $data = json_decode((string) file_get_contents($config['token_file']), true);
    $granted = (string) ($data['scope'] ?? '');
    return in_array($scope, preg_split('/\s+/', trim($granted)) ?: [], true);
}

/** Exchange the stored refresh token for a short-lived access token. */
function google_access_token(array $config): ?string
{
    static $cache = [];
    $key = $config['token_file'] ?? '';
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    if (!google_has_tokens($config)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($config['token_file']), true);
    if (empty($data['refresh_token'])) {
        return null;
    }

    try {
        $response = google_post('https://oauth2.googleapis.com/token', [
            'client_id' => $config['oauth_client_id'] ?? '',
            'client_secret' => $config['oauth_client_secret'] ?? '',
            'refresh_token' => $data['refresh_token'],
            'grant_type' => 'refresh_token',
        ]);
    } catch (RuntimeException $exception) {
        return null; // Expired, revoked, or consent screen in Testing for 7 days.
    }

    $cache[$key] = (string) ($response['access_token'] ?? '');
    return $cache[$key] === '' ? null : $cache[$key];
}

/** Authorized YouTube API call (GET or POST) using a bearer token. */
function yt_api_authorized(array $config, string $resource, array $params, string $method = 'GET', ?array $body = null): array
{
    $accessToken = google_access_token($config);
    if ($accessToken === null) {
        throw new RuntimeException('No valid Google authorization. Sign in again.');
    }

    if ($method === 'GET') {
        $params['key'] = $config['api_key'];
    }
    $url = 'https://www.googleapis.com/youtube/v3/' . $resource . '?' . http_build_query($params);

    $headers = [
        'Authorization: Bearer ' . $accessToken,
        'Accept: application/json',
    ];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_USERAGENT => 'YouTubeMC/1.0',
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode($body ?? [], JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, $options);
    $responseBody = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($responseBody === false) {
        throw new RuntimeException('cURL failed: ' . $error);
    }
    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Invalid API response (HTTP $status): " . substr($responseBody, 0, 300));
    }
    if ($status >= 400 || isset($decoded['error'])) {
        throw new RuntimeException('YouTube API HTTP ' . $status . ': ' . ($decoded['error']['message'] ?? 'unknown'));
    }

    return $decoded;
}

/** @return array<string,mixed> */
function google_post(string $url, array $fields): array
{
    return google_http($url, http_build_query($fields), true);
}

/** @return array<string,mixed> */
function google_get(string $url): array
{
    return google_http($url, null, false);
}

/** @return array<string,mixed> */
function google_http(string $url, ?string $postFields, bool $post): array
{
    $ch = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_USERAGENT => 'YouTubeMC/1.0',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ];
    if ($post) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $postFields;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException('Google request failed: ' . $error);
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("Invalid Google response (HTTP $status)");
    }
    if ($status >= 400 || isset($decoded['error'])) {
        $message = is_array($decoded['error'] ?? null)
            ? ($decoded['error']['message'] ?? 'unknown')
            : (string) ($decoded['error'] ?? 'unknown');
        throw new RuntimeException("Google HTTP $status: $message");
    }
    return $decoded;
}
