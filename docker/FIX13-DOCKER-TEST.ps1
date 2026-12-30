#requires -Version 5.1
[CmdletBinding()]
param(
    [string]$SourceRoot = '',
    [switch]$KeepImage
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
if ([string]::IsNullOrWhiteSpace($SourceRoot)) { $SourceRoot = Split-Path -Parent $PSScriptRoot }
$exitCode = 1
$runId = [DateTime]::UtcNow.ToString('yyyyMMddHHmmss') + [Guid]::NewGuid().ToString('N').Substring(0, 8)
$networkName = 'openbeauty-fix13-net-' + $runId
$databaseName = 'openbeauty-fix13-db-' + $runId
$applicationName = 'openbeauty-fix13-api-' + $runId
$prepareName = 'openbeauty-fix13-prepare-' + $runId
$imageName = 'openbeauty-fix13-test:' + $runId
$testPassword = [Guid]::NewGuid().ToString('N')
$testKey = 'base64:' + [Convert]::ToBase64String([Text.Encoding]::ASCII.GetBytes('Fix13SyntheticKeyOnly12345678901'))

function Invoke-TestDocker {
    param([string[]]$DockerArgs, [AllowNull()][string]$InputText = $null, [switch]$AllowFailure)
    $previousPreference = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        if ($null -ne $InputText -and $InputText.Length -gt 0) {
            $lines = @($InputText | & docker @DockerArgs 2>&1)
        } else {
            $lines = @(& docker @DockerArgs 2>&1)
        }
        $nativeCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousPreference
    }
    $output = @($lines | ForEach-Object { $_.ToString() })
    if ($nativeCode -ne 0 -and -not $AllowFailure) {
        throw ('Docker command failed (exit ' + $nativeCode + '): ' + ($output -join [Environment]::NewLine))
    }
    return [pscustomobject]@{ ExitCode = $nativeCode; Output = $output }
}

function Assert-Test {
    param([bool]$Condition, [string]$Label)
    if (-not $Condition) { throw ('FAIL: ' + $Label) }
    Write-Host ('PASS: ' + $Label)
}

function Invoke-TestHttp {
    param([string]$Uri, [string]$Method = 'GET', [hashtable]$Headers = @{}, [string]$Body = '')
    $request = [Net.HttpWebRequest]::Create($Uri)
    $request.Method = $Method
    $request.Accept = 'application/json'
    $request.Proxy = $null
    $request.Timeout = 5000
    $request.ReadWriteTimeout = 5000
    $request.AllowAutoRedirect = $false
    $request.KeepAlive = $false
    foreach ($header in $Headers.Keys) { $request.Headers[$header] = [string]$Headers[$header] }
    if ($Method -eq 'POST') {
        $request.ContentType = 'application/json'
        $bodyBytes = [Text.Encoding]::UTF8.GetBytes($Body)
        $request.ContentLength = $bodyBytes.Length
        $stream = $request.GetRequestStream()
        try { $stream.Write($bodyBytes, 0, $bodyBytes.Length) } finally { $stream.Dispose() }
    }
    $response = $null
    try {
        try { $response = $request.GetResponse() }
        catch [Net.WebException] {
            if ($null -eq $_.Exception.Response) { throw }
            $response = $_.Exception.Response
        }
        $reader = New-Object IO.StreamReader($response.GetResponseStream())
        try { $text = $reader.ReadToEnd() } finally { $reader.Dispose() }
        return [pscustomobject]@{ Status = [int]$response.StatusCode; Body = $text; Headers = $response.Headers }
    } finally {
        if ($null -ne $response) { $response.Close() }
    }
}

function Wait-TestApplication {
    for ($attempt = 0; $attempt -lt 120; $attempt++) {
        $state = Invoke-TestDocker -DockerArgs @('inspect', '--format', '{{.State.Running}}:{{.State.Health.Status}}', $applicationName)
        $value = $state.Output[-1]
        if ($value -eq 'true:healthy') { return }
        if ($value -like 'false:*') { throw 'The test application exited before becoming healthy.' }
        if ($attempt % 15 -eq 0) { Write-Host ('Waiting for Nginx/FPM/Laravel health: ' + $value) }
        Start-Sleep -Seconds 1
    }
    throw 'The test application did not become healthy within 120 seconds.'
}

