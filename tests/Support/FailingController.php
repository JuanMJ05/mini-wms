<?php

declare(strict_types=1);

namespace MiniWms\Tests\Support;

use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Exception\NotFoundException;
use RuntimeException;

final class FailingController
{
    public const MESSAGE = 'internal detail that must stay private';

    public function fail(): Response
    {
        throw new RuntimeException(self::MESSAGE);
    }

    public function missing(): Response
    {
        throw new NotFoundException('No such record.');
    }

    public function echoParameters(Request $request, int $id, string $name): Response
    {
        return Response::json(['id' => $id, 'name' => $name]);
    }
}
