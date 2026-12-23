<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum Access
{
    case Public;
    case Authenticated;
    case Admin;

    /** Called by another system: no session and no CSRF token. The controller checks who is calling. */
    case Webhook;
}
