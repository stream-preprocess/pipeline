<?php

declare(strict_types=1);

use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\StreamResponse;

require dirname(__DIR__, 5) . '/vendor/autoload.php';

if (!isset($argv[1], $argv[2], $argv[3])) {
    throw new InvalidArgumentException('Expected include path, require path, and cache mode.');
}

[$script, $includePath, $requirePath, $mode] = $argv;
$status = opcache_get_status(false);
if ($status === false || ($status['opcache_enabled'] ?? null) !== true) {
    throw new RuntimeException('OPcache is not enabled.');
}

if ($mode === 'warm') {
    if (!opcache_compile_file($includePath) || !opcache_compile_file($requirePath)) {
        throw new RuntimeException('Could not cache the fixture scripts.');
    }
}
$cachedBefore = [opcache_is_script_cached($includePath), opcache_is_script_cached($requirePath)];
$calls = 0;
Pipe::transform(static function (StreamResponse $response) use (&$calls): StreamResponse {
    ++$calls;
    $source = stream_get_contents($response->getStream());
    if ($source === false) {
        throw new RuntimeException('Could not read fixture source.');
    }
    $stream = fopen('php://temp', 'w+');
    if ($stream === false || fwrite($stream, str_replace('original', 'transformed', $source)) === false || !rewind($stream)) {
        throw new RuntimeException('Could not create transformed stream.');
    }

    return $response->withResource($stream);
}, pattern: Pattern::anyOf(Pattern::suffix($includePath), Pattern::suffix($requirePath)));

try {
    $GLOBALS['opcache_fixture_events'] = [];
    $firstInclude = include $includePath;
    $secondInclude = include $includePath;
    $firstRequire = require_once $requirePath;
    $secondRequire = require_once dirname($requirePath) . '/./' . basename($requirePath);
} finally {
    Pipe::reset();
}

echo json_encode([
    'enabled' => $status['opcache_enabled'],
    'cached_before' => $cachedBefore,
    'includes' => [$firstInclude, $secondInclude],
    'requires' => [$firstRequire, $secondRequire],
    'events' => $GLOBALS['opcache_fixture_events'],
    'transforms' => $calls,
], JSON_THROW_ON_ERROR);
