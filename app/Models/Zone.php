<?php

namespace App\Models;

use App\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Middle organisational unit (e.g. Saurashtra) inside a region. Branches carry
 * `zone_id`; Zonal Heads attached through `user_zones` see every branch here.
 */
class Zone extends Model
{
    use HasAuditColumns, SoftDeletes;

    protected $fillable = ['region_id', 'name', 'code', 'is_active'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_zones')->withTimestamps();
    }

    public function scopeActive($query): void
    {
        $query->where('is_active', true);
    }
}
