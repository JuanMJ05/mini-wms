<?php

declare(strict_types=1);

namespace MiniWms\Core;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class View
{
    /** @var array<string, mixed> */
    private array $shared = [];

    public function __construct(private readonly string $templatesPath)
    {
    }

    public function share(string $key, mixed $value): void
    {
        $this->shared[$key] = $value;
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $data = [...$this->shared, ...$data];
        $content = $this->capture($template, $data);

        return $layout === null ? $content : $this->capture($layout, [...$data, 'content' => $content]);
    }

    /** @param array<string, mixed> $data */
    private function capture(string $template, array $data): string
    {
        if (preg_match('#^[a-z0-9_/-]+$#D', $template) !== 1) {
            throw new InvalidArgumentException('Invalid template name.');
        }

        $file = $this->templatesPath . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new RuntimeException(sprintf('Template "%s" not found.', $template));
        }

        // A static closure keeps $this and local variables out of the template scope.
        $include = static function (string $__file, array $__data): void {
            extract($__data, EXTR_SKIP);
            require $__file;
        };

        ob_start();
        try {
            $include($file, $data);
        } catch (Throwable $exception) {
            ob_end_clean();

            throw $exception;
        }

        return (string) ob_get_clean();
    }
}
