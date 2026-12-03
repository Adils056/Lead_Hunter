<?php

namespace App\Providers;

use App\Auth\TenantAwareUserProvider;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Pagination\Paginator;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Console\Input\InputOption;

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
        // The UI is Bootstrap 5; Laravel's default Tailwind pagination renders giant unstyled arrow SVGs.
        Paginator::useBootstrapFive();

        // ---- SaaS tenancy: which business a login, command or queued job works for ----
        Auth::provider('tenant-eloquent', fn ($app, array $config) => new TenantAwareUserProvider($app['hash'], $config['model']));

        // every artisan command takes --tenant=ID (the scheduler runs tenant work once per active tenant)
        ConsoleApplication::starting(function ($artisan) {
            if (!$artisan->getDefinition()->hasOption('tenant')) {
                $artisan->getDefinition()->addOption(new InputOption('tenant', null, InputOption::VALUE_REQUIRED, 'Tenant (business) id to run for'));
            }
        });
        Event::listen(CommandStarting::class, function (CommandStarting $e) {
            $id = $e->input->getParameterOption('--tenant', null, true);
            if ($id !== null && $id !== false && (int) $id > 0) {
                app(TenantContext::class)->set((int) $id);
            }
        });

        // older migrations read and write through the models before tenant_id exists: no tenant filter while migrating
        Event::listen(MigrationsStarted::class, fn () => app(TenantContext::class)->suspend(true));
        Event::listen(MigrationsEnded::class, fn () => app(TenantContext::class)->suspend(false));

        // a queued job runs for the tenant that dispatched it
        Queue::createPayloadUsing(fn () => ['tenant_id' => app(TenantContext::class)->id()]);
        Event::listen(JobProcessing::class, fn (JobProcessing $e) => app(TenantContext::class)->set($e->job->payload()['tenant_id'] ?? null));
        Event::listen(JobProcessed::class, fn () => app(TenantContext::class)->set(null));
    }
}
