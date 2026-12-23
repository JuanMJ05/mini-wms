<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum MovementType: string
{
    case Receive = 'receive';
    case Adjust = 'adjust';
    case Transfer = 'transfer';
    case Reserve = 'reserve';
    case Pick = 'pick';
}