try {
    $resolvedSource = (Resolve-Path -LiteralPath $SourceRoot).Path
    foreach ($file in @('Dockerfile', '.dockerignore', 'artisan', 'composer.lock', 'docker/entrypoint.sh')) {
        Assert-Test (Test-Path -LiteralPath (Join-Path $resolvedSource $file) -PathType Leaf) ('Source contains ' + $file)
    }
    $null = Get-Command docker -ErrorAction Stop
    Assert-Test ([Convert]::FromBase64String($testKey.Substring(7)).Length -eq 32) 'Synthetic test APP_KEY contains exactly 32 bytes'
    $dockerInfo = Invoke-TestDocker -DockerArgs @('info', '--format', '{{.OSType}}')
    Assert-Test ($dockerInfo.Output[-1] -eq 'linux') 'Docker is connected to a Linux-container engine'
    Write-Host 'Building the real production Dockerfile with no production environment or credentials.'
    $build = Invoke-TestDocker -DockerArgs @('build', '--progress=plain', '--label', ('fix13run=' + $runId), '--tag', $imageName, $resolvedSource)
    $build.Output | ForEach-Object { Write-Host $_ }
    Assert-Test $true 'Production Docker image builds and locked Composer platform requirements pass'

    $null = Invoke-TestDocker -DockerArgs @('pull', 'postgres:18')
    $null = Invoke-TestDocker -DockerArgs @('network', 'create', '--internal', '--label', ('fix13run=' + $runId), $networkName)
    $null = Invoke-TestDocker -DockerArgs @('run', '--detach', '--name', $databaseName, '--label', ('fix13run=' + $runId),
        '--network', $networkName, '--network-alias', 'fix13-postgres', '--tmpfs', '/var/lib/postgresql:rw',
        '--env', 'POSTGRES_DB=openbeauty_fix13_test', '--env', 'POSTGRES_USER=fix13_test',
        '--env', ('POSTGRES_PASSWORD=' + $testPassword), 'postgres:18')
    $databaseReady = $false
    for ($attempt = 0; $attempt -lt 60; $attempt++) {
        $ready = Invoke-TestDocker -DockerArgs @('exec', $databaseName, 'pg_isready', '-U', 'fix13_test', '-d', 'openbeauty_fix13_test') -AllowFailure
        if ($ready.ExitCode -eq 0) { $databaseReady = $true; break }
        Start-Sleep -Seconds 1
    }
    Assert-Test $databaseReady 'Fresh isolated PostgreSQL 18 is ready (no host port, tmpfs data, internal network)'

    # Every application container receives only these synthetic values.
    # No --env-file, host database, secret mounts, or production provider endpoints.
    $testEnvironment = @(
        '--env', 'APP_ENV=testing', '--env', 'APP_DEBUG=false', '--env', ('APP_KEY=' + $testKey),
        '--env', 'APP_URL=http://localhost', '--env', 'DB_CONNECTION=pgsql', '--env', 'DB_URL=', '--env', 'DATABASE_URL=',
        '--env', 'DB_HOST=fix13-postgres', '--env', 'DB_PORT=5432', '--env', 'DB_DATABASE=openbeauty_fix13_test',
        '--env', 'DB_USERNAME=fix13_test', '--env', ('DB_PASSWORD=' + $testPassword), '--env', 'DB_SSLMODE=disable',
        '--env', 'CACHE_STORE=array', '--env', 'SESSION_DRIVER=array', '--env', 'QUEUE_CONNECTION=sync', '--env', 'MAIL_MAILER=array',
        '--env', 'FIREBASE_CREDENTIALS=', '--env', 'FILESYSTEM_DISK=public', '--env', 'SUPABASE_S3_ENDPOINT=http://127.0.0.1:9',
        '--env', 'SUPABASE_S3_ACCESS_KEY_ID=fix13-synthetic', '--env', 'SUPABASE_S3_SECRET_ACCESS_KEY=fix13-synthetic',
        '--env', 'SUPABASE_S3_BUCKET=fix13-test', '--env', 'SUPABASE_S3_REGION=ap-southeast-1', '--env', 'PORT=10037'
    )
    $preparePhp = @'
<?php
declare(strict_types=1);
if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql'
    || getenv('DB_HOST') !== 'fix13-postgres' || getenv('DB_PORT') !== '5432'
    || getenv('DB_DATABASE') !== 'openbeauty_fix13_test' || getenv('DB_USERNAME') !== 'fix13_test'
    || getenv('DB_URL') !== '' || getenv('DATABASE_URL') !== '') {
    throw new RuntimeException('Refused unsafe test environment before any database write.');
}
$pdo = new PDO('pgsql:host=fix13-postgres;port=5432;dbname=openbeauty_fix13_test', 'fix13_test', getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$identity = $pdo->query("select current_database() as db, current_user as usr, current_setting('data_directory') as dir")->fetch(PDO::FETCH_ASSOC);
if ($identity['db'] !== 'openbeauty_fix13_test' || $identity['usr'] !== 'fix13_test'
    || !str_starts_with($identity['dir'], '/var/lib/postgresql/18/')) {
    throw new RuntimeException('Refused PostgreSQL identity: expected the newly created Docker test cluster.');
}
require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
if (config('database.default') !== 'pgsql' || config('database.connections.pgsql.host') !== 'fix13-postgres'
    || config('database.connections.pgsql.database') !== 'openbeauty_fix13_test'
    || config('database.connections.pgsql.username') !== 'fix13_test'
    || config('database.connections.pgsql.url')) {
    throw new RuntimeException('Refused Laravel database configuration before migration.');
}
echo "PASS: PDO and Laravel identify only the owned Docker PostgreSQL test database.\n";
$status = Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]);
echo Illuminate\Support\Facades\Artisan::output();
if ($status !== 0) { exit($status); }
$user = new App\Models\User();
$user->forceFill(['name' => 'Fix13 Docker Synthetic', 'first_name' => 'Fix13', 'last_name' => 'Synthetic',
    'email' => 'fix13-docker@example.test', 'password' => 'Fix13-Synthetic-Only!', 'role' => 'customer', 'email_verified_at' => now()]);
