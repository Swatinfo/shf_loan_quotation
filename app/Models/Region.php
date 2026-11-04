<?php

namespace App\Models;

use App\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Top organisational unit (e.g. Gujarat). Holds zones; Regional Heads are
 * attached through `user_regions` and see every branch of every zone here.
 */
class Region extends Model
{
    use HasAuditColumns, SoftDeletes;

    protected $fillable = ['name', 'code', 'is_active'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function zones(): HasMany
    {
        return $this->hasMany(Zone::class);
    }

    public function branches(): HasManyThrough
    {
        return $this->hasManyThrough(Branch::class, Zone::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_regions')->withTimestamps();
    }

    public function scopeActive($query): void
    {
        $query->where('is_active', true);
    }
}
