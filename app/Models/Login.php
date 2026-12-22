<?php

declare(strict_types=1);

namespace Blocc\Models;

enum Login
{
    case Ok;
    case Failed;
    case Blocked;
}
