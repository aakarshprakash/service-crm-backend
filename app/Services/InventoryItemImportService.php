<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * Bulk add/update of inventory items (spares, consumables, and stock-untracked "common" parts)
 * from an uploaded Excel/CSV sheet. A row whose code already exists in the catalogue updates
 * that item; any other code adds a new one.
 */
class InventoryItemImportService
{
    private const MAX_ROWS = 5000;

    private const COLUMNS = ['Code', 'Name', 'Type', 'Category', 'Unit', 'Price', 'HSN Code', 'GST Rate', 'Reorder Level', 'Active'];

    private const TYPES = ['spare', 'consumable', 'common'];

    private const UNITS = ['nos', 'kg', 'gram', 'ltr', 'ml', 'metre'];

    private const GST_RATES = [0, 0.25, 3, 5, 12, 18, 28];

    /** Recognised header text (lower-cased, trimmed) => the field it fills. */
    private const HEADER_MAP = [
        'code' => 'code', 'name' => 'name', 'item' => 'name', 'type' => 'type', 'category' => 'category',
        'unit' => 'unit_of_measure', 'unit of measure' => 'unit_of_measure', 'uom' => 'unit_of_measure',
        'price' => 'unit_price', 'unit price' => 'unit_price', 'selling price' => 'unit_price', 'selling price per unit' => 'unit_price',
        'hsn code' => 'hsn_code', 'hsn' => 'hsn_code', 'gst rate' => 'gst_rate', 'gst' => 'gst_rate', 'gst %' => 'gst_rate',
        'reorder level' => 'reorder_level', 'active' => 'is_active',
    ];

    /** A blank template with sample rows, dropdowns, and how to fill it. */
    public function template(): string
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Items');
        $sheet->fromArray(self::COLUMNS);
        $sheet->fromArray(['SPR-001', 'Sample fan motor', 'spare', 'AC Parts', 'nos', 450, '8414', 18, 2, 'yes'], null, 'A2');
        $sheet->fromArray(['CMN-TAPE', 'Insulation tape', 'common', '', 'nos', 20, '', '', '', 'yes'], null, 'A3');
        $last = $sheet->getHighestColumn();
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');
        $sheet->freezePane('A2');
        foreach (['A' => 14, 'B' => 28, 'C' => 12, 'D' => 18, 'E' => 10, 'F' => 10, 'G' => 11, 'H' => 10, 'I' => 14, 'J' => 9] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }
        $this->validations($sheet, 2000);

        $help = $book->createSheet()->setTitle('How to fill');
        $help->fromArray([
            ['How to fill the item import template'],
            [''],
            ['One row per item. Code and Name are required on every row.'],
            ['Code already in the catalogue -> that item is updated. A new code adds a new item.'],
            ['Type: spare, consumable or common (pick from the list).'],
            ['Common items are not stock-tracked: technicians can use them on any job regardless of stock, and Reorder Level / stock-in do not apply to them.'],
            ['Unit: nos, kg, gram, ltr, ml or metre.'],
            ['Price is in rupees, including GST.'],
            ['GST Rate is a percentage (0, 0.25, 3, 5, 12, 18 or 28). Leave blank to use the company default.'],
            ['Active: yes or no. Leave blank for yes.'],
        ]);
        $help->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $help->getColumnDimension('A')->setWidth(110);
        $book->setActiveSheetIndex(0);

