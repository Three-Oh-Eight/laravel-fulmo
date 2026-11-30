<?php

declare(strict_types=1);

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;

/*
| Validation against the app ingest JSON Schemas the package ships in
| resources/schemas/app-ingest (byte-identical copies of Fulmo's
| docs/schemas/app-ingest). Data is round-tripped through json_encode first,
| so it is checked exactly as it goes over the wire.
*/

const APP_SCHEMA_PREFIX = 'https://fulmo.io/schemas/app-ingest/v1/';

function appSchemaDir(): string
{
    return dirname(__DIR__, 2).'/resources/schemas/app-ingest';
}

function appSchemaValidator(): Validator
{
    static $validator = null;

    if ($validator === null) {
        $validator = new Validator;
        $validator->resolver()->registerPrefix(APP_SCHEMA_PREFIX, appSchemaDir());
    }

    return $validator;
}

/**
 * The schema errors of $data against `{$schema}.schema.json`; empty when valid.
 * A string is taken as raw JSON, anything else is json_encoded first.
 *
 * @return array<string, list<string>>
 */
function appSchemaErrors(mixed $data, string $schema): array
{
    $json = is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $decoded = json_decode($json, false, flags: JSON_THROW_ON_ERROR);

    $result = appSchemaValidator()->validate($decoded, APP_SCHEMA_PREFIX.$schema.'.schema.json');

    return $result->isValid() ? [] : (new ErrorFormatter)->format($result->error());
}

function assertMatchesAppSchema(mixed $data, string $schema): void
{
    $errors = appSchemaErrors($data, $schema);

    Assert::assertSame([], $errors, "Does not match the {$schema} schema:\n".json_encode($errors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * Headers with their names normalised to the spelling of headers.schema.json.
 *
 * @param  array<string, string>  $headers
 * @return array<string, string>
 */
function appSchemaHeaders(array $headers): array
{
    $schema = json_decode((string) file_get_contents(appSchemaDir().'/headers.schema.json'), true, flags: JSON_THROW_ON_ERROR);
    $names = array_keys($schema['properties']);

    $normalised = [];
    foreach ($headers as $name => $value) {
        $canonical = collect($names)->first(fn (string $known): bool => strcasecmp($known, $name) === 0) ?? $name;
        $normalised[$canonical] = $value;
    }

    return $normalised;
}
