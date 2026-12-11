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

namespace App\Module\DetailedScheduling;

use App\Settings\ExtraModulesSettings;
use Novosga\Module\BaseModule;

/**
 * CimebDetailedSchedulingBundle
 *
 * Local modular NovoSGA bundle for hospital-grade detailed scheduling (CIMEB).
 */
class CimebDetailedSchedulingBundle extends BaseModule
{
    public function getKeyName(): string
    {
        return ExtraModulesSettings::MODULE_DETAILED_SCHEDULING;
    }

    public function getPath(): string
    {
        return __DIR__;
    }

    public function getIconName(): string
    {
        return 'calendar-check-o';
    }

    public function getDisplayName(): string
    {
        return 'module.name';
    }

    public function getHomeRoute(): string
    {
        return 'cimeb_scheduling_index';
    }

    public function getDescription(): ?string
    {
        return 'module.description';
    }

    public function getWebsite(): ?string
    {
        return null;
    }

    public function getAuthor(): ?string
    {
        return 'CIMEB';
    }
}
