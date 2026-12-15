<?php

declare(strict_types=1);

arch('core stays independent of optional panel libraries')
    ->expect('Mebron\Timesheet')
    ->not->toUse(['Filament', 'Livewire'])
    ->ignoring(['Mebron\Timesheet\Filament', 'Mebron\Timesheet\Portal', 'Mebron\Timesheet\Tests']);
