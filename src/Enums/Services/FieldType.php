<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Enums\Services;

enum FieldType: string
{
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';
    case Select = 'select';
    case Boolean = 'boolean';
}
