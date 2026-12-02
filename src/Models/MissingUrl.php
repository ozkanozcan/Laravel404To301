<?php

namespace OzkanOzcan\Laravel404To301\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use OzkanOzcan\Laravel404To301\Support\RedirectRules;

/**
 * @property int         $id
 * @property string      $url
 * @property string|null $referer
 * @property string|null $user_agent
 * @property string|null $ip_address
 * @property int         $hit_count
 * @property \Illuminate\Support\Carbon|null $last_seen_at
 */
class MissingUrl extends Model
{
    protected $fillable = [
        'url',
        'referer',
        'user_agent',
        'ip_address',
        'hit_count',
        'last_seen_at',
    ];

    protected $casts = [
        'hit_count'    => 'integer',
        'last_seen_at' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('redirect404.tables.missing_urls', 'missing_urls');
    }

    /**
     * Record or increment a hit for a missing URL.
     *
     * Uses upsert: on first occurrence creates the record, on subsequent hits increments hit_count and
     * refreshes last_seen_at, referer, user_agent and ip_address with the latest request.
     * Values are cut to the 255 characters of their columns (ip_address: 45).
     */
    public static function recordHit(string $url, Request $request): void
    {
        $now       = now();
        $referer   = RedirectRules::truncate((string) $request->header('referer', ''));
        $userAgent = RedirectRules::truncate((string) $request->userAgent());
        $ip        = RedirectRules::truncate($request->ip(), 45);

        static::upsert(
            [
                [
                    'url'          => mb_substr($url, 0, RedirectRules::MAX_COLUMN_LENGTH),
                    'referer'      => $referer,
                    'user_agent'   => $userAgent,
                    'ip_address'   => $ip,
                    'hit_count'    => 1,
                    'last_seen_at' => $now,
                    'created_at'   => $now,
                    'updated_at'   => $now,
                ],
            ],
            uniqueBy: ['url'],
            update: [
                'hit_count'    => DB::raw('hit_count + 1'),
                'referer'      => $referer,
                'user_agent'   => $userAgent,
                'ip_address'   => $ip,
                'last_seen_at' => $now,
                'updated_at'   => $now,
            ]
        );
    }

    /**
     * Delete the least valuable rows (fewest hits, then oldest last_seen_at) until at most $max remain.
     *
     * @return int Number of deleted rows
     */
    public static function pruneToLimit(int $max): int
    {
        if ($max <= 0) {
            return 0;
        }

        $excess = static::query()->count() - $max;

        if ($excess <= 0) {
            return 0;
        }

        $deleted = 0;

        static::query()
            ->orderBy('hit_count')
            ->orderBy('last_seen_at')
            ->orderBy('id')
            ->limit($excess)
            ->pluck('id')
            ->chunk(500)
            ->each(function ($ids) use (&$deleted) {
                $deleted += static::query()->whereIn('id', $ids->all())->delete();
            });

        return $deleted;
    }
}
