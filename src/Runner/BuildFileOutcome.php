<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline\Runner;

enum BuildFileOutcome: string
{
    case Transformed = 'transformed';
    case Copied = 'copied';
    case Skipped = 'skipped';
}
