<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Log;
use Monolog\Logger;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Set memory limit from environment
        $memoryLimit = env('MEMORY_LIMIT', '1024M');
        ini_set('memory_limit', $memoryLimit);
        
        // Optimize logging to prevent memory issues
        if (app()->environment('local')) {
            // In local environment, limit log level to prevent excessive logging
            config(['logging.channels.single.level' => 'error']);
            config(['logging.channels.daily.level' => 'error']);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fix for MySQL key length issue
        Schema::defaultStringLength(191);
        
        // Additional memory optimization
        if (function_exists('gc_enable')) {
            gc_enable();
        }
        
        // Set garbage collection threshold
        if (function_exists('gc_threshold')) {
            gc_threshold(1000);
        }

        // Webhook rate limit: the local receiver catches up in bursts after downtime
        RateLimiter::for('webhook', function (Request $request) {
            return in_array($request->ip(), ['127.0.0.1', '::1'], true)
                ? Limit::perMinute(1200)->by('webhook:local')
                : Limit::perMinute(120)->by('webhook:' . $request->ip());
        });

        // Login: one shared password, so limit per IP and globally (distributed guessing).
        // Failed attempts are also logged to storage/logs/auth.log for the fail2ban jail.
        RateLimiter::for('login', function (Request $request) {
            return [
                Limit::perMinute(5)->by('login:ip:' . $request->ip()),
                Limit::perHour(30)->by('login:ip-hour:' . $request->ip()),
                Limit::perMinute(20)->by('login:global'),
            ];
        });

        // Avatar proxy is public (<img> cannot send the token); a chat list loads many at once
        RateLimiter::for('avatar', function (Request $request) {
            return Limit::perMinute(300)->by('avatar:' . $request->ip());
        });
    }
}
