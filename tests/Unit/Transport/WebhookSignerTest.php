<?php

declare(strict_types=1);

use ThreeOhEight\Fulmo\Transport\WebhookSigner;

it('signs sha256 over timestamp, a dot and the raw body', function () {
    $signer = new WebhookSigner('example-site', 'secret-value');
    $body = '{"events":[{"n":"pageview"}]}';

    $headers = $signer->headers($body, 'delivery-1', 1_700_000_000);

    expect($headers['X-Webhook-Signature'])
        ->toBe('sha256='.hash_hmac('sha256', '1700000000.'.$body, 'secret-value'))
        ->and($headers['X-Consent-Source'])->toBe('example-site')
        ->and($headers['X-Webhook-Id'])->toBe('delivery-1')
        ->and($headers['X-Webhook-Timestamp'])->toBe('1700000000');
});

it('uses the current time when no timestamp is given', function () {
    $this->freezeTime();
    $signer = new WebhookSigner('example-site', 'secret-value');

    $headers = $signer->headers('{}', 'id');

    expect($headers['X-Webhook-Timestamp'])->toBe((string) now()->getTimestamp());
});

it('reports whether it is configured', function (string $source, string $secret, bool $expected) {
    expect((new WebhookSigner($source, $secret))->configured())->toBe($expected);
})->with([
    'both set' => ['example-site', 'secret', true],
    'no source' => ['', 'secret', false],
    'no secret' => ['example-site', '', false],
]);

it('reads the source id and secret from config', function () {
    config([
        'fulmo-forwarder.transport.source_id' => 'from-config',
        'fulmo-forwarder.transport.secret' => 'config-secret',
    ]);

    $headers = WebhookSigner::fromConfig()->headers('{}', 'id', 10);

    expect($headers['X-Consent-Source'])->toBe('from-config')
        ->and($headers['X-Webhook-Signature'])->toBe('sha256='.hash_hmac('sha256', '10.{}', 'config-secret'));
});
