<?php

namespace App\Providers;

use App\Models\User;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Identity\GoogleIdTokenVerifier;
use App\Modules\Identity\GoogleTokenVerifier;
use App\Modules\Identity\Verification\AgeVerificationProvider;
use App\Modules\Identity\Verification\DisabledAgeVerificationProvider;
use App\Modules\Messaging\Audio\AudioValidator;
use App\Modules\Messaging\Audio\FfmpegAudioValidator;
use App\Modules\Notifications\FirebasePushProvider;
use App\Modules\Notifications\PushProvider;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(GoogleTokenVerifier::class, GoogleIdTokenVerifier::class);
        $this->app->bind(AgeVerificationProvider::class, DisabledAgeVerificationProvider::class);
        $this->app->bind(AudioValidator::class, FfmpegAudioValidator::class);
        $this->app->bind(PushProvider::class, FirebasePushProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->isProduction() && parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https') {
            URL::forceHttps();
        }

        Event::listen(Login::class, function (Login $event): void {
            if ($event->guard === 'admin') {
                session()->put('admin.fingerprint', $event->user->sessionFingerprint());
            }
        });
        Gate::define('use-account', EligibilityPolicy::canUseAccount(...));
        Gate::define('use-safety', fn (User $user): bool => $user->isActive());
        Gate::define('access-adult-features', fn (User $user): bool => $user->canAccessAdultFeatures());

        RateLimiter::for('google-sign-in', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('account', fn (Request $request): Limit => Limit::perMinute(120)->by($request->user()?->id ?? $request->ip()));
        RateLimiter::for('age-declaration', fn (Request $request): Limit => Limit::perMinute(5)->by($request->user()->id));
        RateLimiter::for('connection-request', fn (Request $request): Limit => Limit::perMinute(10)->by($request->user()->id));
        RateLimiter::for('user-report', fn (Request $request): Limit => Limit::perMinute(10)->by($request->user()->id));
        RateLimiter::for('feed-write', fn (Request $request): Limit => Limit::perMinute(30)->by($request->user()->id));
        RateLimiter::for('room-write', fn (Request $request): Limit => Limit::perMinute(20)->by($request->user()->id));
        RateLimiter::for('room-channel', fn (Request $request): Limit => Limit::perMinute(30)->by($request->user()->id));
        RateLimiter::for('messaging-write', fn (Request $request): Limit => Limit::perMinute(40)->by($request->user()->id));
        RateLimiter::for('voice-upload', fn (Request $request): Limit => Limit::perMinute(8)->by($request->user()->id));
        RateLimiter::for('device-write', fn (Request $request): Limit => Limit::perMinute(15)->by($request->user()->id));
        RateLimiter::for('messaging-typing', fn (Request $request): Limit => Limit::perMinute(30)->by($request->user()->id));
        RateLimiter::for('messaging-channel', fn (Request $request): Limit => Limit::perMinute(30)->by($request->user()->id));
        RateLimiter::for('dating-discovery', fn (Request $request): array => [
            Limit::perMinute(30)->by('account:'.$request->user()->id),
            Limit::perMinute(90)->by('ip:'.$request->ip()),
        ]);
        RateLimiter::for('dating-photo', fn (Request $request): array => [
            Limit::perMinute(90)->by('account:'.$request->user()->id),
            Limit::perMinute(240)->by('ip:'.$request->ip()),
        ]);
        RateLimiter::for('dating-matching', fn (Request $request): array => [
            Limit::perMinute(20)->by('account:'.$request->user()->id),
            Limit::perMinute(60)->by('ip:'.$request->ip()),
        ]);
    }
}
