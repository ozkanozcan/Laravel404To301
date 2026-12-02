<?php

namespace OzkanOzcan\Laravel404To301\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use OzkanOzcan\Laravel404To301\Models\MissingUrl;
use OzkanOzcan\Laravel404To301\Models\Redirect;
use OzkanOzcan\Laravel404To301\Exceptions\InvalidRedirectException;
use OzkanOzcan\Laravel404To301\Support\RedirectRules;

class RedirectService
{
    /**
     * Find an active redirect rule for the given URL path.
     *
     * Lookup order:
     *   1. Application cache (if cache_ttl > 0)
     *   2. Database
     *
     * @param  string  $url  The incoming request path (e.g. /old-page)
     */
    public function findRedirect(string $url): ?Redirect
    {
        $ttl = (int) config('redirect404.cache_ttl', 3600);

        if ($ttl > 0) {
            $cacheKey = $this->cacheKey($url);

            // Cache stores the Redirect model serialized, or false when no rule exists
            $cached = Cache::get($cacheKey, '__miss__');

            if ($cached !== '__miss__') {
                return $cached ?: null;
            }

            $redirect = Redirect::findByFromUrl($url);

            // Cache both hits (model) and misses (false) to prevent repeated DB queries
            Cache::put($cacheKey, $redirect ?: false, $ttl);

            return $redirect;
        }

        return Redirect::findByFromUrl($url);
    }

    /**
     * Increment the hit counter for a redirect.
     *
     * The cache entry is deliberately NOT rewritten here: it keeps the fixed expiry set when it was first
     * stored, so edited rules are always picked up within one TTL, even on very busy paths.
     */
    public function incrementHits(Redirect $redirect): void
    {
        $redirect->incrementHits();
    }

    /**
     * Record a 404 miss - write to DB and/or Laravel log depending on config.
     */
    public function recordMissing(string $url, Request $request): void
    {
        if (config('redirect404.db_log_missing', true)) {
            try {
                MissingUrl::recordHit($url, $request);
                $this->maybePruneMissing();
            } catch (\Throwable $e) {
                // Never let logging break the response
                Log::channel(config('redirect404.log_channel', 'daily'))
                    ->error('[Laravel404To301] Failed to record missing URL to DB: ' . $e->getMessage());
            }
        }

        if (config('redirect404.log_missing', true)) {
            Log::channel(config('redirect404.log_channel', 'daily'))
                ->warning('[Laravel404To301] 404 Not Found', [
                    'url'        => $url,
                    'referer'    => $request->header('referer'),
                    'ip'         => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
        }
    }

    /**
     * Occasionally trim the missing_urls table to the configured maximum.
     *
     * Runs with a 1-in-N chance (config `prune_lottery`) so a normal request never pays for it.
     */
    protected function maybePruneMissing(): void
    {
        $max     = (int) config('redirect404.max_missing_urls', 10000);
        $lottery = (int) config('redirect404.prune_lottery', 100);

        if ($max <= 0 || $lottery <= 0) {
            return;
        }

        if ($lottery === 1 || random_int(1, $lottery) === 1) {
            MissingUrl::pruneToLimit($max);
        }
    }

    /**
     * Flush all cached redirect rules of this package (and nothing else).
     *
     * Works on every cache store: instead of Cache::flush() the key "generation" is changed, which
     * makes all previously stored entries unreachable; they expire on their own TTL.
     */
    public function flushCache(): void
    {
        Cache::forever($this->generationKey(), bin2hex(random_bytes(6)));
    }

    /**
     * Flush the cache entry for a single URL.
     */
    public function forgetCache(string $url): void
    {
        Cache::forget($this->cacheKey($url));
    }

    /**
     * Throw when an active rule from $from to $to would create a loop with the existing active rules.
     *
     * @param  array<string, string|null>  $pending  Rules about to be written, keyed by normalized from path;
     *                                               a null value means the rule is inactive. They take
     *                                               precedence over stored rules.
     *
     * @throws InvalidRedirectException
     */
    public function assertNoLoop(string $from, string $to, array $pending = []): void
    {
        $chain = $this->findLoop($from, $to, $pending);

        if ($chain === null) {
            return;
        }

        if (count($chain) === 2 && $chain[0] === $chain[1]) {
            throw InvalidRedirectException::circular($from);
        }

        throw InvalidRedirectException::loop($chain);
    }

    /**
     * Follow the active rules starting at $to and return the chain when it leads back to $from,
     * revisits a path, or is longer than RedirectRules::MAX_CHAIN hops. Paths are normalized
     * (trailing slash and query string ignored). Absolute URLs end the chain.
     *
     * @param  array<string, string|null>  $pending
     * @return array<int, string>|null
     */
    public function findLoop(string $from, string $to, array $pending = []): ?array
    {
        $start = RedirectRules::normalizePath($from);
        $chain = [$start];
        $next  = RedirectRules::targetPath($to);

        while ($next !== null) {
            $visited = in_array($next, $chain, true);
            $chain[] = $next;

            if ($visited || count($chain) > RedirectRules::MAX_CHAIN + 1) {
                return $chain;
            }

            $target = array_key_exists($next, $pending) ? $pending[$next] : $this->storedTarget($next);
            $next   = $target === null ? null : RedirectRules::targetPath($target);
        }

        return null;
    }

    /**
     * The target of the active stored rule for a normalized path (with or without trailing slash).
     */
    protected function storedTarget(string $path): ?string
    {
        $variants = $path === '/' ? ['/'] : [$path, $path . '/'];

        return Redirect::query()
            ->where('is_active', true)
            ->whereIn('from_url', $variants)
            ->value('to_url');
    }

    protected function generationKey(): string
    {
        return config('redirect404.cache_prefix', 'redirect404') . ':generation';
    }

    /**
     * Build the cache key for a given URL path (prefix + generation + hash).
     */
    protected function cacheKey(string $url): string
    {
        $prefix     = config('redirect404.cache_prefix', 'redirect404');
        $generation = Cache::get($this->generationKey(), '0');

        return $prefix . ':' . $generation . ':' . md5($url);
    }
}
