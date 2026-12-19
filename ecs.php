<?php

declare(strict_types=1);

use PhpCsFixer\Fixer\CastNotation\CastSpacesFixer;
use PhpCsFixer\Fixer\ConstantNotation\NativeConstantInvocationFixer;
use PhpCsFixer\Fixer\ControlStructure\TrailingCommaInMultilineFixer;
use PhpCsFixer\Fixer\FunctionNotation\NativeFunctionInvocationFixer;
use PhpCsFixer\Fixer\Import\GlobalNamespaceImportFixer;
use PhpCsFixer\Fixer\Import\NoUnusedImportsFixer;
use PhpCsFixer\Fixer\Import\OrderedImportsFixer;
use PhpCsFixer\Fixer\Operator\NotOperatorWithSuccessorSpaceFixer;
use PhpCsFixer\Fixer\Phpdoc\PhpdocLineSpanFixer;
use PhpCsFixer\Fixer\Whitespace\BlankLineBeforeStatementFixer;
use Symplify\EasyCodingStandard\Config\ECSConfig;

return ECSConfig::configure()
    ->withCache(directory: __DIR__ . '/.ecs-cache')
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withRules([
        NoUnusedImportsFixer::class,
        ClosingControlStructureSniff::class,
    ])
    ->withPreparedSets(
        spaces: true,
        arrays: true,
        docblocks: true,
        namespaces: true,
        comments: true,
        psr12: true,
    )
    ->withConfiguredRule(BlankLineBeforeStatementFixer::class, [
        'statements' => ['return'],
    ])
    ->withConfiguredRule(CastSpacesFixer::class, [
        'space' => 'none',
    ])
    ->withConfiguredRule(TrailingCommaInMultilineFixer::class, [
        'elements' => ['arguments', 'array_destructuring', 'arrays', 'match', 'parameters'],
    ])
    ->withConfiguredRule(OrderedImportsFixer::class, [
        'imports_order' => ['class', 'function', 'const'],
        'sort_algorithm' => 'alpha',
    ])
    ->withConfiguredRule(GlobalNamespaceImportFixer::class, [
        'import_constants' => true,
        'import_classes' => null,
        'import_functions' => true,
    ])
    ->withConfiguredRule(NativeFunctionInvocationFixer::class, [
        'include' => ['@internal'],
        'scope' => 'namespaced',
    ])
    ->withConfiguredRule(NativeConstantInvocationFixer::class, [
        'scope' => 'namespaced',
    ])
    ->withConfiguredRule(PhpdocLineSpanFixer::class, [
        'class' => null,
        'const' => null,
        'property' => null,
        'method' => 'multi',
        'case' => null,
        'function' => null,
    ])
    ->withSkip([
        NotOperatorWithSuccessorSpaceFixer::class,
    ]);
