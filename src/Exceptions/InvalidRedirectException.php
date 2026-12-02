<?php

namespace OzkanOzcan\Laravel404To301\Exceptions;

use RuntimeException;

class InvalidRedirectException extends RuntimeException
{
    /**
     * Machine-readable reason, shared with the Rust crate (fixtures/redirects.json): circular, loop, invalid_code,
     * invalid_code_value, invalid_active_value, missing_field, invalid_source, unsafe_target, too_long,
     * malformed_row.
     */
    private string $kind = 'invalid';

    public function kind(): string
    {
        return $this->kind;
    }

    private static function of(string $kind, string $message): self
    {
        $exception       = new self($message);
        $exception->kind = $kind;

        return $exception;
    }

    /**
     * Thrown when from_url and to_url are identical (circular redirect).
     */
    public static function circular(string $url): self
    {
        return self::of(
            'circular',
            sprintf(
                'Circular redirect detected: from_url and to_url are identical [%s]. ' .
                'A redirect cannot point to itself.',
                $url
            )
        );
    }

    /**
     * Thrown when an invalid HTTP redirect code is provided.
     */
    public static function invalidCode(int $code): self
    {
        return self::of(
            'invalid_code',
            sprintf(
                'Invalid redirect code [%d]. Allowed values are 301, 302, 303, 307 and 308.',
                $code
            )
        );
    }

    /**
     * Thrown when the target is not a relative path or an http/https URL.
     */
    public static function unsafeTarget(string $url): self
    {
        return self::of(
            'unsafe_target',
            sprintf('Unsafe redirect target [%s]. Only relative paths and http/https URLs are allowed.', $url)
        );
    }

    /**
     * Thrown when following the active rules leads back to the source (or never ends).
     *
     * @param  array<int, string>  $chain
     */
    public static function loop(array $chain): self
    {
        return self::of(
            'loop',
            sprintf('Redirect loop detected: %s.', implode(' -> ', $chain))
        );
    }

    public static function missingField(string $field): self
    {
        return self::of('missing_field', sprintf('The %s field is required.', $field));
    }

    public static function tooLong(string $field, int $max): self
    {
        return self::of('too_long', sprintf('The %s field must not be longer than %d characters.', $field, $max));
    }

    /**
     * Thrown when from_url can never match a request (no leading slash, query string, control characters).
     */
    public static function invalidSource(string $message): self
    {
        return self::of('invalid_source', $message);
    }

    /**
     * Thrown when the redirect_code of an import row is not a number.
     */
    public static function invalidCodeValue(string $message): self
    {
        return self::of('invalid_code_value', $message);
    }

    /**
     * Thrown when the is_active value of an import row is not a recognised boolean.
     */
    public static function invalidActiveValue(string $message): self
    {
        return self::of('invalid_active_value', $message);
    }

    /**
     * Thrown for an import row that is not an object or has the wrong number of columns.
     */
    public static function malformedRow(string $message): self
    {
        return self::of('malformed_row', $message);
    }
}
