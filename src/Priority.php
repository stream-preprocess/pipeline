<?php

declare(strict_types=1);

namespace StreamPreprocess\Pipeline;

enum Priority: int
{
    case Macro = -100;
    case Normal = 0;
    case Instrument = 100;
    case Final = 200;
}
