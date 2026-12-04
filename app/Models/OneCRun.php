<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $type
 * @property string $status
 * @property array<string, mixed>|null $params
 * @property array<string, mixed>|null $stats
 * @property string|null $output
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class OneCRun extends Model
{
    protected $table = 'onec_runs';

    protected $fillable = [
        'type',
        'status',
        'params',
        'stats',
        'output',
        'error',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'params' => 'array',
        'stats' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
