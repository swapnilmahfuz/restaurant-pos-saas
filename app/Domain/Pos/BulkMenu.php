<?php

namespace App\Domain\Pos;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Throwable;

/**
 * Bulk menu upload (owner only): food name, category, price and optional VAT / SD / service charge, each included in the price or not.
 * The file is checked first and nothing is saved until the owner confirms. Missing categories are created. A food item with the same
 * name in the same category (already on the menu, or earlier in the file) is skipped, never overwritten. Photos and descriptions are added later.
 */
final class BulkMenu
{
    public const MAX_ROWS = 500;

    public const HEADER = ['Food name', 'Category', 'Price', 'VAT %', 'VAT included? (Yes/No)', 'SD %', 'SD included? (Yes/No)', 'Service charge %', 'Service charge included? (Yes/No)'];

    private const EXAMPLE = ['Chicken burger', 'Burgers', '350', '15', 'Yes', '', '', '10', 'No'];

    private const KEYS = ['name', 'category', 'price', 'vat', 'vat_incl', 'sd', 'sd_incl', 'service', 'service_incl'];

    public static function template(string $format): string
    {
        $path = tempnam(sys_get_temp_dir(), 'menu');
        $writer = $format === 'csv' ? new CsvWriter : new XlsxWriter;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(self::HEADER));
        $writer->addRow(Row::fromValues(self::EXAMPLE));
        $writer->close();

