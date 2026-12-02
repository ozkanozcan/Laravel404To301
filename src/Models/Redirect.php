<?php

namespace OzkanOzcan\Laravel404To301\Models;

use Illuminate\Database\Eloquent\Model;
use OzkanOzcan\Laravel404To301\Services\RedirectService;
use OzkanOzcan\Laravel404To301\Support\RedirectRules;

/**
 * @property int         $id
 * @property string      $from_url
 * @property string      $to_url
 * @property int         $redirect_code
 * @property int         $hits
 * @property bool        $is_active
 * @property string|null $note
 */
class Redirect extends Model
{
    protected $fillable = [
        'from_url',
        'to_url',
        'redirect_code',
        'hits',
        'is_active',
        'note',
    ];

    protected $casts = [
        'redirect_code' => 'integer',
        'hits'          => 'integer',
        'is_active'     => 'boolean',
    ];

    /** Whether the saving hook validates rules (see withoutValidation()). */
    protected static bool $validating = true;

    protected static function booted(): void
    {
        static::saving(function (self $redirect) {
            if (static::$validating) {
                $redirect->validateRule();
            }
        });

        static::saved(function (self $redirect) {
            $redirect->forgetCachedLookups();
        });

        static::deleted(function (self $redirect) {
            $redirect->forgetCachedLookups();
        });
    }

    /**
     * Run a callback without rule validation (used by redirect:sync, which validates the whole file first).
     */
    public static function withoutValidation(callable $callback): mixed
    {
        $previous          = static::$validating;
        static::$validating = false;

        try {
            return $callback();
        } finally {
            static::$validating = $previous;
        }
    }

    /**
     * Validate target, code, length and loops before the rule is stored.
     *
     * @throws \OzkanOzcan\Laravel404To301\Exceptions\InvalidRedirectException
     */
    protected function validateRule(): void
    {
        if ($this->exists && ! $this->isDirty(['from_url', 'to_url', 'redirect_code', 'is_active'])) {
            return;
        }

        $from = (string) $this->from_url;
        $to   = (string) $this->to_url;

        RedirectRules::validateSourceLength($from);
        RedirectRules::validateTarget($to);

        if ($this->redirect_code !== null) {
            RedirectRules::validateCode((int) $this->redirect_code);
        }

        if ($this->is_active ?? true) {
            app(RedirectService::class)->assertNoLoop($from, $to);
        }
    }

    /**
     * Drop the cached lookups for this rule (also under its previous from_url).
     */
    protected function forgetCachedLookups(): void
    {
        $service = app(RedirectService::class);

        $service->forgetCache((string) $this->from_url);

        $original = $this->getOriginal('from_url');
        if (is_string($original) && $original !== $this->from_url) {
            $service->forgetCache($original);
        }
    }

    public function getTable(): string
    {
        return config('redirect404.tables.redirects', 'redirects');
    }

    /**
     * Find an active redirect rule by its source path.
     *
     * @param  string  $url  The incoming request path (e.g. /old-page)
     */
    public static function findByFromUrl(string $url): ?self
    {
        return static::where('from_url', $url)
            ->where('is_active', true)
            ->first();
    }

    /**
     * Increment the hit counter for this redirect.
     */
    public function incrementHits(): void
    {
        $this->increment('hits');
    }
}
