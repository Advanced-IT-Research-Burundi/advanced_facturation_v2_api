<?php

namespace App\Exports;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export des ventes d'une période, à raison d'une ligne par article vendu.
 */
class SalesExport extends DefaultValueBinder implements FromQuery, WithColumnFormatting, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithMapping, WithStyles
{
    private const AMOUNT_FORMAT = '#,##0.00';

    private const PAYMENT_TYPES = [
        '1' => 'Espèces',
        '2' => 'Banque',
        '3' => 'Crédit',
        '4' => 'Mobile Money',
        'cash' => 'Espèces',
        'bank' => 'Banque',
        'credit' => 'Crédit',
        'mobile' => 'Mobile Money',
    ];

    private const INVOICE_TYPES = [
        'FN' => 'Facture Normale',
        'FC' => 'Facture à Crédit',
        'RC' => 'Reçu de Caisse',
    ];

    /**
     * Colonnes disponibles, dans l'ordre du fichier.
     *
     * @var array<string, array{label: string, width: int, format?: string, total?: bool}>
     */
    public const COLUMNS = [
        'invoice_number' => ['label' => 'N° Facture', 'width' => 18],
        'date' => ['label' => 'Date', 'width' => 18, 'format' => 'dd/mm/yyyy hh:mm'],
        'invoice_type' => ['label' => 'Type de facture', 'width' => 18],
        'status' => ['label' => 'Statut', 'width' => 12],
        'customer' => ['label' => 'Client', 'width' => 28],
        'customer_tin' => ['label' => 'NIF client', 'width' => 16],
        'seller' => ['label' => 'Vendu par', 'width' => 20],
        'seller_tin' => ['label' => 'NIF vendeur', 'width' => 16],
        'payment_type' => ['label' => 'Mode de paiement', 'width' => 18],
        'product' => ['label' => 'Produit', 'width' => 35],
        'quantity' => ['label' => 'Quantité', 'width' => 10],
        'unit_price_htva' => ['label' => 'Prix unitaire HTVA', 'width' => 18, 'format' => self::AMOUNT_FORMAT],
        'amount_htva' => ['label' => 'Montant HTVA', 'width' => 16, 'format' => self::AMOUNT_FORMAT, 'total' => true],
        'tva' => ['label' => 'TVA', 'width' => 14, 'format' => self::AMOUNT_FORMAT, 'total' => true],
        'amount_tvac' => ['label' => 'Montant TVAC', 'width' => 16, 'format' => self::AMOUNT_FORMAT, 'total' => true],
    ];

    /** @var array<int, string> */
    private array $columns;

    /**
     * @param  array<int, string>|null  $columns  Clés de self::COLUMNS à exporter (toutes par défaut)
     */
    public function __construct(
        private string $startDate,
        private string $endDate,
        private bool $includeUnvalidated = false,
        ?array $columns = null,
    ) {
        $this->columns = $columns
            ? array_values(array_intersect(array_keys(self::COLUMNS), $columns))
            : array_keys(self::COLUMNS);
    }

    /**
     * @return array<int, string>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    public function query(): Builder
    {
        return Invoice::query()
            ->with(['customer', 'user', 'company:id,tp_TIN', 'invoiceItems.product:id,item_designation'])
            ->whereHas('invoiceItems')
            // Les proformas et les avoirs ne sont pas des ventes
            ->whereIn('invoice_type', array_keys(self::INVOICE_TYPES))
            ->where(function ($q) {
                $q->where('is_cancelled', false)->orWhereNull('is_cancelled');
            })
            ->when(! $this->includeUnvalidated, fn ($q) => $q->where('is_validated', true))
            ->whereDate('invoice_date', '>=', $this->startDate)
            ->whereDate('invoice_date', '<=', $this->endDate)
            ->orderBy('invoice_date')
            ->orderBy('id');
    }

    public function headings(): array
    {
        return array_map(fn (string $key) => self::COLUMNS[$key]['label'], $this->columns);
    }

    /**
     * @param  Invoice  $invoice
     */
    public function map($invoice): array
    {
        return array_map(function (array $row) {
            $row['date'] = $row['date'] ? Date::dateTimeToExcel($row['date']) : null;

            return array_map(fn (string $key) => $row[$key], $this->columns);
        }, $this->rowsFor($invoice));
    }

