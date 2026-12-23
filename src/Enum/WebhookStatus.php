<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum WebhookStatus: string
{
    case Received = 'received';
    case Processed = 'processed';
    case Failed = 'failed';
}
