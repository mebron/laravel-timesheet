<?php

declare(strict_types=1);

use Mebron\Timesheet\Tests\FilamentTestCase;
use Mebron\Timesheet\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Integration');

pest()->extend(FilamentTestCase::class)->in('Filament');