        return $path;
    }

    /** @return list<array<int,string>> the data rows (header removed), cells as trimmed text */
    public static function read(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $reader = match ($extension) {
            'xlsx' => new XlsxReader,
            'csv' => new CsvReader,
            default => throw ValidationException::withMessages(['file' => 'Upload an Excel (.xlsx) or CSV file made from the template.']),
        };
        $rows = [];
        try {
            $reader->open($file->getRealPath());
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = array_map(fn ($cell) => self::text($cell), $row->toArray());
                    if (array_filter($cells, fn ($cell) => $cell !== '') !== []) {
                        $rows[] = $cells;
                    }
                    if (count($rows) > self::MAX_ROWS + 1) {
                        break 2;
                    }
                }
                break;   // the first sheet only
            }
            $reader->close();
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'This file could not be read. Use the template and save it as .xlsx or .csv.']);
        }
        if (count($rows) < 2) {
            throw ValidationException::withMessages(['file' => 'The file has no food rows. Fill the template and try again.']);
        }
        if (count($rows) > self::MAX_ROWS + 1) {
            throw ValidationException::withMessages(['file' => 'The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']);
        }
        $order = self::columns($rows[0]);

        return array_map(fn ($row) => array_map(fn ($index) => $index === null ? '' : ($row[$index] ?? ''), $order), array_slice($rows, 1));
    }

    private static function text(mixed $cell): string
    {
        if (is_int($cell)) {
            return (string) $cell;
        }
        if (is_float($cell)) {
            return rtrim(rtrim(number_format($cell, 2, '.', ''), '0'), '.');
        }
        if ($cell instanceof \DateTimeInterface) {
            return '';
        }

        return trim((string) $cell);
    }

    /** Column positions found by header name, so a re-ordered or extended sheet still works. Food name, Category and Price are needed. */
    private static function columns(array $header): array
    {
        $norm = fn (string $text) => preg_replace('/[^a-z%]/', '', strtolower($text));
        $wanted = ['name' => 'foodname', 'category' => 'category', 'price' => 'price', 'vat' => 'vat%', 'vat_incl' => 'vatincluded', 'sd' => 'sd%', 'sd_incl' => 'sdincluded', 'service' => 'servicecharge%', 'service_incl' => 'servicechargeincluded'];
        $found = [];
        foreach ($header as $index => $title) {
            $key = $norm((string) $title);
            foreach ($wanted as $name => $match) {
                if ($key === $match || ($name !== 'price' && str_starts_with($key, $match) && ! isset($found[$name]))) {
                    $found[$name] ??= $index;
                }
            }
        }
        foreach (['name', 'category', 'price'] as $must) {
            if (! isset($found[$must])) {
                throw ValidationException::withMessages(['file' => 'The first row must have the template headings (Food name, Category, Price ...). Download the template again.']);
            }
        }

        return array_map(fn ($key) => $found[$key] ?? null, self::KEYS);
    }

    /**
     * @param  list<array<int,string>>  $rows
     * @return array{rows: list<array>, new_categories: list<string>, counts: array{add:int, skip:int, error:int}}
     */
    public static function check(int $restaurant, array $rows): array
    {
        $categories = DB::table('menu_categories')->where('restaurant_id', $restaurant)->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => (int) $id])->all();
        $seen = DB::table('menu_products as p')->join('menu_categories as c', fn ($join) => $join->on('c.restaurant_id', '=', 'p.restaurant_id')->on('c.id', '=', 'p.category_id'))
            ->where('p.restaurant_id', $restaurant)->whereNull('p.deleted_at')->get(['p.name', 'c.name as category'])
            ->mapWithKeys(fn ($row) => [mb_strtolower(trim($row->name)).'|'.mb_strtolower($row->category) => true])->all();
        $out = [];
        $newCategories = [];
        $counts = ['add' => 0, 'skip' => 0, 'error' => 0];
        foreach ($rows as $i => $cells) {
            [$name, $category, $price] = [$cells[0], $cells[1], $cells[2]];
            $errors = [];
            $name = trim(preg_replace('/\s+/u', ' ', $name));
            $category = trim(preg_replace('/\s+/u', ' ', $category));
            if ($name === '' || mb_strlen($name) > 120) {
                $errors[] = $name === '' ? 'Food name is empty' : 'Food name is longer than 120 characters';
            }
            if ($category === '' || mb_strlen($category) > 120) {
                $errors[] = $category === '' ? 'Category is empty' : 'Category is longer than 120 characters';
            }
            $price = str_replace(',', '', $price);
            $minor = null;
            if (! preg_match(Money::INPUT_PATTERN, $price) || (float) $price <= 0) {
                $errors[] = 'Price must be a number above 0, like 250 or 250.50';
            } else {
                $minor = Money::minor($price);
            }
            $taxes = [];
            foreach (['vat' => 'VAT', 'sd' => 'SD', 'service' => 'Service charge'] as $kind => $label) {
                $rate = rtrim(trim($cells[array_search($kind, self::KEYS, true)]), '%');
                $mode = strtolower(trim($cells[array_search($kind.'_incl', self::KEYS, true)]));
                if ($rate === '' && $mode === '') {
                    continue;
                }
                if (! preg_match('/\A\d{1,2}(\.\d{1,2})?\z/', $rate) || (float) $rate > 50) {
                    $errors[] = $label.' % must be a number from 0 to 50';

                    continue;
                }
                if (! in_array($mode, ['', 'yes', 'y', 'no', 'n'], true)) {
                    $errors[] = $label.' included must be Yes or No';

                    continue;
                }
                if ((float) $rate > 0) {
                    [$whole, $fraction] = array_pad(explode('.', $rate, 2), 2, '');
                    $taxes[$kind] = ['bp' => (int) $whole * 100 + (int) str_pad($fraction, 2, '0'), 'incl' => in_array($mode, ['yes', 'y'], true)];
                }
            }
            $row = ['line' => $i + 2, 'name' => $name, 'category' => $category, 'price_minor' => $minor, 'taxes' => $taxes, 'status' => 'add', 'note' => ''];
            if ($errors !== []) {
                $row['status'] = 'error';
                $row['note'] = implode('; ', $errors);
            } else {
                $key = mb_strtolower($name).'|'.mb_strtolower($category);
                if (isset($seen[$key])) {
                    $row['status'] = 'skip';
                    $row['note'] = 'Already on the menu, or earlier in this file: skipped';
                } else {
                    $seen[$key] = true;
                    if (! isset($categories[mb_strtolower($category)]) && ! in_array(mb_strtolower($category), array_map('mb_strtolower', $newCategories), true)) {
                        $newCategories[] = $category;
                    }
                }
            }
            $counts[$row['status'] === 'add' ? 'add' : $row['status']]++;
            $out[] = $row;
        }

        return ['rows' => $out, 'new_categories' => $newCategories, 'counts' => $counts];
    }

    // ---- the checked file waits on the server (not in the browser) until the owner confirms

    private static function folder(): string
    {
        $path = storage_path('app/private/menu-import');
        File::ensureDirectoryExists($path);

        return $path;
    }

    private static function file(int $restaurant, int $staff, string $token): string
    {
        abort_unless(Str::isUuid($token), 404);

        return self::folder().'/'.$restaurant.'-'.$staff.'-'.$token.'.json';
    }

    public static function keep(Counter $counter, array $checked): string
    {
        foreach (glob(self::folder().'/*.json') ?: [] as $old) {
            if (filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
        $token = (string) Str::uuid();
        file_put_contents(self::file($counter->staff->restaurant_id, $counter->staff->id, $token), json_encode($checked, JSON_THROW_ON_ERROR));

        return $token;
    }

    public static function load(Counter $counter, string $token): ?array
    {
        $path = self::file($counter->staff->restaurant_id, $counter->staff->id, $token);

        return is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;
    }

    /**
     * Saves the checked rows. The rows are checked again inside the transaction (something may have changed since the preview).
     * The token works once, so pressing the button twice adds nothing twice.
     *
     * @return array{added:int, categories:int, skipped:int}|null null when the preview is gone or was already used
     */
    public static function commit(Counter $counter, string $token): ?array
    {
        abort_unless($counter->staff->role === 'owner', 403);
        $path = self::file($counter->staff->restaurant_id, $counter->staff->id, $token);
        $kept = self::load($counter, $token);
        if ($kept === null || ! @unlink($path)) {
            return null;
        }
        $restaurant = $counter->staff->restaurant_id;
        $result = DB::transaction(function () use ($counter, $restaurant, $kept) {
            $rows = array_map(fn ($row) => [$row['name'], $row['category'], $row['price_minor'] === null ? '' : number_format($row['price_minor'] / 100, 2, '.', ''), '', '', '', '', '', ''], array_values(array_filter($kept['rows'], fn ($row) => $row['status'] !== 'error')));
            $fresh = self::check($restaurant, $rows);
            $taxes = collect($kept['rows'])->filter(fn ($row) => $row['status'] !== 'error')->values();
            $categories = DB::table('menu_categories')->where('restaurant_id', $restaurant)->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => (int) $id])->all();
            $made = 0;
            $added = 0;
            foreach ($fresh['rows'] as $index => $row) {
                if ($row['status'] !== 'add') {
                    continue;
                }
                $key = mb_strtolower($row['category']);
                if (! isset($categories[$key])) {
                    $categories[$key] = (int) DB::table('menu_categories')->insertGetId(['restaurant_id' => $restaurant, 'name' => $row['category'], 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                    $made++;
                }
                $product = DB::table('menu_products')->insertGetId(['restaurant_id' => $restaurant, 'category_id' => $categories[$key], 'name' => $row['name'], 'price_minor' => $row['price_minor'], 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('branch_products')->insert($counter->scope() + ['product_id' => $product, 'available' => true]);
                $assigned = [];
                foreach ($taxes[$index]['taxes'] as $kind => $tax) {
                    $assigned[Tax::rateFor($restaurant, $kind, $tax['bp'])] = $tax['incl'];
                }
                if ($assigned !== []) {
                    Tax::assign($restaurant, $product, $assigned);
                }
                $added++;
            }
            $counter->audit('menu.bulk_import', ['added' => $added, 'categories_created' => $made]);

            return ['added' => $added, 'categories' => $made, 'skipped' => count($kept['rows']) - $added];
        });

        return $result;
    }
}
