<?php

declare(strict_types=1);

namespace Tests\Feature\Shared;

use App\Providers\ModuleServiceProvider;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * With `php artisan route:cache` the framework loads the whole table itself;
 * the modules must not register theirs a second time on every request.
 */
class CachedRoutesTest extends TestCase
{
    public function test_modules_register_their_routes_when_nothing_is_cached(): void
    {
        $this->assertGreaterThan(0, $this->routesAddedByBooting(cached: false));
    }

    public function test_modules_leave_a_cached_route_table_alone(): void
    {
        $this->assertSame(0, $this->routesAddedByBooting(cached: true));
    }

    private function routesAddedByBooting(bool $cached): int
    {
        $this->app->instance('routes.cached', $cached);
        Route::swap(new Router($this->app['events'], $this->app));

        (new ModuleServiceProvider($this->app))->boot();

        return count(Route::getRoutes()->getRoutes());
    }
}
