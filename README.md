# Stream Preprocess Pipeline

A composable file access layer for PHP. It combines independently registered preprocessors in a single `file://` stream wrapper, so multiple tools can participate in the same file read.

PHP allows only one wrapper to be registered for a protocol at a time. Instead of each preprocessor replacing the `file://` wrapper, this package provides a shared pipeline: handlers select files by path, run in priority order, and pass their results to the next stage. A read can therefore combine transformations such as source rewriting and instrumentation without changing the file on disk.

The pipeline supports request preprocessing, middleware, and response transformation. Middleware can wrap or short-circuit a read; otherwise, the underlying file is opened lazily and matching transformers can modify the resulting stream. The wrapper delegates write and update operations to the native filesystem.

## Motivation

Tools such as Go! AOP, Infection, and BypassFinals have independently implemented ways to intercept file reads and transform source code. When such tools each manage their own `file://` wrapper, combining them can be difficult.

This project aims to provide a framework with a consistent API for these kinds of file preprocessing, so tools can contribute their behavior to a shared, composable pipeline. Existing tools need to integrate with the pipeline to use that shared API; registering the pipeline does not automatically combine independently registered wrappers.

## Installation

Requires PHP 8.3 or later.

```sh
composer require stream-preprocess/pipeline
```

## Usage

Create a file named `greeting.txt` containing `Hello, world!`. Register a transformer during application startup, before the files it should process are read:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\StreamResponse;

Pipe::transform(
    static function (StreamResponse $response): StreamResponse {
        $contents = stream_get_contents($response->getStream());
        if ($contents === false) {
            throw new RuntimeException('Could not read the stream.');
        }

        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Could not create a temporary stream.');
        }

        fwrite($stream, str_replace('world', 'pipeline', $contents));
        rewind($stream);

        return $response->withResource($stream);
    },
    pattern: Pattern::suffix('greeting.txt'),
);

// Later in the same process:
echo file_get_contents(__DIR__ . '/greeting.txt'); // Hello, pipeline!
```

The transformer changes the contents returned to the reader; it does not modify the file. Registering a handler installs the pipeline's `file://` wrapper for the current PHP process. Use a pattern to limit which files a handler processes. See [the design document](docs/DESIGN.md) for patterns, priorities, middleware, and other API details.

## File modes and reset

Only read-only modes beginning with `r` pass through the pipeline. Write, append, create, and update modes—including modes containing `+`, such as `r+`—bypass the handlers and use the native file stream. For example, `file_put_contents()` updates the file normally while the pipeline is registered.

`Pipe::reset()` removes all registered handlers, clears extension exclusions, and restores PHP's native `file://` wrapper. It affects the whole process, so call it when the pipeline is no longer needed, such as during test or worker cleanup. It does not restore a custom wrapper that was registered before the pipeline.

## File open warnings

While the pipeline wrapper is registered, a failed native file open can produce both the underlying `fopen()` warning and a wrapper failure warning. See [the design document](docs/DESIGN.md) for details.

## Fibers

The wrapper and registered handlers are shared by all fibers in the process. A handler can suspend while another fiber reads through the pipeline. In-progress reads continue with the registrations and extension exclusions captured at the start of pattern evaluation.

The pipeline temporarily restores PHP's native `file://` wrapper while performing native file operations. If user code invoked during one of those operations—for example, an error handler—suspends its fiber, another fiber can read directly through the native wrapper and bypass the pipeline. Avoid suspending from such callbacks while the pipeline is active.

## OPcache

Register preprocessors before the files they should transform are loaded. When OPcache already contains a compiled script, PHP may execute the cached script without invoking the `file://` wrapper, so registered preprocessors will not run for that script. This can also happen when the cache was populated by an earlier request. The pipeline does not change OPcache settings or invalidate cached scripts automatically.

### Invalidate a known script

When OPcache is enabled and the path is known, invalidate that script before it is included or required:

```php
$path = __DIR__ . '/example.php';

if (!opcache_invalidate($path, true)) {
    throw new RuntimeException('Could not invalidate the cached script.');
}

// Register the preprocessor before loading the script.
```

The `true` argument forces invalidation even when the file has not changed. This affects the specified script in the shared cache rather than resetting the entire cache. Another request can cache the script again, so a one-time invalidation does not guarantee that later reads pass through the pipeline. OPcache API access can also be restricted, and a successful return can mean that there was no cached entry. See [the PHP manual](https://www.php.net/manual/en/function.opcache-invalidate.php).

### Disable OPcache for the current execution

To avoid cached scripts bypassing preprocessing during the current request or CLI execution, disable OPcache before the affected scripts are loaded:

```php
if (function_exists('opcache_get_status') && ini_get('opcache.enable') !== '0') {
    if (ini_set('opcache.enable', '0') === false) {
        throw new RuntimeException('Could not disable OPcache.');
    }
}

// Register the preprocessors before loading the affected scripts.
```

This does not clear the shared cache, but it disables OPcache for the entire current execution, including unrelated scripts. PHP does not allow it to be re-enabled with `ini_set()` during that execution; `Pipe::reset()` does not re-enable it. In a long-running CLI process, the setting therefore remains disabled for the rest of that process. See [the PHP manual](https://www.php.net/manual/en/opcache.configuration.php#ini.opcache.enable).

Neither approach transforms code that has already been loaded or definitions made available through PHP preloading. Choose the strategy appropriate for the application and its deployment environment.

## Copyright

This package is licensed under MIT License.

```
MIT License

Copyright (c) 2026 PHP Stream Preprocess Contributors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```