$user->save();
$token = $user->createToken('fix13-docker-only')->plainTextToken;
echo 'FIX13_SYNTHETIC_AUTH='.json_encode(['id' => $user->id, 'token' => $token], JSON_THROW_ON_ERROR).PHP_EOL;
'@
    $prepareArgs = @('run', '--rm', '--interactive', '--name', $prepareName, '--label', ('fix13run=' + $runId), '--network', $networkName) +
        $testEnvironment + @('--entrypoint', 'php', $imageName)
    $prepared = Invoke-TestDocker -DockerArgs $prepareArgs -InputText $preparePhp
    $authLine = @($prepared.Output | Where-Object { $_ -like 'FIX13_SYNTHETIC_AUTH=*' })
    Assert-Test ($authLine.Count -eq 1) 'Test-only migrations complete and a synthetic Sanctum token is created'
    $syntheticAuth = $authLine[0].Substring('FIX13_SYNTHETIC_AUTH='.Length) | ConvertFrom-Json
    $prepared.Output | Where-Object { $_ -notlike 'FIX13_SYNTHETIC_AUTH=*' } | ForEach-Object { Write-Host $_ }

    $applicationArgs = @('run', '--detach', '--name', $applicationName, '--label', ('fix13run=' + $runId), '--network', $networkName,
        '--publish', '127.0.0.1::10037/tcp') + $testEnvironment + @($imageName)
    $null = Invoke-TestDocker -DockerArgs $applicationArgs
    Wait-TestApplication
    $portResult = Invoke-TestDocker -DockerArgs @('port', $applicationName, '10037/tcp')
    $binding = $portResult.Output[-1]
    Assert-Test ($binding -match '^127\.0\.0\.1:\d+$') 'Custom Render-style PORT=10037 binds only to a random loopback host port'
    $baseUri = 'http://' + $binding

    $health = Invoke-TestHttp -Uri ($baseUri + '/up')
    Assert-Test ($health.Status -eq 200) 'Real HTTP /up reaches Nginx, FPM and Laravel'
    Assert-Test ([string]::IsNullOrEmpty([string]$health.Headers['X-Powered-By'])) 'PHP version header is disabled'
    $api = Invoke-TestHttp -Uri ($baseUri + '/api')
    $apiJson = $api.Body | ConvertFrom-Json
    Assert-Test ($api.Status -eq 200 -and $apiJson.status -eq 'success' -and $apiJson.message -eq 'OpenBeauty API is running' -and $apiJson.version -eq '1.0.0') 'Existing /api JSON response is preserved'
    $unauthorized = Invoke-TestHttp -Uri ($baseUri + '/api/v1/auth/me')
    $unauthorizedJson = $unauthorized.Body | ConvertFrom-Json
    Assert-Test ($unauthorized.Status -eq 401 -and $unauthorizedJson.message -eq 'Unauthenticated.') 'Unauthenticated API remains JSON 401'
    Assert-Test ($unauthorized.Headers['X-Content-Type-Options'] -eq 'nosniff' -and $unauthorized.Headers['Cache-Control'] -like '*no-store*') 'Existing API security headers are preserved'
    $authorized = Invoke-TestHttp -Uri ($baseUri + '/api/v1/auth/me') -Headers @{ Authorization = ('Bearer ' + $syntheticAuth.token) }
    $authorizedJson = $authorized.Body | ConvertFrom-Json
    Assert-Test ($authorized.Status -eq 200 -and $authorizedJson.success -eq $true -and $authorizedJson.data.user.id -eq $syntheticAuth.id) 'Sanctum bearer Authorization survives the real FastCGI boundary'
    $missing = Invoke-TestHttp -Uri ($baseUri + '/api/v1/fix13-deliberately-missing')
    $missingJson = $missing.Body | ConvertFrom-Json
    Assert-Test ($missing.Status -eq 404 -and $null -ne $missingJson.message) 'Unknown API route remains JSON 404'
    $post = Invoke-TestHttp -Uri ($baseUri + '/api/v1/auth/login') -Method 'POST' -Body '{}'
    $postJson = $post.Body | ConvertFrom-Json
    Assert-Test ($post.Status -eq 422 -and $null -ne $postJson.errors) 'JSON POST reaches existing Laravel validation'
    $cors = Invoke-TestHttp -Uri ($baseUri + '/api/v1/auth/me') -Method 'OPTIONS' -Headers @{
        Origin = 'https://fix13.example.test'; 'Access-Control-Request-Method' = 'POST'; 'Access-Control-Request-Headers' = 'authorization,content-type'
    }
    Assert-Test ($cors.Status -eq 204 -and $cors.Headers['Access-Control-Allow-Origin'] -eq '*' -and $cors.Headers['Access-Control-Allow-Headers'] -like '*authorization*') 'Existing CORS preflight handles Authorization and Content-Type'

    $runtimeProbe = @'
