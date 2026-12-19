<?php

use App\Enums\Platform;
use App\Models\Admin;
use App\Models\User;
use App\Platforms\Data\AccountData;
use App\Platforms\PlatformManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Fakes\FakeDriver;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

// The phone API must not load relations one row at a time: a lazy load in a list fails the test.
pest()->beforeEach(fn () => Model::preventLazyLoading())
    ->afterEach(fn () => Model::preventLazyLoading(false))
    ->in('Feature/Api');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/*
|--------------------------------------------------------------------------
| Platform fakes
|--------------------------------------------------------------------------
*/

function profile(Platform $platform, string $handle, array $attributes = []): AccountData
{
    return new AccountData(...[
        'platform' => $platform,
        'externalId' => "{$platform->value}-{$handle}",
        'handle' => $handle,
        'name' => ucfirst($handle),
        'followers' => 1000,
        ...$attributes,
    ]);
}

/**
 * Swap every driver for a fake answering with the given profiles.
 *
 * @return array<string, FakeDriver>
 */
function fakePlatforms(AccountData ...$profiles): array
{
    $manager = app(PlatformManager::class);

    return collect(Platform::cases())->mapWithKeys(function (Platform $platform) use ($manager, $profiles) {
        $driver = FakeDriver::with($platform, ...array_filter($profiles, fn (AccountData $p) => $p->platform === $platform));
        $manager->extend($platform, $driver);

        return [$platform->value => $driver];
    })->all();
}

/*
|--------------------------------------------------------------------------
| Admin panel
|--------------------------------------------------------------------------
*/

/**
 * Mirrors scripts/migrate.sh: Shield generates the permissions and super_admin gets all of them
 * (super_admin is a plain role here, not a gate bypass).
 */
function superAdmin(array $attributes = []): Admin
{
    test()->artisan('shield:generate', ['--all' => true, '--option' => 'permissions', '--panel' => 'admin'])
        ->assertSuccessful();

    $role = Role::findOrCreate('super_admin', 'admin');
    $role->syncPermissions(Permission::where('guard_name', 'admin')->get());

    $admin = Admin::factory()->create($attributes);
    $admin->assignRole($role);

    return $admin;
}

/*
|--------------------------------------------------------------------------
| Phone app API (/api/v1)
|--------------------------------------------------------------------------
*/

/**
 * Send the following requests with a phone app token (`mobile` ability) for the user.
 */
function actingAsMobile(?User $user = null): User
{
    $user ??= User::factory()->create();

    test()->withToken($user->createToken('Pixel 9', ['mobile'])->plainTextToken);

    // The guard keeps the user of the last request; forget it so a second call switches users.
    app('auth')->forgetGuards();

    return $user;
}

/**
 * Every id of a cursor-paginated /api/v1 list, following next_cursor page by page.
 */
function allPages($test, string $uri, int $perPage = 2): array
{
    $ids = [];
    $cursor = null;

    do {
        $separator = str_contains($uri, '?') ? '&' : '?';
        $page = $test->getJson($uri.$separator.'per_page='.$perPage.($cursor ? '&cursor='.urlencode($cursor) : ''))->assertOk()->json();
        $ids = [...$ids, ...array_column($page['data'], 'id')];
        $cursor = $page['meta']['next_cursor'];
    } while ($cursor);

    return $ids;
}

/**
 * @return array{0: string, 1: string} private and public key in PEM form
 */
function makeKey(array $options): array
{
    // PHP on Windows may have no openssl.cnf, and key generation needs one.
    $config = tempnam(sys_get_temp_dir(), 'ssl');
    file_put_contents($config, "[req]\ndefault_bits=2048\ndistinguished_name=dn\n[dn]\n");
    $options['config'] = $config;

    $key = openssl_pkey_new($options);
    openssl_pkey_export($key, $pem, null, $options);

    return [$pem, openssl_pkey_get_details($key)['key']];
}

function makeRsaKey(): string
{
    return makeKey(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA])[0];
}

function useFcm(): void
{
    $pem = makeRsaKey();

    $path = tempnam(sys_get_temp_dir(), 'fcm');
    file_put_contents($path, json_encode([
        'project_id' => 'followly',
        'client_email' => 'push@followly.iam.gserviceaccount.com',
        'private_key' => $pem,
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]));

    config(['services.push.fcm_credentials' => $path]);
}

function fakeFcm(int $status = 200): void
{
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'google-token']),
        'fcm.googleapis.com/*' => Http::response([], $status),
    ]);
}
