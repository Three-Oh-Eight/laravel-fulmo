<?php

declare(strict_types=1);

use ThreeOhEight\Fulmo\Tests\TestCase;

require_once __DIR__.'/Support/app-schema.php';

pest()->extend(TestCase::class)->in(__DIR__);
