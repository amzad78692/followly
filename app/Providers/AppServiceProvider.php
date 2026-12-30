<?php

namespace App\Providers;

use Amzad\FilamentTranslatableGroup\TranslatableGroup;
use App\Http\Middleware\EnsureNotSuspended;
use App\Http\Middleware\RecordActivity;
use App\Models\User;
use App\Platforms\PlatformManager;
use App\Policies\ActivityPolicy;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Dedoc\Scramble\Scramble;
use Filament\Actions\Imports\Models\Import;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\BaseFilter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use SocialiteProviders\Apple\Provider as AppleProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PlatformManager::class);

        // Override Cache::rememberForever to handle missing cache table during migrations
        $this->app->booting(function () {
            if (! Schema::hasTable('cache')) {
                // Temporarily use array cache during migrations
                config(['cache.default' => 'array']);
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Activity::class, ActivityPolicy::class);

        Event::listen(fn (SocialiteWasCalled $event) => $event->extendSocialite('apple', AppleProvider::class));

        // Here rather than bootstrap/app.php; runs after the session has started.
        $this->app['router']->pushMiddlewareToGroup('web', RecordActivity::class);
        $this->app['router']->pushMiddlewareToGroup('web', EnsureNotSuspended::class);

        // A suspended account's tokens stop working at once, even one made after suspension.
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid) => $isValid && ! ($token->tokenable instanceof User && $token->tokenable->isSuspended())
        );

        // Imports are started by Admins, not Users.
        Import::polymorphicUserRelationship();

        Column::configureUsing(function (Column $column): void {
            $column->translateLabel();
        });

        Field::configureUsing(function (Field $field): void {
            $field->translateLabel();
        });

        BaseFilter::configureUsing(function (BaseFilter $filter): void {
            $filter->translateLabel();
        });

        Tab::configureUsing(function (Tab $filter): void {
            $filter->translateLabel();
        });

        Blade::directive('setting', function ($expression) {
            return "<?php echo setting({$expression}); ?>";
        });

        LanguageSwitch::configureUsing(function (LanguageSwitch $switch) {
            $switch
                ->locales(config('app.supported_locales'))
                ->displayLocale(config('app.locale'))
                ->flags([
                    'ar' => 'https://img.icons8.com/color/48/kuwait.png',
                    'en' => 'https://www.svgrepo.com/show/405648/flag-for-flag-us-outlying-islands.svg',
                ]);
        });

        TranslatableGroup::configureUsing(function (TranslatableGroup $component) {
            $component
                ->localesLabels(config('app.locale_labels'))
                ->locales(config('app.supported_locales'))
                ->addDirectionByLocale();
        });

        Gate::define('viewApiDocs', function ($user = null) {
            return auth('admin')->check();
        });

        // The phone app's API as its own document: /docs/api/v1 (admins only, like /docs/api).
        // Exported for the app team with `php artisan scramble:export --api=v1 --path=docs/api/v1.json`.
        Scramble::registerApi('v1', [
            'api_path' => 'api/v1',
            'info' => [
                'version' => config('mobile.api_version'),
                'description' => file_get_contents(resource_path('docs/api-v1.md')),
            ],
        ])
            ->expose(ui: 'docs/api/v1', document: 'docs/api/v1.json');

        // Named so each route counts separately: a watch polling must not use up its login attempts.
        RateLimiter::for('watch-pair-start', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('watch-pair-poll', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('device-login', fn (Request $request) => Limit::perMinute(5)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('watch-api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));

        // Phone app (/api/v1): sign-in attempts per email and IP, everything else per user.
        RateLimiter::for('mobile-auth', fn (Request $request) => Limit::perMinute(config('mobile.rate_limits.auth'))->by(Str::lower((string) $request->input('email')).'|'.$request->ip()));
        RateLimiter::for('mobile-api', fn (Request $request) => Limit::perMinute(config('mobile.rate_limits.api'))->by($request->user()?->id ?: $request->ip()));
        // Reports of profiles and collections: enough for real use, too few to flood the review queue.
        RateLimiter::for('mobile-report', fn (Request $request) => [
            Limit::perMinute(5)->by('minute:'.($request->user()?->id ?: $request->ip())),
            Limit::perDay(30)->by('day:'.($request->user()?->id ?: $request->ip())),
        ]);
    }
}
