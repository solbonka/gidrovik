<?php

namespace Database\Seeders;

use App\Models\Product;
use App\Services\Admin\ProductService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class NomenclatureProductsSeeder extends Seeder
{
    private const FILE = 'Номенклатура и цены.xls';

    public function run(): void
    {
        $path = base_path(self::FILE);

        if (! is_file($path)) {
            $this->command?->warn('Файл '.self::FILE.' не найден, пропускаем импорт.');

            return;
        }

        $reader = IOFactory::createReader('Xls');
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($path)->getSheet(0);

        $usedSlugs = Product::query()->pluck('slug')->filter()->all();
        $existingCodes = array_fill_keys(
            Product::query()->whereNotNull('code')->pluck('code')->all(),
            true,
        );
        $fileCodes = [];

        $service = app(ProductService::class);

        $created = 0;
        $skipped = 0;

        foreach ($sheet->getRowIterator() as $row) {
            $r = $row->getRowIndex();

            if ($r < 2) {
                continue;
            }

            $name = $this->normalizeName($sheet->getCell("A{$r}")->getValue());

            if ($name === null || $this->isRvd($name)) {
                $skipped++;

                continue;
            }

            $code = trim((string) $sheet->getCell("E{$r}")->getValue());

            if ($code === ''
                || isset($existingCodes[$code])
                || isset($fileCodes[$code])
            ) {
                $skipped++;

                continue;
            }

            $article = trim((string) $sheet->getCell("C{$r}")->getValue());
            $unit = $this->normalizeUnit($sheet->getCell("D{$r}")->getValue());
            $price = $sheet->getCell("G{$r}")->getValue();

            $slug = $this->uniqueSlug(Str::slug($name), $usedSlugs);
            $usedSlugs[] = $slug;
            $fileCodes[$code] = true;

            $service->create([
                'category_id' => null,
                'name' => $name,
                'slug' => $slug,
                'code' => $code,
                'article' => $article !== '' ? $article : null,
                'unit' => $unit,
                'retail_price' => is_numeric($price) ? $price : 0,
                'published' => false,
                'is_active' => true,
                'stock_mode' => 'quantity',
                'allow_cutting' => false,
            ]);

            $created++;
        }

        $this->command?->info("Номенклатура импортировано: {$created}, пропущено: {$skipped}");
    }

    private function isRvd(string $name): bool
    {
        return mb_stripos($name, 'РВД') === 0;
    }

    private function normalizeName(mixed $value): ?string
    {
        $name = trim((string) $value);
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;

        if ($name === '' || $name === '<>') {
            return null;
        }

        // кириллическая «х»/«Х» и знак «×» в размерах -> латинская x
        return str_replace(['х', 'Х', '×'], ['x', 'X', 'x'], $name);
    }

    private function normalizeUnit(mixed $value): string
    {
        $unit = trim((string) $value);

        return match ($unit) {
            '', 'шт' => 'шт.',
            'м', 'пог. м' => 'м',
            'л', 'л.' => 'л',
            'упак' => 'упаковка',
            'компл' => 'комплект',
            default => mb_substr($unit, 0, 20) ?: 'шт.',
        };
    }

    private function uniqueSlug(string $base, array $used): string
    {
        $slug = $base !== '' ? $base : 'product';
        $suffix = 1;

        while (in_array($slug, $used, true)) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
