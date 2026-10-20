<?php

namespace App\Providers;

use App\Contracts\DigitalCertificateStorage;
use App\Contracts\ObjectStorage;
use App\Services\PromotionService;
use App\Services\Storage\LocalDigitalCertificateStorage;
use App\Services\Storage\LocalObjectStorage;
use App\Services\Storage\RailwayDigitalCertificateStorage;
use App\Services\Storage\RailwayObjectStorage;
use App\Tenancy\TenantContext;
use App\Mail\Transports\GmailApiTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Contracts\PromotionSchedule::class, \App\Services\Promotions\ConfiguredPromotionSchedule::class);
        $this->app->bind(\App\Contracts\CompanyCatalogStore::class, \App\Repositories\EloquentCompanyCatalogStore::class);
        $this->app->singleton(TenantContext::class);
        $this->app->scoped(PromotionService::class);
        $this->app->singleton(ObjectStorage::class, fn() => match (config('object_storage.driver')) {
            'railway' => new RailwayObjectStorage,
            'local' => new LocalObjectStorage,
            default => throw new RuntimeException('OBJECT_STORAGE_DRIVER debe ser railway o local.'),
        });
        $this->app->singleton(DigitalCertificateStorage::class, fn() => match (config('object_storage.driver')) {
            'railway' => new RailwayDigitalCertificateStorage,
            'local' => new LocalDigitalCertificateStorage,
            default => throw new RuntimeException('OBJECT_STORAGE_DRIVER debe ser railway o local.'),
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Mail::extend('gmail_api', function (array $config = []) {
            return new GmailApiTransport();
        });
        $postgresSslMode = (string) config('database.connections.pgsql.sslmode');
        $databaseUrl = config('database.connections.pgsql.url');
        if (is_string($databaseUrl) && $databaseUrl !== '') {
            $databaseQuery = [];
            parse_str((string) parse_url($databaseUrl, PHP_URL_QUERY), $databaseQuery);
            $postgresSslMode = (string) ($databaseQuery['sslmode'] ?? $postgresSslMode);
        }

        if (
            $this->app->isProduction()
            && config('database.default') === 'pgsql'
            && strtolower($postgresSslMode) !== 'verify-full'
        ) {
            throw new RuntimeException('La conexión PostgreSQL de producción debe usar DB_SSLMODE=verify-full.');
        }

        if (
            $this->app->isProduction()
            && (parse_url((string) config('app.url'), PHP_URL_SCHEME) !== 'https'
                || parse_url((string) config('app.frontend_url'), PHP_URL_SCHEME) !== 'https')
        ) {
            throw new RuntimeException('APP_URL y FRONTEND_URL deben usar HTTPS en produccion.');
        }

        if ($this->app->isProduction() && config('mail.default') === 'smtp') {
            $smtp = (array) config('mail.mailers.smtp', []);
            if (
                ! in_array($smtp['scheme'] ?? null, ['smtp', 'smtps'], true)
                || ! ($smtp['require_tls'] ?? false)
            ) {
                throw new RuntimeException('SMTP de produccion debe usar MAIL_SCHEME=smtp o smtps y MAIL_REQUIRE_TLS=true.');
            }
        }

        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (! in_array($event->command, ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe'], true)) {
                return;
            }

            $connection = $event->input->getParameterOption('--database') ?: config('database.default');
            if (
                config("database.connections.{$connection}.driver") !== 'sqlite'
                || config("database.connections.{$connection}.database") !== ':memory:'
            ) {
                throw new RuntimeException('Comando destructivo bloqueado: solo se permite sobre SQLite en memoria.');
            }
        });

        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string {
            $baseUrl = rtrim((string) config('app.frontend_url'), '/');

            return $baseUrl . '/reset-password?token=' . urlencode($token)
                . '&email=' . urlencode((string) $notifiable->getEmailForPasswordReset());
        });

        Model::creating(function ($model): void {
            if (! $model->getKey()) {
                $model->{$model->getKeyName()} = (string) Str::uuid();
            }
        });

        RateLimiter::for('login', function (Request $request): array {
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute(20)->by('login-ip:' . $request->ip()),
                Limit::perMinute(5)->by('login-account:' . $email . '|' . $request->ip()),
            ];
        });

        RateLimiter::for('refresh', fn(Request $request): Limit => Limit::perMinute(10)
            ->by('refresh:' . $request->ip()));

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
