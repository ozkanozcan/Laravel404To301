<?php

namespace OzkanOzcan\Laravel404To301\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when an import file cannot be read as a whole (as opposed to a single bad row).
 */
class InvalidImportFileException extends InvalidArgumentException
{
    /**
     * @param  string  $kind  unsupported_format, invalid_json or missing_header (shared with the Rust crate)
     */
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
