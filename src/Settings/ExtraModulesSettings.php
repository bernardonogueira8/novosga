<?php

declare(strict_types=1);

/*
 * This file is part of the NovoSGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Settings;

/**
 * ExtraModulesSettings
 */
final class ExtraModulesSettings
{
    public const SCOPE_DISABLED = 'disabled';
    public const SCOPE_ALL_UNITS = 'all_units';
    public const SCOPE_SPECIFIC_UNITS = 'specific_units';

    public const MODULE_DETAILED_SCHEDULING = 'cimeb.scheduling';
    public const NATIVE_SCHEDULING_MODULE = 'novosga.scheduling';
    public const NATIVE_TRIAGE_MODULE = 'novosga.triage';

    public string $detailedSchedulingScope = self::SCOPE_DISABLED;

    /** @var int[] */
    public array $detailedSchedulingUnitIds = [];

    public bool $allowSpontaneousDemand = true;

    public bool $cpfLookupEnabled = false;

    public string $cpfLookupUrl = '';

    public string $cpfLookupAuthHeader = 'Authorization';

    public string $cpfLookupAuthToken = '';

    public int $cpfLookupTimeoutSeconds = 4;
}
