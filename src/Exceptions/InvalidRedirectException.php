<?php

namespace OzkanOzcan\Laravel404To301\Exceptions;

use RuntimeException;

class InvalidRedirectException extends RuntimeException
{
    /**
     * Thrown when from_url and to_url are identical (circular redirect).
     */
    public static function circular(string $url): self
    {
        return new self(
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
        return new self(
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
        return new self(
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
        return new self(
            sprintf('Redirect loop detected: %s.', implode(' -> ', $chain))
        );
    }

    public static function missingField(string $field): self
    {
        return new self(sprintf('The %s field is required.', $field));
    }

    public static function tooLong(string $field, int $max): self
    {
        return new self(sprintf('The %s field must not be longer than %d characters.', $field, $max));
    }
}
