<?php

namespace Goldnead\StatamicProducts\Commands;

use Goldnead\StatamicProducts\Support\Csv\CsvCommand;
use Goldnead\StatamicProducts\Support\Csv\ProductCsv;
use Goldnead\StatamicProducts\Support\Csv\ProductImport;
use Symfony\Component\Console\Output\OutputInterface;

class ImportProducts extends CsvCommand
{
    protected $signature = 'products:import {datei} {--dry-run} {--brand=}';

    protected function process(int $brand): int
    {
        $csv = file_get_contents($this->argument('datei'), length: ProductCsv::MAX_BYTES + 1);
        if ($csv === false) {
            $this->error(__('statamic-products::csv.failed'));

            return self::FAILURE;
        }
        $report = app(ProductImport::class)->run($csv, $brand, ! $this->option('dry-run'));
        $this->info($report['summary']);
        foreach ($report['changes'] as $change) {
            $this->output->writeln($change['line'].' '.$change['id'].' '.json_encode($change['fields'], JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
        }
        foreach ($report['errors'] as $line => $messages) {
            $this->error($line.': '.implode(' ', $messages));
        }

        return $report['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
