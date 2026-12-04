<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Начальный баланс warehouse_stock = сумма всех ячеек склада
     * (включая отрицательные остатки виртуальной WEB-ячейки —
     * они и есть уже проданное, но не укомплектованное).
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO warehouse_stock (product_id, warehouse_id, quantity, created_at, updated_at)
            SELECT
                pl.product_id,
                r.warehouse_id,
                SUM(pl.quantity),
                NOW(),
                NOW()
            FROM product_location AS pl
            JOIN locations AS l ON l.id = pl.location_id
            JOIN racks AS r ON r.id = l.rack_id
            GROUP BY pl.product_id, r.warehouse_id
            ON CONFLICT (product_id, warehouse_id) DO NOTHING
        SQL);
    }

    public function down(): void
    {
        DB::table('warehouse_stock')->delete();
    }
};
