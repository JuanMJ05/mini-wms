<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum Role: string
{
    case Admin = 'admin';
    case Clerk = 'clerk';
}
