<?php

namespace OzkanOzcan\Laravel404To301\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use OzkanOzcan\Laravel404To301\Exceptions\InvalidRedirectException;
use OzkanOzcan\Laravel404To301\Http\Middleware\Handle404Redirect;
use OzkanOzcan\Laravel404To301\Models\MissingUrl;
use OzkanOzcan\Laravel404To301\Models\Redirect;
use OzkanOzcan\Laravel404To301\Redirect404ServiceProvider;
use OzkanOzcan\Laravel404To301\Services\RedirectService;

class HardeningTest extends TestCase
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
        $app['config']->set('redirect404.ignore_patterns', ['*.png', '/favicon*']);
        $app['config']->set('redirect404.prune_lottery', 0);
    }

    private function service(): RedirectService
    {
        return $this->app->make(RedirectService::class);
    }

    private function rule(string $from, string $to, array $extra = []): Redirect
    {
        return Redirect::create(array_merge([
            'from_url' => $from, 'to_url' => $to, 'redirect_code' => 301, 'is_active' => true,
        ], $extra));
    }

    private function handle(Request $request, int $status = 404)
    {
        return $this->app->make(Handle404Redirect::class)
            ->handle($request, fn () => response('Not Found', $status));
    }

    // 1. Cache flush scope

    public function test_flush_cache_does_not_wipe_the_application_cache(): void
    {
        $this->app['config']->set('redirect404.cache_ttl', 60);
        Cache::put('app-key', 'keep-me', 600);
        $this->rule('/old', '/new');
        $this->service()->findRedirect('/old');
        Redirect::where('from_url', '/old')->update(['to_url' => '/newer']);

        $this->service()->flushCache();

        $this->assertSame('keep-me', Cache::get('app-key'));
        $this->assertSame('/newer', $this->service()->findRedirect('/old')->to_url);
    }

    // 2. Target validation

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeTargets')]
    public function test_unsafe_targets_are_rejected(string $target): void
    {
        $this->expectException(InvalidRedirectException::class);

        $this->rule('/x', $target);
    }

    public static function unsafeTargets(): array
    {
        return [
            ['javascript:alert(1)'],
            ['JaVaScRiPt:alert(1)'],
            ['data:text/html,hi'],
            ['vbscript:x'],
            ['file:///etc/passwd'],
            ['ftp://example.com'],
            [' javascript:alert(1)'],
            ["/ok\r\nSet-Cookie: a=b"],
            ['/\\evil'],
        ];
    }

    public function test_unsafe_target_is_rejected_on_update(): void
    {
        $redirect = $this->rule('/x', '/y');

        $this->expectException(InvalidRedirectException::class);

        $redirect->update(['to_url' => 'javascript:alert(1)']);
    }

    public function test_relative_and_http_targets_and_all_codes_are_allowed(): void
    {
        foreach (['/a' => '/b', '/c' => 'relative-page', '/d' => 'https://example.com/x?y=1:2', '/e' => '//cdn.example.com/x'] as $from => $to) {
            $this->rule($from, $to);
        }
        foreach ([302, 303, 307, 308] as $i => $code) {
            $this->rule("/code-$i", '/target', ['redirect_code' => $code]);
        }

        $this->assertSame(8, Redirect::count());
    }

    public function test_invalid_code_is_rejected(): void
    {
        $this->expectException(InvalidRedirectException::class);

        $this->rule('/x', '/y', ['redirect_code' => 200]);
    }

    public function test_middleware_never_sends_an_unsafe_row_written_with_raw_sql(): void
    {
        DB::table('redirects')->insert([
            'from_url' => '/raw', 'to_url' => 'javascript:alert(1)', 'redirect_code' => 301,
            'is_active' => true, 'hits' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->handle(Request::create('/raw', 'GET'));

        $this->assertSame(404, $response->getStatusCode());
    }

    // 3. Loops

    public function test_two_hop_loop_is_rejected(): void
    {
        $this->rule('/a', '/b');

        $this->expectException(InvalidRedirectException::class);
        $this->expectExceptionMessage('loop');

        $this->rule('/b', '/a');
    }

    public function test_three_hop_loop_is_rejected(): void
    {
        $this->rule('/a', '/b');
        $this->rule('/b', '/c');

        $this->expectException(InvalidRedirectException::class);

        $this->rule('/c', '/a');
    }

    public function test_loop_detection_normalizes_trailing_slash_and_query(): void
    {
        $this->rule('/a', '/b/?x=1');

        $this->expectException(InvalidRedirectException::class);

        $this->rule('/b', '/a/');
    }

    public function test_self_redirect_with_query_or_trailing_slash_is_circular(): void
    {
        foreach (['/a?x=1', '/a/', '/a'] as $to) {
            try {
                $this->rule('/a', $to);
                $this->fail("Rule /a -> $to should be rejected");
            } catch (InvalidRedirectException $e) {
                $this->assertStringContainsString('Circular', $e->getMessage());
            }
        }
    }

    public function test_inactive_rules_and_external_urls_do_not_form_loops(): void
    {
        $this->rule('/a', '/b', ['is_active' => false]);
        $this->rule('/b', '/a');
        $this->rule('/x', 'https://example.com/x');
        $this->rule('/y', '/x');

        $this->assertSame(4, Redirect::count());
    }

    public function test_activating_a_rule_that_closes_a_loop_is_rejected(): void
    {
        $a = $this->rule('/a', '/b', ['is_active' => false]);
        $this->rule('/b', '/a');

        $this->expectException(InvalidRedirectException::class);

        $a->update(['is_active' => true]);
    }

    // 4. Cache expiry and invalidation

    public function test_hits_do_not_extend_the_cache_expiry(): void
    {
        $this->app['config']->set('redirect404.cache_ttl', 60);
        $this->rule('/busy', '/one');

        Carbon::setTestNow(Carbon::now());
        $rule = $this->service()->findRedirect('/busy');

        Carbon::setTestNow(Carbon::now()->addSeconds(40));
        $this->service()->incrementHits($rule);
        // Bypass model events so only the TTL can refresh the entry
        Redirect::where('from_url', '/busy')->update(['to_url' => '/two']);

        Carbon::setTestNow(Carbon::now()->addSeconds(30));
        $this->assertSame('/two', $this->service()->findRedirect('/busy')->to_url);

        Carbon::setTestNow();
    }

    public function test_model_events_invalidate_the_cache(): void
    {
        $this->app['config']->set('redirect404.cache_ttl', 60);
        $rule = $this->rule('/e', '/one');
        $this->service()->findRedirect('/e');

        $rule->update(['to_url' => '/two']);
        $this->assertSame('/two', $this->service()->findRedirect('/e')->to_url);

        $rule->update(['from_url' => '/e2']);
        $this->assertNull($this->service()->findRedirect('/e'));

        $rule->delete();
        $this->assertNull($this->service()->findRedirect('/e2'));
    }

    // 5 and 6. Missing URL updates and truncation

    public function test_repeat_hit_updates_referer_user_agent_ip_and_counts(): void
    {
        $first = Request::create('/gone', 'GET', [], [], [], ['REMOTE_ADDR' => '1.1.1.1', 'HTTP_REFERER' => 'https://a.test', 'HTTP_USER_AGENT' => 'UA-1']);
        $second = Request::create('/gone', 'GET', [], [], [], ['REMOTE_ADDR' => '2.2.2.2', 'HTTP_REFERER' => 'https://b.test', 'HTTP_USER_AGENT' => 'UA-2']);

        MissingUrl::recordHit('/gone', $first);
        MissingUrl::recordHit('/gone', $second);

        $row = MissingUrl::where('url', '/gone')->sole();
        $this->assertSame(2, $row->hit_count);
        $this->assertSame('https://b.test', $row->referer);
        $this->assertSame('UA-2', $row->user_agent);
        $this->assertSame('2.2.2.2', $row->ip_address);
    }

    public function test_values_are_truncated_to_255_characters(): void
    {
        $request = Request::create('/' . str_repeat('u', 400), 'GET', [], [], [], [
            'HTTP_REFERER' => 'https://x.test/' . str_repeat('r', 400),
            'HTTP_USER_AGENT' => str_repeat('é', 400),
        ]);

        MissingUrl::recordHit('/' . str_repeat('u', 400), $request);

        $row = MissingUrl::first();
        $this->assertSame(255, mb_strlen($row->url));
        $this->assertSame(255, mb_strlen($row->referer));
        $this->assertSame(255, mb_strlen($row->user_agent));
    }

    // 7. Row cap

    public function test_prune_to_limit_removes_least_hit_then_oldest_rows(): void
    {
        foreach ([['/a', 5, 1], ['/b', 1, 2], ['/c', 1, 3], ['/d', 9, 4], ['/e', 2, 5]] as [$url, $hits, $days]) {
            MissingUrl::create(['url' => $url, 'hit_count' => $hits, 'last_seen_at' => now()->subDays(10 - $days)]);
        }

        $this->assertSame(2, MissingUrl::pruneToLimit(3));

        $this->assertEqualsCanonicalizing(['/a', '/d', '/e'], MissingUrl::pluck('url')->all());
    }

    public function test_recording_prunes_when_lottery_hits(): void
    {
        $this->app['config']->set('redirect404.db_log_missing', true);
        $this->app['config']->set('redirect404.max_missing_urls', 2);
        $this->app['config']->set('redirect404.prune_lottery', 1);

        foreach (['/1', '/2', '/3', '/4'] as $url) {
            $this->service()->recordMissing($url, Request::create($url, 'GET'));
        }

        $this->assertSame(2, MissingUrl::count());
    }

    public function test_recording_does_not_prune_when_lottery_disabled(): void
    {
        $this->app['config']->set('redirect404.db_log_missing', true);
        $this->app['config']->set('redirect404.max_missing_urls', 1);

        foreach (['/1', '/2', '/3'] as $url) {
            $this->service()->recordMissing($url, Request::create($url, 'GET'));
        }

        $this->assertSame(3, MissingUrl::count());
    }

    public function test_prune_command_enforces_max_rows(): void
    {
        foreach (['/1', '/2', '/3'] as $i => $url) {
            MissingUrl::create(['url' => $url, 'hit_count' => $i + 1, 'last_seen_at' => now()]);
        }

        $this->artisan('redirect:prune-missing', ['--max' => 1])->assertExitCode(0);

        $this->assertSame(['/3'], MissingUrl::pluck('url')->all());
    }

    // 8. Methods

    public function test_post_requests_pass_through_untouched(): void
    {
        $this->app['config']->set('redirect404.db_log_missing', true);
        $this->rule('/old', '/new');

        $redirected = $this->handle(Request::create('/old', 'POST'));
        $missing = $this->handle(Request::create('/nothing', 'POST'));

        $this->assertSame(404, $redirected->getStatusCode());
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame(0, MissingUrl::count());
        $this->assertSame(0, Redirect::first()->hits);
    }

    public function test_head_requests_are_redirected(): void
    {
        $this->rule('/old', '/new');

        $this->assertSame(301, $this->handle(Request::create('/old', 'HEAD'))->getStatusCode());
    }

    // 10. Ignore patterns

    public function test_ignore_patterns_are_case_insensitive(): void
    {
        $this->app['config']->set('redirect404.db_log_missing', true);

        $this->handle(Request::create('/Images/LOGO.PNG', 'GET'));
        $this->handle(Request::create('/FAVICON.ico', 'GET'));

        $this->assertSame(0, MissingUrl::count());
    }

    // 9. redirect:sync

    private function file(string $ext, string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rd_') . '.' . $ext;
        file_put_contents($path, $content);

        return $path;
    }

    public function test_sync_defaults_blank_is_active_and_blank_code(): void
    {
        $file = $this->file('csv', "from_url,to_url,redirect_code,is_active,note\n/a,/b,,,\n/c,/d,302,false,\n");

        $this->artisan('redirect:sync', ['file' => $file])->assertExitCode(0);

        $a = Redirect::where('from_url', '/a')->sole();
        $this->assertTrue($a->is_active);
        $this->assertSame(301, $a->redirect_code);
        $this->assertFalse(Redirect::where('from_url', '/c')->sole()->is_active);
    }

    public function test_sync_handles_utf8_bom(): void
    {
        $file = $this->file('csv', "\xEF\xBB\xBFfrom_url,to_url\n/a,/b\n");
        $this->artisan('redirect:sync', ['file' => $file])->assertExitCode(0);
        $this->assertDatabaseHas('redirects', ['from_url' => '/a']);

        $json = $this->file('json', "\xEF\xBB\xBF" . json_encode([['from_url' => '/j', 'to_url' => '/k']]));
        $this->artisan('redirect:sync', ['file' => $json])->assertExitCode(0);
        $this->assertDatabaseHas('redirects', ['from_url' => '/j']);
    }

    public function test_sync_reports_rows_with_wrong_column_count(): void
    {
        $file = $this->file('csv', "from_url,to_url\n/a,/b\n/c\n");

        $this->artisan('redirect:sync', ['file' => $file])
            ->expectsOutputToContain('Row 2')
            ->assertExitCode(1);

        $this->assertSame(0, Redirect::count());
    }

    public function test_sync_reports_non_object_json_rows_without_crashing(): void
    {
        $file = $this->file('json', json_encode(['text', 5, ['from_url' => '/a', 'to_url' => '/b']]));

        $this->artisan('redirect:sync', ['file' => $file, '--skip-errors' => true])
            ->expectsOutputToContain('Row 1')
            ->assertExitCode(0);

        $this->assertSame(['/a'], Redirect::pluck('from_url')->all());
    }

    public function test_sync_writes_nothing_when_a_later_row_is_bad(): void
    {
        $file = $this->file('json', json_encode([
            ['from_url' => '/good', 'to_url' => '/ok'],
            ['from_url' => '/bad', 'to_url' => 'javascript:alert(1)'],
        ]));

        $this->artisan('redirect:sync', ['file' => $file])->assertExitCode(1);

        $this->assertSame(0, Redirect::count());
    }

    public function test_sync_skip_errors_imports_valid_rows_and_exits_zero(): void
    {
        $file = $this->file('json', json_encode([
            ['from_url' => '/good', 'to_url' => '/ok'],
            ['from_url' => '/bad', 'to_url' => 'data:text/html,x'],
            ['from_url' => '/odd', 'to_url' => '/x', 'redirect_code' => 200],
        ]));

        $this->artisan('redirect:sync', ['file' => $file, '--skip-errors' => true])->assertExitCode(0);

        $this->assertSame(['/good'], Redirect::pluck('from_url')->all());
    }

    public function test_sync_detects_loops_inside_the_file_and_against_stored_rules(): void
    {
        $this->rule('/stored', '/s2');
        $file = $this->file('json', json_encode([
            ['from_url' => '/a', 'to_url' => '/b'],
            ['from_url' => '/b', 'to_url' => '/a'],
            ['from_url' => '/s2', 'to_url' => '/stored'],
        ]));

        $this->artisan('redirect:sync', ['file' => $file])->assertExitCode(1);

        $this->assertSame(1, Redirect::count());
    }

    public function test_sync_can_rewrite_rules_whose_final_state_has_no_loop(): void
    {
        $this->rule('/b', '/a');
        $file = $this->file('json', json_encode([
            ['from_url' => '/a', 'to_url' => '/b'],
            ['from_url' => '/b', 'to_url' => '/c'],
        ]));

        $this->artisan('redirect:sync', ['file' => $file])->assertExitCode(0);

        $this->assertSame('/c', Redirect::where('from_url', '/b')->value('to_url'));
    }
}
