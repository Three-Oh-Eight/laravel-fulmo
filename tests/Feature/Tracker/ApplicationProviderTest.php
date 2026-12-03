<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Console\InstallProvider;
use ThreeOhEight\Fulmo\Contracts\EventTransport;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\FulmoApplicationServiceProvider;

require_once __DIR__.'/helpers.php';

/*
| The app's own FulmoServiceProvider (Horizon style): extends
| FulmoApplicationServiceProvider and overrides exclude(); published and
| registered by fulmo:provider or the fulmo-provider tag.
*/

/** The tracker and the consent side on, the bundled track.js. */
const PROVIDER_ALL_ON = [
    'fulmo-forwarder.enabled' => true,
    'fulmo-forwarder.site' => TRACKER_SITE,
    'fulmo-forwarder.script_url' => null,
    'fulmo-forwarder.consent.enabled' => true,
];

/** An app provider that excludes every request carrying X-Staff: 1. */
final class ProviderTestStaffProvider extends FulmoApplicationServiceProvider
{
    protected function exclude(Request $request): bool
    {
        return $request->headers->get('X-Staff') === '1';
    }
}

/** An invokable exclude.resolver that excludes everyone. */
final class ProviderTestExcludeEveryone
{
    public function __invoke(): bool
    {
        return true;
    }
}

/** A temporary app and bootstrap directory, with a bootstrap/providers.php. */
function providerSandbox(): string
{
    $root = sys_get_temp_dir().'/fulmo-provider-'.bin2hex(random_bytes(6));
    $files = new Filesystem;
    $files->ensureDirectoryExists($root.'/app');
    $files->ensureDirectoryExists($root.'/bootstrap');
    $files->put($root.'/bootstrap/providers.php', "<?php\n\nreturn [\n    App\\Providers\\AppServiceProvider::class,\n];\n");

    app()->useAppPath($root.'/app');
    app()->useBootstrapPath($root.'/bootstrap');

    return $root;
}

afterEach(function () {
    if (isset($this->providerRoot)) {
        (new Filesystem)->deleteDirectory($this->providerRoot);
    }

    if (isset($this->publishedProvider) && is_file($this->publishedProvider)) {
        unlink($this->publishedProvider);
    }
});

it('measures everyone with the default exclude()', function () {
    config(PROVIDER_ALL_ON);
    app()->register(FulmoApplicationServiceProvider::class);

    expect(Fulmo::excluded())->toBeFalse()
        ->and(Fulmo::shouldTrack())->toBeTrue()
        ->and(Blade::render('<x-fulmo::scripts />'))->toContain('data-fulmo-tracker');
});

it('leaves a configured exclude.resolver in effect when exclude() is not overridden', function () {
    config(PROVIDER_ALL_ON + ['fulmo-forwarder.exclude.resolver' => ProviderTestExcludeEveryone::class]);
    app()->register(FulmoApplicationServiceProvider::class);

    expect(Fulmo::excluded())->toBeTrue()
        ->and(Fulmo::shouldTrack())->toBeFalse();
});

it('renders no tracker for a visitor the app provider excludes, but keeps the consent bundle', function () {
    config(PROVIDER_ALL_ON);
    app()->register(ProviderTestStaffProvider::class);
    app('request')->headers->set('X-Staff', '1');

    $html = Blade::render('<x-fulmo::scripts />');

    expect(Fulmo::excluded())->toBeTrue()
        ->and($html)->toContain('/consent/consent.js?v=')
        ->not->toContain('data-fulmo-tracker')
        ->not->toContain('track.js');
});

it('drops the beacon of a visitor the app provider excludes with 204', function () {
    $transport = new TrackerFakeTransport;
    app()->instance(EventTransport::class, $transport);
    trackerBoot(['fulmo-forwarder.dispatch.mode' => 'sync']);
    Queue::fake();
    app()->register(ProviderTestStaffProvider::class);

    trackerPost(trackerBeacon(), 'v=3&a=1', ['HTTP_X_STAFF' => '1'])->assertNoContent();

    expect($transport->calls)->toBeEmpty();

    trackerPost(trackerBeacon(), 'v=3&a=1')->assertNoContent();

    expect($transport->calls)->toHaveCount(1);
});

it('publishes the provider stub with the fulmo-provider tag', function () {
    $this->publishedProvider = app_path('Providers/FulmoServiceProvider.php');

    expect(is_file($this->publishedProvider))->toBeFalse();

    $this->artisan('vendor:publish', ['--tag' => 'fulmo-provider'])->assertSuccessful();

    expect(file_get_contents($this->publishedProvider))->toBe(file_get_contents(InstallProvider::STUB));
});

it('writes and registers the app provider with fulmo:provider', function () {
    $this->providerRoot = providerSandbox();

    $this->artisan('fulmo:provider')->assertSuccessful();

    $written = file_get_contents($this->providerRoot.'/app/Providers/FulmoServiceProvider.php');
    $providers = file_get_contents($this->providerRoot.'/bootstrap/providers.php');

    expect($written)->toContain('namespace App\\Providers;')
        ->toContain('extends FulmoApplicationServiceProvider')
        ->toContain('protected function exclude(Request $request): bool')
        ->and($providers)->toContain('App\\Providers\\AppServiceProvider::class')
        ->toContain('App\\Providers\\FulmoServiceProvider::class');

    // A second run keeps the file and does not register the provider twice.
    file_put_contents($this->providerRoot.'/app/Providers/FulmoServiceProvider.php', '<?php // edited');

    $this->artisan('fulmo:provider')->assertSuccessful();

    expect(file_get_contents($this->providerRoot.'/app/Providers/FulmoServiceProvider.php'))->toBe('<?php // edited')
        ->and(substr_count(file_get_contents($this->providerRoot.'/bootstrap/providers.php'), 'FulmoServiceProvider'))->toBe(1);

    $this->artisan('fulmo:provider', ['--force' => true])->assertSuccessful();

    expect(file_get_contents($this->providerRoot.'/app/Providers/FulmoServiceProvider.php'))->toContain('extends FulmoApplicationServiceProvider');
});
