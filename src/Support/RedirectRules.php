<?php

namespace OzkanOzcan\Laravel404To301\Support;

use OzkanOzcan\Laravel404To301\Exceptions\InvalidRedirectException;

/**
 * Pure helpers to validate redirect rules and normalize request paths.
 */
final class RedirectRules
{
    /** Redirect status codes a rule may use. */
    public const ALLOWED_CODES = [301, 302, 303, 307, 308];

    /** Length of the string(255) columns used by the package. */
    public const MAX_COLUMN_LENGTH = 255;

    /** How many hops a redirect chain may have before it is treated as a loop. */
    public const MAX_CHAIN = 10;

    public static function isValidCode(int $code): bool
    {
        return in_array($code, self::ALLOWED_CODES, true);
    }

    /**
     * The scheme of a URL (text before the first ":" when it has no "/", "?" or "#" before it), or null.
     */
    public static function scheme(string $url): ?string
    {
        $pos = strcspn($url, ':/?#');

        return ($pos < strlen($url) && $url[$pos] === ':') ? substr($url, 0, $pos) : null;
    }

    /**
     * A target is safe when it is a relative path or an http/https URL, with no control characters,
     * backslashes or surrounding whitespace (browsers strip those before reading the scheme).
     */
    public static function isSafeTarget(string $to): bool
    {
        if ($to === '' || $to !== trim($to) || preg_match('/[\p{Cc}\\\\]/u', $to) !== 0) {
            return false;
        }

        $scheme = self::scheme($to);

        return $scheme === null || in_array(strtolower($scheme), ['http', 'https'], true);
    }

    /**
     * @throws InvalidRedirectException
     */
    public static function validateTarget(string $to): void
    {
        if ($to === '') {
            throw InvalidRedirectException::missingField('to_url');
        }

        if (mb_strlen($to) > self::MAX_COLUMN_LENGTH) {
            throw InvalidRedirectException::tooLong('to_url', self::MAX_COLUMN_LENGTH);
        }

        if (! self::isSafeTarget($to)) {
            throw InvalidRedirectException::unsafeTarget($to);
        }
    }

    /**
     * @throws InvalidRedirectException
     */
    public static function validateSourceLength(string $from): void
    {
        if ($from === '') {
            throw InvalidRedirectException::missingField('from_url');
        }

        if (mb_strlen($from) > self::MAX_COLUMN_LENGTH) {
            throw InvalidRedirectException::tooLong('from_url', self::MAX_COLUMN_LENGTH);
        }
    }

    /**
     * A from_url must be a path that a request can match: non-empty, at most 255 characters, starting with "/",
     * without a query string or fragment (requests are matched by path only) and without control characters.
     *
     * @throws InvalidRedirectException
     */
    public static function validateSource(string $from): void
    {
        self::validateSourceLength($from);

        if (! str_starts_with($from, '/')) {
            throw InvalidRedirectException::invalidSource('The from_url field must start with /.');
        }

        if (str_contains($from, '?') || str_contains($from, '#')) {
            throw InvalidRedirectException::invalidSource(
                'The from_url field must not contain a query string or fragment (requests are matched by path only).'
            );
        }

        if (preg_match('/\p{Cc}/u', $from) !== 0) {
            throw InvalidRedirectException::invalidSource('The from_url field must not contain control characters.');
        }
    }

    /**
     * Whether a rule would redirect a path to itself (compared with trailing slash, query string and fragment
     * ignored).
     */
    public static function isCircular(string $from, string $to): bool
    {
        $target = self::targetPath($to);

        return $target !== null && $target === self::normalizePath($from);
    }

    /**
     * The static checks of a rule, in order: source, target, circular, code. Loops across rules need the
     * database and are checked by RedirectService::assertNoLoop().
     *
     * @throws InvalidRedirectException
     */
    public static function validateRule(string $from, string $to, int $code): void
    {
        self::validateSource($from);
        self::validateTarget($to);

        if (self::isCircular($from, $to)) {
            throw InvalidRedirectException::circular($from);
        }

        self::validateCode($code);
    }

    /**
     * @throws InvalidRedirectException
     */
    public static function validateCode(int $code): void
    {
        if (! self::isValidCode($code)) {
            throw InvalidRedirectException::invalidCode($code);
        }
    }

    /**
     * The path of a request as the rules see it: exactly one leading slash, however many the request had.
     */
    public static function requestPath(string $pathInfo): string
    {
        return '/' . ltrim($pathInfo, '/');
    }

    /**
     * Whether a path matches one of the fnmatch() glob patterns, ignoring letter case.
     *
     * @param  array<int, string>  $patterns
     */
    public static function isIgnored(string $path, array $patterns): bool
    {
        $path = mb_strtolower($path);

        foreach ($patterns as $pattern) {
            if (fnmatch(mb_strtolower((string) $pattern), $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize a path the way rules are compared for loop detection: query string and fragment removed,
     * one leading slash, no trailing slash (except for the root).
     */
    public static function normalizePath(string $path): string
    {
        $path = preg_split('/[?#]/', $path, 2)[0];
        $path = '/' . trim($path, '/');

        return $path;
    }

    /**
     * The local normalized path a target points at, or null for absolute URLs (the chain ends there).
     */
    public static function targetPath(string $to): ?string
    {
        if (self::scheme($to) !== null || str_starts_with($to, '//')) {
            return null;
        }

        return self::normalizePath($to);
    }

    /**
     * Cut a string to at most $max characters without splitting a multibyte character.
     */
    public static function truncate(?string $value, int $max = self::MAX_COLUMN_LENGTH): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }
}
