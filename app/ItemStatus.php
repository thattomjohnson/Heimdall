<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * heimdall-gusgato: the last status check of one tile.
 *
 * @property int $item_id
 * @property string $state up | down
 * @property int|null $http_code
 * @property int|null $latency_ms
 * @property string|null $error
 * @property \Illuminate\Support\Carbon $checked_at
 */
class ItemStatus extends Model
{
    /** A result older than this shows as "not checked" (grey). */
    public const STALE_AFTER_SECONDS = 300;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'item_id';

    protected $fillable = ['item_id', 'state', 'http_code', 'latency_ms', 'error', 'checked_at'];

    protected $casts = [
        'http_code' => 'integer',
        'latency_ms' => 'integer',
        'checked_at' => 'datetime',
    ];

    public function isFresh(): bool
    {
        return $this->checked_at !== null
            && $this->checked_at->gt(now()->subSeconds(self::STALE_AFTER_SECONDS));
    }
}
