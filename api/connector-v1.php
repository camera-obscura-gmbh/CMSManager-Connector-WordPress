<?php
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace CMSManager\ConnectorV1;

defined('ABSPATH') || exit;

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

function rateDirectoryPath(string $siteSecret): string
{
    return sys_get_temp_dir() . '/cmsmanager-' . hash_hmac('sha256', __DIR__, $siteSecret);
}

function rateDirectory(string $siteSecret): ?string
{
    if ($siteSecret === '') {
        return null;
    }
    $directory = rateDirectoryPath($siteSecret);
    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        return null;
    }
    return !is_link($directory) && is_writable($directory) ? $directory : null;
}

function rateLimit(string $siteSecret, bool $authenticated, string $remote): int
{
    $directory = rateDirectory($siteSecret);
    if ($directory === null) {
        return 503;
    }
    // Unknown clients share a fixed set of slots. Valid credentials use a separate site-wide budget.
    $address = filter_var($remote, FILTER_VALIDATE_IP) ? inet_pton($remote) : '';
    $bucket = $authenticated ? 'authenticated' : substr(hash_hmac('sha256', $address, $siteSecret), 0, 2);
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

/** @return resource|429|503 A request owns the slot until it closes the file. */
function acquireStatusSlot(string $siteSecret): mixed
{
    $directory = rateDirectory($siteSecret);
    if ($directory === null) {
        return 503;
    }
    for ($slot = 0; $slot < 4; ++$slot) {
        $file = @fopen($directory . '/status-' . $slot, 'c+b');
        if ($file === false) {
            return 503;
        }
        if (flock($file, LOCK_EX | LOCK_NB, $busy)) {
            return $file;
        }
        fclose($file);
        if (!$busy) {
            return 503;
        }
    }
    return 429;
}

/** @return array{0:int,1:string,2:string} */
function rateError(int $status): array
{
    return $status === 429
        ? [429, 'rate_limit', 'Too many requests.']
        : [503, 'rate_limit_unavailable', 'Rate limiting is unavailable.'];
}

/** @return array{0:int,1:string,2:string} */
function authorize(bool $https, bool $enabled, string $storedHash, string $authorization, string $siteSecret, string $remote): array
{
    if (!$https) {
        return [403, 'https_required', 'HTTPS is required.'];
    }
    if (!$enabled) {
        return [403, 'connector_disabled', 'The connector is disabled.'];
    }
    $match = [];
    $validHeader = strlen($authorization) === 50 && preg_match('/^Bearer ([A-Za-z0-9_-]{43})$/iD', $authorization, $match) === 1;
    $validHash = preg_match('/^[a-f0-9]{64}$/D', $storedHash) === 1;
    $matches = hash_equals($validHash ? $storedHash : str_repeat('0', 64), tokenHash($match[1] ?? ''));
    $authenticated = $validHeader && $validHash && $matches;
    $limit = rateLimit($siteSecret, $authenticated, $remote);
    if ($limit !== 200) {
        return rateError($limit);
    }
    return $authenticated
        ? [200, '', ''] : [401, 'invalid_token', 'The bearer token is missing or invalid.'];
}
