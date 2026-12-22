<?php

use App\Enums\Platform;
use App\Models\Influencer;
use App\Models\InfluencerAccount;
use App\Models\Post;
use App\Models\Topic;
use App\Models\User;
use App\Notifications\KeywordAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/** Routes anyone may call before signing in. */
const PUBLIC_V1_ROUTES = [
    'api.v1.app.config',
    'api.v1.auth.register',
    'api.v1.auth.login',
    'api.v1.auth.google',
    'api.v1.auth.apple',
    'api.v1.auth.forgot-password',
];

/**
 * @return list<Route>
 */
function v1Routes(): array
{
    return collect(Router::getRoutes()->getRoutes())
        ->filter(fn (Route $route) => str_starts_with($route->uri(), 'api/v1/') || $route->uri() === 'api/v1')
        ->values()
        ->all();
}

function v1Docs(): array
{
    return json_decode(file_get_contents(base_path('docs/api/v1.json')), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The documented schema with its $ref resolved.
 */
function docSchema(array $docs, array $schema): array
{
    if (isset($schema['$ref'])) {
        return docSchema($docs, $docs['components']['schemas'][Str::afterLast($schema['$ref'], '/')]);
    }

    return $schema;
}

/**
 * Check that every required key of an object schema is in the value, two levels down.
 *
 * @return list<string> the missing keys, as dotted paths
 */
function missingKeys(array $docs, array $schema, mixed $value, string $path = '', int $depth = 0): array
{
    $schema = docSchema($docs, $schema);

    if ($depth > 2 || ! is_array($value) || ($schema['type'] ?? null) !== 'object') {
        return [];
    }

    $missing = [];

    foreach ($schema['required'] ?? [] as $key) {
        if (! array_key_exists($key, $value)) {
            $missing[] = ltrim("{$path}.{$key}", '.');

            continue;
        }

        if (isset($schema['properties'][$key])) {
            $missing = [...$missing, ...missingKeys($docs, $schema['properties'][$key], $value[$key], "{$path}.{$key}", $depth + 1)];
        }
    }

    return $missing;
}

it('names, throttles and protects every v1 route', function () {
    $routes = v1Routes();

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        $name = $route->getName();
        $middleware = $route->gatherMiddleware();

        expect($name)->toStartWith('api.v1.', "{$route->uri()} has no api.v1 name");
        expect(collect($middleware)->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:')))->toBeTrue("{$name} is not throttled");

        if (! in_array($name, PUBLIC_V1_ROUTES, true)) {
            expect(in_array('auth:sanctum', $middleware, true))->toBeTrue("{$name} does not need a token");
            expect(collect($middleware)->contains(fn ($m) => is_string($m) && str_ends_with($m, ':mobile')))->toBeTrue("{$name} does not need the mobile ability");
        }
    }
});

it('answers 401 in the API error shape on every protected route without a token', function () {
    foreach (v1Routes() as $route) {
        if (in_array($route->getName(), PUBLIC_V1_ROUTES, true)) {
            continue;
        }

        // A value each parameter's pattern accepts, so the route matches and auth answers first.
        $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => isset($route->wheres[$m[1]]) && str_contains($route->wheres[$m[1]], 'a-f') ? (string) Str::uuid() : '1', $route->uri());
        $method = collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->first();

        $this->json($method, '/'.$uri)
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.', 'code' => 'unauthenticated']);
    }
});

it('documents every v1 route in docs/api/v1.json', function () {
    $documented = collect(v1Docs()['paths'])->flatMap(fn ($operations, $path) => collect($operations)->keys()
        ->filter(fn ($method) => in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true))
        ->map(fn ($method) => strtoupper($method).' '.$path));

    foreach (v1Routes() as $route) {
        $path = preg_replace('/\{(\w+)\??\}/', '{$1}', Str::after('/'.$route->uri(), '/api/v1'));

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            expect($documented->contains("{$method} {$path}"))->toBeTrue("{$method} {$path} is missing from docs/api/v1.json: run php artisan scramble:export --api=v1 --path=docs/api/v1.json");
        }
    }
});

it('returns the documented shape from every GET endpoint', function () {
    $user = actingAsMobile();
    $influencer = Influencer::factory()->create();
    $account = InfluencerAccount::factory()->for($influencer)->create(['platform' => Platform::YouTube]);
    $post = Post::factory()->for($account, 'account')->create();
    $user->follow($influencer);
    $topic = Topic::factory()->create();
    $collection = $user->collections()->create(['name' => 'Tech', 'is_public' => true, 'share_token' => 'share-token']);
    $collection->influencers()->attach($influencer);
    // Its link uses the same token as the collection's, so one {token} serves both.
    $feed = $user->smartFeeds()->create(['name' => 'Tech feed', 'share_token' => 'share-token', 'rules' => ['creators' => [$influencer->id]]]);
    $radar = $user->radars()->create(['type' => 'keyword', 'target' => 'Messi']);
    $user->notify(new KeywordAlertNotification($post, ['Messi'], ['keyword']));

    $params = [
        'influencer' => $influencer->slug,
        'post' => $post->id,
        'collection' => $collection->id,
        'feed' => $feed->id,
        'token' => 'share-token',
        'topic' => $topic->id,
        'radar' => $radar->id,
        'notification' => $user->notifications()->value('id'),
        'session' => $user->tokens()->value('id'),
    ];
    $profile = User::factory()->create(['username' => 'sara', 'is_public' => true]);
    $slugs = ['topic' => $topic->slug, 'user' => $profile->username];
    $query = [
        'api.v1.feed.new-count' => '?since='.urlencode(now()->subDay()->toIso8601ZuluString()),
        'api.v1.calendar.posts' => '?date='.$post->published_at->toDateString(),
        'api.v1.compare' => "?influencers[]={$influencer->id}",
        'api.v1.compare.takeaway' => "?influencers[]={$influencer->id}",
    ];

    $docs = v1Docs();
    $checked = 0;

    foreach (v1Routes() as $route) {
        if (! in_array('GET', $route->methods(), true)) {
            continue;
        }

        // Community routes address a topic by slug ({topic:slug}), profiles a user by username.
        $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => in_array($route->bindingFieldFor($m[1]), ['slug', 'username'], true) ? $slugs[$m[1]] : $params[$m[1]], $route->uri());
        $path = preg_replace('/\{(\w+)\??\}/', '{$1}', Str::after('/'.$route->uri(), '/api/v1'));
        $schema = $docs['paths'][$path]['get']['responses']['200']['content']['application/json']['schema'] ?? null;

        $response = $this->getJson('/'.$uri.($query[$route->getName()] ?? ''));

        expect($response->status())->toBe(200, "GET {$path} answered {$response->status()}: ".Str::limit($response->content(), 300));
        expect($schema)->not->toBeNull("GET {$path} has no documented 200 response");
        expect(missingKeys($docs, $schema, $response->json()))->toBe([], "GET {$path} misses documented keys");

        $checked++;
    }

    expect($checked)->toBeGreaterThan(30);
});
