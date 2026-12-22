<?php

namespace Goldnead\StatamicProducts\Support\Csv;

use Goldnead\StatamicPayments\Support\Brands;
use Illuminate\Console\Command;
use Throwable;

abstract class CsvCommand extends Command
{
    public function handle(): int
    {
        $option = $this->option('brand');
        try {
            if (Brands::mode() === Brands::SINGLE && $option === null) {
                return $this->process(Brands::NONE);
            }
            if (Brands::multiBrand() && filled($option)) {
                return app('brand-context')->runFor(ctype_digit($option) ? (int) $option : $option, function () {
                    $brand = CsvBrand::current();
                    if (! $brand) {
                        throw new \RuntimeException;
                    }

                    return $this->process($brand);
                });
            }
        } catch (Throwable $e) {
            report($e);
            $this->error(__('statamic-products::csv.failed'));

            return self::FAILURE;
        }
        $this->error(__('statamic-products::csv.brand'));

        return self::FAILURE;
    }

    abstract protected function process(int $brand): int;
}
