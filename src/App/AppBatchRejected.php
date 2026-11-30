<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\App;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A whole app batch refused (docs/app-ingest.md section 7.2): the status, the
 * machine code the SDK branches on and a human message. The message never
 * names a value from the request.
 */
final class AppBatchRejected extends RuntimeException
{
    /**
     * @param  array<string, string>  $extra
     */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function invalidApp(string $field): self
    {
        return new self(422, 'invalid_app', 'The app object is missing or a field is invalid.', ['field' => $field]);
    }

    public function toResponse(): JsonResponse
    {
        return response()
            ->json(['error' => $this->error, 'message' => $this->getMessage(), ...$this->extra], $this->status)
            ->header('Cache-Control', 'no-store');
    }
}
