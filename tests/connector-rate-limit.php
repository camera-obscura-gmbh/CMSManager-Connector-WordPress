<?php
declare(strict_types=1);

namespace CMSManager\ConnectorV1 {
    // Fix the time for deterministic tests at minute boundaries.
    function time(): int
    {
        return 600;
    }
}

namespace {
    use function CMSManager\ConnectorV1\acquireStatusSlot;
    use function CMSManager\ConnectorV1\authorize;
    use function CMSManager\ConnectorV1\newToken;
    use function CMSManager\ConnectorV1\rateDirectory;
    use function CMSManager\ConnectorV1\tokenHash;

    define('ABSPATH', true);
    require __DIR__ . '/../api/connector-v1.php';

    function checkStatus(array $result, int $expected): void
    {
        if ($result[0] !== $expected) {
            throw new \RuntimeException("Expected $expected, got " . $result[0]);
        }
    }

    $secret = 'synthetic-timing-fixture';
    $token = newToken();
    $hash = tokenHash($token);
    $good = 'Bearer ' . $token;
    $invalid = 'Bearer ' . newToken();
    $remote = '2001:db8::1';

    checkStatus(authorize(false, true, $hash, $good, $secret, $remote), 403);
    checkStatus(authorize(true, false, $hash, $good, $secret, $remote), 403);
    for ($i = 0; $i < 30; ++$i) {
        checkStatus(authorize(true, true, $hash, $invalid, $secret, $remote), 401);
    }
    checkStatus(authorize(true, true, $hash, $invalid, $secret, '2001:0db8:0:0:0:0:0:1'), 429);

    for ($i = 0; $i < 30; ++$i) {
        checkStatus(authorize(true, true, $hash, $good, $secret, $remote), 200);
    }
    checkStatus(authorize(true, true, $hash, $good, $secret, '192.0.2.1'), 429);
    checkStatus(authorize(true, true, $hash, $invalid, $secret, ''), 401);
    checkStatus(authorize(true, true, $hash, $good, $secret . ':second-site', $remote), 200);
    checkStatus(authorize(true, true, $hash, $good, '', $remote), 503);

    $brokenSecret = $secret . ':broken-storage';
    $directory = rateDirectory($brokenSecret);
    if ($directory === null || !rmdir($directory) || !touch($directory)) {
        throw new \RuntimeException('Could not simulate inaccessible limiter storage');
    }
    checkStatus(authorize(true, true, $hash, $good, $brokenSecret, $remote), 503);
    if (acquireStatusSlot($brokenSecret) !== 503) {
        throw new \RuntimeException('Status processing must fail closed when slot storage is unavailable');
    }

    $slots = [];
    for ($i = 0; $i < 4; ++$i) {
        $slot = acquireStatusSlot($secret);
        if (!is_resource($slot)) {
            throw new \RuntimeException('Expected an available status slot');
        }
        $slots[] = $slot;
    }
    if (acquireStatusSlot($secret) !== 429) {
        throw new \RuntimeException('Expected parallel status requests to be limited');
    }
    fclose(array_pop($slots));
    $slot = acquireStatusSlot($secret);
    if (!is_resource($slot)) {
        throw new \RuntimeException('Expected a released status slot to be reusable');
    }
    fclose($slot);
    foreach ($slots as $slot) {
        fclose($slot);
    }

    echo "Separate request limits and status slots passed.\n";
}
