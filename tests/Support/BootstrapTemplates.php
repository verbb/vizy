<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Reads the JSON bodies of `<template data-vizy-bootstrap>` elements from field HTML.
 *
 * The body is encoded with JSON_HEX_TAG, so it never contains `<`. Matching `[^<]*`
 * is exact and linear, where a lazy `(.*?)` exhausts `pcre.backtrack_limit` once a
 * body passes about 1 MB.
 */
final class BootstrapTemplates
{
    private const PATTERN = '/<template\b[^>]*data-vizy-bootstrap[^>]*>([^<]*)<\/template>/';

    /**
     * Returns the body of the first bootstrap template.
     */
    public static function first(string $html): string
    {
        $result = preg_match(self::PATTERN, $html, $matches);

        if ($result !== 1) {
            throw new RuntimeException($result === false
                ? 'Bootstrap template match failed: ' . preg_last_error_msg()
                : 'No data-vizy-bootstrap template found in ' . strlen($html) . ' bytes of HTML.');
        }

        return $matches[1];
    }

    /**
     * Returns the body of every bootstrap template, in document order.
     *
     * @return list<string>
     */
    public static function all(string $html): array
    {
        $result = preg_match_all(self::PATTERN, $html, $matches);

        if ($result === false || preg_last_error() !== PREG_NO_ERROR) {
            throw new RuntimeException('Bootstrap template match failed: ' . preg_last_error_msg());
        }

        return $matches[1];
    }
}
