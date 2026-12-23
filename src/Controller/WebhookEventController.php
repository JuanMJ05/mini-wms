<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Session;
use MiniWms\Core\View;
use MiniWms\Enum\WebhookStatus;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\WebhookService;

/** The admin view of received webhooks. The public endpoint is in WebhookController. */
final class WebhookEventController
{
    public function __construct(
        private readonly WebhookService $webhooks,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    public function index(Request $request): Response
    {
        $page = $this->webhooks->events($request->query('after'), $request->query('before'));

        return Response::html($this->view->render('webhooks/index', [
            'title' => 'Webhooks',
            'events' => $page->items,
            'pageLinks' => PageLinks::for($page, '/webhooks', []),
        ]));
    }

    public function retry(Request $request, int $id): Response
    {
        try {
            $event = $this->webhooks->retry($id);
            if ($event->status === WebhookStatus::Processed) {
                $this->session->flash('success', 'The event was processed.');
            } else {
                $this->session->flash('error', 'The event failed again. ' . $event->error);
            }
        } catch (ValidationException $exception) {
            $this->session->flash('error', implode(' ', $exception->errors()));
        }

        return Response::redirect('/webhooks');
    }
}
