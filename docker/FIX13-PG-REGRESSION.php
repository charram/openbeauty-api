<?php

declare(strict_types=1);

/**
 * Run the 21 existing standalone suites against the independently initialized
 * local PostgreSQL test cluster. Never reads .env or contacts a provider.
 *
 * Usage: php docker/FIX13-PG-REGRESSION.php
 * The guarded test cluster must already exist at 127.0.0.1:55473, database/user
 * openbeauty_test, with data_directory <source>/.fix13-work/pgdata.
 * Set FIX13_TEST_DB_PASSWORD only if that local test cluster requires one.
 *
 * Six corrected suites run directly. Fourteen unchanged suites are SHA256
 * checked, copied into a per-run directory, and adapted only at database,
 * environment/cache and source-path fixture boundaries. Fix15 already uses
 * PostgreSQL and requires public-schema foreign keys; it retains that schema
 * in this exact guarded test database and rolls back its own transaction.
 * Original test files, business code, credentials and production are untouched.
 */

$root = dirname(__DIR__);
$originalHashes = [
    'account_erasure_check.php' => '7b26b13d069243917992f802ee6dc1ea234c9dae8425f289af71af0c1d99e281',
    'booking_agreement_flow_check.php' => 'a124275d4a0d49f61f45a7560935a4e07e340148f53d954121250051e67c431b',
    'clinic_booking_flow_check.php' => '7e5d04e29ba7daeb51073fcaa2a37088f7b40daa725372ce39cbb16f3a99e397',
    'clinic_finance_dashboard_check.php' => '954352de012da39701b82b84817e36adfbca1deaaed865b60f389263542fd221',
    'clinic_payout_account_check.php' => '965d1493cb67f5a1bff2d791019fb525aca3984111dd9b2db6704d6361d57f33',
    'clinic_presentation_check.php' => 'aabcf034ffe7cf3e7822898a8d1a3d35caa7fbe39ef2e4506c755813d4e1b128',
    'customer_saved_cards_check.php' => '585f663c16b1f75a147b9114593b4c4dd0a48d5c14c79c9d58c40d5cc02a190b',
    'dashboard_check.php' => 'bfe3b87161333e977eab22c6aefc0c7a3e8c4073ca34f9c901de96abff2f807c',
    'finance_filters_check.php' => '84f5c8dc82fd8e12c73a44d814d4b5101cfe6daa9e0bf8760278a8589d27afc6',
    'finance_foundation_check.php' => '14851bf1fc8f95785ecf23e3189d26bb4330f3873b6aa36a4d951be499d7bfa6',
    'finance_workspace_check.php' => 'f8fb312514c7c48b25f6d2c3834840e7173b3dced03aeb259d35d71e6cf5d769',
    'fix12_auth_integration_check.php' => '31cf09935b2c67ffd84e47c806e1caf13c27dd314e9caac34187435f32ef0f9e',
    'fix12_security_check.php' => 'c964babcd83753fe74954d8d921fcee8add642161eaa1e6742ae5a473f42b8eb',
    'fixed_booking_fee_check.php' => '209f719087588e4e59ab271b4cbce06299647f1cbb31a16ce4b3dbc6c1c9ddba',
    'gateway_production_check.php' => '6de0526a432bf6b40f11734d1243d2260fb903fc1b03e9d1aaf4d8e162472671',
    'manual_clinic_payout_check.php' => '566a61a16402025c0a7b24e1a8ef10688ad1cb05704e3ea8b00405729c8ce391',
    'manual_transfer_check.php' => 'a77b635bb1aa32c6dc9782ec5ef1d4e90eb280376046804615b964f3a9aaeb6b',
    'offer_detail_fields_check.php' => '222629bd9046e21aca2350e5a4b3f4bf59159101cf12ce2af6a15de8bd708155',
    'review_studio_check.php' => '8a7473e04175b1fd7d6c597c99a24419c43c5678b8dfb11003ee63e4a5cd582a',
    'super_admin_platform_check.php' => '3ddc2656f96002aecffb291f1224ea47ff2bcf1077d9485f8355f92d0b56b4be',
    'super_admin_session_check.php' => '77c6dff4500f8d5320aec915227ec8ebae5ec2306d4aa6f48865e8b44f44c2d8',
];
$corrected = ['booking_agreement_flow_check.php', 'fixed_booking_fee_check.php',
    'clinic_finance_dashboard_check.php', 'clinic_payout_account_check.php',
    'gateway_production_check.php', 'customer_saved_cards_check.php'];
