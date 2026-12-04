<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Переводит полимерные товары (трубки, стержни, прутки — Zedex,
     * капролон, фторопласт, полиамид, полиуретан и т.п.) в учёт по длине:
     * stock_mode=length, unit='м'.
     *
     * Существующие остатки в product_location конвертируются в отрезки
     * product_segments (1 ед. остатка = 1 м = 1000 мм).
     */
    public function up(): void
    {
        $polymerTerms = [
            'zedex', 'капролон', 'полиамид', 'фторопласт', 'PTFE',
            'полиуретан', 'нейлон', 'полиэтилен', 'полиацетал',
            'POM ', 'пластик', 'PVC', 'пвх',
        ];

        $formTerms = ['стержен', 'пруток', 'трубк', 'труба ', 'трубы'];

        $excludeTerms = [
            'лист', 'пластин', 'втулк', 'кольц', 'муфт', 'наконечник',
            'алюмин', 'стальн', 'латун', 'бронз', 'хром', 'оцинкован',
            'фосфатирован', 'текстолит', 'металло', 'фитинг', 'шланг', 'рукав',
        ];

        $productIds = DB::table('products')
            ->where(function ($query) use ($polymerTerms): void {
                foreach ($polymerTerms as $term) {
                    $query->orWhere('name', 'ilike', '%'.$term.'%')
                        ->orWhere('article', 'ilike', '%'.$term.'%');
                }
            })
            ->where(function ($query) use ($formTerms): void {
                foreach ($formTerms as $term) {
                    $query->orWhere('name', 'ilike', '%'.$term.'%');
                }
            })
            ->where(function ($query) use ($excludeTerms): void {
                foreach ($excludeTerms as $term) {
                    $query->where('name', 'not ilike', '%'.$term.'%');
                }
            })
            ->pluck('id');

        if ($productIds->isEmpty()) {
            return;
        }

        DB::table('products')
            ->whereIn('id', $productIds)
            ->update([
                'stock_mode' => 'length',
                'unit' => 'м',
                'updated_at' => now(),
            ]);

        // Остатки → отрезки (только положительные; отрезков ещё нет)
        $rows = DB::table('product_location')
            ->whereIn('product_id', $productIds)
            ->where('quantity', '>', 0)
            ->get(['product_id', 'location_id', 'quantity']);

        $now = now();

        foreach ($rows as $row) {
            $exists = DB::table('product_segments')
                ->where('product_id', $row->product_id)
                ->where('location_id', $row->location_id)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('product_segments')->insert([
                'product_id' => $row->product_id,
                'location_id' => $row->location_id,
                'parent_segment_id' => null,
                'length_mm' => bcmul((string) $row->quantity, '1000', 3),
                'status' => 'available',
                'stock_movement_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Обратный перевод не выполняется: отрезки и история движений
        // не должны теряться при откате миграции.
    }
};
