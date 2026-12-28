<?php

namespace App\Support;

/**
 * Invoice module is unused in the current school app.
 * Fees and Accounts cover finance.
 */
final class UnusedSchoolModules
{
    public const SLUGS = ['invoices'];

    public static function contains(?string $slug): bool
    {
        return $slug !== null && in_array($slug, self::SLUGS, true);
    }
}