$resultsRoot = $root.'/.fix13-work/results-resume';
$runDirectory = $resultsRoot.'/pg-regression-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
$summary = ['started_utc' => gmdate(DATE_ATOM), 'mode' => 'guarded PostgreSQL only',
    'production_data_changed' => false, 'provider_credentials' => 'synthetic only', 'suites' => []];

function fix13RunnerSnapshot(string $root): array
{
    $snapshot = [];
    foreach (['app', 'bootstrap', 'config', 'database', 'public', 'resources', 'routes'] as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->isLink()) { continue; }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root)+1));
            if (str_starts_with($relative, 'bootstrap/cache/') || str_contains($relative, '.bak')
                || str_contains($relative, '.backup') || str_ends_with($relative, '.sqlite')) { continue; }
            $snapshot[$relative] = hash_file('sha256', $file->getPathname());
        }
    }
    foreach (['artisan', 'composer.json', 'composer.lock', 'phpunit.xml'] as $relative) {
        $snapshot[$relative] = hash_file('sha256', $root.'/'.$relative);
    }
    ksort($snapshot);
    return $snapshot;
}

function fix13RunnerRewriteTokens(string $source, string $sourceFile, array &$counts): string
{
    $result = '';
    foreach (token_get_all($source, TOKEN_PARSE) as $token) {
        if (!is_array($token)) { $result .= $token; continue; }
        [$type, $value] = $token;
        if ($type === T_DIR || $type === T_FILE) {
            $result .= var_export($type === T_DIR ? dirname($sourceFile) : $sourceFile, true);
            $counts['source_magic_paths']++;
        } elseif ($type === T_CONSTANT_ENCAPSED_STRING) {
            $plain = substr($value, 1, -1);
            $replacement = match ($plain) {
                'sqlite' => 'pgsql', ':memory:' => 'openbeauty_test', 'pdo_sqlite' => 'pdo_pgsql',
                default => str_replace('SQLite :memory:', 'PostgreSQL isolated', $plain),
            };
            if ($replacement !== $plain) {
                $result .= var_export($replacement, true);
                $counts['database_driver_or_isolation_literals']++;
            } else { $result .= $value; }
        } else { $result .= $value; }
    }
    return $result;
}

