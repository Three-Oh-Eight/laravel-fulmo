<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\SortedMiddleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use ThreeOhEight\Fulmo\Facades\Fulmo;
use ThreeOhEight\Fulmo\Http\Middleware\ExpectsJson;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;

require_once __DIR__.'/helpers.php';

/*
| POST {prefix}/app is always a JSON API route: a host guard set up to redirect
| guests to its login page answers 401 JSON there, while the host's own web
| routes keep redirecting.
*/

beforeEach(function () {
    // A host app: a bearer token guard, guests redirected to its login page.
    Auth::viaRequest('fulmo-test-token', static fn (Request $request): ?GenericUser => $request->bearerToken() === 'ok'
        ? new GenericUser(['id' => 'rider-1'])
        : null);

    config(['auth.guards.api' => ['driver' => 'fulmo-test-token']]);

    Authenticate::redirectUsing(static fn (): string => '/login');

    Route::get('login', static fn (): string => 'login')->name('login');
    Route::get('account', static fn (): string => 'account')->middleware('auth:api');
});

afterEach(function () {
    (new ReflectionProperty(Authenticate::class, 'redirectToCallback'))->setValue(null, null);
});

it('answers 401 JSON without a token and 202 with one, with no Accept header', function () {
    appBoot(['fulmo-forwarder.app.middleware' => ['auth:api', 'throttle:60,1']]);
    Queue::fake();

    appPost(appBatch([appScreen()]))
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);

    Queue::assertNothingPushed();

    appPost(appBatch([appScreen()]), ['HTTP_AUTHORIZATION' => 'Bearer ok'])->assertStatus(202);

    Queue::assertPushed(ForwardEvent::class, 1);
});

it('answers 401 JSON even when the client asks for HTML', function () {
    appBoot(['fulmo-forwarder.app.middleware' => ['auth:api']]);
    Queue::fake();

    appPost(appBatch([appScreen()]), ['HTTP_ACCEPT' => 'text/html'])
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
});

it('runs before the host guard when the routes sit in a group with priority middleware', function () {
    config([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => APP_SITE,
        'fulmo-forwarder.app.enabled' => true,
        'fulmo-forwarder.app.middleware' => ['auth:api'],
        'logging.default' => 'null',
    ]);

    Route::middleware([SubstituteBindings::class])->group(static fn () => Fulmo::routes());
    Queue::fake();

    // The kernel syncs its aliases and priority (with ExpectsJson prepended) to the router when built.
    app(HttpKernel::class);
    $router = app('router');
    $router->getRoutes()->refreshNameLookups();
    // The order the router runs them in: gathered, then sorted by the priority list.
    $middleware = collect(array_values((new SortedMiddleware(
        $router->middlewarePriority,
        $router->gatherRouteMiddleware($router->getRoutes()->getByName('fulmo.app')),
    ))->all()));
    $position = static fn (string $class): int|false => $middleware->search(
        static fn (mixed $entry): bool => is_string($entry) && is_a(explode(':', $entry)[0], $class, true),
    );

    expect($position(Authenticate::class))->toBeInt();

    expect($position(ExpectsJson::class))->toBeLessThan($position(Authenticate::class));

    appPost(appBatch([appScreen()]))
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
});

it('answers 404 before 401 for a disabled app route in a group with priority middleware', function () {
    config([
        'fulmo-forwarder.enabled' => true,
        'fulmo-forwarder.site' => APP_SITE,
        'fulmo-forwarder.app.enabled' => false,
        'fulmo-forwarder.app.middleware' => ['auth:api'],
        'logging.default' => 'null',
    ]);

    Route::middleware([SubstituteBindings::class])->group(static fn () => Fulmo::routes());
    Queue::fake();

    // Build the kernel so its priority list reaches the router.
    app(HttpKernel::class);

    appPost(appBatch([appScreen()]))->assertNotFound();

    Queue::assertNothingPushed();
});

it('leaves the host app web routes redirecting guests to login', function () {
    appBoot(['fulmo-forwarder.app.middleware' => ['auth:api']]);

    $this->get('/account')->assertRedirect('/login');
    $this->get('/account', ['Authorization' => 'Bearer ok'])->assertSuccessful();
});
