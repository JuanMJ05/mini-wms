<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum Access
{
    case Public;
    case Authenticated;
    case Admin;
}
