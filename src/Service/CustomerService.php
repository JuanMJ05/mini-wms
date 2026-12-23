<?php

declare(strict_types=1);

namespace MiniWms\Service;

use MiniWms\Core\Clock;
use MiniWms\Dto\Address;
use MiniWms\Dto\Customer;
use MiniWms\Dto\CustomerInput;
use MiniWms\Dto\Order;
use MiniWms\Dto\Page;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\CustomerRepository;
use MiniWms\Repository\OrderRepository;
use mysqli_sql_exception;

final class CustomerService
{
    public const PAGE_SIZE = 25;

    private const ERROR_ROW_IS_REFERENCED = 1451;

    private const HAS_ORDERS = 'This customer has orders and cannot be deleted.';

    public function __construct(
        private readonly CustomerRepository $customers,
        private readonly OrderRepository $orders,
        private readonly Clock $clock,
    ) {
    }

    public function get(int $id): Customer
    {
        return $this->customers->findById($id) ?? throw new NotFoundException('Customer not found.');
    }

    /** @return Page<Customer> */
    public function list(string $search, ?string $after, ?string $before): Page
    {
        $search = mb_scrub($search);

        return Page::keyset(
            $this->cursor($after),
            $this->cursor($before),
            self::PAGE_SIZE,
            fn (?string $cursor, bool $backward, int $limit): array
                => $this->customers->search($search, $cursor === null ? null : (int) $cursor, $backward, $limit),
            static fn (Customer $customer): string => (string) $customer->id,
        );
    }

    public function create(CustomerInput $input): int
    {
        [$name, $email, $phone, $address] = $this->validate($input);

        return $this->customers->create($name, $email, $phone, $address, null, $this->clock->now());
    }

    public function update(int $id, CustomerInput $input): void
    {
        $this->get($id);
        [$name, $email, $phone, $address] = $this->validate($input);

        $this->customers->update($id, $name, $email, $phone, $address, $this->clock->now());
    }

    public function delete(int $id): void
    {
        $this->get($id);
        if ($this->orders->customerHasOrders($id)) {
            throw new ValidationException(['customer' => self::HAS_ORDERS]);
        }

        try {
            $this->customers->delete($id);
        } catch (mysqli_sql_exception $e) {
            // An order arrived after the check above; the foreign key kept the customer.
            if ($e->getCode() === self::ERROR_ROW_IS_REFERENCED) {
                throw new ValidationException(['customer' => self::HAS_ORDERS]);
            }

            throw $e;
        }
    }

    /** @return Page<Order> newest first */
    public function ordersOf(int $customerId, ?string $after, ?string $before): Page
    {
        $this->get($customerId);

        return Page::keyset(
            $this->cursor($after),
            $this->cursor($before),
            self::PAGE_SIZE,
            fn (?string $cursor, bool $backward, int $limit): array => $this->orders->byCustomer(
                $customerId,
                $cursor === null ? null : (int) $cursor,
                $backward,
                $limit,
            ),
            static fn (Order $order): string => (string) $order->id,
        );
    }

    private function cursor(?string $cursor): ?string
    {
        return $cursor !== null && preg_match('/^\d{1,18}$/D', $cursor) === 1 ? $cursor : null;
    }

    /** @return array{string, ?string, ?string, Address} name, email, phone, address */
    private function validate(CustomerInput $input): array
    {
        $errors = [];
        $fields = [
            'name' => [$input->name, 'name', 190],
            'email' => [$input->email, 'email', 190],
            'phone' => [$input->phone, 'phone number', 40],
            'address_line1' => [$input->addressLine1, 'address', 190],
            'address_line2' => [$input->addressLine2, 'address', 190],
            'city' => [$input->city, 'city', 100],
            'region' => [$input->region, 'region', 100],
            'postal_code' => [$input->postalCode, 'postal code', 20],
        ];
        foreach ($fields as $field => [$value, $label, $max]) {
            if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max) {
                $errors[$field] = sprintf('The %s can have at most %d characters.', $label, $max);
            } elseif (preg_match('/\p{C}/u', $value) === 1) {
                $errors[$field] = sprintf('The %s cannot contain tabs, line breaks or invisible characters.', $label);
            }
        }

        if ($input->name === '') {
            $errors['name'] = 'Enter a name.';
        }
        if (!isset($errors['email']) && $input->email !== '') {
            if (filter_var($input->email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
                $errors['email'] = 'Enter a valid email address.';
            }
        }
        if ($input->countryCode !== '' && preg_match('/^[A-Za-z]{2}$/D', $input->countryCode) !== 1) {
            $errors['country_code'] = 'Enter a two letter country code, such as US.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $optional = static fn (string $value): ?string => $value === '' ? null : $value;

        return [
            $input->name,
            $optional($input->email),
            $optional($input->phone),
            new Address(
                $optional($input->addressLine1),
                $optional($input->addressLine2),
                $optional($input->city),
                $optional($input->region),
                $optional($input->postalCode),
                $optional(strtoupper($input->countryCode)),
            ),
        ];
    }
}