<?php
declare(strict_types=1);
foreach (['/app/storage/app/public', '/app/storage/app/private', '/app/storage/framework/cache/data', '/app/storage/framework/sessions', '/app/storage/framework/views', '/app/storage/logs', '/app/bootstrap/cache'] as $directory) {
    if (!is_writable($directory)) { throw new RuntimeException('www-data cannot write expected directory.'); }
}
file_put_contents('/app/storage/app/public/fix13-runtime-probe.txt', 'fix13-static-upload-ok');
file_put_contents('/app/storage/app/public/fix13-runtime-probe.php', '<?php echo "must-never-execute";');
echo "PASS: www-data permissions and synthetic public upload writes.\n";
$probePath = '/tmp/fix13-fpm-probe-'.bin2hex(random_bytes(6)).'.php';
$probe = <<<'FPM_PHP'
<?php
header('Content-Type: application/json');
$status = opcache_get_status(false);
echo json_encode(['sapi'=>PHP_SAPI, 'opcache_active'=>is_array($status) && ($status['opcache_enabled'] ?? false),
    'opcache_memory'=>ini_get('opcache.memory_consumption'), 'timestamps'=>ini_get('opcache.validate_timestamps'),
    'upload'=>ini_get('upload_max_filesize'), 'post'=>ini_get('post_max_size'), 'files'=>ini_get('max_file_uploads'),
    'memory'=>ini_get('memory_limit'), 'execution'=>ini_get('max_execution_time'), 'display'=>ini_get('display_errors'),
    'runtime_env'=>getenv('APP_KEY') !== false], JSON_THROW_ON_ERROR);
