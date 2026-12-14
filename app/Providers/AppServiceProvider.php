<?php

namespace App\Providers;

use App\Models\Navigation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        // Force HTTPS in production or when FORCE_HTTPS is true
        if (config('app.env') === 'production' || 
            env('FORCE_HTTPS', false) || 
            request()->isSecure()) {
            URL::forceScheme('https');
        }

        View::composer('*', function ($view) {
            $user = auth()->user();

            if ($user === null) {
                return;
            }

            $request = request();
            $cacheKey = 'shared_navigation_data';

            if ($request->attributes->has($cacheKey)) {
                $data = $request->attributes->get($cacheKey);
            } else {
                $allowedNavigations = Navigation::whereHas('userNavigations', function ($q) use ($user) {
                    $q->where('account_level_id', $user->accountLevel->id)
                        ->where('permission', '>', 0);
                })->with([
                            'userNavigations' => function ($q) use ($user) {
                                $q->where('account_level_id', $user->accountLevel->id)
                                    ->where('permission', '>', 0);
                            }
                        ])->get();

                // Include dropdown parents for any permitted child so menus render correctly
                // even if the parent itself doesn't have a permission row.
                $parentIds = $allowedNavigations
                    ->pluck('parent_id')
                    ->filter(fn ($v) => !empty($v) && (int) $v > 0)
                    ->map(fn ($v) => (int) $v)
                    ->unique()
                    ->values();

                $parentNavigations = $parentIds->isEmpty()
                    ? collect()
                    : Navigation::whereIn('id', $parentIds)->get();

                $navigations = $parentNavigations
                    ->merge($allowedNavigations)
                    ->unique('id')
                    ->sortBy('id')
                    ->values();

                $currentLink = $request->segment(1);
                $userPermission = $navigations
                    ->where('link', $currentLink)
                    ->first()
                    ?->userNavigations
                    ->first()
                        ?->permission ?? 0;

                $data = [
                    'navigations' => $navigations,
                    'userPermission' => $userPermission,
                ];

                $request->attributes->set($cacheKey, $data);
            }

            $view->with('navigations', $data['navigations'])
                ->with('userPermission', $data['userPermission']);
        });
    }

    private function configureRateLimiting(): void
    {
        // Two limits in one limiter need different keys or they share a counter.
        RateLimiter::for('api-login', function (Request $request) {
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower($email) : '';

            return [
                Limit::perMinute(5)->by("e:{$email}|{$request->ip()}"),
                Limit::perMinute(30)->by("ip:{$request->ip()}"),
                // Proxies are trusted blindly, so the IP can be forged. This one cannot.
                Limit::perMinute(10)->by("a:{$email}"),
            ];
        });

        RateLimiter::for('otp-send', fn (Request $request) => [
            Limit::perMinute(3)->by("m:{$request->user()->id}"),
            Limit::perHour(10)->by("h:{$request->user()->id}"),
        ]);

        RateLimiter::for('otp-verify', fn (Request $request) => Limit::perMinute(10)->by($request->user()->id));
        RateLimiter::for('api-logout', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        RateLimiter::for('queue-status', fn (Request $request) => Limit::perMinute(120)->by($request->user()->id));
    }
}
