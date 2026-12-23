<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum OrderSource: string
{
    case Manual = 'manual';
    case Shopify = 'shopify';
}
