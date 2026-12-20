# API & Behavior Reference

This document describes the public API of `stream-preprocess/pipeline` (`StreamPreprocess\Pipeline`) and the runtime semantics developers should understand when registering handlers, writing transformers or middleware, and managing process state.

## Table of Contents

- [Requirements](#requirements)
- [Execution Model](#execution-model)
  - [When the Pipeline Runs](#when-the-pipeline-runs)
  - [Execution Order](#execution-order)
  - [Middleware Wrapping Order](#middleware-wrapping-order)
- [Registration & Lifecycle (`Pipe`)](#registration--lifecycle-pipe)
- [Standalone Pipeline (`Pipeline`)](#standalone-pipeline-pipeline)
- [Build Runner (`Runner\BuildRunner`)](#build-runner-runnerbuildrunner)
- [Autoloader Runner (`Runner\AutoloaderRunner`)](#autoloader-runner-runnerautoloaderrunner)
- [Priority Phases (`Priority`)](#priority-phases-priority)
- [Request & Response (`StreamRequest`, `StreamResponse`)](#request--response-streamrequest-streamresponse)
  - [`StreamRequest`](#streamrequest)
  - [`StreamResponse`](#streamresponse)
  - [Handler Interfaces](#handler-interfaces)
- [Path Matching & Exclusions](#path-matching--exclusions)
  - [`Pattern` and Built-in Patterns](#pattern-and-built-in-patterns)
  - [`ExtRegistry`](#extregistry)
  - [Custom Patterns](#custom-patterns)
- [Filesystem, Include, and Stream Semantics](#filesystem-include-and-stream-semantics)
  - [Include and `require_once` Identity](#include-and-require_once-identity)
  - [`stream_cast()`, `stream_select()`, and `flock()`](#stream_cast-stream_select-and-flock)
  - [Lazy Responses Evaluated After `Pipe::reset()`](#lazy-responses-evaluated-after-pipereset)
- [Runtime Caveats and Edge Cases](#runtime-caveats-and-edge-cases)
  - [OPcache and Preloading](#opcache-and-preloading)
  - [Re-entrancy and Fibers](#re-entrancy-and-fibers)
  - [Warnings and Native Open Failures](#warnings-and-native-open-failures)
- [Internal Types](#internal-types)

---

## Requirements

- PHP `^8.3`
- Zero runtime Composer dependencies

## Execution Model

### When the Pipeline Runs

When the pipeline's `file://` stream wrapper is active, a `stream_open()` call (triggered by `fopen()`, `file_get_contents()`, `include`, `require`, etc.) passes through the pipeline only when **all** of the following hold:

1. **Read-only mode**: `$mode` begins with `'r'` and does not contain `'+'` (e.g., `'r'`, `'rb'`, `'rt'`). Any write, append, create, or update mode (`w`, `a`, `c`, `x`, `r+`, `rb+`, etc.) bypasses all handlers and opens the native file directly.
2. **Non-reentrant open in the current Fiber**: Opening a file synchronously from inside an active pipeline handler or pattern (e.g., reading a cache file or triggering Composer autoloading) bypasses the pipeline and opens natively to prevent infinite recursion.
3. **At least one matching handler**: If no registered `before`, `middleware`, or `transform` handler matches the path, the wrapper falls back directly to native `fopen()`.

Directory operations (`opendir`, `readdir`, `rewinddir`, `closedir`) and filesystem/metadata calls (`stat`, `lstat`, `touch`, `chmod`, `chown`, `chgrp`, `unlink`, `rename`, `mkdir`, `rmdir`) always delegate directly to the native filesystem.

### Execution Order

For a matching read:

1. **Snapshot & match**: The pipeline snapshots current `ExtRegistry` exclusions and filters all registered handlers whose pattern matches `$path` (each handler's pattern is evaluated once per read).
2. **Sort**: Matching handlers are sorted ascending by `[priority, registrationOrder]`.
3. **`before` stage**: Matching `before` handlers run sequentially in sorted order, receiving and returning `StreamRequest`. The pipeline has not opened the target file yet, although handlers may perform their own I/O.
4. **`middleware` stage**: Matching `middleware` handlers wrap the terminal handler (PSR-15 style).
5. **Terminal loader**: Creates a `StreamResponse::fromLazy(...)` factory for the native file; creating the response does not open it. If middleware short-circuits without calling `$next->handle($request)`, neither the loader nor downstream `transform` handlers run.
6. **`transform` stage**: Matching `transform` handlers run sequentially in sorted order, receiving and returning `StreamResponse`.
7. **Stream materialization**: `FileStreamWrapper::stream_open()` calls `$response->getStream()` to obtain the final PHP stream resource. If the final response still uses the loader's lazy factory, this opens the underlying file unless a handler already did so. A replacement response can avoid the native open entirely.

Patterns are evaluated against the original path before any `before` handler runs. If a handler returns a request with a different path, the pipeline does not match the handlers again.

### Middleware Wrapping Order

Because handlers are sorted ascending by `[priority, registrationOrder]` and wrapped around the terminal handler from last to first, **lower-priority (or earlier-registered) middleware sits on the outside**:

- Outer middleware's pre-`$next->handle()` logic runs **first**.
- Inner middleware's pre-`$next->handle()` logic runs **closer to the loader/transformers**.
- Post-`$next->handle()` logic unwinds in reverse (innermost first, outermost last).

For example, given middlewares registered with priorities `10` (`late`), `0` (`first`), and `0` (`second`), the execution trace is:

```text
first (before) → second (before) → late (before) → [Loader + transform()] → late (after) → second (after) → first (after)
```

---

## Registration & Lifecycle (`Pipe`)

Namespace: `StreamPreprocess\Pipeline\Pipe` (`final class`)

```php
public static function before(
    \Closure $before,
    int|Priority $priority = Priority::Normal,
    ?PathPatternInterface $pattern = null,
): void
```
Registers a pre-processing closure with signature `Closure(StreamRequest): StreamRequest`. Runs before middleware and before the pipeline opens the target file; the closure can perform its own I/O.

```php
public static function middleware(
    MiddlewareInterface|\Closure $middleware,
    int|Priority $priority = Priority::Normal,
    ?PathPatternInterface $pattern = null,
): void
```
Registers an around-processing middleware (`MiddlewareInterface` or `Closure(StreamRequest, HandlerInterface): StreamResponse`).

```php
public static function transform(
    TransformerInterface|\Closure $transformer,
    int|Priority $priority = Priority::Normal,
    ?PathPatternInterface $pattern = null,
): void
```
Registers a post-processing transformer (`TransformerInterface` or `Closure(StreamResponse): StreamResponse`).

```php
public static function matches(?PathPatternInterface $pattern, string $path): bool
```
Evaluates `$pattern` against `$path` using the pipeline's `ExtRegistry`-aware matching rules. A `null` pattern matches every path. Captures a snapshot of `ExtRegistry` exclusions at the start of the call.

```php
public static function reset(): void
```
Clears all registered handlers, resets `ExtRegistry` exclusions, and restores PHP's native `file://` wrapper if the pipeline wrapper is registered.

### Process-Global Wrapper Side Effects

- The first call to `Pipe::before()`, `Pipe::middleware()`, or `Pipe::transform()` unregisters PHP's current `file://` wrapper and registers `FileStreamWrapper`.
- If another custom `file://` wrapper was registered before `Pipe`, it is replaced. `Pipe::reset()` restores PHP's built-in `plainfile` wrapper—it does **not** restore a previously registered custom wrapper.
- Call `Pipe::reset()` in test `tearDown()` hooks or long-running worker cleanup when the pipeline should no longer intercept reads.

---

## Standalone Pipeline (`Pipeline`)

Namespace: `StreamPreprocess\Pipeline\Pipeline` (`final class`)

`Pipeline` provides an instantiable, runner-agnostic pipeline definition. Unlike `Pipe`, it never registers a global `file://` stream wrapper and does not read from the process-global `ExtRegistry`.

```php
$pipeline = (new Pipeline())
    ->exclude('php', '.blade.php')
    ->before($before, Priority::Normal, Pattern::ext('php'))
    ->middleware($middleware, Priority::Normal, Pattern::ext('php'))
    ->transform($transformer, Priority::Final, Pattern::ext('php'));
```

- **Registration & local exclusions** (all return `$this` for chaining):
  - `before(Closure $before, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): self`
  - `middleware(MiddlewareInterface|Closure $middleware, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): self`
  - `transform(TransformerInterface|Closure $transformer, int|Priority $priority = Priority::Normal, ?PathPatternInterface $pattern = null): self`
  - `exclude(string $extension, string $suffix): self` — registers a local suffix exclusion for `Pattern::ext()` matching on this instance (normalizes leading `.` and case, matching `ExtRegistry` rules).
  - `reset(): void` — clears all handlers and local exclusions on this instance without affecting other `Pipeline` instances, `Pipe`, or `ExtRegistry`.
- **Matching & execution**:
  - `matches(?PathPatternInterface $pattern, string $path): bool` — evaluates `$pattern` using this instance's local exclusions (`null` matches every path).
  - `resolve(string $path, HandlerInterface $loader): ?HandlerInterface` — matches handlers against `$path` using a snapshot of current registrations and local exclusions. Returns `null` when no handler matches (allowing callers such as autoloaders or builders to take a fast bypass path), or a reusable `HandlerInterface` wrapping `$loader`.
  - `process(StreamRequest $request, HandlerInterface $loader): StreamResponse` — runs matching handlers for `$request`, or delegates directly to `$loader->handle($request)` when no handler matches.
- **Attaching to the `file://` stream wrapper**:
  - `Pipe::attach(Pipeline $pipeline): void` — installs the `file://` wrapper (if not already registered) and routes `file://` reads and `Pipe::matches()` through `$pipeline` (using `$pipeline`'s local exclusions, superseding any prior static `Pipe` registrations until `Pipe::reset()`).
  - Calling `Pipe::before()`, `Pipe::middleware()`, or `Pipe::transform()` while a `Pipeline` is attached throws `LogicException`.
  - Calling `Pipe::reset()` detaches `$pipeline` and restores PHP's native `file://` wrapper without clearing `$pipeline`'s own handlers or exclusions, allowing the same `Pipeline` instance to be reused.

Because `Pipeline` does not own the underlying source I/O, callers provide the terminal `HandlerInterface $loader` and remain responsible for closing any underlying resources opened by `$loader` if downstream handlers replace the returned stream.

---

## Build Runner (`Runner\BuildRunner`)

Namespace: `StreamPreprocess\Pipeline\Runner`

`BuildRunner` executes a standalone `Pipeline` ahead-of-time (AOT) against individual files or entire directory trees without registering the `file://` stream wrapper.

```php
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Runner\BuildRunner;
use StreamPreprocess\Pipeline\Runner\UnmatchedFilePolicy;

$pipeline = (new Pipeline())
    ->exclude('php', '.blade.php')
    ->transform($transformer, pattern: Pattern::ext('php'));

$runner = new BuildRunner($pipeline, UnmatchedFilePolicy::Copy);
$result = $runner->buildDirectory(__DIR__ . '/src', __DIR__ . '/build/src');
```

- **`BuildRunner::__construct(Pipeline $pipeline, UnmatchedFilePolicy $unmatched = UnmatchedFilePolicy::Copy)`**:
  - `UnmatchedFilePolicy::Copy` (default): copies unmatched files atomically to the output directory so relative includes and non-PHP assets continue to work from the built tree.
  - `UnmatchedFilePolicy::Skip`: omits unmatched files from the output.
- **`buildFile(string $sourcePath, string $targetPath): BuildFileOutcome`**:
  - Builds a single file and returns `BuildFileOutcome::Transformed`, `Copied`, or `Skipped`.
  - Writes outputs through a temporary file in the target directory (respecting the process `umask`, and preserving source permissions on `Copied` files) and atomically renames it into place. On failure, the temporary file is removed and any existing target file remains intact.
  - Rejects unreadable/missing source files, empty or directory target paths, and in-place overwrites (`$sourcePath` resolving to the same file as `$targetPath`) with `InvalidArgumentException`.
  - Reads source files bypassing any active global `Pipe` stream wrapper, and closes both the final stream and any underlying source handles opened by the internal file loader.
- **`buildDirectory(string $sourceDir, string $targetDir): BuildResult`**:
  - Recursively processes files in deterministic sorted relative-path order and returns a `BuildResult` (`$transformed`, `$copied`, `$skipped` lists of `/`-normalized relative paths).
  - Rejects missing source directories, empty or file target paths, and target directories that are the same as or nested inside `$sourceDir` (including after normalizing `.` / `..` segments) with `InvalidArgumentException`.
  - Symlinked directories inside `$sourceDir` are not traversed; symlinked files are dereferenced into regular output files; empty subdirectories are not recreated.
  - Files are written incrementally as they succeed; if an error occurs mid-build, earlier files remain written in `$targetDir`. Pre-existing unrelated files in `$targetDir` are not deleted—clean the output directory beforehand if a clean rebuild is required.
- **`__FILE__`, `__DIR__`, and stack traces**:
  - Built files are plain PHP files executed from `$targetDir`, so `__FILE__`, `__DIR__`, and stack traces reflect the built output paths.

---

## Autoloader Runner (`Runner\AutoloaderRunner`)

Namespace: `StreamPreprocess\Pipeline\Runner`

`AutoloaderRunner` intercepts class loading through a standalone `Pipeline` without registering the global `file://` stream wrapper.

```php
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pipeline;
use StreamPreprocess\Pipeline\Runner\AutoloaderRunner;

/** @var \Composer\Autoload\ClassLoader $composerLoader */
$pipeline = (new Pipeline())
    ->transform($transformer, pattern: Pattern::ext('php'));

$runner = new AutoloaderRunner(
    $pipeline,
    $composerLoader->findFile(...),
    __DIR__ . '/var/cache/preprocess',
);
$runner->register();
```

- **`AutoloaderRunner::__construct(Pipeline $pipeline, Closure $fileResolver, string $cacheDir)`**:
  - `$fileResolver` has signature `Closure(string): (string|false|null)`, matching Composer's `ClassLoader::findFile(...)` directly with zero Composer dependency.
  - Throws `InvalidArgumentException` if `$cacheDir` is empty/whitespace or points to an existing regular file.
- **`register(bool $prepend = true): void` / `unregister(): void` / `isRegistered(): bool`**:
  - Prepends the autoloader by default so it runs ahead of existing autoloaders such as Composer. Both `register()` and `unregister()` are idempotent.
- **`loadClass(string $class): bool`**:
  - Returns `false` without invoking `$fileResolver` if `$class` is already declared (class, interface, trait, or enum), or if a transformation is already in progress on the current Fiber (per-Fiber re-entrancy guard, allowing handler dependencies such as `nikic/php-parser` to be loaded normally by the underlying autoloader).
  - Returns `false` (delegating to subsequent autoloaders) if `$fileResolver` returns `false`, `null`, an empty string, or a non-existent path.
  - When no handler matches (`Pipeline::resolve()` returns `null`), requires the original file directly without touching `$cacheDir`.
  - When handlers match, transforms the source, writes it atomically to a content-addressed file in `$cacheDir` (skipping the write when an identical cached file already exists), and requires the cached file in an isolated static scope after leaving the re-entrancy guard (so parent classes and implemented interfaces loaded during `require_once` are still preprocessed). Transformation errors propagate without leaving partial cache files behind.
  - Returns `true` only if `$class` is declared after requiring the file.
- **Scope & caveats**:
  - Only autoloaded class/interface/trait/enum files are intercepted; raw `include`/`require` calls and non-class function files are not covered.
  - Transformed classes are required from `$cacheDir`, so `__FILE__` and `__DIR__` inside transformed classes reflect the cached file path, whereas unmatched classes retain their original path.

---

## Priority Phases (`Priority`)

Namespace: `StreamPreprocess\Pipeline\Priority` (`enum Priority: int`)

```php
enum Priority: int
{
    case Macro = -100;
    case Normal = 0;
    case Instrument = 100;
    case Final = 200;
}
```

- **Named phases** let independent tools compose by semantic role without knowing about each other:
  - `Macro` (`-100`): syntax extensions, macro expansion, DSL compilation.
  - `Normal` (`0`): general source/stream transformations (e.g., mutation testing).
  - `Instrument` (`100`): runtime instrumentation, coverage, contract assertions.
  - `Final` (`200`): final constraint removal (e.g., stripping `final`) so it applies to code generated or modified by earlier phases.
- **Fine-grained ordering**: All registration methods (`before`, `middleware`, `transform`) accept `int|Priority`. Pass integers such as `Priority::Normal->value + 10` to order relative to a phase.
- **Tie-breaking**: Handlers with equal integer priority run in registration order.

---

## Request & Response (`StreamRequest`, `StreamResponse`)

### `StreamRequest`

Namespace: `StreamPreprocess\Pipeline\StreamRequest` (`final readonly class`)

```php
public function __construct(
    public string $path,
    public string $mode = 'r',
    public int $options = 0,
    private array $attributes = [],
    public mixed $context = null,
)
```

- **Public properties**:
  - `$path` (`string`): path passed to `stream_open()` (may include `file://` or be relative).
  - `$mode` (`string`): open mode (e.g., `'r'`, `'rb'`).
  - `$options` (`int`): PHP stream open flags bitmask (e.g., `STREAM_USE_PATH`).
  - `$context` (`resource|null`): stream context resource if provided by the caller, or `null`.
- **Attributes**:
  - `getAttribute(string $name, mixed $default = null): mixed`
  - `withAttribute(string $name, mixed $value): self` (returns a new `StreamRequest` instance without mutating the original).

### `StreamResponse`

Namespace: `StreamPreprocess\Pipeline\StreamResponse` (`final class`)

- **Construction**:
  - `StreamResponse::fromResource(mixed $resource): self` — wraps an open PHP stream resource. Throws `InvalidArgumentException` if `$resource` is not an open resource. The runtime check does not verify the resource's type; callers must provide a stream.
  - `StreamResponse::fromLazy(Closure $resourceFactory): self` — wraps a `Closure(): resource` evaluated on the first `getStream()` call.
- **Accessing the stream**:
  - `getStream(): mixed` — returns the stream `resource`.
    - Evaluates the lazy factory on first access and caches the resulting resource (releasing the closure reference afterward).
    - If the lazy factory throws, the exception propagates and the failure is **not** cached (subsequent calls retry the factory).
    - If the factory returns a non-resource or closed resource, throws `RuntimeException` (`'Resource is invalid or closed.'`) and retries the factory on the next call. If a previously cached resource has been closed, it throws the same exception without retrying the already-released factory.
- **Immutability & attributes**:
  - `getAttribute(string $name, mixed $default = null): mixed`
  - `withAttribute(string $name, mixed $value): self` — clones the response with the updated attribute **without** triggering lazy stream evaluation.
  - `withResource(mixed $resource): self` — returns a new response wrapping `$resource` and preserving existing attributes, **without** evaluating an existing lazy factory. Throws `InvalidArgumentException` if `$resource` is invalid or closed.
  - `withLazy(Closure $resourceFactory): self` — returns a new response with a replacement lazy factory and preserved attributes.

Each response caches its own lazy result. If `withAttribute()` clones a response before its factory has run, accessing both responses can invoke the factory separately. Clones made after evaluation share the same underlying resource; closing it affects both responses.

### Handler Interfaces

All interfaces live in `StreamPreprocess\Pipeline`:

- `HandlerInterface`: `public function handle(StreamRequest $request): StreamResponse;`
- `MiddlewareInterface`: `public function process(StreamRequest $request, HandlerInterface $handler): StreamResponse;`
- `TransformerInterface`: `public function transform(StreamResponse $response): StreamResponse;`

#### Practical guidelines for handlers

- **Rewind replacement streams**: When writing transformed content into a fresh stream such as `fopen('php://temp', 'w+')`, call `rewind($stream)` before returning `$response->withResource($stream)`.
- **Preserve lazy evaluation when possible**: Transformers that only inspect or update attributes (without needing stream contents) should avoid calling `$response->getStream()`.
- **Preserve attributes**: Use `$response->withResource($stream)` or `$response->withLazy($factory)` rather than `StreamResponse::fromResource($stream)` unless you intentionally want to discard attributes attached by earlier stages.

---

## Path Matching & Exclusions

### `Pattern` and Built-in Patterns

`StreamPreprocess\Pipeline\Pattern` (`final readonly class`) provides factory methods for the built-in `PathPatternInterface` implementations in `StreamPreprocess\Pipeline\Pattern`:

| Factory Method | Concrete Class | Matching Behavior | Subject to `ExtRegistry`? |
| :--- | :--- | :--- | :--- |
| `Pattern::ext(string $extension)` | `Pattern\Ext` | Strips leading `.`, lowercases, compares against `pathinfo($path, PATHINFO_EXTENSION)`. Throws `InvalidArgumentException` if empty. | **Yes** (when evaluated via `Pipe`) |
| `Pattern::suffix(string $suffix)` | `Pattern\Suffix` | `str_ends_with($path, $suffix)` (**case-sensitive**). | **No** (always bypasses `ExtRegistry`) |
| `Pattern::allOf(PathPatternInterface ...$patterns)` | `Pattern\AllOf` | Logical AND. Empty `allOf()` returns `true`. | Propagates to nested `Ext` |
| `Pattern::anyOf(PathPatternInterface ...$patterns)` | `Pattern\AnyOf` | Logical OR. Empty `anyOf()` returns `false`. | Propagates to nested `Ext` |
| `Pattern::not(PathPatternInterface $pattern)` | `Pattern\Not` | Logical NOT. | Propagates to nested `Ext` |

> [!IMPORTANT]
> Calling `$ext->matches($path)` directly on a `Pattern\Ext` instance is pure and **does not** consult `ExtRegistry`. Always use `Pipe::matches($pattern, $path)` if you want to test how the pipeline will evaluate a pattern with exclusions applied.

### `ExtRegistry`

Namespace: `StreamPreprocess\Pipeline\Pattern\ExtRegistry` (`final class`)

`ExtRegistry` allows frameworks and applications to exclude compound extensions (such as `.blade.php` or `.razor.php`) globally without requiring every preprocessor to hardcode framework-specific exclusions.

```php
ExtRegistry::get('php')
    ->exclude('.blade.php')
    ->exclude('.razor.php');
```

- `ExtRegistry::get(string $extension): self` — normalizes leading `.` and case (e.g., `'php'` and `'.PHP'` share the same registry).
- `exclude(string $suffix): self` — registers a suffix exclusion (stored lowercase, matched case-insensitively with `str_ends_with`). Returns `$this` for chaining.
- `excludes(string $path): bool` — tests whether `$path` ends with any registered exclusion for this extension (case-insensitive).
- `ExtRegistry::reset(): void` — clears all extension exclusions (also called automatically by `Pipe::reset()`).

#### Exclusion nuances

- **Order independent**: Exclusions can be added before or after handlers are registered with `Pipe`.
- **Nested combinators**: Exclusions apply even when `Pattern::ext()` is nested inside `AllOf`, `AnyOf`, or `Not`. For example, with `.blade.php` excluded from `'php'`, `Pipe::matches(Pattern::not(Pattern::ext('php')), 'view.blade.php')` returns `true`.
- **Escape hatch**: If a handler must match even excluded files (e.g., every `.php` file including `.blade.php`), use `Pattern::suffix('.php')` instead of `Pattern::ext('php')`.

### Custom Patterns

Implement `StreamPreprocess\Pipeline\PathPatternInterface`:

```php
interface PathPatternInterface
{
    public function matches(string $path): bool;
}
```

When evaluation reaches a custom pattern, the pipeline calls its `matches($path)` method directly. Each registered handler's top-level pattern is evaluated once per read; combinators can short-circuit, and a custom pattern appearing multiple times can be called multiple times.

---

## Filesystem, Include, and Stream Semantics

### Include and `require_once` Identity

The wrapper reports an opened path to PHP, resolving the include path when requested and using `realpath()` when it succeeds. For existing files with resolvable paths:

- `__FILE__` and `__DIR__` inside transformed included files reflect the canonical path on disk, not a temporary stream URI.
- `require_once` deduplicates aliases (relative `./` segments, `file://` URIs, and symlinks) normally.

### `stream_cast()`, `stream_select()`, and `flock()`

`FileStreamWrapper` delegates `stream_cast()`, `stream_select()` compatibility, `stream_lock()`, `stream_stat()`, `stream_seek()`, `stream_read()`, `stream_write()`, `stream_flush()`, and `stream_set_option()` to the underlying stream resource returned by the pipeline:

- **Capability follows the returned resource**:
  - `php://temp` may support selection or locking depending on its backing stream and platform. For example, selecting it can cause PHP to use a file-backed stream, changing whether locking is supported; use `stream_supports_lock()` to check.
  - `php://memory` cannot be cast to a selectable descriptor. If it is the only stream passed to `stream_select()`, PHP raises `ValueError` after warnings.
- **Buffered socket caveat**: `stream_select()` delegates to the underlying resource and cannot detect unread bytes already sitting in PHP's user-space stream buffer (e.g., if a transformer partially read a socket before returning it). `stream_select()` may report the stream as not ready and emit a buffered-data warning even though `fread()` can still read those bytes.

Closing the wrapper stream also closes the underlying resource returned by the pipeline. Handlers should not assume that a returned resource remains open after the caller closes the wrapper.

### Lazy Responses Evaluated After `Pipe::reset()`

If middleware captures a lazy `StreamResponse` returned by `$next->handle($request)` and calls `$response->getStream()` **after** `Pipe::reset()` has been called, the native open uses whichever `file://` wrapper is currently active and does not reinstall the pipeline wrapper.

---

## Runtime Caveats and Edge Cases

### OPcache and Preloading

Register handlers before the files they should transform are compiled or loaded.

- If OPcache already holds a compiled script, including from an earlier request in FPM or a persistent worker, PHP may execute cached opcodes without opening the file through `file://`. Preloaded definitions are already available before normal application startup.
- The pipeline never modifies OPcache configuration or invalidates cached entries automatically.

#### Option 1: Invalidate a specific script before loading

```php
$path = __DIR__ . '/example.php';

if (!opcache_invalidate($path, true)) {
    throw new RuntimeException('Could not invalidate the cached script.');
}
```

- Pass `true` to force invalidation even if the file timestamp has not changed.
- Another worker/request can re-populate the shared cache later, and `opcache_invalidate()` may be restricted by `opcache.restrict_api`. A successful return can also mean that no cached entry existed.

#### Option 2: Disable OPcache for the current execution

```php
if (function_exists('opcache_get_status') && ini_get('opcache.enable') !== '0') {
    if (ini_set('opcache.enable', '0') === false) {
        throw new RuntimeException('Could not disable OPcache.');
    }
}
```

- Disables OPcache for the entire current request or CLI process (including unrelated scripts) without clearing the shared cache.
- PHP does not allow `opcache.enable` to be re-enabled via `ini_set()` during the same execution, and `Pipe::reset()` does not re-enable it.

Neither approach affects code already loaded in memory or definitions provided by PHP preloading.

### Re-entrancy and Fibers

- **Same-fiber re-entrancy**: The wrapper tracks open depth per execution context (`Fiber` via `WeakMap`, plus main stack depth). If a pattern or handler opens a file synchronously inside the same Fiber, depth > 0 causes that nested open to bypass the pipeline and read natively.
  - Note: If a handler triggers Composer autoloading for a previously unloaded class, that autoload `include` happens at depth > 0 and will bypass the pipeline.
- **Concurrent Fibers**:
  - One Fiber can suspend inside a pattern or handler while another Fiber performs its own pipeline reads.
  - Pipeline selection captures registered handlers and `ExtRegistry` exclusions at the start of evaluation; `Pipe::matches()` captures the exclusions for its own call. Changes to those registrations or exclusions in another Fiber do not alter that snapshot. Custom patterns can still observe changes to their own mutable state.
- **Native-operation Fiber suspension caveat**: During native filesystem operations (e.g., `fopen()`, `stat()`, `unlink()`), the wrapper temporarily restores PHP's native `file://` wrapper and restores `FileStreamWrapper` in a `finally` block (unless `Pipe::reset()` occurred in the meantime). If user code invoked inside that native operation—such as a custom error handler—suspends the Fiber, other Fibers running during that suspension will open files through the native wrapper and bypass the pipeline. Avoid calling `Fiber::suspend()` from error handlers while the pipeline is active.

### Warnings and Native Open Failures

- **Native open failure exception**: When native `fopen()` fails inside the terminal loader, it throws an internal `RuntimeException` (`NativeStreamOpenException`, `@internal`). If unhandled by middleware, `FileStreamWrapper::stream_open()` catches it and returns `false`. Middleware that calls `$response->getStream()` can catch `\RuntimeException` to provide a fallback stream.
- **Dual warnings on failed opens**: While the pipeline wrapper is registered, a failed native `fopen()` can emit both the underlying `fopen()` warning and PHP's stream wrapper failure warning (`Failed to open stream`), including for unmatched paths and write modes.
  - Standard `@` error suppression is respected (custom error handlers should check `error_reporting() & $level` as usual).
  - If a custom error handler converts warnings to exceptions and throws on the first warning, the exception propagates immediately before the second warning occurs.

---

## Internal Types

The following classes are `@internal` and not part of the public backward-compatibility contract:

- `StreamPreprocess\Pipeline\FileStreamWrapper` (public only so PHP's stream wrapper subsystem can instantiate and invoke it)
- `StreamPreprocess\Pipeline\Pipe::resolve()`
- `StreamPreprocess\Pipeline\Pipe::process()`
- `StreamPreprocess\Pipeline\Internal\AtomicFileWriter`
- `StreamPreprocess\Pipeline\Internal\FileLoader`
- `StreamPreprocess\Pipeline\Internal\FileWrapperState`
- `StreamPreprocess\Pipeline\Internal\NativeStreamOpenException`
- `StreamPreprocess\Pipeline\Internal\Pipeline`
