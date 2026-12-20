# Architecture & Design: `stream-preprocess/pipeline`

* **Organization / Vendor:** `stream-preprocess`
* **Package:** `stream-preprocess/pipeline`
* **Namespace:** `StreamPreprocess\Pipeline`
* **License:** MIT (`Copyright (c) 2026 PHP Stream Preprocess Contributors`)
* **Core Dependency:** Zero dependencies (PHP runtime only)

## 1. Problem & Goal

In PHP, tools that act as preprocessors—such as **BypassFinals**, **Infection** (mutation testing), **typephp** (runtime assertions from PHPDoc), and custom **macro engines**—rely on `stream_wrapper_register()`. Because PHP only allows a single stream wrapper per protocol (e.g., `file://`), these tools conflict when used together.

`stream-preprocess/pipeline` solves this by registering a **single, unified stream wrapper** that routes file operations through a composable, zero-dependency pipeline. While designed primarily for the PHP ecosystem, it operates at the stream level and supports preprocessing any file type (PHP, JSON, YAML, templates, custom DSLs).

## 2. Design Rationale

* **Why `stream-preprocess/pipeline` (not `multiplexer`):** A *multiplexer* implies selecting one input from many. In practice, every active processor runs sequentially in a pipeline over the stream.
* **Why not `php-preprocess`:** Stream wrappers intercept all file types, not just `.php` files. (The `PHP` prefix is reserved for the formal license/group name, `PHP Stream Preprocess Contributors`, reflecting the runtime ecosystem.)
* **Why static entry points (`Pipe::...`):** `stream_wrapper_register()` mutates process-global state. A static facade under a PSR-4 namespace (`StreamPreprocess\Pipeline\Pipe`) reflects that reality cleanly while leaving room for future classes and contracts in the same namespace.
* **Why separate lifecycle layers instead of pure PSR-15:** Pure PSR-15 wraps every operation in `$next` closures, adding boilerplate and call-stack overhead for simple transformations. Separating concerns into `before`, `middleware`, `[Loader]`, and `transform` preserves the familiar PSR-15 mental model where needed (e.g., caching, short-circuiting) while keeping pure transformations simple and predictable.
* **Why these layer names:** Earlier terms like `Interceptor` and `Decorator` carry conflicting meanings (AOP/GoF patterns) and obscure execution timing. `before` → `middleware` → `[Loader]` → `transform` explicitly communicates *what* each layer does and *when* it runs.

## 3. Execution Pipeline (4-Layer Model)

```text
[file open / include / require]
   │
   ▼
0. [Pattern Check] : If no registered handler matches the path (with ExtRegistry exclusions applied),
   │                 bypass immediately to native fopen()
   ▼
1. before()        : Pre-processing only (filter paths, attach metadata to StreamRequest)
   │
   ▼
2. middleware()    : PSR-15 style wrap (caching / short-circuiting, profiling, AST PrettyPrint flush)
   │
   ▼
3. [Loader]        : Terminal handler (opens native resource lazily via fopen())
   │
   ▼
4. transform()     : Post-processing only (ordered by Priority: Macro → Normal → Instrument → Final)
   │
   ▼
[PHP engine / caller]
```

Only read-only `r` modes pass through the pipeline. Write, append, create, and update modes (including modes containing `+`) bypass all registered handlers and open the native file directly.

## 4. Public API

```php
namespace StreamPreprocess\Pipeline;

final class Pipe
{
    /**
     * Pre-processing: modify StreamRequest or attach attributes before I/O.
     * @param Closure(StreamRequest): StreamRequest $before
     */
    public static function before(
        \Closure $before,
        int|Priority $priority = Priority::Normal,
        ?PathPatternInterface $pattern = null,
    ): void;

    /**
     * Wrap processing (PSR-15 style): control execution flow, cache, or short-circuit.
     * @param MiddlewareInterface|Closure(StreamRequest, HandlerInterface): StreamResponse $middleware
     */
    public static function middleware(
        MiddlewareInterface|\Closure $middleware,
        int|Priority $priority = Priority::Normal,
        ?PathPatternInterface $pattern = null,
    ): void;

    /**
     * Post-processing: transform StreamResponse contents or shared AST.
     * @param TransformerInterface|Closure(StreamResponse): StreamResponse $transformer
     */
    public static function transform(
        TransformerInterface|\Closure $transformer,
        int|Priority $priority = Priority::Normal,
        ?PathPatternInterface $pattern = null,
    ): void;

    /**
     * Reset registered handlers and ExtRegistry exclusions (primarily for testing and worker cleanup).
     */
    public static function reset(): void;

    /**
     * Match a path using the pipeline's pattern rules and extension exclusions.
     * A null pattern matches every path.
     */
    public static function matches(?PathPatternInterface $pattern, string $path): bool;
}
```

