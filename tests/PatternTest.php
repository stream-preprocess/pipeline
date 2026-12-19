<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

use Fiber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use StreamPreprocess\Pipeline\Pattern\ExtRegistry;

#[CoversClass(Pattern::class)]
#[CoversClass(Pattern\ExtRegistry::class)]
#[CoversClass(Pattern\Ext::class)]
#[CoversClass(Pattern\Suffix::class)]
#[CoversClass(Pattern\AllOf::class)]
#[CoversClass(Pattern\AnyOf::class)]
#[CoversClass(Pattern\Not::class)]
#[CoversClass(Pipe::class)]
#[CoversClass(Internal\Pipeline::class)]
final class PatternTest extends TestCase
{
    protected function tearDown(): void
    {
        Pipe::reset();
    }

    public function testNamedVariadicPatternsAreStoredAsAnOrderedList(): void
    {
        $first = Pattern::ext('php');
        $second = Pattern::suffix('.inc');

        $this->assertSame([$first, $second], Pattern::allOf(first: $first, second: $second)->patterns);
        $this->assertSame([$first, $second], Pattern::anyOf(first: $first, second: $second)->patterns);
    }

    #[DataProvider('combinatorCases')]
    public function testCombinatorsAndEmptyPatterns(PathPatternInterface $pattern, string $path, bool $expected): void
    {
        $this->assertSame($expected, $pattern->matches($path));
    }

    /**
     * @return iterable<string, list{PathPatternInterface, string, bool}>
     */
    public static function combinatorCases(): iterable
    {
        yield 'empty allOf matches' => [Pattern::allOf(), 'file.php', true];
        yield 'empty anyOf does not match' => [Pattern::anyOf(), 'file.php', false];

        $pattern = Pattern::allOf(Pattern::anyOf(Pattern::ext('PHP'), Pattern::suffix('.inc')), Pattern::not(Pattern::suffix('.blade.php')));
        yield 'extension matches case insensitively' => [$pattern, 'app.php', true];
        yield 'alternative suffix matches' => [$pattern, 'app.inc', true];
        yield 'excluded suffix does not match' => [$pattern, 'app.blade.php', false];
        yield 'unrelated extension does not match' => [$pattern, 'app.txt', false];
    }

    #[DataProvider('registryCases')]
    public function testRegistryResolvesNestedExtensionsAndSuffixBypassesExclusions(PathPatternInterface $pattern, string $path, bool $expected): void
    {
        ExtRegistry::get('php')->exclude('.blade.php')->exclude('.force.php');
        $this->assertSame($expected, Pipe::matches($pattern, $path));
    }

    /**
     * @return iterable<string, list{PathPatternInterface, string, bool}>
     */
    public static function registryCases(): iterable
    {
        yield 'empty allOf matches' => [Pattern::allOf(), 'view.php', true];
        yield 'empty anyOf does not match' => [Pattern::anyOf(), 'view.php', false];
        $pattern = Pattern::anyOf(Pattern::allOf(Pattern::ext('php'), Pattern::not(Pattern::suffix('.skip.php'))), Pattern::suffix('.force.php'));
        yield 'nested extension exclusion' => [$pattern, 'view.blade.php', false];
        yield 'suffix bypasses exclusion' => [$pattern, 'view.force.php', true];
        yield 'negated suffix' => [$pattern, 'view.skip.php', false];
        yield 'normal extension' => [$pattern, 'view.php', true];
        yield 'negated excluded extension' => [Pattern::not(Pattern::ext('php')), 'view.blade.php', true];
    }

    public function testDirectPatternMatchingDoesNotApplyRegistry(): void
    {
        ExtRegistry::get('php')->exclude('.blade.php');
        $this->assertTrue(Pattern::ext('php')->matches('view.blade.php'));
    }

