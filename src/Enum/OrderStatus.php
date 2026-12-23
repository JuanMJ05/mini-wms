<?php

declare(strict_types=1);

namespace MiniWms\Enum;

enum OrderStatus: string
{
    case New = 'new';
    case OnHold = 'on_hold';
    case Reserved = 'reserved';
    case Picked = 'picked';
    case Shipped = 'shipped';

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::New => [self::Reserved, self::OnHold],
            self::OnHold => [self::Reserved],
            self::Reserved => [self::Picked],
            self::Picked => [self::Shipped],
            self::Shipped => [],
        }, true);
    }
}
