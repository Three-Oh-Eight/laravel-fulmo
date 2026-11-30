<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\App;

use Illuminate\Http\Request;
use JsonException;

/**
 * Reads the envelope of an app batch (docs/app-ingest.md sections 1, 2 and
 * 7.2): the Content-Type and Content-Encoding headers, the X-Fulmo-Batch-Id,
 * the wire body bounded to max_body_bytes, an optional single gzip member
 * inflated with the same bound, and the JSON object with its top-level shape.
 * Every refusal is an AppBatchRejected; nothing here logs.
 */
final class AppBatchReader
{
    public const string BATCH_ID_HEADER = 'X-Fulmo-Batch-Id';

    /** A lowercase UUID v4: the batch id here, an event's `sid` in AppEventBuilder. */
    public const string UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /** Compressed bytes fed to zlib per step, so one step inflates to about 1 MiB at most. */
    private const int INFLATE_CHUNK = 1024;

    public function maxBodyBytes(): int
    {
        $max = config('fulmo-forwarder.app.max_body_bytes', 65536);

        return is_numeric($max) && (int) $max > 0 ? (int) $max : 65536;
    }

    public function maxEvents(): int
    {
        $max = config('fulmo-forwarder.app.max_events', 50);

        return is_numeric($max) && (int) $max > 0 ? (int) $max : 50;
    }

    /**
     * The batch id and the decoded batch, `events` already checked to hold
     * 1 to max_events entries.
     *
     * @return array{0: string, 1: array<string, mixed>}
     *
     * @throws AppBatchRejected
     */
    public function read(Request $request): array
    {
        $this->assertContentType($request);
        $gzip = $this->gzip($request);
        $batchId = $request->headers->get(self::BATCH_ID_HEADER);

        if (! is_string($batchId) || preg_match(self::UUID_V4_PATTERN, $batchId) !== 1) {
            throw new AppBatchRejected(400, 'invalid_batch_id', 'X-Fulmo-Batch-Id is missing or not a lowercase UUID v4.');
        }

        $max = $this->maxBodyBytes();
        $body = $this->boundedBody($request, $max);

        if ($gzip) {
            $body = $this->gunzip($body, $max);
        }

        $batch = $this->decode($body);
        $events = $batch['events'];
        $count = count($events);

        if ($count === 0) {
            throw new AppBatchRejected(422, 'empty_batch', 'The batch holds no events.');
        }

        if ($count > $this->maxEvents()) {
            throw new AppBatchRejected(413, 'too_many_events', 'The batch holds more events than allowed.');
        }

        return [$batchId, $batch];
    }

    /** `application/json`, optionally with `charset=utf-8`, else 415. */
    private function assertContentType(Request $request): void
    {
        $parts = array_map('trim', explode(';', strtolower((string) $request->headers->get('Content-Type', ''))));
        $media = array_shift($parts);
        $params = array_values(array_filter($parts, fn (string $part): bool => $part !== ''));

        $valid = $media === 'application/json'
            && ($params === [] || $params === ['charset=utf-8'] || $params === ['charset="utf-8"']);

        if (! $valid) {
            throw new AppBatchRejected(415, 'unsupported_media_type', 'Content-Type must be application/json.');
        }
    }

    /** Whether the body is gzip; absent and `identity` are plain, anything else is 415. */
    private function gzip(Request $request): bool
    {
        $encoding = strtolower(trim((string) $request->headers->get('Content-Encoding', '')));

        return match ($encoding) {
            '', 'identity' => false,
            'gzip' => true,
            default => throw new AppBatchRejected(415, 'unsupported_encoding', 'Content-Encoding must be absent, identity or gzip.'),
        };
    }

    /** The wire body, read up to $max + 1 bytes so an oversized body is never read whole. */
    private function boundedBody(Request $request, int $max): string
    {
        $length = $request->headers->get('Content-Length');

        if (is_string($length) && ctype_digit($length) && (int) $length > $max) {
            throw $this->tooLarge();
        }

        $stream = $request->getContent(true);
        $body = is_resource($stream) ? stream_get_contents($stream, $max + 1) : false;

        if (! is_string($body)) {
            throw new AppBatchRejected(400, 'malformed_body', 'The body could not be read.');
        }

        if (strlen($body) > $max) {
            throw $this->tooLarge();
        }

        return $body;
    }

    /**
     * Exactly one RFC 1952 member, inflated step by step so the output never
     * grows past $max + about 1 MiB: corrupt, truncated or followed by any
     * byte is invalid_gzip, an output over $max is body_too_large.
     */
    private function gunzip(string $wire, int $max): string
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        $length = strlen($wire);

        if ($context === false || $length === 0) {
            throw $this->invalidGzip();
        }

        $out = '';

        for ($offset = 0; $offset < $length; $offset += self::INFLATE_CHUNK) {
            $part = @inflate_add($context, substr($wire, $offset, self::INFLATE_CHUNK), ZLIB_SYNC_FLUSH);

            if ($part === false) {
                throw $this->invalidGzip();
            }

            $out .= $part;

            if (strlen($out) > $max) {
                throw $this->tooLarge();
            }

            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                break;
            }
        }

        if (inflate_get_status($context) !== ZLIB_STREAM_END || inflate_get_read_len($context) !== $length) {
            throw $this->invalidGzip();
        }

        return $out;
    }

    /**
     * The JSON object with an integer `sent_at` and a list `events`; any
     * other shape, invalid UTF-8 or invalid JSON is malformed_body.
     *
     * @return array<string, mixed>
     */
    private function decode(string $body): array
    {
        if (! str_starts_with(ltrim($body, " \t\r\n"), '{')) {
            throw $this->malformed();
        }

        try {
            $batch = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $this->malformed();
        }

        if (! is_array($batch) || ! is_int($batch['sent_at'] ?? null)
            || ! is_array($batch['events'] ?? null) || ! array_is_list($batch['events'])) {
            throw $this->malformed();
        }

        return $batch;
    }

    private function malformed(): AppBatchRejected
    {
        return new AppBatchRejected(400, 'malformed_body', 'The body is not a valid batch object.');
    }

    private function invalidGzip(): AppBatchRejected
    {
        return new AppBatchRejected(400, 'invalid_gzip', 'The gzip body is corrupt, truncated or followed by trailing data.');
    }

    private function tooLarge(): AppBatchRejected
    {
        return new AppBatchRejected(413, 'body_too_large', 'The body is larger than allowed.');
    }
}
