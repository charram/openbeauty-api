<?php

declare(strict_types=1);

/**
 * Fix13 isolated PostgreSQL + Laravel HTTP-kernel integration checks.
 *
 * This script never loads .env and never calls a cloud provider. It accepts
 * only a loopback PostgreSQL server, the exact test database/user, and a server
 * data_directory matching the independently initialized test cluster. All test
 * rows are enclosed in a transaction and rolled back; no schemas are dropped.
 *
 * Native defaults: 127.0.0.1:55473, openbeauty_test/openbeauty_test,
 * <source>/.fix13-work/pgdata. Override FIX13_TEST_DB_PORT / FIX13_TEST_PGDATA
 * only to point to another independently initialized LOCAL test cluster.
 * This checks the Laravel HTTP kernel, not the Nginx/FPM network listener.
 */

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

$source = dirname(__DIR__);
$host = getenv('FIX13_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('FIX13_TEST_DB_PORT') ?: '55473';
$database = getenv('FIX13_TEST_DB_DATABASE') ?: 'openbeauty_test';
$username = getenv('FIX13_TEST_DB_USERNAME') ?: 'openbeauty_test';
$password = getenv('FIX13_TEST_DB_PASSWORD') ?: '';
$expectedDataDirectory = getenv('FIX13_TEST_PGDATA') ?: $source.'/.fix13-work/pgdata';
$sandbox = sys_get_temp_dir().'/openbeauty-fix13-check-'.bin2hex(random_bytes(10));
$checks = 0;
$failures = [];
$transactionStarted = false;
$connection = null;
$syntheticUserId = null;
$exitCode = 0;

$check = static function (string $label, bool $success) use (&$checks, &$failures): void {
    $checks++;
    echo ($success ? 'PASS: ' : 'FAIL: ').$label.PHP_EOL;
    if (!$success) {
        $failures[] = $label;
    }
};

$normalizePath = static function (string $path): string {
    $canonical = realpath($path);
    if ($canonical === false) {
        throw new RuntimeException('Expected test-cluster directory does not exist.');
    }
    return strtolower(rtrim(str_replace('\\', '/', $canonical), '/'));
};

try {
    if (!extension_loaded('pdo_pgsql')) {
        throw new RuntimeException('pdo_pgsql is required.');
    }
    if ($host !== '127.0.0.1' || !ctype_digit((string) $port)
        || (int) $port < 1025 || (int) $port > 65535 || (int) $port === 55432
        || $database !== 'openbeauty_test' || $username !== 'openbeauty_test') {
        throw new RuntimeException('Refused database configuration: exact isolated loopback test target required.');
    }
    $expectedDataDirectory = $normalizePath($expectedDataDirectory);
    if (!is_file($source.'/vendor/autoload.php')) {
        throw new RuntimeException('Install the locked Composer dependencies first.');
    }

    foreach (['', '/storage/framework/cache/data', '/storage/framework/sessions',
        '/storage/framework/views', '/storage/logs', '/storage/app/public', '/cache'] as $suffix) {
        if (!mkdir($sandbox.$suffix, 0700, true) && !is_dir($sandbox.$suffix)) {
            throw new RuntimeException('Could not create isolated test storage.');
        }
    }
    // Set these before bootstrap so no existing production config/route cache
    // or package-discovery cache can silently replace the isolated settings.
    foreach (['APP_CONFIG_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE',
        'APP_SERVICES_CACHE', 'APP_PACKAGES_CACHE'] as $key) {
        $value = $sandbox.'/cache/'.strtolower($key).'.php';
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }
    putenv('APP_ENV=testing');
    $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
    require $source.'/vendor/autoload.php';
    $app = require $source.'/bootstrap/app.php';
    // Laravel's default absolute cache prefixes omit Windows drive letters.
    $app->addAbsoluteCachePathPrefix($sandbox);
    $app->useEnvironmentPath($sandbox);
    $app->loadEnvironmentFrom('no-production-env');
    $app->useStoragePath($sandbox.'/storage');
    $app->afterBootstrapping(
        Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
        static function ($app) use ($host, $port, $database, $username, $password, $sandbox): void {
            $config = $app['config'];
            $config->set('database.default', 'fix13_test');
            $config->set('database.connections', ['fix13_test' => [
                'driver' => 'pgsql', 'host' => $host, 'port' => (int) $port,
                'database' => $database, 'username' => $username, 'password' => $password,
                'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'disable',
                'options' => [PDO::ATTR_TIMEOUT => 5],
            ]]);
            $config->set('app.env', 'testing');
            $config->set('app.debug', false);
            $config->set('app.url', 'http://localhost');
            $config->set('app.key', 'base64:'.base64_encode(str_repeat('f', 32)));
            $config->set('cache.default', 'array');
            $config->set('session.driver', 'array');
            $config->set('queue.default', 'sync');
            $config->set('mail.default', 'array');
            $config->set('logging.default', 'stderr');
            $config->set('hashing.bcrypt.rounds', 4);
            $config->set('services.firebase.credentials', $sandbox.'/firebase-not-configured.json');
            $config->set('filesystems.disks.supabase.key', 'fix13-test-only');
            $config->set('filesystems.disks.supabase.secret', 'fix13-test-only');
            $config->set('filesystems.disks.supabase.endpoint', 'http://127.0.0.1:1');
            $config->set('filesystems.disks.supabase.url', 'https://media.example.test');
            $config->set('filesystems.disks.supabase.region', 'ap-southeast-1');
            $config->set('filesystems.disks.supabase.bucket', 'avatars');
        }
    );
    $kernel = $app->make(Kernel::class);
    $kernel->bootstrap();
    Http::preventStrayRequests();
    $connection = DB::connection('fix13_test');
    $identity = $connection->selectOne(
        "select current_database() as db, current_user as username, current_setting('data_directory') as data_directory"
    );
    if ($identity->db !== $database || $identity->username !== $username
        || $normalizePath($identity->data_directory) !== $expectedDataDirectory
        || count(config('database.connections')) !== 1 || DB::getDefaultConnection() !== 'fix13_test') {
        throw new RuntimeException('Refused test server: database/user/data_directory isolation check failed.');
    }
    $check('PostgreSQL test-cluster identity verified before writes', true);
    $check('PostgreSQL query succeeds', (int) $connection->selectOne('select 1 as value')->value === 1);
    $connection->beginTransaction();
    $transactionStarted = true;

    $request = static function (string $method, string $path, array $parameters = [],
        array $headers = [], array $files = []) use ($kernel) {
        Auth::forgetGuards();
        $request = Request::create('http://localhost'.$path, $method, $parameters, [], $files, [
            'HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost',
        ]);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        return $response;
    };
    $json = static fn ($response): array => json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $response = $request('GET', '/up');
    $check('Laravel /up health responds HTTP 200', $response->getStatusCode() === 200);
    $response = $request('GET', '/api');
    $check('Existing /api exact JSON format retained', $response->getStatusCode() === 200
        && $json($response) === ['status' => 'success', 'message' => 'OpenBeauty API is running', 'version' => '1.0.0']);
    foreach (['/api/v1/auth/me', '/api/v1/admin/clinics', '/api/v1/super-admin/session'] as $path) {
        $response = $request('GET', $path);
        $check('Unauthenticated JSON 401 '.$path, $response->getStatusCode() === 401
            && $json($response) === ['message' => 'Unauthenticated.']);
        $check('API security headers '.$path,
            str_contains((string) $response->headers->get('Cache-Control'), 'no-store')
            && $response->headers->get('X-Content-Type-Options') === 'nosniff');
    }
    $response = $request('GET', '/api/v1/fix13-deliberately-missing');
    $check('Unknown API route remains JSON 404', $response->getStatusCode() === 404
        && isset($json($response)['message']));
    $response = $request('OPTIONS', '/api/v1/auth/me', [], [
        'Origin' => 'https://fix13.example.test', 'Access-Control-Request-Method' => 'GET',
        'Access-Control-Request-Headers' => 'authorization,content-type',
    ]);
    $check('Existing bearer-token CORS preflight remains available', $response->getStatusCode() === 204
        && $response->headers->get('Access-Control-Allow-Origin') === '*'
        && str_contains(strtolower((string) $response->headers->get('Access-Control-Allow-Headers')), 'authorization')
        && !$response->headers->has('Access-Control-Allow-Credentials'));

    $check('Supabase S3 adapter can initialize with test-only credentials',
        Storage::disk('supabase') instanceof Illuminate\Filesystem\AwsS3V3Adapter);
    $check('Firebase SDK and credential file configuration remain supported',
        class_exists(Kreait\Firebase\Factory::class)
        && is_string(config('services.firebase.credentials'))
        && !is_file(config('services.firebase.credentials')));
    $response = $request('POST', '/api/v1/auth/firebase/verify', ['id_token' => 'fix13-not-a-real-token']);
    $check('Missing Firebase credentials fail safely without external call',
        $response->getStatusCode() === 503 && ($json($response)['success'] ?? null) === false);

    $user = new User();
    $user->forceFill([
        'name' => 'Fix13 Synthetic Customer', 'first_name' => 'Fix13', 'last_name' => 'Synthetic',
        'email' => 'fix13-'.bin2hex(random_bytes(10)).'@example.test',
        'password' => 'Fix13-Only-Test-Password!', 'role' => 'customer', 'email_verified_at' => now(),
    ]);
    $user->save();
    $syntheticUserId = $user->getKey();
    $token = $user->createToken('fix13-synthetic-only')->plainTextToken;
    $response = $request('GET', '/api/v1/auth/me', [], ['Authorization' => 'Bearer '.$token]);
    $body = $json($response);
    $check('Real PostgreSQL Sanctum bearer token authenticates existing /auth/me format',
        $response->getStatusCode() === 200 && ($body['success'] ?? null) === true
        && (int) ($body['data']['user']['id'] ?? 0) === $syntheticUserId
        && !isset($body['data']['user']['password']));

    // Successful multipart handling uses local fake storage. This tests the
    // existing upload controller without making a Supabase write or network call.
    Storage::fake('supabase', ['url' => 'https://media.example.test']);
    $imagePath = $sandbox.'/fix13-upload.png';
    file_put_contents($imagePath, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j9E0AAAAASUVORK5CYII=', true
    ));
    $file = new UploadedFile($imagePath, 'fix13-upload.png', 'image/png', null, true);
    $response = $request('POST', '/api/v1/profile/avatar', [], ['Authorization' => 'Bearer '.$token], ['avatar' => $file]);
    $body = $json($response);
    $avatarPath = $body['data']['user']['avatar_path'] ?? '';
    $check('Authenticated multipart upload retains response format using isolated fake Supabase storage',
        $response->getStatusCode() === 200 && ($body['success'] ?? null) === true
        && is_string($avatarPath) && str_starts_with($avatarPath, 'supabase-avatars/'.$syntheticUserId.'/')
        && Storage::disk('supabase')->exists($avatarPath));
    $response = $request('POST', '/api/v1/profile/avatar', [], ['Authorization' => 'Bearer '.$token]);
    $check('Upload validation retains JSON 422 response', $response->getStatusCode() === 422
        && ($json($response)['success'] ?? null) === false && isset($json($response)['errors']['avatar']));

    $response = $request('POST', '/api/v1/auth/logout', [], ['Authorization' => 'Bearer '.$token]);
    $check('Existing logout revokes Sanctum token', $response->getStatusCode() === 200
        && $json($response) === ['success' => true, 'message' => 'Logged out successfully.']);
    $response = $request('GET', '/api/v1/auth/me', [], ['Authorization' => 'Bearer '.$token]);
    $check('Revoked bearer token is rejected', $response->getStatusCode() === 401);
} catch (Throwable $exception) {
    // Deliberately omit exception values/SQL parameters to keep credentials,
    // tokens, and local infrastructure details out of the distributable report.
    $detail = get_class($exception) === RuntimeException::class
        ? $exception->getMessage() : 'Execution failed; sensitive exception details omitted.';
    fwrite(STDERR, 'ERROR: '.get_class($exception).': '.$detail.PHP_EOL);
    $exitCode = 1;
} finally {
    if ($transactionStarted && $connection !== null) {
        try {
            while ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            $check('All synthetic PostgreSQL rows rolled back', $syntheticUserId === null
                || !$connection->table('users')->where('id', $syntheticUserId)->exists());
        } catch (Throwable $exception) {
            fwrite(STDERR, 'ERROR: PostgreSQL rollback could not be verified.'.PHP_EOL);
            $exitCode = 1;
        }
    }
    if (is_dir($sandbox)) {
        // Only remove the exact freshly-created randomized temporary directory.
        $realSandbox = realpath($sandbox);
        $realTemp = realpath(sys_get_temp_dir());
        if ($realSandbox !== false && $realTemp !== false
            && str_starts_with(strtolower(str_replace('\\', '/', $realSandbox)),
                strtolower(rtrim(str_replace('\\', '/', $realTemp), '/')).'/openbeauty-fix13-check-')) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($realSandbox, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $entry) {
                if ($entry->isDir() && !$entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($realSandbox);
        }
    }
}

echo 'Fix13 checks: '.$checks.'; failures: '.count($failures).PHP_EOL;
echo 'Scope: real local PostgreSQL + Laravel HTTP kernel; fake upload disk; no provider calls; no Nginx/FPM listener assertion.'.PHP_EOL;
exit($exitCode !== 0 || $failures !== [] ? 1 : 0);
