<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Location extends Model
{
    use HasFactory;

    protected $fillable = [
        'rack_id',
        'number',
    ];

    protected $appends = [
        'code',
    ];

    protected function code(): Attribute
    {
        return Attribute::get(
            fn (): string => "{$this->rack->code}-{$this->number}",
        );
    }

    /**
     * Ячейки, доступные для новых операций: без ячеек
     * архивных стеллажей.
     */
    public function scopeSelectable(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->whereHas('rack', fn (Builder $rack) => $rack->whereNull('archived_at'))
                ->orWhereNull('rack_id');
        });
    }

    public function rack(): BelongsTo
    {
        return $this->belongsTo(Rack::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(
            Product::class,
            'product_location',
        )
            ->select('products.*')
            ->withPivot('quantity')->withTimestamps();
    }

    public function incomingMovements(): HasMany
    {
        return $this->hasMany(
            StockMovement::class,
            'to_location_id',
        );
    }

    public function outgoingMovements(): HasMany
    {
        return $this->hasMany(
            StockMovement::class,
            'from_location_id',
        );
    }
}
