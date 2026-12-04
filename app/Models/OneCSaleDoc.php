<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Обработанный документ продажи из 1С (РеализацияТоваровУслуг).
 *
 * Гарантирует идемпотентность импорта продаж: каждый документ 1С
 * проводится в остатки сайта ровно один раз.
 */
class OneCSaleDoc extends Model
{
    protected $table = 'onec_sales_docs';

    protected $fillable = [
        'onec_guid',
        'doc_type',
        'order_guid',
        'doc_number',
        'doc_date',
        'items_count',
        'stats',
        'processed_at',
        'reverted_at',
    ];

    protected $casts = [
        'doc_date' => 'date',
        'stats' => 'array',
        'processed_at' => 'datetime',
        'reverted_at' => 'datetime',
    ];
}
