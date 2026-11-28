<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Tests;

use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as Orchestra;
use ThreeOhEight\Fulmo\FulmoServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        // The suite never talks to a live Fulmo: an unfaked request fails the test.
        Http::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [
            FulmoServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        // A rendered tracker would defer a version refresh against fulmo.io;
        // ScriptVersionTest switches it back on against a faked source.
        $app['config']->set('fulmo-forwarder.script_version.enabled', false);
    }
}
