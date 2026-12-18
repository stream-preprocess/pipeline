<?php

declare(strict_types=1);

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;

final class ClosingControlStructureSniff implements Sniff
{
    public function register(): array
    {
        return [T_CLOSE_CURLY_BRACKET];
    }

    public function process(File $phpcsFile, int $stackPtr): void
    {
        $tokens = $phpcsFile->getTokens();
        $owner = $tokens[$stackPtr]['scope_condition'] ?? null;
        if ($owner === null || !in_array($tokens[$owner]['code'], [T_IF, T_ELSEIF, T_ELSE, T_FOR, T_FOREACH, T_WHILE, T_DO, T_SWITCH, T_TRY, T_CATCH, T_FINALLY], true)) {
            return;
        }
        $next = $phpcsFile->findNext(T_WHITESPACE, $stackPtr + 1, null, true);
        if ($next === false || $tokens[$next]['line'] !== $tokens[$stackPtr]['line'] || in_array($tokens[$next]['code'], [T_ELSE, T_ELSEIF, T_CATCH, T_FINALLY, T_CLOSE_CURLY_BRACKET, T_SEMICOLON], true) || ($tokens[$owner]['code'] === T_DO && $tokens[$next]['code'] === T_WHILE)) {
            return;
        }
        if ($phpcsFile->addFixableError('Statement after a control structure must start on a new line', $stackPtr, 'StatementAfter')) {
            $phpcsFile->fixer->addNewline($stackPtr);
            if ($tokens[$stackPtr + 1]['code'] === T_WHITESPACE) {
                $phpcsFile->fixer->replaceToken($stackPtr + 1, '');
            }
        }
    }
}
