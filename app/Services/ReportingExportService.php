<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Font;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class ReportingExportService
{
    /** @param array<string, mixed> $report
     *  @return array{contents: string, filename: string, mime_type: string} */
    public function make(string $format, string $companyId, string $view, array $report): array
    {
        $company = Company::query()->findOrFail($companyId, ['id', 'name', 'trade_name', 'ruc']);
        $filename = sprintf('reporte-%s-%s-%s.%s', $view, $report['meta']['period']['from'], $report['meta']['period']['to'], $format);

        if ($format === 'pdf') {
            return [
                'contents' => Pdf::loadView('pdf.analytics-report', [
                    'company' => $company,
                    'report' => $report,
                    'view' => $view,
                    'table' => $this->tableFor($view, $report),
                ])->setPaper('a4', 'landscape')->output(),
                'filename' => $filename,
                'mime_type' => 'application/pdf',
            ];
        }

        return [
            'contents' => $this->xlsx($company, $view, $report),
            'filename' => $filename,
            'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
    }

    /** @param array<string, mixed> $report */
    private function xlsx(Company $company, string $view, array $report): string
    {
        $spreadsheet = new Spreadsheet();
        $overview = $spreadsheet->getActiveSheet();
        $overview->setTitle('Resumen');
        $overview->mergeCells('A1:C1')->setCellValue('A1', $company->trade_name ?: $company->name);
        $overview->mergeCells('A2:C2')->setCellValue('A2', 'Reporte de '.$this->viewLabel($view));
        $overview->setCellValue('A3', 'Período')->setCellValue('B3', $report['meta']['period']['from'].' al '.$report['meta']['period']['to']);
        $overview->setCellValue('A4', 'Generado')->setCellValue('B4', $report['meta']['generated_at']);
        $overview->fromArray(['Indicador', 'Valor actual', 'Período anterior', 'Variación'], null, 'A6');
        $row = 7;
        foreach ($report['summary'] as $metric) {
            $overview->fromArray([$metric['label'], $metric['value'], $metric['previous'], $metric['change_percent']], null, 'A'.$row++);
        }
        $this->styleSheet($overview, 4, $row - 1);
        $overview->getStyle('A1')->getFont()->setBold(true)->setSize(16)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFFFF'));
        $overview->getStyle('A1:C1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF17324D');
        $overview->getStyle('A2')->getFont()->setBold(true)->setSize(12);

        $table = $this->tableFor($view, $report);
        $detail = $spreadsheet->createSheet();
        $detail->setTitle('Detalle');
        $detail->mergeCells('A1:'.$this->columnLetter(count($table['columns'])).'1')->setCellValue('A1', $table['title']);
        $detail->fromArray($table['columns'], null, 'A3');
        $row = 4;
        foreach ($table['rows'] as $values) {
            foreach ($values as $column => $value) {
                $detail->setCellValueExplicit($this->columnLetter($column + 1).$row, (string) ($value ?? ''), DataType::TYPE_STRING);
            }
            $row++;
        }
        $this->styleSheet($detail, 3, max(3, $row - 1));
        $detail->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFFFF'));
        $detail->getStyle('A1:'.$this->columnLetter(count($table['columns'])).'1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF17324D');

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');

        return (string) ob_get_clean();
    }

    private function styleSheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, int $headerRow, int $lastRow): void
    {
        $lastColumn = $sheet->getHighestColumn();
        $sheet->freezePane('A'.($headerRow + 1));
        $sheet->getStyle('A'.$headerRow.':'.$lastColumn.$headerRow)->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFFFF'));
        $sheet->getStyle('A'.$headerRow.':'.$lastColumn.$headerRow)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1F5D8F');
        $sheet->getStyle('A'.$headerRow.':'.$lastColumn.$lastRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A'.$headerRow.':'.$lastColumn.$lastRow)->getAlignment()->setWrapText(true);
        foreach (range('A', $lastColumn) as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $sheet->setAutoFilter('A'.$headerRow.':'.$lastColumn.$headerRow);
    }

    /** @param array<string, mixed> $report
     *  @return array{title: string, columns: array<int, string>, rows: array<int, array<int, mixed>>} */
    private function tableFor(string $view, array $report): array
    {
        $tables = [
            'products' => ['Productos vendidos', ['Producto', 'SKU', 'Unidades', 'Ingreso neto', 'COGS', 'Margen bruto', 'Margen %'], $report['rankings']['products'], fn (array $row): array => [$row['name'], $row['sku'], $row['units'], $row['revenue'], $row['cogs'], $row['gross_profit'], $row['margin_percent'].'%']],
            'customers' => ['Clientes y cartera', ['Cliente', 'Facturación', 'Ventas', 'Ticket', 'Pendiente', 'Vencido'], $report['rankings']['customers'], fn (array $row): array => [$row['name'], $row['revenue'], $row['sales_count'], $row['average_ticket'], $row['outstanding'], $row['overdue']]],
            'suppliers' => ['Proveedores y obligaciones', ['Proveedor', 'Compras', 'Pagado', 'Pendiente', 'Vencido', 'Documentos'], $report['rankings']['suppliers'], fn (array $row): array => [$row['name'], $row['purchases'], $row['paid'], $row['outstanding'], $row['overdue'], $row['purchase_count']]],
            'expenses' => ['Gastos por categoría', ['Categoría', 'Monto', 'Registros', 'Variación'], $report['rankings']['expense_categories'], fn (array $row): array => [$row['name'], $row['amount'], $row['count'], $row['change_percent'] === null ? 'Nuevo' : $row['change_percent'].'%']],
            'payments' => ['Cobros por cliente y método', ['Cliente', 'Método', 'Cobrado neto'], $report['details']['customer_payments'], fn (array $row): array => [$row['customer'], $row['method'], $row['amount']]],
            'taxes' => ['Impuestos por tarifa', ['Tarifa', 'Base imponible', 'Impuesto'], $report['details']['taxes'], fn (array $row): array => [$row['rate'].'%', $row['base'], $row['amount']]],
            'team' => ['Ventas por usuario', ['Usuario', 'Ventas', 'Facturación neta'], $report['rankings']['sales_by_user'], fn (array $row): array => [$row['name'], $row['sales_count'], $row['revenue']]],
            'sales' => ['Evolución diaria', ['Fecha', 'Vendido', 'Cobrado', 'Gastos', 'Margen bruto'], $report['series'], fn (array $row): array => [$row['date'], $row['sales'], $row['collected'], $row['expenses'], $row['gross_profit']]],
        ];
        $definition = $tables[$view] ?? ['Resumen de rentabilidad', ['Ingreso neto', 'COGS', 'Margen bruto', 'Gastos', 'Resultado operativo'], [[
            'net_revenue' => $report['summary']['net_revenue']['value'], 'cogs' => $report['summary']['cogs']['value'], 'gross_profit' => $report['summary']['gross_profit']['value'], 'expenses' => $report['summary']['expenses']['value'], 'operating_result' => $report['summary']['operating_result']['value'],
        ]], fn (array $row): array => array_values($row)];

        return ['title' => $definition[0], 'columns' => $definition[1], 'rows' => array_map($definition[3], $definition[2])];
    }

    private function viewLabel(string $view): string
    {
        return ['sales' => 'Ventas', 'products' => 'Productos', 'customers' => 'Clientes', 'suppliers' => 'Compras y proveedores', 'expenses' => 'Gastos', 'profitability' => 'Rentabilidad', 'payments' => 'Pagos', 'taxes' => 'Impuestos', 'team' => 'Usuarios y operación'][$view] ?? 'Reporte';
    }

    private function columnLetter(int $count): string
    {
        return \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max(1, $count));
    }
}