FPM_PHP;
file_put_contents($probePath, $probe);
chmod($probePath, 0600);
$record = static fn(int $type, string $body): string => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0).$body;
$read = static function ($stream, int $length): string {
    $data = '';
    while (strlen($data) < $length) {
        $part = fread($stream, $length-strlen($data));
        if ($part === false || $part === '') { throw new RuntimeException('Incomplete FastCGI probe response.'); }
        $data .= $part;
    }
    return $data;
};
try {
    $socket = stream_socket_client('unix:///run/openbeauty-fpm.sock', $errno, $error, 5);
    if (!$socket) { throw new RuntimeException('FPM socket unavailable.'); }
    stream_set_timeout($socket, 5);
    $params = '';
    foreach (['SCRIPT_FILENAME'=>$probePath, 'SCRIPT_NAME'=>'/fix13-fpm-probe.php', 'REQUEST_METHOD'=>'GET',
        'REQUEST_URI'=>'/fix13-fpm-probe.php', 'SERVER_PROTOCOL'=>'HTTP/1.1', 'GATEWAY_INTERFACE'=>'CGI/1.1',
        'SERVER_NAME'=>'localhost', 'SERVER_PORT'=>'10037', 'REMOTE_ADDR'=>'127.0.0.1', 'CONTENT_LENGTH'=>'0'] as $key=>$value) {
        $params .= chr(strlen($key)).chr(strlen($value)).$key.$value;
    }
    fwrite($socket, $record(1, pack('nCxxxxx', 1, 0)).$record(4, $params).$record(4, '').$record(5, ''));
    $stdout = '';
    do {
        $header = unpack('Cversion/Ctype/nrequest/nlength/Cpadding/Creserved', $read($socket, 8));
        $body = $header['length'] ? $read($socket, $header['length']) : '';
        if ($header['padding']) { $read($socket, $header['padding']); }
        if ($header['type'] === 6) { $stdout .= $body; }
        if ($header['type'] === 7 && $body !== '') { throw new RuntimeException('FPM probe emitted an error.'); }
    } while ($header['type'] !== 3);
    fclose($socket);
    $separator = strpos($stdout, "\r\n\r\n");
    if ($separator === false) { throw new RuntimeException('Invalid FastCGI output.'); }
    $settings = json_decode(substr($stdout, $separator+4), true, 512, JSON_THROW_ON_ERROR);
    foreach (['sapi'=>'fpm-fcgi', 'opcache_active'=>true, 'opcache_memory'=>'128', 'timestamps'=>'0', 'upload'=>'50M',
        'post'=>'128M', 'files'=>'128', 'memory'=>'512M', 'execution'=>'180', 'display'=>'', 'runtime_env'=>true] as $key=>$expected) {
        if (($settings[$key] ?? null) !== $expected) { throw new RuntimeException('FPM setting mismatch: '.$key); }
    }
    echo "PASS: real FPM OPcache active, timestamps off, runtime environment and existing upload/timeout limits.\n";
} finally { unlink($probePath); }
'@
    $probeResult = Invoke-TestDocker -DockerArgs @('exec', '--interactive', '--user', 'www-data', $applicationName, 'php') -InputText $runtimeProbe
    $probeResult.Output | ForEach-Object { Write-Host $_ }
    $upload = Invoke-TestHttp -Uri ($baseUri + '/storage/fix13-runtime-probe.txt')
    Assert-Test ($upload.Status -eq 200 -and $upload.Body -eq 'fix13-static-upload-ok') 'Nginx serves the synthetic persisted-upload file'
    $scriptUpload = Invoke-TestHttp -Uri ($baseUri + '/storage/fix13-runtime-probe.php')
    Assert-Test ($scriptUpload.Status -eq 404) 'Nginx refuses execution or disclosure of uploaded PHP'
    $dotFile = Invoke-TestHttp -Uri ($baseUri + '/.env')
    Assert-Test ($dotFile.Status -eq 404) 'Nginx blocks dotfiles'

    $null = Invoke-TestDocker -DockerArgs @('stop', '--time', '210', $applicationName)
    $stopped = Invoke-TestDocker -DockerArgs @('inspect', '--format', '{{.State.ExitCode}}', $applicationName)
    Assert-Test ($stopped.Output[-1] -eq '0') 'SIGTERM drains Nginx/FPM and exits cleanly'
    $null = Invoke-TestDocker -DockerArgs @('start', $applicationName)
    Wait-TestApplication
    $killFpm = @'
