<?php

use App\Models\User;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;

require dirname(__DIR__).'/vendor/autoload.php';

$app = require dirname(__DIR__).'/bootstrap/app.php';

$app->afterBootstrapping(
    Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
    function ($app) {
        $app['config']->set('database.default', 'fix12_auth');
        $app['config']->set('database.connections', [
            'fix12_auth' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true
            ]
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('mail.default', 'array');
    }
);

$app->make(
    Illuminate\Contracts\Console\Kernel::class
)->bootstrap();

if (
    DB::getDefaultConnection() !== 'fix12_auth' ||
    DB::connection()->getDriverName() !== 'sqlite' ||
    DB::connection()->getDatabaseName() !== ':memory:'
) {
    throw new RuntimeException('Unsafe database');
}

Schema::create('users', function (Blueprint $t) {
    $t->id();
    $t->string('name');
    $t->string('first_name')->nullable();
    $t->string('last_name')->nullable();
    $t->string('email')->unique();
    $t->string('password')->nullable();
    $t->string('role')->default('customer');
    $t->string('phone')->nullable();
    $t->timestamp('email_verified_at')->nullable();
    $t->timestamp('phone_verified_at')->nullable();
    $t->timestamp('clinic_invite_accepted_at')->nullable();
    $t->rememberToken();
    $t->timestamps();
});

Schema::create('personal_access_tokens', function (Blueprint $t) {
    $t->id();
    $t->morphs('tokenable');
    $t->string('name');
    $t->string('token', 64)->unique();
    $t->text('abilities')->nullable();
    $t->timestamp('last_used_at')->nullable();
    $t->timestamp('expires_at')->nullable();
    $t->timestamps();
});

(require dirname(__DIR__).
'/database/migrations/2026_12_28_140000_create_customer_onboarding_preferences.php')->up();

$failures = [];
$count = 0;

$check = function ($name, $pass) use (&$failures, &$count) {
    $count++;
    echo ($pass ? 'PASS: ' : 'FAIL: ').$name.PHP_EOL;
    if (!$pass) $failures[] = $name;
};

$call = function ($method, $data) {
    try {
        $request = Request::create('/isolated-auth', 'POST', $data);
        $response = app(AuthController::class)->$method($request);
        return [$response->getStatusCode(), $response->getData(true)];
    } catch (Illuminate\Validation\ValidationException $e) {
        return [422, []];
    }
};

$body = [
    'first_name' => 'Synthetic',
    'last_name' => 'Customer',
    'email' => 'fix12@example.test',
    'password' => 'TestOnly123456!',
    'password_confirmation' => 'TestOnly123456!',
    'terms_accepted' => true,
    'role' => 'super_admin',
    'onboarding' => [
        'language' => 'th',
        'interests' => ['facial'],
        'notifications' => false
    ]
];

[$status, $result] = $call('register', $body);

$check('Register without OTP', $status === 201);
$check('Registration returns token', !empty($result['data']['token']));
$check('OTP not required', ($result['data']['verification_required'] ?? null) === false);

$user = User::where('email', $body['email'])->first();

if (!$user) {
    throw new RuntimeException('Registration did not create user');
}

$check('Cannot inject admin role', $user->isCustomer());
$check('Password is hashed', Hash::check($body['password'], $user->password));
$check('No fake email verification', $user->email_verified_at === null);
$check('No fake phone verification', $user->phone_verified_at === null);

$row = DB::table('customer_onboarding_preferences')
    ->where('user_id', $user->id)->first();

$check('Onboarding saved', $row && json_decode($row->preferences, true) === $body['onboarding']);

$token = $result['data']['token'] ?? '';

$check(
    'Sanctum token belongs to customer',
    Laravel\Sanctum\PersonalAccessToken::findToken($token)?->tokenable_id === $user->id
);

[$status] = $call('register', array_replace($body, [
    'email' => 'FIX12@example.test'
]));

$check('Duplicate email rejected', $status === 422);

[$status, $login] = $call('login', [
    'email' => $body['email'],
    'password' => $body['password']
]);

$check('Login without OTP', $status === 200 && !empty($login['data']['token']));

[$status] = $call('login', [
    'email' => $body['email'],
    'password' => 'WrongPassword'
]);

$check('Wrong password rejected', $status === 422);

[$status] = $call('register', array_replace($body, [
    'email' => 'no-consent@example.test',
    'terms_accepted' => false
]));

$check('Rejected terms prevent registration', $status === 422);

$admin = new User([
    'name' => 'Synthetic Admin',
    'email' => 'admin@example.test',
    'password' => $body['password']
]);

$admin->role = User::ROLE_CLINIC_ADMIN;
$admin->save();

[$status] = $call('login', [
    'email' => $admin->email,
    'password' => $body['password']
]);

$check('Unverified admin remains blocked', $status === 403);

echo 'AUTH CHECKS: '.$count.PHP_EOL;
echo 'FAILURES: '.count($failures).PHP_EOL;
echo 'PRODUCTION DATA CHANGED: NO'.PHP_EOL;

exit(count($failures) ? 1 : 0);