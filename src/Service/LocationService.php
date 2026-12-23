<?php

declare(strict_types=1);

namespace MiniWms\Service;

use MiniWms\Dto\Location;
use MiniWms\Dto\LocationInput;
use MiniWms\Dto\LocationTotals;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\LocationRepository;
use MiniWms\Repository\StockRepository;
use mysqli_sql_exception;

final class LocationService
{
    private const ERROR_DUPLICATE_KEY = 1062;

    private const CODE_TAKEN = 'Another location already uses this code.';

    public function __construct(
        private readonly LocationRepository $locations,
        private readonly StockRepository $stock,
    ) {
    }

    public function get(int $id): Location
    {
        return $this->locations->findById($id) ?? throw new NotFoundException('Location not found.');
    }

    /** @return list<Location> */
    public function all(): array
    {
        return $this->locations->all();
    }

    /** @return list<LocationTotals> by code */
    public function totals(): array
    {
        return $this->locations->withTotals();
    }

    /**
     * @param list<LocationTotals> $totals
     * @return list<LocationTotals> only locations that hold stock, largest first
     */
    public function largestFirst(array $totals): array
    {
        $holding = array_values(array_filter($totals, static fn (LocationTotals $row): bool => $row->units > 0));
        usort($holding, static fn (LocationTotals $a, LocationTotals $b): int
            => [$b->units, $a->location->code] <=> [$a->units, $b->location->code]);

        return $holding;
    }

    /** @return list<Location> */
    public function active(): array
    {
        return $this->locations->active();
    }

    public function countActive(): int
    {
        return $this->locations->countActive();
    }

    public function create(LocationInput $input): int
    {
        [$code, $description] = $this->validate($input, null);

        try {
            return $this->locations->create($code, $description);
        } catch (mysqli_sql_exception $e) {
            throw $this->translateDuplicate($e);
        }
    }

    public function update(int $id, LocationInput $input): void
    {
        $this->get($id);
        [$code, $description] = $this->validate($input, $id);

        try {
            $this->locations->update($id, $code, $description);
        } catch (mysqli_sql_exception $e) {
            throw $this->translateDuplicate($e);
        }
    }

    public function deactivate(int $id): void
    {
        $this->get($id);
        // The second check covers stock that arrives after the first one.
        if ($this->stock->hasStockAt($id) || !$this->locations->deactivateIfEmpty($id)) {
            throw new ValidationException([
                'location' => 'This location still holds stock. Move or adjust it first.',
            ]);
        }
    }

    public function activate(int $id): void
    {
        $this->get($id);
        $this->locations->activate($id);
    }

    /**
     * @return array{string, ?string} code, description
     */
    private function validate(LocationInput $input, ?int $id): array
    {
        $errors = [];

        $code = strtoupper($input->code);
        if ($code === '') {
            $errors['code'] = 'Enter a code.';
        } elseif (preg_match('/^[A-Z0-9-]{1,32}$/D', $code) !== 1) {
            $errors['code'] = 'Use up to 32 letters, digits and dashes.';
        } elseif (($other = $this->locations->findByCode($code)) !== null && $other->id !== $id) {
            $errors['code'] = self::CODE_TAKEN;
        }

        $description = $input->description === '' ? null : $input->description;
        if (
            $description !== null
            && (!mb_check_encoding($description, 'UTF-8') || mb_strlen($description) > 190)
        ) {
            $errors['description'] = 'The description can have at most 190 characters.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [$code, $description];
    }

    private function translateDuplicate(mysqli_sql_exception $e): ValidationException|mysqli_sql_exception
    {
        return $e->getCode() === self::ERROR_DUPLICATE_KEY
            ? new ValidationException(['code' => self::CODE_TAKEN])
            : $e;
    }
}