<?php
foreach (glob('/proc/[0-9]*/cmdline') as $path) {
    $command = @file_get_contents($path);
    if (is_string($command) && str_starts_with($command, 'php-fpm: master process')) {
        if (!posix_kill((int)basename(dirname($path)), 9)) { throw new RuntimeException('Could not kill the test FPM master.'); }
        echo "PASS: killed only the owned test-container FPM master.\n";
        exit(0);
    }
}
throw new RuntimeException('Test FPM master not found.');
'@
    $killResult = Invoke-TestDocker -DockerArgs @('exec', '--interactive', $applicationName, 'php') -InputText $killFpm
    $killResult.Output | ForEach-Object { Write-Host $_ }
    $failedClosed = $false
    for ($attempt = 0; $attempt -lt 30; $attempt++) {
        $state = Invoke-TestDocker -DockerArgs @('inspect', '--format', '{{.State.Running}}:{{.State.ExitCode}}', $applicationName)
        if ($state.Output[-1] -match '^false:([1-9][0-9]*)$') { $failedClosed = $true; break }
        Start-Sleep -Seconds 1
    }
    Assert-Test $failedClosed 'Container exits nonzero when the FPM master dies'
    Write-Host 'PASS: Docker production acceptance gate completed. No deployment performed.'
    $exitCode = 0
} catch {
    Write-Host ('FAIL: ' + $_.Exception.Message) -ForegroundColor Red
    if (Get-Command docker -ErrorAction SilentlyContinue) {
        $logResult = Invoke-TestDocker -DockerArgs @('logs', '--tail', '35', $applicationName) -AllowFailure
        if ($logResult.ExitCode -eq 0) { $logResult.Output | ForEach-Object { Write-Host $_ } }
    }
} finally {
    # Delete only exact objects carrying this run's ownership label. No prune,
    # wildcard deletion, database wipe, named volume, or existing service changes.
    if (Get-Command docker -ErrorAction SilentlyContinue) {
        foreach ($container in @($prepareName, $applicationName, $databaseName)) {
            $owned = Invoke-TestDocker -DockerArgs @('container', 'inspect', '--format', '{{.Config.Labels.fix13run}}', $container) -AllowFailure
            if ($owned.ExitCode -eq 0 -and $owned.Output[-1] -eq $runId) {
                $removed = Invoke-TestDocker -DockerArgs @('container', 'rm', '--force', '--volumes', $container) -AllowFailure
                if ($removed.ExitCode -ne 0) { Write-Warning ('Could not remove owned test container: ' + $container); $exitCode = 1 }
            }
        }
        $ownedNetwork = Invoke-TestDocker -DockerArgs @('network', 'inspect', '--format', '{{.Labels.fix13run}}', $networkName) -AllowFailure
        if ($ownedNetwork.ExitCode -eq 0 -and $ownedNetwork.Output[-1] -eq $runId) {
            $removed = Invoke-TestDocker -DockerArgs @('network', 'rm', $networkName) -AllowFailure
            if ($removed.ExitCode -ne 0) { Write-Warning ('Could not remove owned test network: ' + $networkName); $exitCode = 1 }
        }
        if (-not $KeepImage) {
            $ownedImage = Invoke-TestDocker -DockerArgs @('image', 'inspect', '--format', '{{.Config.Labels.fix13run}}', $imageName) -AllowFailure
            if ($ownedImage.ExitCode -eq 0 -and $ownedImage.Output[-1] -eq $runId) {
                $removed = Invoke-TestDocker -DockerArgs @('image', 'rm', $imageName) -AllowFailure
                if ($removed.ExitCode -ne 0) { Write-Warning ('Could not remove owned test image: ' + $imageName); $exitCode = 1 }
            }
        } else { Write-Host ('Retained test image: ' + $imageName) }
    }
}
exit $exitCode
