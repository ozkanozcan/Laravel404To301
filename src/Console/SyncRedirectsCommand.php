<?php

namespace OzkanOzcan\Laravel404To301\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use OzkanOzcan\Laravel404To301\Exceptions\InvalidImportFileException;
use OzkanOzcan\Laravel404To301\Exceptions\InvalidRedirectException;
use OzkanOzcan\Laravel404To301\Models\Redirect;
use OzkanOzcan\Laravel404To301\Services\RedirectService;
use OzkanOzcan\Laravel404To301\Support\RedirectImporter;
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

        try {
            $rows = RedirectImporter::parse($extension, $content, (int) config('redirect404.default_code', 301));
        } catch (InvalidImportFileException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Parsed ' . count($rows) . " row(s) from [{$file}]");
        $this->line('');

        // Pass 1: validate every row before anything is written
        $valid  = [];
        $errors = [];

        foreach ($rows as $number => $row) {
            if ($row instanceof InvalidRedirectException) {
                $errors[$number] = $row->getMessage();

                continue;
            }

            $valid[$number] = $row;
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
}
