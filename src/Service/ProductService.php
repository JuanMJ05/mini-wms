<?php

declare(strict_types=1);

namespace MiniWms\Service;

use InvalidArgumentException;
use MiniWms\Dto\Page;
use MiniWms\Dto\Product;
use MiniWms\Dto\ProductInput;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\ProductRepository;
use MiniWms\Repository\StockRepository;
use MiniWms\Support\Money;
use mysqli_sql_exception;

final class ProductService
{
    public const PAGE_SIZE = 25;

    /** Largest value of an INT UNSIGNED column. */
    private const MAX_UNSIGNED = 4294967295;

    private const ERROR_DUPLICATE_KEY = 1062;
    private const ERROR_ROW_IS_REFERENCED = 1451;

    private const SKU_TAKEN = 'Another product already uses this SKU.';
    private const BARCODE_TAKEN = 'Another product already uses this barcode.';
    private const SKU_IS_A_BARCODE = 'Another product already uses this value as its barcode.';
    private const BARCODE_IS_A_SKU = 'Another product already uses this value as its SKU.';
    private const HAS_HISTORY = 'This product has orders or stock history. Archive it instead.';

    public function __construct(
        private readonly ProductRepository $products,
        private readonly StockRepository $stock,
    ) {
    }

    public function get(int $id): Product
    {
        return $this->products->findById($id) ?? throw new NotFoundException('Product not found.');
    }

    public function findByCode(string $code): ?Product
    {
        if ($code === '') {
            return null;
        }
        $code = mb_scrub($code);

        return $this->products->findBySku($code) ?? $this->products->findByBarcode($code);
    }

    /** @return Page<Product> */
    public function list(string $search, ?string $after, ?string $before): Page
    {
        // Broken UTF-8 from a hand-made URL must not reach the database.
        $search = mb_scrub($search);

        return Page::keyset(
            $after === null || $after === '' ? null : mb_scrub($after),
            $before === null || $before === '' ? null : mb_scrub($before),
            self::PAGE_SIZE,
            fn (?string $cursor, bool $backward, int $limit): array
                => $this->products->search($search, $cursor, $backward, $limit),
            static fn (Product $product): string => $product->sku,
        );
    }

    public function countActive(): int
    {
        return $this->products->countActive();
    }

    public function create(ProductInput $input): int
    {
        [$sku, $barcode, $name, $cents, $threshold] = $this->validate($input, null);

        try {
            return $this->products->create($sku, $barcode, $name, $cents, $threshold);
        } catch (mysqli_sql_exception $e) {
            throw $this->translateDuplicate($e);
        }
    }

    public function update(int $id, ProductInput $input): void
    {
        $this->get($id);
        [$sku, $barcode, $name, $cents, $threshold] = $this->validate($input, $id);

        try {
            $this->products->update($id, $sku, $barcode, $name, $cents, $threshold);
        } catch (mysqli_sql_exception $e) {
            throw $this->translateDuplicate($e);
        }
    }

    public function archive(int $id): void
    {
        $this->get($id);
        $this->products->setActive($id, false);
    }

    public function restore(int $id): void
    {
        $this->get($id);
        $this->products->setActive($id, true);
    }

    public function delete(int $id): void
    {
        $this->get($id);
        if ($this->stock->hasMovements($id)) {
            throw new ValidationException(['product' => self::HAS_HISTORY]);
        }

        try {
            $this->products->delete($id);
        } catch (mysqli_sql_exception $e) {
            // Stock arrived after the check above; the foreign keys kept the product.
            if ($e->getCode() === self::ERROR_ROW_IS_REFERENCED) {
                throw new ValidationException(['product' => self::HAS_HISTORY]);
            }

            throw $e;
        }
    }

    /**
     * @return array{string, ?string, string, int, int} sku, barcode, name, price in cents, threshold
     */
    private function validate(ProductInput $input, ?int $id): array
    {
        $errors = [];

        $sku = $input->sku;
        if ($sku === '') {
            $errors['sku'] = 'Enter a SKU.';
        } elseif (!$this->fits($sku, 64)) {
            $errors['sku'] = 'The SKU can have at most 64 characters.';
        } elseif ($this->hasHiddenCharacters($sku)) {
            $errors['sku'] = 'The SKU cannot contain tabs, line breaks or invisible characters.';
        } elseif (($other = $this->products->findBySku($sku)) !== null && $other->id !== $id) {
            $errors['sku'] = self::SKU_TAKEN;
        } elseif (($other = $this->products->findByBarcode($sku)) !== null && $other->id !== $id) {
            // A scanned code has to name a single product.
            $errors['sku'] = self::SKU_IS_A_BARCODE;
        }

        $barcode = $input->barcode === '' ? null : $input->barcode;
        if ($barcode !== null) {
            if (!$this->fits($barcode, 64)) {
                $errors['barcode'] = 'The barcode can have at most 64 characters.';
            } elseif ($this->hasHiddenCharacters($barcode)) {
                $errors['barcode'] = 'The barcode cannot contain tabs, line breaks or invisible characters.';
            } elseif (($other = $this->products->findByBarcode($barcode)) !== null && $other->id !== $id) {
                $errors['barcode'] = self::BARCODE_TAKEN;
            } elseif (($other = $this->products->findBySku($barcode)) !== null && $other->id !== $id) {
                $errors['barcode'] = self::BARCODE_IS_A_SKU;
            }
        }

        if ($input->name === '') {
            $errors['name'] = 'Enter a name.';
        } elseif (!$this->fits($input->name, 190)) {
            $errors['name'] = 'The name can have at most 190 characters.';
        } elseif ($this->hasHiddenCharacters($input->name)) {
            $errors['name'] = 'The name cannot contain tabs, line breaks or invisible characters.';
        }

        $cents = 0;
        try {
            $cents = Money::parse($input->unitPrice);
            if ($cents > self::MAX_UNSIGNED) {
                $errors['unit_price'] = 'The price is too large.';
            }
        } catch (InvalidArgumentException) {
            $errors['unit_price'] = 'Enter a price such as 12.50.';
        }

        $threshold = $input->lowStockThreshold === '' ? '0' : $input->lowStockThreshold;
        if (preg_match('/^\d+$/D', $threshold) !== 1 || (int) $threshold > self::MAX_UNSIGNED) {
            $errors['low_stock_threshold'] = 'Enter a whole number, 0 or more.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [$sku, $barcode, $input->name, $cents, (int) $threshold];
    }

    private function fits(string $value, int $max): bool
    {
        return mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $max;
    }

    /** Control and format characters, which look like nothing on screen. */
    private function hasHiddenCharacters(string $value): bool
    {
        return preg_match('/\p{C}/u', $value) === 1;
    }

    /** Two requests can pass the checks together; the unique index then stops the second one. */
    private function translateDuplicate(mysqli_sql_exception $e): ValidationException|mysqli_sql_exception
    {
        if ($e->getCode() !== self::ERROR_DUPLICATE_KEY) {
            return $e;
        }

        return str_contains($e->getMessage(), 'uq_products_barcode')
            ? new ValidationException(['barcode' => self::BARCODE_TAKEN])
            : new ValidationException(['sku' => self::SKU_TAKEN]);
    }
}
