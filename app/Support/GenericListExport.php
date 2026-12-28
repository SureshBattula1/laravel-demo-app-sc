<?php

namespace App\Support;

use App\Services\CsvExportService;
use App\Services\ExportService;
use App\Services\PdfExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Facades\Excel;

class GenericListExport
{
    /**
     * Download a filtered collection, honoring selected table ids when present.
     *
     * @param  array<string, string>  $columns  key => header label
     */
    public static function download(
        iterable $rows,
        Request $request,
        string $module,
        array $columns,
        string $title
    ) {
        $format = $request->get('format', 'csv');
        $selected = ExportSelection::constrain($rows, $request)->map(function ($row) use ($columns) {
            $item = [];
            foreach (array_keys($columns) as $key) {
                $item[$key] = data_get($row, $key);
            }
            $item['id'] = data_get($row, 'id');
            return $item;
        });

        $exportService = new ExportService($module);
        $exportService->setColumns(array_keys($columns));

        return match ($format) {
            'excel' => Excel::download(
                new class($selected, array_values($columns)) implements FromCollection, WithHeadings {
                    public function __construct(
                        private Collection $rows,
                        private array $headings
                    ) {}

                    public function collection(): Collection
                    {
                        return $this->rows->map(fn ($row) => collect($row)->except('id')->values());
                    }

                    public function headings(): array
                    {
                        return $this->headings;
                    }
                },
                $exportService->generateFilename('xlsx')
            ),
            'pdf' => tap(new PdfExportService($module), function (PdfExportService $pdf) use ($columns) {
                $pdf->setColumns(array_keys($columns));
                $pdf->setOrientation('landscape');
            })->generate($selected, $title)->download($exportService->generateFilename('pdf')),
            default => tap(new CsvExportService($module), function (CsvExportService $csv) use ($columns) {
                $csv->setColumns(array_keys($columns));
            })->generate($selected, $exportService->generateFilename('csv')),
        };
    }
}
