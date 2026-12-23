<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Session;
use MiniWms\Core\View;
use MiniWms\Dto\Location;
use MiniWms\Dto\LocationInput;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\LocationService;
use MiniWms\Service\StockService;
use MiniWms\Support\RackLayout;

final class LocationController
{
    public function __construct(
        private readonly LocationService $locations,
        private readonly StockService $stock,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    public function index(): Response
    {
        return $this->page('locations/index', [
            'title' => 'Locations',
            'locations' => $this->locations->all(),
            'map' => RackLayout::build($this->locations->totals()),
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $location = $this->locations->get($id);

        return $this->page('locations/show', [
            'title' => 'Location ' . $location->code,
            'location' => $location,
            'levels' => $this->stock->levelsForLocation($id),
        ]);
    }

    public function newForm(): Response
    {
        return $this->form(null, new LocationInput('', ''));
    }

    public function create(Request $request): Response
    {
        $input = $this->input($request);

        try {
            $id = $this->locations->create($input);
        } catch (ValidationException $exception) {
            return $this->form(null, $input, $exception->errors(), 422);
        }

        $this->session->flash('success', sprintf('Location %s was created.', $this->locations->get($id)->code));

        return Response::redirect('/locations/' . $id);
    }

    public function edit(Request $request, int $id): Response
    {
        $location = $this->locations->get($id);

        return $this->form($location, new LocationInput($location->code, $location->description ?? ''));
    }

    public function update(Request $request, int $id): Response
    {
        $location = $this->locations->get($id);
        $input = $this->input($request);

        try {
            $this->locations->update($id, $input);
        } catch (ValidationException $exception) {
            return $this->form($location, $input, $exception->errors(), 422);
        }

        $this->session->flash('success', 'Changes saved.');

        return Response::redirect('/locations/' . $id);
    }

    public function deactivate(Request $request, int $id): Response
    {
        try {
            $this->locations->deactivate($id);
            $this->session->flash('success', 'The location was deactivated.');
        } catch (ValidationException $exception) {
            $this->session->flash('error', implode(' ', $exception->errors()));
        }

        return Response::redirect('/locations/' . $id);
    }

    public function activate(Request $request, int $id): Response
    {
        $this->locations->activate($id);
        $this->session->flash('success', 'The location is active again.');

        return Response::redirect('/locations/' . $id);
    }

    private function input(Request $request): LocationInput
    {
        return new LocationInput($request->input('code'), $request->input('description'));
    }

    /** @param array<string, string> $errors */
    private function form(?Location $location, LocationInput $input, array $errors = [], int $status = 200): Response
    {
        return $this->page('locations/form', [
            'title' => $location === null ? 'New location' : 'Edit ' . $location->code,
            'location' => $location,
            'input' => $input,
            'errors' => $errors,
        ], $status);
    }

    /** @param array<string, mixed> $data */
    private function page(string $template, array $data, int $status = 200): Response
    {
        return Response::html($this->view->render($template, $data), $status);
    }
}
