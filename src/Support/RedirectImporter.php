<?php

namespace OzkanOzcan\Laravel404To301\Support;

use OzkanOzcan\Laravel404To301\Exceptions\InvalidImportFileException;
use OzkanOzcan\Laravel404To301\Exceptions\InvalidRedirectException;

/**
 * Pure parser behind redirect:sync: turns the text of a CSV or JSON file into validated rules.
 *
 * Every data row is keyed by its 1-based number and is either a rule (an array) or the
 * InvalidRedirectException that explains why it was refused. Loops need the database and are not checked here.
 */
final class RedirectImporter
{
    /**
     * @return array<int, array{from_url: string, to_url: string, redirect_code: int, is_active: bool, note: string|null}|InvalidRedirectException>
     *
     * @throws InvalidImportFileException
     */
    public static function parse(string $extension, string $content, int $defaultCode = 301): array
    {
        $extension = strtolower($extension);

        if ($extension !== 'csv' && $extension !== 'json') {
            throw new InvalidImportFileException(
                'unsupported_format',
                "Unsupported file type [{$extension}]. Use .csv or .json"
            );
        }

        // A UTF-8 byte order mark would end up in the first header name / break json_decode
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        $rows = $extension === 'json' ? self::jsonRows($content) : self::csvRows($content);

        foreach ($rows as $number => $row) {
            if ($row instanceof InvalidRedirectException) {
                continue;
            }

            try {
                $rows[$number] = self::buildRule($row, $defaultCode);
            } catch (InvalidRedirectException $e) {
                $rows[$number] = $e;
            }
        }

        return $rows;
    }

    /**
     * Validate one row and normalize its values.
     *
     * @param  array<string, mixed>  $row
     * @return array{from_url: string, to_url: string, redirect_code: int, is_active: bool, note: string|null}
     *
     * @throws InvalidRedirectException
     */
    private static function buildRule(array $row, int $defaultCode): array
    {
        $from = $row['from_url'] ?? null;
        $to   = $row['to_url'] ?? null;

        if (! is_string($from) || trim($from) === '') {
            throw InvalidRedirectException::missingField('from_url');
        }

        if (! is_string($to) || trim($to) === '') {
            throw InvalidRedirectException::missingField('to_url');
        }

        $from = trim($from);
        $to   = trim($to);
        $code = self::parseCode($row['redirect_code'] ?? null, $defaultCode);

        RedirectRules::validateRule($from, $to, $code);

        $note = $row['note'] ?? null;
        $note = is_scalar($note) ? trim((string) $note) : '';

        if (mb_strlen($note) > RedirectRules::MAX_COLUMN_LENGTH) {
            throw InvalidRedirectException::tooLong('note', RedirectRules::MAX_COLUMN_LENGTH);
        }

        return [
            'from_url'      => $from,
            'to_url'        => $to,
            'redirect_code' => $code,
            'is_active'     => self::parseActive($row['is_active'] ?? null),
            'note'          => $note === '' ? null : $note,
        ];
    }

    /**
     * A missing or blank redirect_code falls back to the default code.
     */
    private static function parseCode(mixed $value, int $defaultCode): int
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return $defaultCode;
        }

        $code = filter_var($value, FILTER_VALIDATE_INT);

        if ($code === false) {
            throw InvalidRedirectException::invalidCodeValue('The redirect_code field must be an integer.');
        }

        return $code;
    }

    /**
     * A missing or blank is_active means active.
     */
    private static function parseActive(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }

        if (is_string($value)) {
            $value = strtolower(trim($value));

            if ($value === '' || in_array($value, ['true', '1', 'yes', 'on'], true)) {
                return true;
            }

            if (in_array($value, ['false', '0', 'no', 'off'], true)) {
                return false;
            }
        }

        throw InvalidRedirectException::invalidActiveValue(
            'The is_active field must be true/false, 1/0, yes/no or on/off.'
        );
    }

    /**
     * @return array<int, array<string, mixed>|InvalidRedirectException>
     *
     * @throws InvalidImportFileException
     */
    private static function jsonRows(string $content): array
    {
        $data = json_decode($content);

        // Only an array of objects: a JSON object (even an empty one) is not a list of rules
        if (! is_array($data)) {
            throw new InvalidImportFileException(
                'invalid_json',
                'Invalid JSON structure. Expected an array of objects.'
            );
        }

        $rows = [];

        foreach (array_values($data) as $index => $row) {
            $rows[$index + 1] = $row instanceof \stdClass
                ? self::scalars((array) $row)
                : InvalidRedirectException::malformedRow('Row is not a JSON object.');
        }

        return $rows;
    }

    /**
     * Arrays and objects count as absent values.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function scalars(array $row): array
    {
        return array_map(fn ($value) => is_scalar($value) ? $value : null, $row);
    }

    /**
     * @return array<int, array<string, mixed>|InvalidRedirectException>
     *
     * @throws InvalidImportFileException
     */
    private static function csvRows(string $content): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $headers = fgetcsv($handle);

        if (! $headers || $headers === [null]) {
            fclose($handle);

            throw new InvalidImportFileException('missing_header', 'The CSV file has no header row.');
        }

        $headers = array_map(fn ($h) => trim((string) $h), $headers);

        if (implode('', $headers) === '') {
            fclose($handle);

            throw new InvalidImportFileException('missing_header', 'The CSV file has no header row.');
        }

        $rows   = [];
        $number = 0;

        while (($row = fgetcsv($handle)) !== false) {
            // Blank line
            if ($row === [null]) {
                continue;
            }

            $number++;

            if (count($row) !== count($headers)) {
                $rows[$number] = InvalidRedirectException::malformedRow(sprintf(
                    'Expected %d column(s), found %d.',
                    count($headers),
                    count($row)
                ));

                continue;
            }

            $rows[$number] = array_combine($headers, array_map(fn ($v) => trim((string) $v), $row));
        }

        fclose($handle);

        return $rows;
    }
}
