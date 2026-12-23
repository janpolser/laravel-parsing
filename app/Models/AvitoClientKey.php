<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AvitoClientKey extends Model
{
    public const STATUS_CANDIDATE = 'candidate';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_STALE = 'stale';

    public const STATUS_REJECTED = 'rejected';

    protected $connection = 'avito';

    protected $table = 'avito_client_keys';

    protected $fillable = [
        'key',
        'proxy',
        'api_version',
        'source',
        'status',
        'failures',
        'meta',
        'checked_at',
        'last_ok_at',
    ];

    protected $casts = [
        'meta' => 'array',
        'checked_at' => 'datetime',
        'last_ok_at' => 'datetime',
        'failures' => 'integer',
        'api_version' => 'integer',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeForProxy(Builder $query, string $proxy): Builder
    {
        return $query->where('proxy', $proxy);
    }

    public function isStale(int $ttlSeconds): bool
    {
        if ($this->last_ok_at === null) {
            return true;
        }

        return $this->last_ok_at->lt(now()->subSeconds($ttlSeconds));
    }

    public function maskedKey(): string
    {
        $length = strlen($this->key);

        if ($length <= 12) {
            return $this->key;
        }

        return substr($this->key, 0, 6).'…'.substr($this->key, -4);
    }
}
