<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum WebhookOutcome
{
    case Accepted;
    case Duplicate;
    case BadSignature;
    case BadRequest;
}
