<?php

namespace App\Providers;

use App\Models\Setting;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        \Illuminate\Pagination\Paginator::useBootstrapFour();

        \Illuminate\Support\Facades\Gate::policy(\App\Modules\Counseling\Models\CounselingCase::class, \App\Modules\Counseling\Policies\CounselingCasePolicy::class);

        \Illuminate\Support\Facades\Gate::policy(\App\Modules\Gamification\Models\PointTransaction::class, \App\Modules\Gamification\Policies\PointsPolicy::class);

        \Illuminate\Support\Facades\Event::listen(\App\Modules\SpecialPrograms\Events\ProgramAttemptCompleted::class, \App\Modules\SpecialPrograms\Listeners\AwardProgramPoints::class);

        $this->loadMigrationsFrom(app_path('Modules/ReportsCenter/Database/Migrations'));
        \Illuminate\Support\Facades\Event::listen(
            \Illuminate\Auth\Events\Login::class,
            \App\Modules\ReportsCenter\Listeners\RecordLogin::class,
        );

        RateLimiter::for('auth-login', fn (Request $request) => [
            Limit::perMinute(5)->by($request->ip()),
        ]);

        // Share platform brand settings with all Blade views.
        // school_id = null reads the platform-level (super-admin) brand row.
        // Falls back to hardcoded defaults so the app works before migration runs.
        $this->shareGlobalBrand();
    }

    private function shareGlobalBrand(): void
    {
        // Skip DB hit during artisan commands that don't render views
        if ($this->app->runningInConsole()) {
            view()->share([
                'brand_name_ar'         => 'منصة الأول',
                'brand_name_en'         => 'Alawal',
                'brand_logo'            => '',
                'brand_favicon'         => '',
                'brand_primary_color'   => '#C9A227',
                'brand_secondary_color' => '#14233A',
                'brand_font'            => 'Cairo',
            ]);
            return;
        }

        try {
            $brand = Cache::remember('platform_brand', 3600, function () {
                return [
                    'brand_name_ar'         => Setting::get('brand_name_ar', 'منصة الأول', null),
                    'brand_name_en'         => Setting::get('brand_name_en', 'Alawal',  null),
                    'brand_logo'            => Setting::get('brand_logo',    '',                 null),
                    'brand_favicon'         => Setting::get('brand_favicon', '',                 null),
                    'brand_primary_color'   => Setting::get('brand_primary_color',   '#C9A227',  null),
                    'brand_secondary_color' => Setting::get('brand_secondary_color', '#14233A',  null),
                    'brand_font'            => Setting::get('brand_font',             'Cairo',   null),
                ];
            });
        } catch (\Exception $e) {
            // DB not yet migrated (fresh install) — use hardcoded defaults
            $brand = [
                'brand_name_ar'         => 'منصة الأول',
                'brand_name_en'         => 'Alawal',
                'brand_logo'            => '',
                'brand_favicon'         => '',
                'brand_primary_color'   => '#C9A227',
                'brand_secondary_color' => '#14233A',
                'brand_font'            => 'Cairo',
            ];
        }

        view()->share($brand);

        // Views print the brand via @lang('auth.app_name'); point it at the settings row
        // so each deployment shows its own name.
        // load() first: addLines() on an unloaded group would mark it loaded with only this key.
        foreach (['ar' => $brand['brand_name_ar'], 'en' => $brand['brand_name_en']] as $locale => $name) {
            app('translator')->load('*', 'auth', $locale);
            // e(): @lang echoes unescaped and this value is editable from the settings page.
            app('translator')->addLines(['auth.app_name' => e($name)], $locale);
        }
    }
}
