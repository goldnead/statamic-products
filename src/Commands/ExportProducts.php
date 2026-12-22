<?php

namespace Goldnead\StatamicProducts\Commands;

use Goldnead\StatamicProducts\Support\Csv\CsvCommand;
use Goldnead\StatamicProducts\Support\Csv\ProductCsv;

class ExportProducts extends CsvCommand
{
    protected $signature = 'products:export {datei} {--brand=}';

    protected function process(int $brand): int
    {
        $csv = ProductCsv::export($brand, fn ($handle) => $this->warn($handle.': '.__('statamic-products::csv.restricted')));
        if (file_put_contents($this->argument('datei'), $csv) !== strlen($csv)) {
            $this->error(__('statamic-products::csv.failed'));

            return self::FAILURE;
        }
        $this->info(__('statamic-products::csv.exported'));

        return self::SUCCESS;
    }
}