`FileStreamWrapper`, `Pipe::resolve()`, `Pipe::process()`, and classes under `StreamPreprocess\Pipeline\Internal\` are internal implementation details (see [Internal Types](api.md#internal-types)). Applications should register handlers through `Pipe` or a standalone `Pipeline` instead.

For execution modes that do not want process-global `file://` wrapper side effects (such as custom autoloaders, build/AOT runners, or isolated profiles), `StreamPreprocess\Pipeline\Pipeline` exposes the same 4-layer model as an instantiable definition with local extension exclusions (`exclude()`), `resolve(string $path, HandlerInterface $loader): ?HandlerInterface`, and `process(StreamRequest $request, HandlerInterface $loader): StreamResponse`. Built-in runners live in `StreamPreprocess\Pipeline\Runner` (`BuildRunner` and `AutoloaderRunner`), and a standalone `Pipeline` can also be attached to the global `file://` wrapper via `Pipe::attach()`.

If a lazy response opens its underlying file after `Pipe::reset()`, it uses the current `file://` wrapper without registering the pipeline again. In particular, a different wrapper registered after the reset is not replaced by the pending response.

### Priority Phases (`transform()` Ordering)

Phases are defined by **semantic role** rather than tool name so independent libraries compose cleanly without knowing about one another. The backing `int` allows fine-grained offsets (e.g., `Priority::Normal->value + 10`) when needed.

```php
namespace StreamPreprocess\Pipeline;

enum Priority: int
{
    /** Syntax extensions & code generation (macros, custom DSL compilation). */
    case Macro = -100;

    /** Logic & semantic transformations (Infection mutation testing, general preprocessors). */
    case Normal = 0;

    /** Runtime instrumentation & contract assertions (typephp, coverage). */
    case Instrument = 100;

    /** Final runtime constraint removal (BypassFinals / unfinal). */
    case Final = 200;
}
```

**Ordering Rationale:**

* **Macros before Mutation Testing:** Macros generate user logic that must be valid PHP before Infection mutates it.
* **Mutation Testing before Instrumentation (`typephp`):** Auto-generated runtime assertions from PHPDoc are not user logic; mutating them creates unactionable escaped mutants.
* **Unfinal (BypassFinals) at `Final`:** Stripping `final` last guarantees it applies to any class/method generated or mutated by earlier phases.

## 5. Data Structures & I/O Optimization

1. **Lazy Evaluation by Default:**
   * `StreamRequest` holds metadata (`path`, `mode`, `options`) and **does not read the file contents**.
   * `StreamResponse::fromResource()` wraps an existing resource; `StreamResponse::fromLazy()` wraps a lazy `Closure` that returns a resource. `getStream()` evaluates the resource factory on first use and caches the resource in that response. If no `transform()` modifies the stream, the original file handle is returned directly to avoid extra memory copies.
2. **Short-Circuiting via Middleware:**
   * A caching middleware can inspect file `mtime`/hash and return a cached `StreamResponse` without invoking the terminal `Loader` or any downstream `transform()` hooks.
3. **Zero-Dependency AST Sharing via Attributes:**
   * Both `StreamRequest` and `StreamResponse` expose PSR-7 style `getAttribute(string $name)` / `withAttribute(string $name, mixed $value)`.
   * Future bridge packages (e.g., `stream-preprocess/php-parser-bridge`) can store a lazily parsed AST under a shared key, allowing multiple transformers (macros, Infection, typephp, unfinal) to mutate the **same AST** and pretty-print it **once** at the very end—while keeping `stream-preprocess/pipeline` itself free of parser dependencies.

### Stream casting and selection

`stream_cast()` returns the stream used by the wrapper, including a stream returned by a transformer. `stream_select()` can therefore select the wrapper when the underlying stream supports selection; a non-selectable stream such as `php://memory` remains non-selectable.

Selection does not reliably detect data already buffered inside the underlying stream. For example, if a transformer returns a socket after partially reading it, the socket may retain unread bytes in its PHP buffer while `stream_select()` on the wrapper reports it as not ready and emits a buffered-data warning. The bytes remain readable. Callers must not rely on wrapper selection to detect data buffered in an underlying stream; a blocking selection may wait even when such data is available.

## 6. Path Filtering & `ExtRegistry`

To avoid unnecessary I/O and eliminate repetitive path-checking boilerplate inside every middleware/transformer, registration methods accept an optional `pattern` parameter implementing `PathPatternInterface`.

```php
namespace StreamPreprocess\Pipeline;

interface PathPatternInterface
{
    public function matches(string $path): bool;
}
```

* **Short-circuit optimization:** If no registered `before`, `middleware`, or `transform` matches the opened file path, the pipeline MUST bypass all processing and fall back directly to native `fopen()`.