        return $this->save($book);
    }

    /** @return array{lines: int, created: int, updated: int, rejected: int, problems: array} */
    public function import(UploadedFile $file, bool $dryRun): array
    {
        $rows = $this->rows($file);
        $problems = [];
        $byCode = [];
        foreach ($rows as $row) {
            if (isset($row['error'])) {
                $problems[] = $row['error'];

                continue;
            }
            $byCode[mb_strtoupper($row['fields']['code'])] = $row['fields']; // a later row with the same code wins
        }

        $tenantId = app(TenantContext::class)->id();
        $existing = InventoryItem::where('tenant_id', $tenantId)->whereIn('code', array_keys($byCode))->get()->keyBy(fn ($i) => mb_strtoupper($i->code));

        $creates = [];
        $updates = [];
        foreach ($byCode as $code => $fields) {
            $item = $existing->get($code);
            unset($fields['code']);
            if ($item) {
                $updates[] = [$item, $fields];
            } else {
                $creates[$code] = $fields;
            }
        }

        $summary = [
            'lines' => count($rows), 'created' => count($creates), 'updated' => count($updates),
            'rejected' => count($problems), 'problems' => array_slice($problems, 0, 100),
        ];
        if ($dryRun || (! $creates && ! $updates)) {
            return $summary;
        }

        DB::transaction(function () use ($creates, $updates) {
            foreach ($creates as $code => $fields) {
                InventoryItem::create($fields + ['code' => $code]);
            }
            foreach ($updates as [$item, $fields]) {
                $item->fill($fields)->save();
            }
        });

        return $summary;
    }

    /** @return array<int, array{fields?: array, error?: string}> */
    private function rows(UploadedFile $file): array
    {
        try {
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($file->getRealPath(), [
                \PhpOffice\PhpSpreadsheet\IOFactory::READER_XLSX, \PhpOffice\PhpSpreadsheet\IOFactory::READER_XLS, \PhpOffice\PhpSpreadsheet\IOFactory::READER_CSV,
            ]);
            $sheet = $reader->load($file->getRealPath())->getActiveSheet();
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'This file could not be opened. Upload the Excel file (.xlsx, .xls or .csv) exported from the template.']);
        }

        $lastRow = $sheet->getHighestDataRow();
        if ($lastRow > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'This file has more than '.number_format(self::MAX_ROWS).' rows. Split it into smaller files and upload them one after another.']);
        }
        $grid = $sheet->rangeToArray('A1:'.$sheet->getHighestDataColumn().$lastRow, null, true, false, false);

        $map = null;
        $headerIndex = null;
        foreach (array_slice($grid, 0, 5, true) as $i => $cells) {
            $candidate = [];
            foreach ($cells as $c => $header) {
                $key = mb_strtolower(trim((string) $header));
                if (isset(self::HEADER_MAP[$key]) && ! in_array(self::HEADER_MAP[$key], $candidate, true)) {
                    $candidate[$c] = self::HEADER_MAP[$key];
                }
            }
            if (in_array('code', $candidate, true) && in_array('name', $candidate, true)) {
                $map = $candidate;
                $headerIndex = $i;
                break;
            }
        }
        if ($map === null) {
            throw ValidationException::withMessages(['file' => 'No "Code" and "Name" columns found. Download the template and keep its headings.']);
        }

        $rows = [];
        foreach (array_slice($grid, $headerIndex + 1, null, true) as $rowNumber => $cells) {
            $raw = [];
            foreach ($map as $c => $field) {
                $raw[$field] = $cells[$c] ?? null;
            }
            if (array_filter($raw, fn ($v) => $v !== null && trim((string) $v) !== '') === []) {
                continue; // blank row
            }
            $rows[] = $this->parseRow($raw, $rowNumber + 1);
        }

        return $rows;
    }

    private function parseRow(array $raw, int $excelRow): array
    {
        $code = trim((string) ($raw['code'] ?? ''));
        $name = trim((string) ($raw['name'] ?? ''));
        if ($code === '' || $name === '') {
            return ['error' => "Row {$excelRow}: Code and Name are both required."];
        }
        if (! preg_match('/^[A-Za-z0-9._\-\/]+$/', $code)) {
            return ['error' => "Row {$excelRow}: \"{$code}\" is not a valid code (letters, numbers, . _ - / only)."];
        }

        $type = mb_strtolower(trim((string) ($raw['type'] ?? 'spare')));
        if (! in_array($type, self::TYPES, true)) {
            return ['error' => "Row {$excelRow}: Type must be spare, consumable or common."];
        }

        $unit = mb_strtolower(trim((string) ($raw['unit_of_measure'] ?? 'nos')));
        if (! in_array($unit, self::UNITS, true)) {
            return ['error' => "Row {$excelRow}: Unit must be one of ".implode(', ', self::UNITS).'.'];
        }

        $priceRaw = $raw['unit_price'] ?? null;
        if ($priceRaw === null || trim((string) $priceRaw) === '' || ! is_numeric($priceRaw) || (float) $priceRaw < 0) {
            return ['error' => "Row {$excelRow}: Price must be a number of 0 or more."];
        }

        $hsn = trim((string) ($raw['hsn_code'] ?? ''));
        if ($hsn !== '' && ! preg_match('/^[0-9]{4,8}$/', $hsn)) {
            return ['error' => "Row {$excelRow}: HSN code must be 4 to 8 digits."];
        }

        $gstRaw = $raw['gst_rate'] ?? null;
        $gst = null;
        if ($gstRaw !== null && trim((string) $gstRaw) !== '') {
            $gst = (float) $gstRaw;
            if (! in_array($gst, self::GST_RATES)) {
                return ['error' => "Row {$excelRow}: GST Rate must be one of ".implode(', ', self::GST_RATES).'.'];
            }
        }

        $reorderRaw = $raw['reorder_level'] ?? null;
        $reorder = 0;
        if ($reorderRaw !== null && trim((string) $reorderRaw) !== '') {
            if (! is_numeric($reorderRaw) || (float) $reorderRaw < 0) {
                return ['error' => "Row {$excelRow}: Reorder Level must be a number of 0 or more."];
            }
            $reorder = (float) $reorderRaw;
        }

        $activeRaw = mb_strtolower(trim((string) ($raw['is_active'] ?? 'yes')));
        $active = ! in_array($activeRaw, ['no', 'false', '0', 'inactive'], true);

        return ['fields' => [
            'code' => $code, 'name' => $name, 'type' => $type, 'category' => trim((string) ($raw['category'] ?? '')) ?: null,
            'unit_of_measure' => $unit, 'unit_price' => (int) round((float) $priceRaw * 100), 'hsn_code' => $hsn ?: null,
            'gst_rate' => $gst, 'reorder_level' => $reorder, 'is_active' => $active,
        ]];
    }

    private function validations(Worksheet $sheet, int $rows): void
    {
        $lists = ['C' => self::TYPES, 'E' => self::UNITS, 'J' => ['yes', 'no']];
        foreach ($lists as $col => $values) {
            $rule = new DataValidation;
            $rule->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)->setShowErrorMessage(true)
                ->setErrorTitle('Pick from the list')->setError('Choose one of the values in the list.')
                ->setFormula1('"'.implode(',', $values).'"');
            $sheet->setDataValidation("{$col}2:{$col}{$rows}", $rule);
        }
    }

    private function save(Spreadsheet $book): string
    {
        $path = tempnam(sys_get_temp_dir(), 'inv'); // sent as .xlsx and deleted after the download
        (new Xlsx($book))->save($path);

        return $path;
    }
}
