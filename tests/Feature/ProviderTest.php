<?php

declare(strict_types=1);

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use ThreeOhEight\Fulmo\Consent\ConsentCookie;

beforeEach(function () {
    Route::get('/provider-probe', fn (Request $request): array => [
        'consent' => $request->cookie(ConsentCookie::NAME),
        'other' => $request->cookie('other_plain'),
    ])->middleware(EncryptCookies::class);
});

it('exempts the consent cookie from cookie encryption', function () {
    expect(app(EncryptCookies::class)->isDisabled(ConsentCookie::NAME))->toBeTrue();
});

it('lets a route with EncryptCookies read the script-written consent cookie unchanged', function () {
    $this->withUnencryptedCookie(ConsentCookie::NAME, 'v1.tier-1.opted-out')
        ->withUnencryptedCookie('other_plain', 'plain-value')
        ->get('/provider-probe')
        ->assertSuccessful()
        ->assertExactJson([
            'consent' => 'v1.tier-1.opted-out',
            'other' => null,
        ]);
});
