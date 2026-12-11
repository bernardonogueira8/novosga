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
 * Extended visual, media, and audio settings for a NovoSGA TV Panel (ported from panel-app).
 */
final class PainelExtendedSettings
{
    public const MEDIA_SLIDES = 'slides';
    public const MEDIA_IPTV = 'iptv';
    public const MEDIA_VIDEO = 'video';
    public const MEDIA_YOUTUBE = 'youtube';
    public const MEDIA_IFRAME = 'iframe';

    public string $locale = 'pt_BR';
    public string $footerText = '';
    public bool $showPatientName = true;

    // Normal / Priority color palette (default: Saúde Pública Claro)
    public string $pageBgColorNormal = '#F8FAFC';
    public string $pageFontColorNormal = '#0F172A';
    public string $pageBgColorPriority = '#FEF2F2';
    public string $pageFontColorPriority = '#7F1D1D';
    public string $featuredFontColorNormal = '#0F172A';
    public string $featuredFontColorPriority = '#991B1B';
    public string $historyFontColorNormal = '#0F172A';
    public string $historyFontColorPriority = '#B91C1C';
    public string $sidebarBgColorNormal = '#EFF4F9';
    public string $sidebarFontColorNormal = '#0F172A';
    public string $sidebarBgColorPriority = '#EFF4F9';
    public string $sidebarFontColorPriority = '#0F172A';
    public string $footerBgColorNormal = '#FFFFFF';
    public string $footerFontColorNormal = '#0F172A';
    public string $footerBgColorPriority = '#FFFFFF';
    public string $footerFontColorPriority = '#0F172A';
    public string $clockBgColorNormal = '#E2ECF5';
    public string $clockFontColorNormal = '#0F172A';
    public string $clockBgColorPriority = '#E2ECF5';
    public string $clockFontColorPriority = '#0F172A';

    // Media area (16:9 top-right)
    public bool $mediaEnabled = true;
    public string $mediaType = self::MEDIA_SLIDES;
    public string $mediaUrl = '';
    public string $mediaChannelName = '';
    public string $mediaPlaylistUrl = '';
    public string $mediaSlides = '';
    public int $mediaInterval = 10;
    public bool $mediaMuted = true;

    // Sound & Web Speech
    public string $alert = 'ekiga-vm.wav';
    public bool $speech = true;
}
