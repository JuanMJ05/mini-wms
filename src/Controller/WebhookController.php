<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Enum\WebhookOutcome;
use MiniWms\Service\WebhookService;

final class WebhookController
{
    public function __construct(private readonly WebhookService $webhooks)
    {
    }

    public function ordersCreate(Request $request): Response
    {
        if (strlen($request->body) > Request::MAX_BODY_BYTES) {
            return Response::json(['error' => 'The body is too large.'], 413);
        }

        $outcome = $this->webhooks->handle(
            $request->body,
            $request->header('X-Shopify-Hmac-Sha256') ?? '',
            $request->header('X-Shopify-Webhook-Id') ?? '',
            $request->header('X-Shopify-Topic') ?? '',
            $request->header('X-Shopify-Shop-Domain') ?? '',
        );

        return match ($outcome) {
            WebhookOutcome::Accepted => Response::json(['status' => 'accepted']),
            WebhookOutcome::Duplicate => Response::json(['status' => 'duplicate']),
            WebhookOutcome::BadSignature => Response::json(['error' => 'Invalid signature.'], 401),
            WebhookOutcome::BadRequest => Response::json(['error' => 'Missing webhook id or wrong topic.'], 400),
        };
    }
}
