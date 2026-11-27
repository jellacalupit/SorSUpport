<?php

namespace App\Providers;

use App\Services\EmailNotificationService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(EmailNotificationService::class, fn () => new EmailNotificationService());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('production')) {
            $connection = \Illuminate\Support\Facades\DB::connection()->getConfig();
            if (in_array($connection['driver'], ['mysql', 'mariadb', 'pgsql', 'sqlsrv'], true)
                && (in_array(strtolower((string) $connection['username']), ['', 'root', 'postgres', 'sa'], true)
                    || blank($connection['password']))) {
                throw new \RuntimeException('Configure a dedicated database user and password for production.');
            }
        }

        // bcrypt accepts up to 72 bytes and rejects embedded NULs.
        \Illuminate\Validation\Rules\Password::defaults(fn () => \Illuminate\Validation\Rules\Password::min(8)
            ->rules(['regex:/\A[^\x00]{1,72}\z/']));

        // Brevo delivers email over its web API, which works where a host blocks SMTP ports.
        Mail::extend('brevo', fn () => (new BrevoTransportFactory)->create(
            new Dsn('brevo+api', 'default', (string) config('services.brevo.key'))
        ));
    }
}
