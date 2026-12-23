<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Dto\Customer;
use MiniWms\Dto\CustomerInput;
use MiniWms\Exception\NotFoundException;
use PHPUnit\Framework\Attributes\Test;

final class CustomerServiceTest extends OrderTestCase
{
    #[Test]
    public function createsAndUpdatesACustomer(): void
    {
        $id = $this->customers->create(new CustomerInput('Ana', 'ana@example.com'));
        $this->clock->advance('+1 day');
        $this->customers->update($id, new CustomerInput('Ana B', phone: '555 0100', city: 'Springfield'));

        $customer = $this->customers->get($id);
        self::assertSame('Ana B', $customer->name);
        self::assertNull($customer->email);
        self::assertNull($customer->address->line1);
        self::assertSame('Springfield', $customer->address->city);
        self::assertNull($customer->shopifyCustomerId);
        self::assertSame('2026-01-15', $customer->createdAt->format('Y-m-d'));
        self::assertSame('2026-01-16', $customer->updatedAt->format('Y-m-d'));
    }

    #[Test]
    public function validatesTheFields(): void
    {
        $this->assertInvalid(
            fn () => $this->customers->create(new CustomerInput(
                '',
                'nope',
                str_repeat('1', 41),
                countryCode: 'USA',
            )),
            'phone',
            'name',
            'email',
            'country_code',
        );
    }

    #[Test]
    public function searchesByNamePrefixOrExactEmail(): void
    {
        $this->customers->create(new CustomerInput('Ana', 'ana@example.com'));
        $this->customers->create(new CustomerInput('Bruno', 'b@example.com'));
        $names = fn (string $search): array => array_map(
            static fn (Customer $c): string => $c->name,
            $this->customers->list($search, null, null)->items,
        );

        self::assertSame(['Bruno'], $names('bru'));
        self::assertSame(['Ana'], $names('ana@example.com'));
        self::assertSame([], $names('example.com'));
    }

    #[Test]
    public function pagesByNameWithoutLosingNamesakes(): void
    {
        $expected = [];
        foreach (['Cy', 'Al', 'Bo'] as $name) {
            for ($i = 0; $i < 21; $i++) {
                $expected[$name][] = (string) $this->customer($name);
            }
        }
        ksort($expected);

        $this->assertPaging(
            fn (?string $a, ?string $b) => $this->customers->list('', $a, $b),
            static fn (Customer $c): string => (string) $c->id,
            array_merge(...array_values($expected)),
        );
    }

    #[Test]
    public function deletesOnlyCustomersWithoutOrders(): void
    {
        $this->product('MUG-1');
        $buyer = $this->customer();
        $other = $this->customer();
        $this->order(['MUG-1' => 1], $buyer);

        $this->assertInvalid(fn () => $this->customers->delete($buyer), 'customer');
        $this->customers->delete($other);

        self::assertSame($buyer, $this->customers->get($buyer)->id);
        $this->expectException(NotFoundException::class);
        $this->customers->get($other);
    }
}
