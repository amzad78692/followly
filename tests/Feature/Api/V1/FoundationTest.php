<?php

use App\Http\Api\Pagination;
use App\Http\Middleware\MobileClient;
use App\Http\Resources\V1\PostResource;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * Routes that exist only in these tests, with the same middleware as routes/api_v1.php.
 */
function testRoutes(): void
{
    Route::middleware(['api', MobileClient::class])->prefix('api/v1/_test')->group(function () {
        Route::get('posts', fn (Request $request) => Pagination::response(
            Pagination::paginate(Post::query()->orderByDesc('published_at')->orderByDesc('id'), $request),
            PostResource::class,
        ));
        Route::get('post/{post}', fn (Post $post) => new PostResource($post));
        Route::post('validate', fn (Request $request) => $request->validate(['email' => ['required', 'email']]));
        Route::get('boom', fn () => throw new RuntimeException('secret detail'));
        Route::get('locale', fn () => ['locale' => app()->getLocale()]);
    });
}

describe('authentication', function () {
    it('refuses requests without a token in the API error shape', function () {
        $this->get('/api/v1/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.', 'code' => 'unauthenticated']);
    });

    it('refuses an invalid token', function () {
        $this->withToken('1|nope')->getJson('/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    });

    it('refuses a watch token', function () {
        $user = User::factory()->create();
        $this->withToken($user->createToken('Watch', ['watch'])->plainTextToken);

        $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('code', 'forbidden');
    });

    it('keeps mobile tokens off the watch API', function () {
        actingAsMobile();

        $this->getJson('/api/watch/home')->assertForbidden();
    });

    it('returns the signed-in user with a mobile token', function () {
        $user = actingAsMobile(User::factory()->create(['name' => 'Sara Ali', 'email' => 'sara@example.com']));

        $this->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.name', 'Sara Ali')
            ->assertJsonPath('data.email', 'sara@example.com')
            ->assertJsonPath('data.email_verified', true)
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');
    });
});

describe('errors', function () {
    beforeEach(fn () => testRoutes());

    it('returns validation errors with a code and the field errors', function () {
        $this->post('/api/v1/_test/validate', ['email' => 'nope'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['message', 'code', 'errors' => ['email']]);
    });

    it('returns 404 for a missing model without naming the model', function () {
        $this->get('/api/v1/_test/post/999')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Not found.', 'code' => 'not_found']);
    });

    it('returns 404 for an unknown route', function () {
        $this->get('/api/v1/nothing-here')->assertNotFound()->assertJsonPath('code', 'not_found');
    });

    it('hides server error details when debug is off', function () {
        config(['app.debug' => false]);

        $this->get('/api/v1/_test/boom')
            ->assertStatus(500)
            ->assertJsonPath('code', 'server_error')
            ->assertJsonMissing(['message' => 'secret detail']);
    });

    it('logs server errors with the app version and platform', function () {
        $logged = [];
        Log::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event;
        });

        $this->withHeaders(['X-App-Version' => '1.0.0', 'X-App-Platform' => 'ios'])->get('/api/v1/_test/boom')->assertStatus(500);

        $error = collect($logged)->firstWhere('level', 'error');
        expect($error)->not->toBeNull()
            ->and($error->message)->toContain('secret detail')
            ->and(Log::sharedContext())->toMatchArray(['app_version' => '1.0.0', 'app_platform' => 'ios']);
    });

    it('returns 429 with Retry-After once the limit is used up', function () {
        config(['mobile.rate_limits.api' => 2]);

        $this->get('/api/v1/app/config')->assertOk();
        $this->get('/api/v1/app/config')->assertOk();
        $this->get('/api/v1/app/config')
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'too_many_requests')
            ->assertHeader('Retry-After');
    });

    it('leaves the watch API error format as it was', function () {
        $this->withToken('nope')->get('/api/watch/home')->assertUnauthorized()->assertJsonMissingPath('code');
    });
});

describe('locale', function () {
    beforeEach(fn () => testRoutes());

    it('uses a supported Accept-Language', function () {
        $this->get('/api/v1/_test/locale', ['Accept-Language' => 'ar-KW,ar;q=0.9'])->assertJsonPath('locale', 'ar');
    });

    it('falls back to the default for an unsupported language', function () {
        $this->get('/api/v1/_test/locale', ['Accept-Language' => 'fr'])->assertJsonPath('locale', 'en');
    });
});

describe('pagination', function () {
    beforeEach(fn () => testRoutes());

    it('pages with a cursor without repeating or skipping posts', function () {
        Post::factory()->count(5)->create(['published_at' => now()]);

        $first = $this->get('/api/v1/_test/posts?per_page=3')->assertOk()->json();
        $second = $this->get('/api/v1/_test/posts?per_page=3&cursor='.$first['meta']['next_cursor'])->assertOk()->json();

        expect($first['data'])->toHaveCount(3)
            ->and($first['meta'])->toMatchArray(['has_more' => true, 'per_page' => 3])
            ->and($second['data'])->toHaveCount(2)
            ->and($second['meta'])->toMatchArray(['next_cursor' => null, 'has_more' => false])
            ->and(collect([...$first['data'], ...$second['data']])->pluck('id')->unique())->toHaveCount(5);
    });

    it('keeps per_page within the configured bounds', function () {
        Post::factory()->count(3)->create();
        config(['mobile.per_page.max' => 2]);

        $this->get('/api/v1/_test/posts?per_page=500')->assertJsonPath('meta.per_page', 2);
        $this->get('/api/v1/_test/posts?per_page=0')->assertJsonPath('meta.per_page', 1);
    });

    it('starts from the first page on a broken cursor', function () {
        Post::factory()->count(2)->create();

        $this->get('/api/v1/_test/posts?cursor=garbage')->assertOk()->assertJsonCount(2, 'data');
    });
});

describe('resources', function () {
    beforeEach(fn () => testRoutes());

    it('formats a post with UTC dates, integer metrics and the creator', function () {
        $post = Post::factory()->create([
            'published_at' => '2026-12-01 10:00:00',
            'metrics' => ['views' => '1200', 'likes' => 30],
        ]);

        $this->get('/api/v1/_test/post/'.$post->id)
            ->assertOk()
            ->assertJsonPath('data.id', $post->id)
            ->assertJsonPath('data.platform', $post->platform->value)
            ->assertJsonPath('data.published_at', '2026-12-01T10:00:00Z')
            ->assertJsonPath('data.metrics.views', 1200)
            ->assertJsonMissingPath('data.influencer');
    });
});