    public function testExtensionAndRegistryNormalizeCaseAndLeadingDot(): void
    {
        $extension = Pattern::ext('.PhP');
        $this->assertTrue($extension->matches('APP.PHP'));
        $this->assertTrue($extension->matches('app.php'));
        ExtRegistry::get('.PhP')->exclude('.BLADE.PHP');
        $this->assertFalse(Pipe::matches($extension, 'VIEW.BLADE.PHP'));
        $this->assertTrue(Pipe::matches($extension, 'VIEW.PHP'));
        Pipe::reset();
        $this->assertTrue(Pipe::matches($extension, 'VIEW.blade.php'));
    }

    public function testRegistryReusesNormalizedExtensionAndPreservesExclusions(): void
    {
        ExtRegistry::get('php')->exclude('.blade.php');
        ExtRegistry::get('.PHP')->exclude('.other.php');

        $extension = Pattern::ext('php');
        $this->assertFalse(Pipe::matches($extension, 'view.blade.php'));
        $this->assertFalse(Pipe::matches($extension, 'view.other.php'));
        $this->assertTrue(Pipe::matches($extension, 'view.php'));
    }

    public function testRegistryExcludesPathsBySuffixCaseInsensitively(): void
    {
        $registry = ExtRegistry::get('php');
        $this->assertFalse($registry->excludes('VIEW.BLADE.PHP'));
        $registry->exclude('.blade.php')->exclude('.FORCE.PHP');

        $this->assertTrue($registry->excludes('VIEW.BLADE.PHP'));
        $this->assertTrue($registry->excludes('view.force.php'));
        $this->assertFalse($registry->excludes('view.blade.php.txt'));
        $this->assertFalse($registry->excludes('view.php'));
    }

    public function testSnapshotPreservesExclusionsForEachExtension(): void
    {
        ExtRegistry::get('php')->exclude('.blade.php');
        ExtRegistry::get('inc')->exclude('.template.inc');

        $php = Pattern::ext('php');
        $inc = Pattern::ext('inc');
        $this->assertFalse(Pipe::matches($php, 'view.blade.php'));
        $this->assertFalse(Pipe::matches($inc, 'view.template.inc'));
        $this->assertTrue(Pipe::matches($php, 'view.php'));
        $this->assertTrue(Pipe::matches($inc, 'view.inc'));
    }

    #[DataProvider('exclusionChanges')]
    public function testNestedMatcherUsesExclusionsFromStartOfEvaluation(bool $excludedAtStart): void
    {
        $registry = ExtRegistry::get('php');
        if ($excludedAtStart) {
            $registry->exclude('.blade.php');
        }
        $pause = new class() implements PathPatternInterface {
            public function matches(string $path): bool
            {
                Fiber::suspend('matching');

                return true;
            }
        };
        $pattern = Pattern::allOf(
            $pause,
            Pattern::anyOf(Pattern::suffix('.inc'), Pattern::not(Pattern::not(Pattern::ext('php')))),
        );
        $evaluating = new Fiber(static fn (): bool => Pipe::matches($pattern, 'view.blade.php'));
        $changing = new Fiber(static function () use ($excludedAtStart, $registry): void {
            if ($excludedAtStart) {
                Pipe::reset();
                ExtRegistry::get('php')->exclude('.other.php');
            } else {
                $registry->exclude('.blade.php');
            }
        });
        try {
            $this->assertSame('matching', $evaluating->start());
            $changing->start();
            $evaluating->resume();
            $this->assertSame(!$excludedAtStart, $evaluating->getReturn());
            $this->assertSame($excludedAtStart, Pipe::matches(Pattern::ext('php'), 'view.blade.php'));
        } finally {
            if ($evaluating->isSuspended()) {
                $evaluating->resume();
            }
        }
    }

    /**
     * @return iterable<string, list{bool}>
     */
    public static function exclusionChanges(): iterable
    {
        yield 'reset exclusions' => [true];
        yield 'add exclusion' => [false];
    }
}
