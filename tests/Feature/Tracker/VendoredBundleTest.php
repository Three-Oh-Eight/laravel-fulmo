<?php

declare(strict_types=1);

/**
 * Parse the `key: value` lines of public/VERSION.
 *
 * @return array<string, string>
 */
function vendoredBundleNote(): array
{
    $note = [];

    foreach (file(dirname(__DIR__, 3).'/public/VERSION', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^(version|source|sha256|bytes|vendored):\s*(.+)$/', $line, $m) === 1) {
            $note[$m[1]] = trim($m[2]);
        }
    }

    return $note;
}

it('records the sha256 of the vendored bundle', function () {
    $bundle = dirname(__DIR__, 3).'/public/fulmo-consent.min.js';

    expect(vendoredBundleNote())->toHaveKey('sha256')
        ->and(hash_file('sha256', $bundle))->toBe(vendoredBundleNote()['sha256']);
});

it('records the byte size of the vendored bundle', function () {
    $bundle = dirname(__DIR__, 3).'/public/fulmo-consent.min.js';

    expect(vendoredBundleNote())->toHaveKey('bytes')
        ->and(filesize($bundle))->toBe((int) vendoredBundleNote()['bytes']);
});

it('starts the version line with a semver', function () {
    expect(vendoredBundleNote())->toHaveKey('version')
        ->and(vendoredBundleNote()['version'])->toMatch('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?(?:\s|$)/');
});