    /**
     * Lignes de l'export (une par article vendu), avec les mêmes colonnes que
     * le fichier Excel, pour l'aperçu à l'écran et l'export PDF.
     *
     * @return array<int, array<string, mixed>>
     */
    public function previewRows(): array
    {
        $rows = [];

        foreach ($this->query()->cursor() as $invoice) {
            foreach ($this->rowsFor($invoice) as $row) {
                $row['date'] = $row['date']?->format('Y-m-d H:i:s');
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rowsFor(Invoice $invoice): array
    {
        return $invoice->invoiceItems->map(function ($item) use ($invoice) {
            $amountHtva = round($item->item_price_nvat * $item->item_quantity, 2);

            return [
                'invoice_number' => $invoice->invoice_number,
                'date' => $invoice->invoice_date,
                'invoice_type' => self::INVOICE_TYPES[$invoice->invoice_type],
                'status' => $invoice->is_validated ? 'Validée' : 'Non validée',
                'customer' => $invoice->customer?->customer_name ?? $invoice->customer_name ?? 'Client Anonyme',
                'customer_tin' => $invoice->customer_TIN ?: $invoice->customer?->customer_TIN,
                'seller' => $invoice->user?->name ?? 'Inconnu',
                'seller_tin' => $invoice->tp_TIN ?: $invoice->company?->tp_TIN,
                'payment_type' => self::PAYMENT_TYPES[$invoice->payment_type] ?? $invoice->payment_type ?? 'Espèces',
                'product' => $item->item_designation ?? $item->product?->item_designation,
                'quantity' => $item->item_quantity,
                'unit_price_htva' => $item->item_price_nvat,
                'amount_htva' => $amountHtva,
                'tva' => round($item->item_total_amount - $amountHtva, 2),
                'amount_tvac' => $item->item_total_amount,
            ];
        })->all();
    }

    /**
     * Les textes restent des textes : un nom de client commençant par « = »
     * ne doit pas être interprété comme une formule par Excel.
     */
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnFormats(): array
    {
        $formats = [];
        foreach ($this->columns as $index => $key) {
            if (isset(self::COLUMNS[$key]['format'])) {
                $formats[$this->letter($index)] = self::COLUMNS[$key]['format'];
            }
        }

        return $formats;
    }

    public function columnWidths(): array
    {
        $widths = [];
        foreach ($this->columns as $index => $key) {
            $widths[$this->letter($index)] = self::COLUMNS[$key]['width'];
        }

        return $widths;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => 'FFFFFF'],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '10B981'],
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastRow = $sheet->getHighestDataRow();
                $totalRow = $lastRow + 1;
                $lastColumn = $this->letter(count($this->columns) - 1);

                $sheet->freezePane('A2');
                $sheet->setAutoFilter("A1:{$lastColumn}{$lastRow}");

                $sheet->setCellValueExplicit("A{$totalRow}", 'TOTAL', DataType::TYPE_STRING);
                foreach ($this->columns as $index => $key) {
                    if (empty(self::COLUMNS[$key]['total'])) {
                        continue;
                    }
                    $column = $this->letter($index);
                    $sheet->setCellValueExplicit("{$column}{$totalRow}", "=SUM({$column}2:{$column}{$lastRow})", DataType::TYPE_FORMULA);
                    $sheet->getStyle("{$column}{$totalRow}")->getNumberFormat()->setFormatCode(self::AMOUNT_FORMAT);
                }
                $sheet->getStyle("A{$totalRow}:{$lastColumn}{$totalRow}")->getFont()->setBold(true);
            },
        ];
    }

    private function letter(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index + 1);
    }
}
