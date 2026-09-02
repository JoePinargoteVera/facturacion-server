<?php

namespace App\Providers;

use App\Tenancy\TenantContext;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $testRecipient = config('mail.test_recipient');
        if (! $this->app->environment('production')
            && is_string($testRecipient)
            && filter_var($testRecipient, FILTER_VALIDATE_EMAIL)
        ) {
            Mail::alwaysTo($testRecipient);
        }

        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            $baseUrl = rtrim((string) config('app.frontend_url'), '/');

            return $baseUrl.'/reset-password?token='.urlencode($token)
                .'&email='.urlencode((string) $notifiable->getEmailForPasswordReset());
        });

        Model::creating(function ($model): void {
            if (! $model->getKey()) {
                $model->{$model->getKeyName()} = (string) Str::uuid();
            }
        });

        RateLimiter::for('login', function (Request $request): array {
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute(20)->by('login-ip:'.$request->ip()),
                Limit::perMinute(5)->by('login-account:'.$email.'|'.$request->ip()),
            ];
        });

        RateLimiter::for('refresh', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('refresh:'.$request->ip()));

        $slowQueryThreshold = (int) config('operations.slow_query_ms', 750);
        if ($slowQueryThreshold > 0) {
            DB::whenQueryingForLongerThan($slowQueryThreshold, function (Connection $connection, QueryExecuted $event): void {
                Log::warning('database.slow_query', [
                    'connection' => $connection->getName(),
                    'duration_ms' => round($event->time, 2),
                    'sql' => $event->sql,
                ]);
            });
        }
    }
}
