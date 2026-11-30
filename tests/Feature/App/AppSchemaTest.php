<?php

declare(strict_types=1);

/*
| The shipped app ingest schemas against their own examples: every valid
| example passes, every invalid one fails. An example is named after its
| schema: `{schema}.{case}.json` or `{schema}.json`.
*/

/** @return array<string, array{string, string}> */
function appSchemaExamples(string $dir): array
{
    $examples = [];
    foreach (glob(appSchemaDir().'/'.$dir.'/*.json') ?: [] as $path) {
        $name = basename($path, '.json');
        $examples[$name] = [explode('.', $name)[0], $path];
    }

    return $examples;
}

it('ships the five schemas', function () {
    $schemas = array_map(fn (string $path): string => basename($path), glob(appSchemaDir().'/*.schema.json') ?: []);

    expect($schemas)->toEqualCanonicalizing([
        'batch.schema.json',
        'headers.schema.json',
        'response-accepted.schema.json',
        'response-error.schema.json',
        'forwarded-event.schema.json',
    ]);
});

it('validates every valid example', function (string $schema, string $path) {
    assertMatchesAppSchema((string) file_get_contents($path), $schema);
})->with(appSchemaExamples('examples'));

it('fails every invalid example', function (string $schema, string $path) {
    expect(appSchemaErrors((string) file_get_contents($path), $schema))->not->toBe([]);
})->with(appSchemaExamples('examples/invalid'));
