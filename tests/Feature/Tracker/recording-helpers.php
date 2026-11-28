<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use ThreeOhEight\Fulmo\Jobs\ForwardRecording;

require_once __DIR__.'/helpers.php';

/** A cookie that grants recordings. */
const RECORDING_GRANT = 'v=3&a=1&rec=1';

/**
 * The tracker plus all three recording features on, `rec` offered.
 *
 * @param  array<string, mixed>  $overrides
 */
function recordingBoot(array $overrides = []): void
{
    trackerTrustProxy();

    trackerBoot(array_merge([
        'fulmo-forwarder.consent.categories' => ['a', 'om', 'dl', 'rec'],
        'fulmo-forwarder.heatmap.enabled' => true,
        'fulmo-forwarder.forms.enabled' => true,
        'fulmo-forwarder.replay.enabled' => true,
    ], $overrides));
}

/**
 * A browser body per endpoint.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function recordingBody(string $path, array $overrides = []): array
{
    $base = $path === 'sr'
        ? [
            'session_id' => 'sr_abc123_def456',
            'chunk_index' => 0,
            'is_start' => true,
            'is_end' => false,
            'events' => [['type' => 2, 'timestamp' => 1700000000000, 'data' => ['node' => ['id' => 1]]]],
            'meta' => ['viewport' => ['w' => 1440, 'h' => 900], 'path' => '/blog', 'user_agent_hash' => 'abc123', 'tid' => 'ab12cd34', 'extra' => 'x'],
        ]
        : ['events' => [['type' => 'click', 'x' => 10, 'y' => 20, 'path' => '/blog']]];

    return array_merge($base, $overrides);
}

/**
 * Post a recording beacon from a visitor in NL behind the trusted proxy.
 *
 * @param  array<string, mixed>|string  $payload
 * @param  array<string, string>  $server
 */
function recordingPost(string $path, array|string $payload, string $consent = RECORDING_GRANT, array $server = []): TestResponse
{
    return trackerPost($payload, $consent, [
        'REMOTE_ADDR' => TRACKER_PROXY_IP,
        'HTTP_X_FORWARDED_FOR' => TRACKER_VISITOR_IP,
        'HTTP_CF_IPCOUNTRY' => 'NL',
        'HTTP_CF_REGION_CODE' => 'NH',
        ...$server,
    ], '/fulmo/'.$path);
}

function recordingQueuedJob(): ForwardRecording
{
    Queue::assertPushed(ForwardRecording::class, 1);

    return Queue::pushed(ForwardRecording::class)->first();
}
