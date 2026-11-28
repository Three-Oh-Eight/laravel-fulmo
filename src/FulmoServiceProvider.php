<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo;

use Illuminate\Contracts\Container\Container;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\ServiceProvider;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;
use ThreeOhEight\Fulmo\Console\ForwardConsentProofs;
use ThreeOhEight\Fulmo\Contracts\ConsentProofTransport;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Tracker\ScriptVersion;
use ThreeOhEight\Fulmo\Transport\HttpTransport;

class FulmoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/fulmo-forwarder.php', 'fulmo-forwarder');

        $this->app->singleton(Fulmo::class);
        $this->app->singleton(ScriptVersion::class);

        // One HTTP transport for both contracts. The "If" variants keep a binding the app made first;
        // one made later, or through Fulmo::transportUsing(), replaces these.
        $this->app->singleton(HttpTransport::class);
        $this->app->singletonIf(EventTransport::class, static fn (Container $app): EventTransport => $app->make(HttpTransport::class));
        $this->app->singletonIf(ConsentProofTransport::class, static fn (Container $app): ConsentProofTransport => $app->make(HttpTransport::class));
    }

    public function boot(): void
    {
        $views = __DIR__.'/../resources/views';
        $lang = __DIR__.'/../resources/lang';

        $this->loadViewsFrom($views, 'fulmo');
        $this->loadTranslationsFrom($lang, 'fulmo');

        $this->app->make(Fulmo::class)->registerRateLimiters();

        // consent.js writes the consent cookie in plain text; encrypted, the app would read it as null.
        EncryptCookies::except(ConsentCookie::NAME);

        if ($this->app->runningInConsole()) {
            $this->commands([
                ForwardConsentProofs::class,
            ]);

            $this->publishes([
                __DIR__.'/../config/fulmo-forwarder.php' => config_path('fulmo-forwarder.php'),
            ], 'fulmo-config');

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