/** Compare every existing $check()/check() call after the documented fixture literals are normalized. */
function fix13RunnerAssertions(string $source): array
{
    $tokens = array_values(array_filter(token_get_all($source, TOKEN_PARSE),
        static fn ($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $assertions = [];
    foreach ($tokens as $index => $token) {
        if (!is_array($token) || !in_array($token[1], ['$check', 'check'], true) || ($tokens[$index+1] ?? null) !== '(') { continue; }
        if (is_array($tokens[$index-1] ?? null) && $tokens[$index-1][0] === T_FUNCTION) { continue; }
        $depth = 0; $text = '';
        for ($position = $index+1; $position < count($tokens); $position++) {
            $part = $tokens[$position]; $value = is_array($part) ? $part[1] : $part;
            if ($part === '(') { $depth++; }
            if ($part === ')') { $depth--; }
            $text .= $value;
            if ($depth === 0) { break; }
        }
        $assertions[] = hash('sha256', $text);
    }
    return $assertions;
}

function fix13RunnerConvert(string $source, string $sourceFile, bool $publicErasure): array
{
    global $root;
    $counts = ['source_magic_paths' => 0, 'database_driver_or_isolation_literals' => 0,
        'connection_fixture_arrays' => 0, 'application_isolation_injections' => 0, 'post_boot_guard_injections' => 0];
    $code = fix13RunnerRewriteTokens($source, $sourceFile, $counts);
    $normalizedAssertions = fix13RunnerAssertions($code);
    preg_match("/'database\\.default'\\s*,\\s*'([a-z0-9_]+)'/", $code, $nameMatch);
    $connectionName = $nameMatch[1] ?? 'validation_test';
    $sqliteArray = "/\\[\\s*'driver'\\s*=>\\s*'pgsql'\\s*,\\s*'database'\\s*=>\\s*'openbeauty_test'\\s*,\\s*'prefix'\\s*=>\\s*''\\s*,\\s*'foreign_key_constraints'\\s*=>\\s*true\\s*,?\\s*\\]/s";
    $pattern = $publicErasure
        ? "/\\[\\s*'driver'\\s*=>\\s*'pgsql'\\s*,\\s*'host'\\s*=>\\s*'127\\.0\\.0\\.1'.*?'sslmode'\\s*=>\\s*'disable'\\s*,?\\s*\\]/s"
        : $sqliteArray;
    $code = preg_replace_callback($pattern, static fn (): string => '$GLOBALS[\'fix13RunnerConnection\']', $code, -1, $counts['connection_fixture_arrays']);
    $bootstrapPattern = '/\\$app\\s*=\\s*require\\s+[^;]*bootstrap\\/app\\.php[^;]*;/';
    $helper = var_export($root.'/tests/fix13_isolated_database.php', true);
    $initialization = 'require_once '.$helper.';'.PHP_EOL
        .'$GLOBALS[\'fix13RunnerConnection\'] = fix13RegressionConnection('.var_export($connectionName, true).');'.PHP_EOL;
    if ($publicErasure) { $initialization .= '$GLOBALS[\'fix13RunnerConnection\'][\'search_path\'] = \'public\';'.PHP_EOL; }
    $noFixtureArray = $counts['connection_fixture_arrays'] === 0;
    if ($publicErasure && $noFixtureArray) { throw new RuntimeException('Expected the exact existing PostgreSQL erasure fixture.'); }
    $afterCreation = 'fix13RegressionPrepareApp($app);'.PHP_EOL;
    if ($noFixtureArray) {
        $afterCreation .= '$app->afterBootstrapping(\\Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::class, static function ($application): void {'
            .'$application[\'config\']->set(\'database.default\', '.var_export($connectionName, true).');'
            .'$application[\'config\']->set(\'database.connections\', ['.var_export($connectionName, true).' => $GLOBALS[\'fix13RunnerConnection\']]);'
            .'$application[\'config\']->set(\'cache.default\', \'array\');$application[\'config\']->set(\'session.driver\', \'array\');});'.PHP_EOL;
    }
    $code = preg_replace_callback($bootstrapPattern, static fn (array $match): string =>
        $initialization.$match[0].PHP_EOL.$afterCreation, $code, -1, $counts['application_isolation_injections']);
    if ($counts['application_isolation_injections'] !== 1) { throw new RuntimeException('Expected exactly one application construction.'); }
    $afterBootstrap = $publicErasure ? <<<'PUBLIC_GUARD'
$identity = \Illuminate\Support\Facades\DB::selectOne("select current_database() as db, current_user as username, current_schema() as schema, current_setting('data_directory') as directory");
$actualDirectory = realpath($identity->directory);
if ($identity->db !== 'openbeauty_test' || $identity->username !== 'openbeauty_test' || $identity->schema !== 'public'
    || $actualDirectory === false || strtolower(rtrim(str_replace('\\', '/', $actualDirectory), '/')) !== $GLOBALS['fix13RegressionState']['directory']) {
    throw new RuntimeException('Refused public-schema Fix15 test target.');
}
\Illuminate\Support\Facades\Http::preventStrayRequests();
PUBLIC_GUARD : 'fix13RegressionAssertIsolated('.var_export($connectionName, true).');'.PHP_EOL.<<<'SEQUENCE_GUARD'
\Illuminate\Support\Facades\Http::preventStrayRequests();
\Illuminate\Support\Facades\DB::listen(static function (\Illuminate\Database\Events\QueryExecuted $query): void {
    static $busy = false;
    if ($busy || !preg_match('/\A\s*insert\s+into\s+[^()]+\(([^)]+)\)/i', $query->sql, $columns)
        || !preg_match('/(?:\A|,)\s*"id"\s*(?:,|\z)/', $columns[1])) { return; }
    $busy = true;
    try { fix13RegressionSyncSequences(); } finally { $busy = false; }
});
SEQUENCE_GUARD;
    $code = preg_replace_callback('/->bootstrap\\s*\\(\\s*\\)\\s*;/',
        static fn (array $match): string => $match[0].PHP_EOL.$afterBootstrap.PHP_EOL,
        $code, -1, $counts['post_boot_guard_injections']);
    if ($counts['post_boot_guard_injections'] !== 1) { throw new RuntimeException('Expected exactly one kernel bootstrap.'); }
    if (fix13RunnerAssertions($code) !== $normalizedAssertions) {
        throw new RuntimeException('Refused conversion because an existing business assertion changed.');
    }
    token_get_all($code, TOKEN_PARSE);
    return [$code, $counts, count($normalizedAssertions), $publicErasure ? 'guarded test PostgreSQL public schema, existing transaction rollback' : 'guarded unique PostgreSQL schema'];
}

try {
    if (!is_dir($runDirectory) && !mkdir($runDirectory, 0700, true)) { throw new RuntimeException('Cannot create results directory.'); }
    if (!is_file($root.'/vendor/autoload.php') || !is_file($root.'/tests/fix13_isolated_database.php')) {
        throw new RuntimeException('Locked Composer dependencies and the regression guard helper are required.');
    }
    $businessBefore = fix13RunnerSnapshot($root);
    $environment = [];
    foreach (['PATH', 'SystemRoot', 'WINDIR', 'COMSPEC', 'PATHEXT', 'TEMP', 'TMP', 'USERPROFILE'] as $name) {
        if (getenv($name) !== false) { $environment[$name] = getenv($name); }
    }
    $environment += ['APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('T', 32)),
        'APP_URL' => 'http://localhost', 'OPENBEAUTY_FIX13_PG' => '1',
        'FIX13_TEST_DB_HOST' => '127.0.0.1', 'FIX13_TEST_DB_PORT' => '55473', 'FIX13_TEST_DB_DATABASE' => 'openbeauty_test',
        'FIX13_TEST_DB_USERNAME' => 'openbeauty_test', 'FIX13_TEST_DB_PASSWORD' => getenv('FIX13_TEST_DB_PASSWORD') ?: 'synthetic-test-only',
        'OPENBEAUTY_TEST_DB_PASSWORD' => getenv('FIX13_TEST_DB_PASSWORD') ?: 'synthetic-test-only',
        'DB_CONNECTION' => 'pgsql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '55473', 'DB_DATABASE' => 'openbeauty_test',
        'DB_USERNAME' => 'openbeauty_test', 'DB_PASSWORD' => getenv('FIX13_TEST_DB_PASSWORD') ?: 'synthetic-test-only', 'DB_SSLMODE' => 'disable', 'DB_URL' => '', 'DATABASE_URL' => '',
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'stderr',
        'FIREBASE_CREDENTIALS' => $runDirectory.'/no-firebase-credentials.json',
        'AWS_ACCESS_KEY_ID' => 'synthetic-test-only', 'AWS_SECRET_ACCESS_KEY' => 'synthetic-test-only',
        'SUPABASE_S3_ACCESS_KEY_ID' => 'synthetic-test-only', 'SUPABASE_S3_SECRET_ACCESS_KEY' => 'synthetic-test-only',
        'SUPABASE_S3_ENDPOINT' => 'http://127.0.0.1:9', 'SUPABASE_S3_BUCKET' => 'fix13-test', 'SUPABASE_S3_REGION' => 'ap-southeast-1'];
    foreach ($originalHashes as $file => $originalHash) {
        $entry = ['source' => 'tests/'.$file, 'original_sha256' => $originalHash];
        try {
            $sourcePath = $root.'/tests/'.$file;
            $source = file_get_contents($sourcePath);
            $entry['source_sha256'] = hash('sha256', $source);
            $isCorrected = in_array($file, $corrected, true);
            if (!$isCorrected && !hash_equals($originalHash, $entry['source_sha256'])) {
                throw new RuntimeException('Unchanged original test SHA256 does not match the captured source.');
            }
            if ($isCorrected) {
                if (!str_contains($source, 'fix13RegressionConnection(') || !str_contains($source, 'fix13RegressionAssertIsolated(')) {
                    throw new RuntimeException('The corrected suite must use the guarded PostgreSQL helper directly.');
                }
                $executionPath = $sourcePath;
                $entry['execution'] = 'corrected source executed directly with PostgreSQL guard';
                $entry['conversions'] = [];
            } else {
                [$converted, $counts, $assertionCount, $scope] = fix13RunnerConvert($source, $sourcePath, $file === 'account_erasure_check.php');
                $executionPath = $runDirectory.'/'.$file;
                file_put_contents($executionPath, $converted);
                $entry += ['execution' => $scope, 'conversions' => $counts, 'existing_assertion_calls_preserved' => $assertionCount,
                    'converted_sha256' => hash('sha256', $converted), 'converted_source' => $executionPath];
            }
            $stem = substr($file, 0, -4);
            $stdout = $runDirectory.'/'.$stem.'.stdout.log'; $stderr = $runDirectory.'/'.$stem.'.stderr.log';
            $process = proc_open([PHP_BINARY, $executionPath], [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']], $pipes, $root, $environment);
            if (!is_resource($process)) { throw new RuntimeException('Could not launch standalone test process.'); }
            fclose($pipes[0]); $entry['exit_code'] = proc_close($process);
            $output = file_get_contents($stdout); $errors = file_get_contents($stderr);
            $entry['stdout_log'] = $stdout; $entry['stderr_log'] = $stderr;
            $reported = json_decode(trim($output), true);
            $passed = $entry['exit_code'] === 0 && !preg_match('/^FAIL[: ]/m', $output);
            if (is_array($reported)) {
                $entry['reported_result'] = $reported['result'] ?? null;
                if (isset($reported['result']) && $reported['result'] !== 'PASS') { $passed = false; }
                if (isset($reported['checks'])) {
                    $entry['checks'] = count($reported['checks']);
                    foreach ($reported['checks'] as $check) { if (($check['pass'] ?? false) !== true) { $passed = false; } }
                }
                if (!empty($reported['failures'])) { $passed = false; }
            }
            if (!hash_equals($entry['source_sha256'], hash_file('sha256', $sourcePath))) {
                throw new RuntimeException('Original test source changed during execution.');
            }
            $entry['result'] = $passed ? 'PASS' : 'FAIL';
            echo $entry['result'].' '.$file.' (PostgreSQL, exit '.$entry['exit_code'].')'.PHP_EOL;
            if (!$passed) { echo substr($output.PHP_EOL.$errors, -2800).PHP_EOL; }
        } catch (Throwable $error) {
            $entry['result'] = 'FAIL'; $entry['error'] = $error->getMessage();
            echo 'FAIL '.$file.': '.$error->getMessage().PHP_EOL;
        }
        $summary['suites'][] = $entry;
        file_put_contents($resultsRoot.'/pg-regression-summary.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    }
    $summary['business_source_unchanged'] = $businessBefore === fix13RunnerSnapshot($root);
    $summary['finished_utc'] = gmdate(DATE_ATOM);
    $summary['passed'] = count(array_filter($summary['suites'], static fn (array $suite): bool => $suite['result'] === 'PASS'));
    $summary['failed'] = count($summary['suites'])-$summary['passed'];
    $summary['result'] = $summary['failed'] === 0 && count($summary['suites']) === 21 && $summary['business_source_unchanged'] ? 'PASS' : 'FAIL';
    file_put_contents($resultsRoot.'/pg-regression-summary.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    file_put_contents($runDirectory.'/summary.json', json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    echo $summary['result'].': '.$summary['passed'].'/21 standalone suites; business source unchanged='.
        ($summary['business_source_unchanged'] ? 'yes' : 'NO').PHP_EOL;
    echo 'Evidence: '.$resultsRoot.'/pg-regression-summary.json'.PHP_EOL;
    exit($summary['result'] === 'PASS' ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: '.$error->getMessage().PHP_EOL);
    exit(1);
}