When a native file open fails while the pipeline wrapper is registered, PHP can emit both the underlying `fopen()` warning and a wrapper failure warning, including for unmatched paths and bypassed modes. A custom error handler can receive both; if it throws on the first, the exception propagates before the second warning. PHP still calls custom error handlers for warnings suppressed with `@`; handlers can inspect `error_reporting()` to check suppression.

### Built-in Pattern Primitives

Concrete pattern classes live in `StreamPreprocess\Pipeline\Pattern`; the `Pattern` helper exposes `ext`, `suffix`, `allOf`, `anyOf`, and `not` factory methods. `PathPatternInterface` remains in the root namespace.

* **`Ext(string $extension)`** — A pure, stateless value object matching files ending with the given extension (e.g., `Pattern::ext('php')`). Normalizes leading dot / case sensitivity consistently. Matches compound extensions like `app.config.php` by default (matching `pathinfo()` mental model).
* **`Suffix(string $suffix)`** — Matches raw path suffixes unconditionally (e.g., `.blade.php`, `routes.php`). Useful when targeting exact compound extensions or explicitly opting out of `ExtRegistry` exclusions.
* **Combinators** — `AllOf`, `AnyOf`, `Not` implementing `PathPatternInterface` for composing arbitrary rules without bloating `Pipe` method signatures with extra arguments (like `exclude:`).

### `ExtRegistry` (Resolution-Time Exclusions)

Different frameworks introduce compound extensions such as `.blade.php` or `.razor.php`. Individual preprocessors (e.g., unfinal, Infection, macro engines) must NOT have to hardcode knowledge of every framework's template extensions or remember to use a special registry pattern.

With **Option B (Resolution-time Registry Lookup)**:

1. **`Ext` stays pure and stateless.** It holds no global state and never calls `ExtRegistry` inside its own `matches()` method.
2. **Preprocessors simply use `Pattern::ext('php')`.**
3. **Frameworks/apps declare exclusions via `ExtRegistry`.**
4. **The `Pipe` matcher resolves `ExtRegistry` rules at evaluation time** when matching a `StreamRequest` path against registered `Ext` patterns (whereas `Suffix` bypasses `ExtRegistry`).

Each pipeline selection captures the current handler registrations and a snapshot of extension exclusion lists before evaluating any pattern. `Pipe::matches()` also takes a snapshot at the start of each call. The same snapshot is used throughout nested combinators and all handlers selected for a read. If a pattern suspends a Fiber, subsequent exclusion additions or resets affect later evaluations, not the one in progress. Custom patterns may still observe changes to their own mutable state.

The following example assumes an application-provided `UnfinalTransformer` implementing `TransformerInterface`.

```php
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;

// Declared once by framework adapter or app bootstrap
ExtRegistry::get('php')
    ->exclude('.blade.php')
    ->exclude('.razor.php');

// Consumed naturally by preprocessors without knowing framework-specific suffixes
Pipe::transform(
    new UnfinalTransformer(),
    priority: Priority::Final,
    pattern: Pattern::ext('php'),
);
```

### Trade-offs & Design Considerations (Option B vs. Explicit `ExtRegistry::get()`)

* **Pros (Why Option B was chosen):**
  * **Best DX & Ecosystem Safety:** Preprocessor authors just write `Pattern::ext('php')`. They cannot accidentally forget to use `ExtRegistry::get('php')` and break `.blade.php` templates in user apps.
  * **Pure Value Objects:** `Ext` itself remains stateless and easy to unit-test in isolation without resetting global state.
  * **Minimal API Surface:** Only framework adapters / app bootstraps need to interact with `ExtRegistry`.
  * **Order Independence:** Because exclusions are resolved at match time inside `Pipe`, calling `ExtRegistry::get('php')->exclude('.blade.php')` after a processor is registered still works.
* **Cons / Caveats to Handle in Implementation:**
  * **Implicit Behavior:** Looking only at `pattern: Pattern::ext('php')`, it is not immediately obvious that `ExtRegistry` exclusions apply unless documented clearly.
  * **Nested Combinators:** When `Ext` is nested inside `AllOf`, `AnyOf`, or `Not`, the `Pipe` resolver must either traverse the combinator tree or pass a resolution context (e.g., an internal matcher helper) so exclusions still apply consistently.
  * **Consistency Gap:** Calling `$ext->matches($path)` directly in unit tests ignores `ExtRegistry`, while evaluating it through `Pipe` applies `ExtRegistry`. Document this distinction explicitly.
* **Escape Hatch:** A processor that genuinely wants *every* file ending in `.php` (including excluded compound extensions) should explicitly use `Pattern::suffix('.php')` instead of `Pattern::ext('php')`.
* **`reset()` integration:** `Pipe::reset()` (and `ExtRegistry::reset()`) clears registered exclusions to keep test suites isolated.

