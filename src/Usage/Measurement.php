<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Usage;

use InvalidArgumentException;

/**
 * One measured quantity of a usage record: a name, a unit and a value, null when unknown.
 *
 * The constants name the measurements and units the library records itself. Names and units stay free strings:
 * an application may record its own measurements.
 */
readonly class Measurement
{
    public const string INPUT = 'input';
    public const string OUTPUT = 'output';
    public const string TOTAL = 'total';
    public const string CACHED_INPUT = 'cached_input';
    public const string COST = 'cost';
    public const string UNIT_TOKEN = 'token';
    public const string UNIT_IMAGE = 'image';

    public function __construct(public string $name, public string $unit, public int|float|null $value)
    {
        if ($name === '' || $unit === '' || ($value !== null && (!is_finite((float) $value) || $value < 0))) {
            throw new InvalidArgumentException('Measurements require names, units and non-negative finite values or null.');
        }
    }
}
