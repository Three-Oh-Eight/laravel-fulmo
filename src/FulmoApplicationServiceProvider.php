<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo;

use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use ReflectionMethod;

/**
 * The base of the app's own App\Providers\FulmoServiceProvider (published
 * with `php artisan fulmo:provider` or the fulmo-provider tag), the way
 * Horizon's gate works: override exclude() to keep visitors such as the
 * site's own staff out of the numbers. The default excludes nobody.
 *
 * boot() hands exclude() to Fulmo::excludeUsing() only when a subclass
 * overrides it, so a callback set later with excludeUsing() replaces it, and
 * it wins over exclude.resolver. An unmodified provider leaves
 * exclude.resolver alone.
 */
class FulmoApplicationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // An unmodified published provider must not replace exclude.resolver.
        if ((new ReflectionMethod($this, 'exclude'))->getDeclaringClass()->getName() === self::class) {
            return;
        }

        $this->app->make(Fulmo::class)->excludeUsing(fn (Request $request): bool => $this->exclude($request));
    }

    /** Whether the visitor of $request must not be measured. */
    protected function exclude(Request $request): bool
    {
        return false;
    }
}