## 7. Ecosystem & Package Architecture

To keep the core library lightweight and prevent `nikic/php-parser` major version conflicts (v4 vs. v5), functionality is split across focused packages:

1. **`stream-preprocess/pipeline`** (Zero dependencies)
   * Core 4-layer pipeline, `Pipe`, `Priority`, `PathPatternInterface`, `ExtRegistry`, `StreamRequest`, `StreamResponse` (Attribute container only).
2. **`stream-preprocess/php-parser-bridge`** (Depends on `pipeline` + `nikic/php-parser`)
   * Manages lazy AST parsing, dirty-state tracking, and single-pass PrettyPrint flushing.
   * Isolates `nikic/php-parser` dependency from tools that do not need an AST.
3. **`stream-preprocess/unfinal`** (Depends on `pipeline` only; native BypassFinals alternative)
   * Native `TransformerInterface` implementation (no external wrapper adapter overhead).
   * Name avoids confusion with `dg/bypass-finals` (candidate alternative: `unseal` if scope expands to `readonly`/`private`).
   * **Hybrid AST / Token Strategy:**
     * If a shared AST attribute is already present on `StreamResponse` (from an earlier macro or `typephp` pass), strip `MODIFIER_FINAL` directly from AST node flags (zero re-parse, zero PrettyPrint round-trip, immune to string/comment false positives).
     * Otherwise (standalone usage), fall back to `token_get_all()` directly on the source body—keeping `unfinal` zero-dependency and fast.

## 8. Usage Example

The middleware and transformer classes below are illustrative implementations supplied by participating tools, not classes provided by this package.

```php
use StreamPreprocess\Pipeline\Pattern;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;
use StreamPreprocess\Pipeline\Pipe;
use StreamPreprocess\Pipeline\Priority;
use StreamPreprocess\Pipeline\StreamRequest;

// Framework / app declares template exclusions once
ExtRegistry::get('php')
    ->exclude('.blade.php')
    ->exclude('.razor.php');

// 1. Pre-processing
Pipe::before(static function (StreamRequest $request): StreamRequest {
    return $request->withAttribute('is_app', str_starts_with($request->path, __DIR__ . '/src'));
});

// 2. Around-processing (PSR-15 style)
Pipe::middleware(new CacheMiddleware('/tmp/cache'));

// 3. Post-processing (ordered by semantic phase; ExtRegistry applied at resolution time)
Pipe::transform(new MacroTransformer(), Priority::Macro, pattern: Pattern::ext('php'));
Pipe::transform(new InfectionTransformer(), Priority::Normal, pattern: Pattern::ext('php'));
Pipe::transform(new TypePhpAssertionTransformer(), Priority::Instrument, pattern: Pattern::ext('php'));
Pipe::transform(new UnfinalTransformer(), Priority::Final, pattern: Pattern::ext('php'));
```

## 9. Open Implementation Details & Undecided Points

* **Core Contracts & Primitives:**
  * Define exact interfaces: `MiddlewareInterface`, `HandlerInterface`, `TransformerInterface`, and `PathPatternInterface`.
  * Implement `Ext`, `Suffix`, `AllOf`, `AnyOf`, `Not`, and `ExtRegistry`.
  * Implement the resolution-time matcher in `Pipe` so `ExtRegistry` exclusions apply to `Ext` (including when nested inside combinators) while bypassing `Suffix`.
* **Stream Payload Semantics:**
  * Design `StreamRequest` and `StreamResponse` immutability vs. mutability, plus how lazy `resource`/`Closure` payloads materialize during `stream_read()`.
* **Registration Lifecycle:**
  * Consider returning an unregister/disposable token from `before()`, `middleware()`, and `transform()` in addition to `Pipe::reset()`.
* **AST Sharing Convention (Undecided):**
  * Finalize the exact attribute key name (e.g., `'php-parser.ast'` vs. a class constant) and dirty-flag protocol so zero-dependency packages like `stream-preprocess/unfinal` can inspect/mutate a shared AST without requiring `stream-preprocess/php-parser-bridge`.
  * Confirm the PrettyPrint flush mechanism: registering `stream-preprocess/php-parser-bridge` in the `middleware()` layer (flushing once after `$next($request)` returns if AST is dirty) vs. a dedicated post-`Final` hook.
* **Package Naming & Scope (Undecided):**
  * Finalize `stream-preprocess/unfinal` vs. `stream-preprocess/unseal` (depending on whether `readonly` / visibility unlocking will be included).
* **Repository Layout:**
  * Keep the initial repository unified (`stream-preprocess/pipeline`) containing both the stream wrapper implementation and interfaces; split out `stream-preprocess/contracts` later only if external packages require it.
