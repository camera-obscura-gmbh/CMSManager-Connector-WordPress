<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace CMSManager\ConnectorV1;

function newToken(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function tokenHash(string $token): string
{
    return hash('sha256', $token);
}

function utc(int $seconds = 0): ?string
{
    return $seconds > 0 ? gmdate('Y-m-d\TH:i:s\Z', $seconds) : null;
}

function plainText(mixed $value, int $limit = 128): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $text = trim(strip_tags($value));
    if ($text === '' || preg_match('/^.{1,' . $limit . '}/us', $text, $match) !== 1) {
        return null;
    }
    return $match[0];
}

/**
 * Bound storage and serialize concurrent requests in each slot. Use only the
 * server-provided client address and keep rate state outside the CMS web root.
 */
function rateLimit(string $siteSecret, string $remote): int
{
    if ($siteSecret === '') {
        return 503;
    }
    $directory = sys_get_temp_dir() . '/cmsmanager-' . hash_hmac('sha256', __DIR__, $siteSecret);
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        return 503;
    }
    if (is_link($directory) || !is_writable($directory)) {
        return 503;
    }
    $bucket = substr(hash_hmac('sha256', $remote, $siteSecret), 0, 2);
    $file = @fopen($directory . '/' . $bucket, 'c+b');
    if ($file === false) {
        return 503;
    }
    try {
        if (!flock($file, LOCK_EX)) {
            return 503;
        }
        $window = intdiv(time(), 60);
        $state = explode(':', (string) fread($file, 64), 2);
        $count = (int) ($state[0] ?? -1) === $window ? (int) ($state[1] ?? 0) : 0;
        if ($count >= 30) {
            return 429;
        }
        rewind($file);
        $record = $window . ':' . ($count + 1);
        if (fwrite($file, $record) !== strlen($record) || !ftruncate($file, strlen($record)) || !fflush($file)) {
            return 503;
        }
        return 200;
    } finally {
        fclose($file);
    }
}

/** @return array{0:int,1:string,2:string} */
function authorize(bool $https, bool $enabled, string $storedHash, string $authorization, string $siteSecret, string $remote): array
{
    if (!$https) {
        return [403, 'https_required', 'HTTPS is required.'];
    }
    $limit = rateLimit($siteSecret, $remote);
    if ($limit === 429) {
        return [429, 'rate_limit', 'Too many requests.'];
    }
    if ($limit !== 200) {
        return [503, 'rate_limit_unavailable', 'Rate limiting is unavailable.'];
    }
    if (!$enabled) {
        return [403, 'connector_disabled', 'The connector is disabled.'];
    }
    $validHeader = preg_match('/^Bearer ([A-Za-z0-9_-]{43})$/iD', $authorization, $match) === 1;
    $validHash = preg_match('/^[a-f0-9]{64}$/D', $storedHash) === 1;
    $matches = hash_equals($validHash ? $storedHash : str_repeat('0', 64), tokenHash($match[1] ?? ''));
    return $validHeader && $validHash && $matches
        ? [200, '', ''] : [401, 'invalid_token', 'The bearer token is missing or invalid.'];
}
