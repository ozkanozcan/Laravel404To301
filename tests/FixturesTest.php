<?php

namespace OzkanOzcan\Laravel404To301\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Orchestra\Testbench\TestCase;
use OzkanOzcan\Laravel404To301\Exceptions\InvalidImportFileException;
use OzkanOzcan\Laravel404To301\Exceptions\InvalidRedirectException;
use OzkanOzcan\Laravel404To301\Http\Middleware\Handle404Redirect;
use OzkanOzcan\Laravel404To301\Models\MissingUrl;
use OzkanOzcan\Laravel404To301\Models\Redirect;
use OzkanOzcan\Laravel404To301\Redirect404ServiceProvider;
use OzkanOzcan\Laravel404To301\Services\RedirectService;
use OzkanOzcan\Laravel404To301\Support\RedirectImporter;
use OzkanOzcan\Laravel404To301\Support\RedirectRules;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Rules, paths, imports and the middleware, driven by fixtures/redirects.json, which the Rust crate
 * (laravel-404to301) runs too. Keep the two copies byte-identical.
 */
class FixturesTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [Redirect404ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('redirect404.cache_ttl', 0);
        $app['config']->set('redirect404.log_missing', false);
        $app['config']->set('redirect404.db_log_missing', false);
        $app['config']->set('redirect404.max_missing_urls', 0);
        $app['config']->set('redirect404.enabled', true);
    }

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        static $fixture = null;

        return $fixture ??= json_decode(
            (string) file_get_contents(__DIR__ . '/../fixtures/redirects.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    private static function cases(string $section): array
    {
        $cases = [];

        foreach (self::fixture()[$section] as $case) {
            $cases[$case['id']] = [$case];
        }

        return $cases;
    }

    /**
     * "ok" for a rule that passes, the error kind otherwise.
     */
    private static function verdict(callable $check): string
    {
        try {
            $check();
        } catch (InvalidRedirectException $e) {
            return $e->kind();
        }

        return 'ok';
    }

    // Pure helpers

    public static function requestPaths(): array { return self::cases('request_path'); }
    public static function rulePaths(): array { return self::cases('rule_path'); }
    public static function targetPaths(): array { return self::cases('target_path'); }
    public static function targets(): array { return self::cases('target_validation'); }
    public static function sources(): array { return self::cases('source_validation'); }
    public static function codes(): array { return self::cases('codes'); }
    public static function rules(): array { return self::cases('rule_validation'); }
    public static function ignores(): array { return self::cases('ignore'); }
    public static function truncations(): array { return self::cases('truncate'); }
    public static function imports(): array { return self::cases('import_parse'); }

    #[DataProvider('requestPaths')]
    public function test_request_paths(array $case): void
    {
        $this->assertSame($case['expected'], RedirectRules::requestPath($case['input']));
    }

    #[DataProvider('rulePaths')]
    public function test_rule_paths(array $case): void
    {
        $this->assertSame($case['expected'], RedirectRules::normalizePath($case['input']));
    }

    #[DataProvider('targetPaths')]
    public function test_target_paths(array $case): void
    {
        $this->assertSame($case['expected'], RedirectRules::targetPath($case['input']));
    }

    #[DataProvider('targets')]
    public function test_target_validation(array $case): void
    {
        $this->assertSame(
            $case['expected'],
            self::verdict(fn () => RedirectRules::validateTarget($case['input']))
        );
    }

    #[DataProvider('sources')]
    public function test_source_validation(array $case): void
    {
        $this->assertSame(
            $case['expected'],
            self::verdict(fn () => RedirectRules::validateSource($case['input']))
        );
    }

    #[DataProvider('codes')]
    public function test_redirect_codes(array $case): void
    {
        $this->assertSame($case['valid'], RedirectRules::isValidCode($case['code']));
    }

    #[DataProvider('rules')]
    public function test_rule_validation(array $case): void
    {
        $this->assertSame(
            $case['expected'],
            self::verdict(fn () => RedirectRules::validateRule(
                $case['from_url'],
                $case['to_url'],
                $case['redirect_code']
            ))
        );
    }

    #[DataProvider('ignores')]
    public function test_ignore_patterns(array $case): void
    {
        $this->assertSame($case['expected'], RedirectRules::isIgnored($case['path'], [$case['pattern']]));
    }

    #[DataProvider('truncations')]
    public function test_truncation(array $case): void
    {
        $this->assertSame($case['expected'], RedirectRules::truncate($case['input'], $case['max']));
    }

    #[DataProvider('imports')]
    public function test_imports(array $case): void
    {
        $expected = $case['expected'];

        try {
            $rows = RedirectImporter::parse($case['format'], $case['text'], $case['default_code']);
        } catch (InvalidImportFileException $e) {
            $this->assertSame($expected['file_error'] ?? null, $e->kind);

            return;
        }

        $this->assertArrayHasKey('rows', $expected, 'the file should have been refused');
        $this->assertSame(count($expected['rows']), count($rows), 'the number of rows');
        $this->assertSame($rows === [] ? [] : range(1, count($rows)), array_keys($rows), 'rows are numbered from 1');

        foreach (array_values($rows) as $index => $row) {
            $want = $expected['rows'][$index];

            if (isset($want['error'])) {
                $this->assertInstanceOf(InvalidRedirectException::class, $row, 'row ' . ($index + 1));
                $this->assertSame($want['error'], $row->kind(), 'row ' . ($index + 1));

                continue;
            }

            $this->assertIsArray($row, 'row ' . ($index + 1) . ': ' . ($row instanceof \Throwable ? $row->getMessage() : ''));
            $this->assertSame($want, $row, 'row ' . ($index + 1));
        }
    }

    public function test_default_ignore_patterns(): void
    {
        $config = require __DIR__ . '/../config/redirect404.php';

        $this->assertSame(self::fixture()['default_ignore_patterns'], $config['ignore_patterns']);
    }

    // Database backed sections

    private function insertRule(array $rule): void
    {
        Redirect::withoutValidation(function () use ($rule) {
            Redirect::create([
                'from_url'      => $rule['from_url'],
                'to_url'        => $rule['to_url'],
                'redirect_code' => $rule['redirect_code'] ?? 301,
                'is_active'     => $rule['is_active'] ?? true,
                'note'          => $rule['note'] ?? null,
            ]);
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function storedRules(): array
    {
        return Redirect::query()->orderBy('from_url')->get()->map(fn (Redirect $rule) => [
            'from_url'      => $rule->from_url,
            'to_url'        => $rule->to_url,
            'redirect_code' => $rule->redirect_code,
            'is_active'     => $rule->is_active,
            'note'          => $rule->note,
        ])->all();
    }

    public static function loops(): array { return self::cases('loops'); }
    public static function syncs(): array { return self::cases('sync'); }

    #[DataProvider('loops')]
    public function test_loop_detection(array $case): void
    {
        foreach ($case['stored_rules'] as $rule) {
            $this->insertRule($rule);
        }

        $service  = $this->app->make(RedirectService::class);
        $expected = $case['expected'];

        $kind = self::verdict(fn () => $service->assertNoLoop($case['from_url'], $case['to_url']));

        $this->assertSame($expected['kind'] ?? 'ok', $kind);

        if ($kind === 'loop') {
            $this->assertSame($expected['chain'], $service->findLoop($case['from_url'], $case['to_url']));
        }
    }

    public function test_middleware(): void
    {
        $fixture = self::fixture()['middleware'];

        $this->app['config']->set('redirect404.ignore_patterns', self::fixture()['default_ignore_patterns']);

        foreach ($fixture['rules'] as $rule) {
            $this->insertRule($rule);
        }

        $middleware = $this->app->make(Handle404Redirect::class);

        foreach ($fixture['cases'] as $case) {
            $request  = Request::create('http://localhost' . $case['uri'], $case['method']);
            $response = $middleware->handle($request, fn () => response('Not Found', 404));
            $expected = $case['expected'];

            $this->assertSame($expected['status'], $response->getStatusCode(), $case['id'] . ' ' . $case['uri']);

            if ($expected['location'] === null) {
                $this->assertNull($response->headers->get('Location'), $case['id']);

                continue;
            }

            // The framework makes a path absolute on the host of the request
            $location = $expected['location'];
            $location = (str_starts_with($location, '/') && ! str_starts_with($location, '//'))
                ? 'http://localhost' . $location
                : $location;

            $this->assertSame($location, $response->headers->get('Location'), $case['id']);
        }
    }

    public function test_stored_request_values(): void
    {
        $this->app['config']->set('redirect404.db_log_missing', true);

        $middleware = $this->app->make(Handle404Redirect::class);

        foreach (self::fixture()['missing_urls'] as $case) {
            $server = ['HTTP_USER_AGENT' => $case['user_agent'] ?? ''];

            if ($case['referer'] !== null) {
                $server['HTTP_REFERER'] = $case['referer'];
            }

            $request = Request::create('http://localhost' . $case['uri'], 'GET', [], [], [], $server);
            $middleware->handle($request, fn () => response('Not Found', 404));

            $expected = $case['expected'];
            $row      = MissingUrl::query()->where('url', $expected['url'])->first();

            $this->assertNotNull($row, $case['id'] . ': the missing URL should be recorded');
            $this->assertSame($expected['referer'], $row->referer, $case['id'] . ': referer');
            $this->assertSame($expected['user_agent'], $row->user_agent, $case['id'] . ': user agent');
        }
    }

    #[DataProvider('syncs')]
    public function test_redirect_sync(array $case): void
    {
        foreach ($case['existing_rules'] as $rule) {
            $this->insertRule($rule);
        }

        $path = sys_get_temp_dir() . '/redirect404-fixture-' . uniqid('', true) . '.' . $case['format'];
        file_put_contents($path, $case['text']);

        try {
            $options = [];

            if ($case['skip_errors']) {
                $options['--skip-errors'] = true;
            }

            if ($case['dry_run']) {
                $options['--dry-run'] = true;
            }

            $this->artisan('redirect:sync', ['file' => $path] + $options)
                ->assertExitCode($case['expected']['success'] ? 0 : 1);
        } finally {
            @unlink($path);
        }

        $this->assertSame($case['expected']['rules'], $this->storedRules());
    }
}
