<?php

namespace OzkanOzcan\Laravel404To301\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use OzkanOzcan\Laravel404To301\Exceptions\InvalidRedirectException;
use OzkanOzcan\Laravel404To301\Models\Redirect;
use OzkanOzcan\Laravel404To301\Services\RedirectService;
use OzkanOzcan\Laravel404To301\Support\RedirectRules;

class SyncRedirectsCommand extends Command
{
    protected $signature = 'redirect:sync
                            {file : Path to CSV or JSON file containing redirect rules}
                            {--dry-run : Validate the file without writing to the database}
                            {--skip-errors : Skip invalid rows instead of aborting}';

    protected $description = 'Import redirect rules from a CSV or JSON file';

    public function __construct(protected RedirectService $service)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $file   = $this->argument('file');
        $dryRun = (bool) $this->option('dry-run');
        $skip   = (bool) $this->option('skip-errors');

        if (! is_file($file)) {
            $this->components->error("File not found: {$file}");

            return self::FAILURE;
        }

        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        $content = file_get_contents($file);
        if ($content === false) {
            $this->components->error("Could not read file: {$file}");

            return self::FAILURE;
        }

        // A UTF-8 byte order mark would end up in the first header name / break json_decode
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        try {
            $rows = match ($extension) {
                'json'  => $this->parseJson($content),
                'csv'   => $this->parseCsv($content),
                default => null,
            };
        } catch (\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($rows === null) {
            $this->components->error("Unsupported file type [{$extension}]. Use .csv or .json");

            return self::FAILURE;
        }

        $this->info('Parsed ' . count($rows) . " row(s) from [{$file}]");
        $this->line('');

        // Pass 1: validate every row before anything is written
        $valid  = [];
        $errors = [];

        foreach ($rows as $number => $row) {
            if (is_string($row)) {
                $errors[$number] = $row;

                continue;
            }

            try {
                $valid[$number] = $this->buildRule($row);
            } catch (InvalidRedirectException|\InvalidArgumentException $e) {
                $errors[$number] = $e->getMessage();
            }
        }

        // Pass 2: loop detection against stored rules and the other rows of the file
        $pending = [];
        foreach ($valid as $rule) {
            $pending[RedirectRules::normalizePath($rule['from_url'])] = $rule['is_active'] ? $rule['to_url'] : null;
        }

        foreach ($valid as $number => $rule) {
            if (! $rule['is_active']) {
                continue;
            }

            try {
                $this->service->assertNoLoop($rule['from_url'], $rule['to_url'], $pending);
            } catch (InvalidRedirectException $e) {
                $errors[$number] = $e->getMessage();
                unset($valid[$number]);
            }
        }

        ksort($errors);

        foreach ($errors as $number => $message) {
            $skip
                ? $this->components->warn("Row {$number} skipped - {$message}")
                : $this->components->error("Row {$number}: {$message}");
        }

        if ($errors !== [] && ! $skip) {
            $this->components->error('Nothing was imported. Fix the rows above or use --skip-errors.');

            return self::FAILURE;
        }

        foreach ($valid as $rule) {
            $this->line("  <fg=green>+</> {$rule['from_url']} -> {$rule['to_url']} [{$rule['redirect_code']}]");
        }

        $this->line('');

        if (! $dryRun) {
            try {
                DB::transaction(function () use ($valid) {
                    Redirect::withoutValidation(function () use ($valid) {
                        foreach ($valid as $rule) {
                            Redirect::updateOrCreate(
                                ['from_url' => $rule['from_url']],
                                [
                                    'to_url'        => $rule['to_url'],
                                    'redirect_code' => $rule['redirect_code'],
                                    'is_active'     => $rule['is_active'],
                                    'note'          => $rule['note'],
                                ]
                            );
                        }
                    });
                });
            } catch (\Throwable $e) {
                $this->components->error('Import failed, no rules were written: ' . $e->getMessage());

                return self::FAILURE;
            }

            foreach ($valid as $rule) {
                $this->service->forgetCache($rule['from_url']);
            }
        }

        $count   = count($valid);
        $skipped = count($errors);

        if ($dryRun) {
            $this->components->warn("[Dry run] Would import {$count} rule(s). Skipped: {$skipped}.");
        } else {
            $this->components->info("Import complete. Imported: {$count}. Skipped: {$skipped}.");
        }

        return self::SUCCESS;
    }

