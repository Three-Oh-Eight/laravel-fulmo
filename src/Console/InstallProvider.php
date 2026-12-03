<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Write app/Providers/FulmoServiceProvider.php from the package stub (with
 * the app's own namespace) and register it in bootstrap/providers.php, the
 * way horizon:install does. An existing file is kept unless --force.
 */
final class InstallProvider extends Command
{
    public const string STUB = __DIR__.'/../../stubs/FulmoServiceProvider.stub';

    protected $signature = 'fulmo:provider {--force : Overwrite an existing app/Providers/FulmoServiceProvider.php}';

    protected $description = 'Publish and register the app\'s FulmoServiceProvider (exclude visitors from measurement).';

    public function handle(Filesystem $files): int
    {
        $namespace = $this->appNamespace();
        $target = $this->laravel->path('Providers/FulmoServiceProvider.php');

        if ($files->exists($target) && ! $this->option('force')) {
            $this->components->warn('app/Providers/FulmoServiceProvider.php already exists; use --force to overwrite it.');
        } else {
            $files->ensureDirectoryExists(dirname($target));
            $files->put($target, str_replace(
                'namespace App\\Providers;',
                'namespace '.$namespace.'\\Providers;',
                $files->get(self::STUB),
            ));

            $this->components->info('Published app/Providers/FulmoServiceProvider.php.');
        }

        $provider = $namespace.'\\Providers\\FulmoServiceProvider';

        if (ServiceProvider::addProviderToBootstrapFile($provider)) {
            $this->components->info('Registered '.$provider.' in bootstrap/providers.php.');
        } else {
            $this->components->warn('No bootstrap/providers.php found: register '.$provider.' yourself.');
        }

        return self::SUCCESS;
    }

    /** The app's root namespace without the trailing backslash, App when it cannot be read. */
    private function appNamespace(): string
    {
        try {
            return rtrim($this->laravel->getNamespace(), '\\');
        } catch (RuntimeException) {
            return 'App';
        }
    }
}
