# stream-preprocess/pipeline

A composable `file://` read-preprocessing pipeline for PHP. It registers a single `file://` stream wrapper so multiple tools—such as macro compilers, mutation testers, instrumentation libraries, and `final`-stripping utilities—can transform the same file read without overwriting each other or modifying files on disk.

PHP allows only one stream wrapper per protocol (`file://`) at a time. Instead of each tool registering its own wrapper, participating tools register handlers with `Pipe`, select target files with patterns, and execute in deterministic priority order.

> [!NOTE]
> Tools must integrate with `stream-preprocess/pipeline` to share the pipeline; registering a handler replaces any previously active `file://` wrapper rather than merging independent third-party wrappers.

## Pipeline Overview

Only read-only opens (`r` modes without `+`, such as `r` and `rb`, including `include`, `require`, and `file_get_contents()`) enter the pipeline. Write, update, directory, and metadata operations pass straight through to the native filesystem.

```text
file read (r / rb / include / require)
  │
  ├─► No matching pattern ──────────────────────► native fopen()
  │
  ▼
1. before()     Inspect or attach metadata to StreamRequest
  │
  ▼
2. middleware() Wrap execution around the open (cache, short-circuit, fallback)
  │
  ▼
3. Loader       Create a lazy response for the underlying file
  │
  ▼
4. transform()  Modify StreamResponse in Priority order:
                Macro (-100) → Normal (0) → Instrument (100) → Final (200)
```

If no registered handler's pattern matches the path, the pipeline bypasses all handlers and opens the file natively.
The loader opens the file when its response stream is first accessed, if it is still needed after handlers have run.

## Installation

Requires PHP 8.3 or later and has no runtime dependencies.

Install the package with Composer:

```sh
composer require stream-preprocess/pipeline
```

## Usage

### Quick start

Register a transformer during startup before the target file is read. Create `greeting.txt` containing `Hello, world!`:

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

### Composing handlers, patterns, and exclusions

Independent tools and frameworks coordinate through `Priority`, `Pattern`, and `ExtRegistry`:

```php
<?php

use StreamPreprocess\Pipeline\HandlerInterface;
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\StreamRequest;
use StreamPreprocess\Pipeline\StreamResponse;

// Frameworks or apps exclude template extensions once for all Pattern::ext('php') handlers
ExtRegistry::get('php')->exclude('.blade.php');

// 1. Attach request metadata before I/O
Pipe::before(
    static fn (StreamRequest $request): StreamRequest => $request->withAttribute('is_app', str_starts_with($request->path, __DIR__ . '/src')),
    pattern: Pattern::ext('php'),
);

// 2. Wrap the open in middleware (e.g., caching or short-circuiting)
Pipe::middleware(
    static function (StreamRequest $request, HandlerInterface $next): StreamResponse {
        return $next->handle($request);
    },
    pattern: Pattern::ext('php'),
);

// 3. Transform streams in semantic priority order
Pipe::transform(
    static function (StreamResponse $response): StreamResponse {
        // e.g., expand macros before normal transformations
        return $response;
    },
    priority: Priority::Macro,
    pattern: Pattern::ext('php'),
);

Pipe::transform(
    static function (StreamResponse $response): StreamResponse {
        // e.g., strip final modifiers after earlier phases finish
        return $response;
    },
    priority: Priority::Final,
    pattern: Pattern::ext('php'),
);
```

See the [API & Behavior Reference](docs/api.md) for all classes, interfaces, pattern combinators, and lazy stream methods.

### Standalone `Pipeline` and execution runners

To keep pipeline definitions independent of the process-global `file://` wrapper and `ExtRegistry`, build a `Pipeline` instance with local exclusions and pass it to the execution mode you need:

```php
<?php

use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Runner\AutoloaderRunner;
use StreamPreprocess\Pipeline\Runner\BuildRunner;

$pipeline = (new Pipeline())
    ->exclude('php', '.blade.php')
    ->transform($transformer, pattern: Pattern::ext('php'));

// 1. Stream wrapper mode (process-global file:// interception)
Pipe::attach($pipeline);

// 2. Ahead-of-time build mode (writes transformed tree to disk)
(new BuildRunner($pipeline))->buildDirectory(__DIR__ . '/src', __DIR__ . '/build/src');

// 3. Autoloader mode (hooks class autoloading without replacing file://)
$autoloader = new AutoloaderRunner($pipeline, $composerLoader->findFile(...), __DIR__ . '/var/cache');
$autoloader->register();
```

See [Standalone Pipeline](docs/api.md#standalone-pipeline-pipeline), [Build Runner](docs/api.md#build-runner-runnerbuildrunner), and [Autoloader Runner](docs/api.md#autoloader-runner-runnerautoloaderrunner) for details and mode-specific caveats.

## Key Behaviors & Caveats

- **Read-only interception**: Writable and read/write modes (`w`, `a`, `c`, `x`, and any `+` mode such as `r+`) bypass all handlers and operate directly on the native filesystem.
- **Process-global wrapper & `Pipe::reset()`**: Registering the first handler replaces PHP's `file://` wrapper process-wide. Call `Pipe::reset()` during test teardown or worker cleanup to clear handlers and `ExtRegistry` exclusions and restore PHP's native `file://` wrapper (any custom wrapper active before the pipeline is not restored).
- **OPcache & preloading**: Register handlers before affected PHP files are loaded. PHP may execute scripts already compiled in OPcache without invoking the `file://` wrapper; preloaded definitions are already available. See [OPcache and Preloading](docs/api.md#opcache-and-preloading).
- **Fibers & warnings**: Reads use per-fiber re-entrancy tracking and snapshots, but a Fiber suspended during native I/O can allow another Fiber to bypass the pipeline. Failed native opens can also emit two warnings. See [Runtime Caveats and Edge Cases](docs/api.md#runtime-caveats-and-edge-cases).

## Documentation

- [API & Behavior Reference](docs/api.md) — public API reference, execution ordering, pattern rules, stream semantics, OPcache, Fibers, and error handling.
- [Pipeline Design](docs/DESIGN.md) — design rationale for the pipeline.
- [Architecture](https://github.com/stream-preprocess/stream-preprocess/blob/master/docs/architecture.md) — package relationships and the direction of the ecosystem.

## Support

Report bugs and request features in the [monorepo issue tracker](https://github.com/stream-preprocess/stream-preprocess/issues). For security vulnerabilities, see the [security policy](https://github.com/stream-preprocess/.github/blob/master/SECURITY.md).

## Development

See the monorepo's [contributing guide](https://github.com/stream-preprocess/stream-preprocess/blob/master/CONTRIBUTING.md) for setup and development instructions.

## License

Licensed under the [MIT License](LICENSE).
