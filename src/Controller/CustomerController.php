<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Session;
use MiniWms\Core\View;
use MiniWms\Dto\Customer;
use MiniWms\Dto\CustomerInput;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\CustomerService;

final class CustomerController
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    public function index(Request $request): Response
    {
        $search = $request->query('q');
        $page = $this->customers->list($search, $request->query('after'), $request->query('before'));

        return $this->page('customers/index', [
            'title' => 'Customers',
            'search' => $search,
            'customers' => $page->items,
            'pageLinks' => PageLinks::for($page, '/customers', ['q' => $search]),
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $customer = $this->customers->get($id);
        $page = $this->customers->ordersOf($id, $request->query('after'), $request->query('before'));

        return $this->page('customers/show', [
            'title' => $customer->name,
            'customer' => $customer,
            'orders' => $page->items,
            'pageLinks' => PageLinks::for($page, '/customers/' . $id, []),
        ]);
    }

    public function newForm(): Response
    {
        return $this->form(null, new CustomerInput(''));
    }

    public function create(Request $request): Response
    {
        $input = $this->input($request);

        try {
            $id = $this->customers->create($input);
        } catch (ValidationException $exception) {
            return $this->form(null, $input, $exception->errors(), 422);
        }

        $this->session->flash('success', sprintf('Customer %s was created.', $input->name));

        return Response::redirect('/customers/' . $id);
    }

    public function edit(Request $request, int $id): Response
    {
        $customer = $this->customers->get($id);
        $address = $customer->address;

        return $this->form($customer, new CustomerInput(
            $customer->name,
            $customer->email ?? '',
            $customer->phone ?? '',
            $address->line1 ?? '',
            $address->line2 ?? '',
            $address->city ?? '',
            $address->region ?? '',
            $address->postalCode ?? '',
            $address->countryCode ?? '',
        ));
    }

    public function update(Request $request, int $id): Response
    {
        $customer = $this->customers->get($id);
        $input = $this->input($request);

        try {
            $this->customers->update($id, $input);
        } catch (ValidationException $exception) {
            return $this->form($customer, $input, $exception->errors(), 422);
        }

        $this->session->flash('success', 'Changes saved.');

        return Response::redirect('/customers/' . $id);
    }

    public function delete(Request $request, int $id): Response
    {
        try {
            $this->customers->delete($id);
        } catch (ValidationException $exception) {
            $this->session->flash('error', implode(' ', $exception->errors()));

            return Response::redirect('/customers/' . $id);
        }

        $this->session->flash('success', 'The customer was deleted.');

        return Response::redirect('/customers');
    }

    private function input(Request $request): CustomerInput
    {
        return new CustomerInput(
            $request->input('name'),
            $request->input('email'),
            $request->input('phone'),
            $request->input('address_line1'),
            $request->input('address_line2'),
            $request->input('city'),
            $request->input('region'),
            $request->input('postal_code'),
            $request->input('country_code'),
        );
    }

    /** @param array<string, string> $errors */
    private function form(?Customer $customer, CustomerInput $input, array $errors = [], int $status = 200): Response
    {
        return $this->page('customers/form', [
            'title' => $customer === null ? 'New customer' : 'Edit ' . $customer->name,
            'customer' => $customer,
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
