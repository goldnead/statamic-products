<?php

namespace Goldnead\StatamicProducts\Support\Csv;

use Goldnead\StatamicPayments\Support\Brands;

final class CsvBrand
{
    public static function current(): ?int
    {
        return match (Brands::mode()) {
            Brands::SINGLE => Brands::NONE,
            Brands::MULTI => Brands::readerId() ?: null,
            default => null,
        };
    }
}
