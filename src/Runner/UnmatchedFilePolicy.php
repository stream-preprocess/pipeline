<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Runner;

enum UnmatchedFilePolicy: string
{
    case Copy = 'copy';
    case Skip = 'skip';
}
