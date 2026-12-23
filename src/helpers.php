<?php

declare(strict_types=1);

if (!function_exists('e')) {
    function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('field_attributes')) {
    /**
     * Marks a form control as invalid and links it to its help text and error message.
     *
     * @param array<string, string> $errors
     */
    function field_attributes(array $errors, string $field, bool $hasHelp = false): string
    {
        $describedBy = $hasHelp ? [$field . '-help'] : [];
        $attributes = '';
        if (isset($errors[$field])) {
            $describedBy[] = $field . '-error';
            $attributes = ' aria-invalid="true"';
        }

        return $describedBy === []
            ? $attributes
            : $attributes . ' aria-describedby="' . e(implode(' ', $describedBy)) . '"';
    }
}

if (!function_exists('field_error')) {
    /** @param array<string, string> $errors */
    function field_error(array $errors, string $field): string
    {
        return isset($errors[$field])
            ? '<p class="field__error" id="' . e($field) . '-error">' . e($errors[$field]) . '</p>'
            : '';
    }
}

if (!function_exists('time_tag')) {
    /**
     * A UTC timestamp. With $relative the script turns it into "3 hours ago" and keeps this
     * text as the tooltip; lists that are read as a record keep the exact time.
     */
    function time_tag(DateTimeImmutable $time, bool $relative = true): string
    {
        return '<time datetime="' . e($time->format(DATE_ATOM)) . '"' . ($relative ? ' data-relative' : '') . '>'
            . e($time->format('Y-m-d H:i')) . ' UTC</time>';
    }
}

if (!function_exists('status_label')) {
    function status_label(MiniWms\Enum\OrderStatus $status): string
    {
        return ucfirst(str_replace('_', ' ', $status->value));
    }
}
