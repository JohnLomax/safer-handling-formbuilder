<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Coolify / Traefik / Caddy terminate TLS and forward X-Forwarded-* headers
        $middleware->trustProxies(at: '*');
        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureUserIsAdmin::class,
            'log.enquiry.api' => \App\Http\Middleware\LogEnquiryApiRequests::class,
        ]);

        $middleware->appendToGroup('web', \App\Http\Middleware\LogInternalUserActivity::class);
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Reminder to accept quote / add venue details 24 hours before preferred date.
        $schedule->command('booking:send-venue-reminders')->hourly()->withoutOverlapping();

        // Daily Quote Sent reminder: please don't forget to confirm your booking (preferred date within 30 days).
        $schedule->command('quote:send-reminders')
            ->dailyAt('09:00')
            ->timezone('Europe/London')
            ->withoutOverlapping();

        // Auto-reply (email.html) for office inbox messages with no human reply after N hours.
        $schedule->command('email:send-office-auto-replies')->everyFifteenMinutes()->withoutOverlapping();

        // Invoice-sent progression is driven by emailing the customer (Brevo) or the Xero webhook —
        // not by polling Xero invoice status every few minutes.
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
