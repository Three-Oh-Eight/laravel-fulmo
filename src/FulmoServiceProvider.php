<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;
use ThreeOhEight\Fulmo\Console\ForwardConsentProofs;
use ThreeOhEight\Fulmo\Console\InstallProvider;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Contracts\RecordingTransport;
use ThreeOhEight\Fulmo\Http\Middleware\EnsureEnabled;
use ThreeOhEight\Fulmo\Http\Middleware\ExpectsJson;
use ThreeOhEight\Fulmo\Http\Middleware\GuardFulmoBodySize;
use ThreeOhEight\Fulmo\Tracker\ScriptVersion;
use ThreeOhEight\Fulmo\Transport\HttpTransport;

class FulmoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/fulmo-forwarder.php', 'fulmo-forwarder');

        $this->app->singleton(Fulmo::class);
        $this->app->singleton(ScriptVersion::class);

        // One HTTP transport for all three contracts. The "If" variants keep a binding the app made first;
        // one made later, or through Fulmo::transportUsing(), replaces these.
        $this->app->singleton(HttpTransport::class);
        $this->app->singletonIf(EventTransport::class, static fn (Container $app): EventTransport => $app->make(HttpTransport::class));
        $this->app->singletonIf(ConsentProofTransport::class, static fn (Container $app): ConsentProofTransport => $app->make(HttpTransport::class));
        $this->app->singletonIf(RecordingTransport::class, static fn (Container $app): RecordingTransport => $app->make(HttpTransport::class));
    }

    public function boot(): void
    {
        $views = __DIR__.'/../resources/views';
        $lang = __DIR__.'/../resources/lang';

        $this->loadViewsFrom($views, 'fulmo');
        $this->loadTranslationsFrom($lang, 'fulmo');

        // @fulmoScripts: the same tags as <x-fulmo::scripts />, once per request.
        $this->callAfterResolving('blade.compiler', static function (BladeCompiler $blade): void {
            $blade->directive('fulmoScripts', static fn (): string => '<?php echo app(\\'.Fulmo::class.'::class)->scripts(); ?>');
        });

        $this->app->make(Fulmo::class)->registerRateLimiters();

        // consent.js writes the consent cookie in plain text; encrypted, the app would read it as null.
        EncryptCookies::except(ConsentCookie::NAME);

        // Ahead of TrimStrings, which would json-decode an oversized Fulmo body first.
        if ((bool) config('fulmo-forwarder.routes.global_body_guard', true)) {
            $this->callAfterResolving(HttpKernel::class, static function (HttpKernel $kernel): void {
                if ($kernel instanceof Kernel && ! $kernel->hasMiddleware(GuardFulmoBodySize::class)) {
                    $kernel->prependMiddleware(GuardFulmoBodySize::class);
                }
            });
        }

        // First in the priority list (EnsureEnabled, then ExpectsJson), so the sorter never moves the
        // host's Authenticate or limiter (both in the list) ahead of them, also when Fulmo::routes()
        // sits inside a middleware group. A disabled app route answers 404 before any 401.
        $this->callAfterResolving(HttpKernel::class, static function (HttpKernel $kernel): void {
            if ($kernel instanceof Kernel) {
                $kernel->prependToMiddlewarePriority(ExpectsJson::class);
                $kernel->prependToMiddlewarePriority(EnsureEnabled::class);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                ForwardConsentProofs::class,
                InstallProvider::class,
            ]);

            // The app's own FulmoServiceProvider; fulmo:provider also registers it and sets the namespace.
            $this->publishes([
                InstallProvider::STUB => app_path('Providers/FulmoServiceProvider.php'),
            ], 'fulmo-provider');

            $this->publishes([
                __DIR__.'/../config/fulmo-forwarder.php' => config_path('fulmo-forwarder.php'),
            ], 'fulmo-config');

            // Deprecated since 0.6.1: the bundle is served at GET {consent_prefix}/consent.js and a
            // published copy is no longer referenced. Kept so an existing publish step does not fail.
            $this->publishes([
                // Not the whole directory: fulmo-perf.min.js is served only through the gated
                // GET {prefix}/perf.js route and must not land in a site's public folder.
                __DIR__.'/../public/fulmo-consent.min.js' => public_path('vendor/fulmo/fulmo-consent.min.js'),
                __DIR__.'/../public/VERSION' => public_path('vendor/fulmo/VERSION'),
            ], 'fulmo-assets');

            // Publish-only: the app decides when the outbox table is created.
            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'fulmo-migrations');

            $this->publishes([
                $lang => $this->app->langPath('vendor/fulmo'),
            ], 'fulmo-lang');

            $this->publishes([
                $views => resource_path('views/vendor/fulmo'),
            ], 'fulmo-views');
        }
    }
}
