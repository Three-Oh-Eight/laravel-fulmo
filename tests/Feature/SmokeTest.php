<?php

declare(strict_types=1);

use ThreeOhEight\Fulmo\Facades\Fulmo as FulmoFacade;
use ThreeOhEight\Fulmo\Fulmo;

it('merges the forwarder config', function (): void {
    expect(config('fulmo-forwarder'))->toBeArray()
        ->and(config('fulmo-forwarder.routes.prefix'))->toBe('fulmo')
        ->and(config('fulmo-forwarder.transport.timeout'))->toBe(3);
});

it('binds the manager as a singleton', function (): void {
    expect(app(Fulmo::class))->toBe(app(Fulmo::class));
});

it('resolves the facade and reads the enabled flag', function (): void {
    expect(FulmoFacade::enabled())->toBeFalse();

    config()->set('fulmo-forwarder.enabled', true);

    expect(FulmoFacade::enabled())->toBeTrue();
});