    /**
     * Validate one row and normalize its values.
     *
     * @param  array<string, mixed>  $row
     * @return array{from_url: string, to_url: string, redirect_code: int, is_active: bool, note: string|null}
     *
     * @throws InvalidRedirectException|\InvalidArgumentException
     */
    protected function buildRule(array $row): array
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

        if (! str_starts_with($from, '/')) {
            throw new \InvalidArgumentException('The from_url field must start with /.');
        }

        if (str_contains($from, '?') || str_contains($from, '#')) {
            throw new \InvalidArgumentException(
                'The from_url field must not contain a query string or fragment (requests are matched by path only).'
            );
        }

        RedirectRules::validateSourceLength($from);
        RedirectRules::validateTarget($to);

        $code = $this->parseCode($row['redirect_code'] ?? null);
        RedirectRules::validateCode($code);

        $note = $row['note'] ?? null;
        $note = is_scalar($note) ? trim((string) $note) : '';

        if (mb_strlen($note) > RedirectRules::MAX_COLUMN_LENGTH) {
            throw InvalidRedirectException::tooLong('note', RedirectRules::MAX_COLUMN_LENGTH);
        }

        return [
            'from_url'      => $from,
            'to_url'        => $to,
            'redirect_code' => $code,
            'is_active'     => $this->parseActive($row['is_active'] ?? null),
            'note'          => $note === '' ? null : $note,
        ];
    }

    /**
     * A missing or blank redirect_code falls back to the configured default (301).
     */
    protected function parseCode(mixed $value): int
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return (int) config('redirect404.default_code', 301);
        }

        $code = filter_var($value, FILTER_VALIDATE_INT);

        if ($code === false) {
            throw new \InvalidArgumentException('The redirect_code field must be an integer.');
        }

        return $code;
    }

    /**
     * A missing or blank is_active means active.
     */
    protected function parseActive(mixed $value): bool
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

        throw new \InvalidArgumentException('The is_active field must be true/false, 1/0, yes/no or on/off.');
    }

    /**
     * Rows are returned keyed by their 1-based data row number. A row that cannot be read is a string
     * (the error message).
     *
     * @return array<int, array<string, mixed>|string>
     *
     * @throws \InvalidArgumentException
     */
    protected function parseJson(string $content): array
    {
        $data = json_decode($content, true);

        if (! is_array($data) || ($data !== [] && ! array_is_list($data))) {
            throw new \InvalidArgumentException('Invalid JSON structure. Expected an array of objects.');
        }

        $rows = [];

        foreach (array_values($data) as $index => $row) {
            $rows[$index + 1] = (is_array($row) && ! array_is_list($row))
                ? $row
                : 'Row is not a JSON object.';
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>|string>
     *
     * @throws \InvalidArgumentException
     */
    protected function parseCsv(string $content): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $headers = fgetcsv($handle);

        if (! $headers || $headers === [null]) {
            fclose($handle);

            throw new \InvalidArgumentException('The CSV file has no header row.');
        }

        $headers = array_map(fn ($h) => trim((string) $h), $headers);

        $rows   = [];
        $number = 0;

        while (($row = fgetcsv($handle)) !== false) {
            // Blank line
            if ($row === [null]) {
                continue;
            }

            $number++;

            if (count($row) !== count($headers)) {
                $rows[$number] = sprintf(
                    'Expected %d column(s), found %d.',
                    count($headers),
                    count($row)
                );

                continue;
            }

            $rows[$number] = array_combine($headers, array_map(fn ($v) => trim((string) $v), $row));
        }

        fclose($handle);

        return $rows;
    }
}
