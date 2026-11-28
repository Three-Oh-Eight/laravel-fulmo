<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use ThreeOhEight\Fulmo\Contracts\RecordingTransport;
use ThreeOhEight\Fulmo\Jobs\ForwardEvent;
use ThreeOhEight\Fulmo\Jobs\ForwardRecording;
use ThreeOhEight\Fulmo\Recording\Recording;
use ThreeOhEight\Fulmo\Transport\TransportResult;

require_once __DIR__.'/recording-helpers.php';

/*
| POST {prefix}/hm|fa|sr: one job per granted beacon, carrying the
| whitelisted browser fields and the server fields; nothing without a grant.
*/

const RECORDING_PATHS = ['heatmap' => 'hm', 'forms' => 'fa', 'replay' => 'sr'];

it('queues nothing when the wire body would exceed Fulmo\'s cap', function () {
    recordingBoot();
    Queue::fake();

    // 1e9 decodes to a float and re-encodes as 1000000000.0: under the
    // package limit in, about 3x over Fulmo's 98,304 bytes out.
    $raw = '{"events":[{"type":"click","v":['.implode(',', array_fill(0, 16_000, '1e9')).']}]}';
    expect(strlen($raw))->toBeLessThan(Recording::Heatmap->defaultMaxBodyBytes());

    recordingPost('hm', $raw)->assertStatus(413);

    Queue::assertNothingPushed();
});

it('queues nothing for a beacon nested deeper than Fulmo decodes', function () {
    recordingBoot();
    Queue::fake();

    $raw = '{"events":[{"type":"click","d":'.str_repeat('[', 600).str_repeat(']', 600).'}]}';

    recordingPost('hm', $raw)->assertNoContent();

    Queue::assertNothingPushed();
});

it('queues exactly one ForwardRecording with the server fields', function (string $path) {
    Carbon::setTestNow('2026-11-28 10:00:00.123');
    recordingBoot();
    Queue::fake();

    recordingPost($path, recordingBody($path))->assertNoContent();

    $job = recordingQueuedJob();
    $envelope = $job->envelope();

    expect($job->recording)->toBe(Recording::from($path))
        ->and($job->deliveryId)->toMatch('/^[0-9a-f-]{36}$/')
        ->and($envelope)->toMatchArray([
            'endpoint' => '/'.$path,
            's' => TRACKER_SITE,
            'country' => 'NL',
            'region' => 'NH',
            'consent_flags' => ['v' => 3, 'a' => 1, 'sd' => 0, 'om' => 0, 'dl' => 0, 'utm' => 0, 'mk' => 0, 'rec' => 1],
            'received_at' => '2026-11-28T10:00:00.123Z',
        ])
        ->and($envelope)->not->toHaveKeys(['tier', 'site', 'ip', 'ua', 'gpc']);

    Queue::assertNotPushed(ForwardEvent::class);
})->with(RECORDING_PATHS);

it('whitelists the replay chunk and its meta', function () {
    recordingBoot();
    Queue::fake();

    recordingPost('sr', recordingBody('sr', ['chunk_index' => 7, 'is_start' => false, 'is_end' => true, 'url' => '/x']))->assertNoContent();

    $envelope = recordingQueuedJob()->envelope();

    expect($envelope)->toMatchArray([
        'session_id' => 'sr_abc123_def456',
        'chunk_index' => 7,
        'is_start' => false,
        'is_end' => true,
        'meta' => ['viewport' => ['w' => 1440, 'h' => 900], 'path' => '/blog', 'user_agent_hash' => 'abc123', 'tid' => 'ab12cd34'],
    ])->and($envelope)->not->toHaveKey('url')
        ->and($envelope['events'][0]['data'])->toBe(['node' => ['id' => 1]]);
});

it('drops or overwrites every server field the browser sends', function (string $path) {
    recordingBoot();
    Queue::fake();

    recordingPost($path, recordingBody($path, [
        'tier' => 2,
        's' => 'evil.example',
        'site' => 'evil.example',
        'country' => 'US',
        'region' => 'CA',
        'consent_flags' => ['v' => 3, 'a' => 1, 'utm' => 1, 'mk' => 1, 'rec' => 1],
        'endpoint' => '/e',
        'received_at' => '2000-01-01T00:00:00.000Z',
        'gpc' => false,
        'ip' => '203.0.113.77',
        'ua' => 'Smuggled/1.0',
    ]))->assertNoContent();

    $envelope = recordingQueuedJob()->envelope();

    expect($envelope)->not->toHaveKeys(['tier', 'site', 'ip', 'ua', 'gpc'])
        ->and($envelope['s'])->toBe(TRACKER_SITE)
        ->and($envelope['country'])->toBe('NL')
        ->and($envelope['region'])->toBe('NH')
        ->and($envelope['endpoint'])->toBe('/'.$path)
        ->and($envelope['received_at'])->not->toBe('2000-01-01T00:00:00.000Z')
        ->and($envelope['consent_flags'])->toMatchArray(['utm' => 0, 'mk' => 0]);
})->with(RECORDING_PATHS);

it('queues nothing without a grant', function (string $consent, array $config, array $server) {
    recordingBoot($config);
    Queue::fake();

    foreach (RECORDING_PATHS as $path) {
        recordingPost($path, recordingBody($path), $consent, $server)->assertNoContent();
    }

    Queue::assertNothingPushed();
})->with([
    'rec=0' => ['v=3&a=1&rec=0', [], []],
    'rec absent' => ['v=3&a=1', [], []],
    'a=0' => ['v=3&a=0&rec=1', [], []],
    'no cookie' => ['', [], []],
    'full, not granular' => ['full', [], []],
    'gpc' => [RECORDING_GRANT, [], ['HTTP_SEC_GPC' => '1']],
    'rec not offered' => [RECORDING_GRANT, ['fulmo-forwarder.consent.categories' => ['a', 'om', 'dl']], []],
    'max tier 1' => [RECORDING_GRANT, ['fulmo-forwarder.consent.max_tier' => 1], []],
]);

it('delivers inline in sync mode without the queue', function () {
    $transport = new class implements RecordingTransport
    {
        /** @var list<array{recording: Recording, envelope: array<string, mixed>, id: string}> */
        public array $calls = [];

        public function sendRecording(Recording $recording, array $envelope, string $deliveryId): TransportResult
        {
            $this->calls[] = ['recording' => $recording, 'envelope' => $envelope, 'id' => $deliveryId];

            return TransportResult::delivered();
        }
    };
    app()->instance(RecordingTransport::class, $transport);
    recordingBoot(['fulmo-forwarder.dispatch.mode' => 'sync']);
    Queue::fake();

    recordingPost('hm', recordingBody('hm'))->assertNoContent();

    Queue::assertNothingPushed();

    expect($transport->calls)->toHaveCount(1)
        ->and($transport->calls[0]['recording'])->toBe(Recording::Heatmap)
        ->and($transport->calls[0]['envelope']['endpoint'])->toBe('/hm');
});

it('queues on dispatch.connection and dispatch.queue', function () {
    recordingBoot(['fulmo-forwarder.dispatch.connection' => 'redis', 'fulmo-forwarder.dispatch.queue' => 'fulmo-events']);
    Queue::fake();

    recordingPost('fa', recordingBody('fa'))->assertNoContent();

    Queue::assertPushedOn('fulmo-events', ForwardRecording::class);

    expect(recordingQueuedJob()->connection)->toBe('redis');
});
