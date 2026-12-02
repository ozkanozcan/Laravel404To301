# Changelog

All notable changes to `laravel-404-to-301` will be documented in this file.

This project adheres to [Semantic Versioning](https://semver.org/) and
[Conventional Commits](https://www.conventionalcommits.org/).

---

## [1.2.0] - 2026-12-02

### Added
- `fixtures/redirects.json`, a test file shared with the Rust crate `laravel-404to301` (`tests/FixturesTest.php`).
- `InvalidRedirectException::kind()`, `RedirectRules::validateSource()`, `validateRule()`, `isCircular()`,
  `requestPath()` and `isIgnored()`, and `Support\RedirectImporter` (the parser behind `redirect:sync`).

### Fixed
- A `from_url` must start with `/`, have no query string or fragment and no control characters on every save, not
  only in `redirect:sync` (such a rule could never match a request).
- `redirect:sync` treats a header row without any name as a missing header.
- `redirect:sync` treats an empty JSON object (`{}`) as invalid instead of as an empty list, and JSON values that are
  arrays or objects count as absent.
- The `invalid_code` language strings list all five allowed codes (301, 302, 303, 307, 308).

---

## [1.1.0] - 2026-12-02

### Added
- Config `max_missing_urls` (default 10000) caps the `missing_urls` table; the least-hit, oldest rows are pruned
  on about 1 in `prune_lottery` (default 100) recorded 404s and by `redirect:prune-missing` (new `--max` option).
- `InvalidRedirectException::unsafeTarget()`, `loop()`, `missingField()`, `tooLong()`; `RedirectService::findLoop()`
  and `assertNoLoop()`; `Support\RedirectRules` helper.
- Redirect codes 303, 307 and 308 are now allowed (besides 301 and 302).

### Fixed
- `RedirectService::flushCache()` no longer calls `Cache::flush()` (which wiped the whole application cache); it
  bumps a cache key generation so only this package's entries are dropped, on every cache store.
- Redirect targets are validated on create/update (model `saving` event) and in `redirect:sync`: `javascript:`,
  `data:` and other non-http(s) schemes, control characters and surrounding whitespace are rejected. The middleware
  also refuses to send an unsafe row written with raw SQL.
- Loop detection now normalizes trailing slashes and query strings and detects multi-hop loops against active rules.
- Cache entries keep a fixed expiry from the first store (hits no longer refresh the TTL) and are invalidated by
  model created/updated/deleted events.
- Repeat 404 hits now update referer, user agent, IP, last seen and hit count.
- Stored values are truncated to 255 characters (the column length) instead of 500.
- Only GET and HEAD requests are redirected and logged.
- Ignore patterns are case-insensitive.
- `redirect:sync`: blank `is_active` defaults to active, blank `redirect_code` to the default code, a UTF-8 BOM is
  ignored, rows with a wrong column count and non-object JSON rows are reported, invalid JSON fails, the whole file is
  validated before anything is written and the import runs in a transaction. With `--skip-errors` the exit code
  is 0 when all valid rows were imported.

### Changed
- Cache keys now include a generation segment (existing entries are simply not reused after upgrading).
- Creating a rule through the model clears a cached "no rule" entry for its path immediately.
 
---

## [1.0.2] - 2026-09-18

### Fixed
- **CI / Composer Policy:** Fixed CI matrix test failures on Laravel 10 and 11 caused by Composer 2.8+ / Packagist `policy.advisories.block` blocking older framework versions with known security advisories. Added `policy.advisories.block: false` in `composer.json` config and `COMPOSER_POLICY_ADVISORIES_BLOCK: 0` in GitHub Actions workflow.

---

## [1.0.1] - 2026-08-11

### Fixed
- **Critical:** Added missing `use Illuminate\Support\Facades\DB;` import in `MissingUrl` model - `DB::raw()` call inside `recordHit()` caused a fatal `Class not found` error at runtime when `db_log_missing` was enabled.
- `SyncRedirectsCommand`: `is_active` field now correctly handles string values from CSV files (`'true'`, `'false'`, `'1'`, `'0'`, `'no'`), previously always cast to `true` for any non-empty string.

### Changed
- `composer.json`: Set `minimum-stability` from `dev` to `stable` - more appropriate for a released library package.

---

## [1.0.0] - 2024-08-11

### Added
- `Handle404Redirect` middleware for automatic 404 interception and 301/302 redirection.
- `Redirect` Eloquent model and `redirects` table migration with hit tracking and active toggles.
- `MissingUrl` Eloquent model and `missing_urls` table migration with hit counter, referrer, IP, and user-agent logging.
- `RedirectService` caching layer with configurable TTL and key prefixes.
- `Redirect404Facade` facade access to underlying service methods.
- `php artisan redirect:missing` command to inspect missing 404 logs.
- `php artisan redirect:sync` command to bulk import CSV/JSON redirect rules.
- `php artisan redirect:prune-missing` command to prune old missing URL records.
- Configurable `ignore_patterns` to skip static asset 404s.
- Dual missing URL logging (Database + Laravel Log channel).
- Language support (`en`, `tr`).
- Full PHPUnit test suite.
- GitHub Actions CI workflow for PHP 8.2/8.3/8.4 and Laravel 10/11/12.

[Unreleased]: https://github.com/ozkanozcan/Laravel404To301/compare/v1.0.2...HEAD
[1.0.2]: https://github.com/ozkanozcan/Laravel404To301/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/ozkanozcan/Laravel404To301/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/ozkanozcan/Laravel404To301/releases/tag/v1.0.0
