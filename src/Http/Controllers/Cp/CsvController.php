<?php

namespace Goldnead\StatamicProducts\Http\Controllers\Cp;

use Goldnead\StatamicProducts\Support\Csv\CsvBrand;
use Goldnead\StatamicProducts\Support\Csv\ProductCsv;
use Goldnead\StatamicProducts\Support\Csv\ProductImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Statamic\Http\Controllers\CP\CpController;

class CsvController extends CpController
{
    private function brand(): int
    {
        abort_unless(Gate::allows('access products utility'), 403);
        $brand = CsvBrand::current();
        abort_if($brand === null, 403);

        return $brand;
    }

    public function export()
    {
        $restricted = [];
        $csv = ProductCsv::export($this->brand(), function ($handle) use (&$restricted) {
            $restricted[] = $handle;
        });

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="products.csv"',
            'Cache-Control' => 'private, no-store',
            'X-Restricted-Count' => count($restricted),
        ]);
    }

    private function key(int $brand, string $token): string
    {
        return 'products:csv:'.$brand.':'.auth()->id().':'.$token;
    }

    public function preview(Request $request, ProductImport $import)
    {
        $brand = $this->brand();
        $request->validate(['file' => ['required', 'file', 'max:2048']]);
        $csv = $request->file('file')->get();
        $report = $import->run($csv, $brand);
        if (! $report['errors']) {
            $token = bin2hex(random_bytes(16)).hash('sha256', $csv);
            abort_unless(Cache::put($this->key($brand, $token), $csv, now()->addMinutes(30)), 503);
            $report['token'] = $token;
        }

        return response()->json($report);
    }

    public function apply(Request $request, ProductImport $import)
    {
        $brand = $this->brand();
        $token = $request->validate(['token' => ['required', 'string', 'size:96', 'alpha_num:ascii']])['token'];
        $csv = Cache::pull($this->key($brand, $token));
        if (! is_string($csv) || ! hash_equals(substr($token, 32), hash('sha256', $csv))) {
            throw ValidationException::withMessages(['token' => __('statamic-products::csv.expired')]);
        }

        $report = $import->run($csv, $brand, true, (string) auth()->id());
        if (! $request->header('X-Inertia')) {
            return response()->json($report);
        }
        if ($report['errors']) {
            $errors = [];
            foreach ($report['errors'] as $line => $messages) {
                $errors['row'.$line] = __('statamic-products::csv.line').' '.$line.': '.implode(' ', $messages);
            }

            return back()->withErrors($errors);
        }

        return back()->with('message', __('statamic-products::csv.applied').' '.$report['summary']);
    }
}
