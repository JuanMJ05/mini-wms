<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Session;
use MiniWms\Core\View;
use MiniWms\Dto\Product;
use MiniWms\Dto\ProductInput;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\ProductService;
use MiniWms\Service\StockService;
use MiniWms\Support\Chart\DistributionBar;
use MiniWms\Support\Chart\StockLineChart;
use MiniWms\Support\Money;

final class ProductController
{
    private const RECENT_MOVEMENTS = 10;

    public function __construct(
        private readonly ProductService $products,
        private readonly StockService $stock,
        private readonly View $view,
        private readonly Session $session,
    ) {
    }

    public function index(Request $request): Response
    {
        $search = $request->query('q');
        $page = $this->products->list(
            $search,
            $request->query('after'),
            $request->query('before'),
        );

        return $this->page('products/index', [
            'title' => 'Products',
            'search' => $search,
            'products' => $page->items,
            'pageLinks' => PageLinks::for($page, '/products', ['q' => $search]),
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $product = $this->products->get($id);
        $movements = $this->stock->movements($id, null, null, null, null)->items;
        $levels = $this->stock->levelsForProduct($id);

        return $this->page('products/show', [
            'title' => $product->name,
            'product' => $product,
            'price' => Money::format($product->unitPriceCents),
            'levels' => $levels,
            'segments' => DistributionBar::segments($levels),
            'history' => StockLineChart::from($this->stock->onHandHistory($product)),
            'total' => $this->stock->totalForProduct($product, $levels),
            'movements' => array_slice($movements, 0, self::RECENT_MOVEMENTS),
        ]);
    }

    public function newForm(): Response
    {
        return $this->form(null, new ProductInput('', '', '', '', '0'));
    }

    public function create(Request $request): Response
    {
        $input = $this->input($request);

        try {
            $id = $this->products->create($input);
        } catch (ValidationException $exception) {
            return $this->form(null, $input, $exception->errors(), 422);
        }

        $this->session->flash('success', sprintf('Product %s was created.', $input->sku));

        return Response::redirect('/products/' . $id);
    }

    public function edit(Request $request, int $id): Response
    {
        $product = $this->products->get($id);

        return $this->form($product, new ProductInput(
            $product->sku,
            $product->barcode ?? '',
            $product->name,
            Money::format($product->unitPriceCents),
            (string) $product->lowStockThreshold,
        ));
    }

    public function update(Request $request, int $id): Response
    {
        $product = $this->products->get($id);
        $input = $this->input($request);

        try {
            $this->products->update($id, $input);
        } catch (ValidationException $exception) {
            return $this->form($product, $input, $exception->errors(), 422);
        }

        $this->session->flash('success', 'Changes saved.');

        return Response::redirect('/products/' . $id);
    }

    public function archive(Request $request, int $id): Response
    {
        $this->products->archive($id);
        $this->session->flash('success', 'The product was archived.');

        return Response::redirect('/products/' . $id);
    }

    public function restore(Request $request, int $id): Response
    {
        $this->products->restore($id);
        $this->session->flash('success', 'The product is active again.');

        return Response::redirect('/products/' . $id);
    }

    public function delete(Request $request, int $id): Response
    {
        try {
            $this->products->delete($id);
        } catch (ValidationException $exception) {
            $this->session->flash('error', implode(' ', $exception->errors()));

            return Response::redirect('/products/' . $id);
        }

        $this->session->flash('success', 'The product was deleted.');

        return Response::redirect('/products');
    }

    private function input(Request $request): ProductInput
    {
        return new ProductInput(
            $request->input('sku'),
            $request->input('barcode'),
            $request->input('name'),
            $request->input('unit_price'),
            $request->input('low_stock_threshold'),
        );
    }

    /** @param array<string, string> $errors */
    private function form(?Product $product, ProductInput $input, array $errors = [], int $status = 200): Response
    {
        return $this->page('products/form', [
            'title' => $product === null ? 'New product' : 'Edit ' . $product->sku,
            'product' => $product,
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
