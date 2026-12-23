<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum LoginResult
{
    case Success;
    case InvalidCredentials;
    case Throttled;
}
