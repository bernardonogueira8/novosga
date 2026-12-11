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

namespace App\Service;

use App\Settings\PainelExtendedSettings;
use Novosga\Entity\PainelInterface;
use Novosga\Repository\PainelMetadataRepositoryInterface;
use Novosga\Settings\PainelSettings;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Persists extended TV panel settings (media, audio, TTS, themes) per Painel in paineis_metadata.
 */
class PainelExtendedSettingsService
{
    public const NAMESPACE = 'cimeb.panel';
    public const NAME = 'extended_settings';

    /** @var array<string,string> */
    public const ALERTS = [
        'ekiga-vm.wav' => 'Padrão (Ekiga)',
        'airport-bingbong.wav' => 'Aeroporto (Bing-bong)',
        'ding-dong.wav' => 'Ding-dong',
        'doorbell-bingbong.wav' => 'Campainha (Bing-bong)',
        'infobleep.wav' => 'Info bleep',
        'quito-mariscal-sucre.wav' => 'Quito Mariscal Sucre',
        'toydoorbell.wav' => 'Campainha suave',
    ];

    public function __construct(
        private readonly PainelMetadataRepositoryInterface $metadataRepository,
        private readonly NormalizerInterface $normalizer,
        private readonly DenormalizerInterface $denormalizer,
    ) {
    }

    public function load(PainelInterface $painel): PainelExtendedSettings
    {
        $meta = $this->metadataRepository->get($painel, self::NAMESPACE, self::NAME);
        $raw = $meta?->getValue();

        if (!is_array($raw)) {
            return new PainelExtendedSettings();
        }

        /** @var PainelExtendedSettings $settings */
        $settings = $this->denormalizer->denormalize($raw, PainelExtendedSettings::class);

        return $settings;
    }

    public function save(PainelInterface $painel, PainelExtendedSettings $settings): void
    {
        $settings->locale = in_array($settings->locale, ['pt_BR', 'en', 'es'], true) ? $settings->locale : 'pt_BR';
        $settings->mediaType = in_array($settings->mediaType, [
            PainelExtendedSettings::MEDIA_SLIDES,
            PainelExtendedSettings::MEDIA_IPTV,
            PainelExtendedSettings::MEDIA_VIDEO,
            PainelExtendedSettings::MEDIA_YOUTUBE,
            PainelExtendedSettings::MEDIA_IFRAME,
        ], true) ? $settings->mediaType : PainelExtendedSettings::MEDIA_SLIDES;
        $settings->mediaInterval = max(3, min(120, $settings->mediaInterval));
        if (!array_key_exists($settings->alert, self::ALERTS)) {
            $settings->alert = 'ekiga-vm.wav';
        }

        $value = $this->normalizer->normalize($settings);
        $this->metadataRepository->set($painel, self::NAMESPACE, self::NAME, $value);
    }

    /**
     * Merges native PainelSettings with extended settings into a flat JS config payload.
     *
     * @return array<string,mixed>
     */
    public function toFrontendConfig(
        PainelInterface $painel,
        PainelSettings $native,
        PainelExtendedSettings $ext,
    ): array {
        $footerText = trim($ext->footerText) !== ''
            ? trim($ext->footerText)
            : (string) ($painel->getUnidade()?->getNome() ?? $painel->getNome() ?? 'Unidade de Saúde');

        return [
            'locale' => $ext->locale,
            'logo' => trim((string) $native->logo),
            'footerText' => $footerText,
            'showPatientName' => $ext->showPatientName,
            'pageBgColorNormal' => $ext->pageBgColorNormal ?: ($native->corFundoDestaque ?: '#F8FAFC'),
            'pageFontColorNormal' => $ext->pageFontColorNormal ?: '#0F172A',
            'pageBgColorPriority' => $ext->pageBgColorPriority ?: '#FEF2F2',
            'pageFontColorPriority' => $ext->pageFontColorPriority ?: '#7F1D1D',
            'featuredFontColorNormal' => $ext->featuredFontColorNormal ?: '#0F172A',
            'featuredFontColorPriority' => $ext->featuredFontColorPriority ?: '#991B1B',
            'historyFontColorNormal' => $ext->historyFontColorNormal ?: '#0F172A',
            'historyFontColorPriority' => $ext->historyFontColorPriority ?: '#B91C1C',
            'sidebarBgColorNormal' => $ext->sidebarBgColorNormal ?: ($native->corFundoHistorico ?: '#EFF4F9'),
            'sidebarFontColorNormal' => $ext->sidebarFontColorNormal ?: '#0F172A',
            'sidebarBgColorPriority' => $ext->sidebarBgColorPriority ?: ($native->corFundoHistorico ?: '#EFF4F9'),
            'sidebarFontColorPriority' => $ext->sidebarFontColorPriority ?: '#0F172A',
            'footerBgColorNormal' => $ext->footerBgColorNormal ?: ($native->corFundoRodape ?: '#FFFFFF'),
            'footerFontColorNormal' => $ext->footerFontColorNormal ?: '#0F172A',
            'footerBgColorPriority' => $ext->footerBgColorPriority ?: ($native->corFundoRodape ?: '#FFFFFF'),
            'footerFontColorPriority' => $ext->footerFontColorPriority ?: '#0F172A',
            'clockBgColorNormal' => $ext->clockBgColorNormal ?: ($native->corFundoRelogio ?: '#E2ECF5'),
            'clockFontColorNormal' => $ext->clockFontColorNormal ?: '#0F172A',
            'clockBgColorPriority' => $ext->clockBgColorPriority ?: ($native->corFundoRelogio ?: '#E2ECF5'),
            'clockFontColorPriority' => $ext->clockFontColorPriority ?: '#0F172A',
            'mediaEnabled' => $ext->mediaEnabled,
            'mediaType' => $ext->mediaType,
            'mediaUrl' => $ext->mediaUrl,
            'mediaChannelName' => $ext->mediaChannelName,
            'mediaSlides' => $ext->mediaSlides,
            'mediaInterval' => $ext->mediaInterval,
            'mediaMuted' => $ext->mediaMuted,
            'alert' => $ext->alert,
            'speech' => $ext->speech,
        ];
    }

    /**
     * @return array<int,array{id:string,name:string,swatch:string[],colors:array<string,string>}>
     */
    public function colorPresets(): array
    {
        return [
            [
                'id' => 'public-health-light',
                'name' => 'Saúde Pública Claro (Padrão)',
                'swatch' => ['#F8FAFC', '#EFF4F9'],
                'colors' => [
                    'pageBgColorNormal' => '#F8FAFC',
                    'pageFontColorNormal' => '#0F172A',
                    'pageBgColorPriority' => '#FEF2F2',
                    'pageFontColorPriority' => '#7F1D1D',
                    'featuredFontColorNormal' => '#0F172A',
                    'featuredFontColorPriority' => '#991B1B',
                    'historyFontColorNormal' => '#0F172A',
                    'historyFontColorPriority' => '#B91C1C',
                    'sidebarBgColorNormal' => '#EFF4F9',
                    'sidebarFontColorNormal' => '#0F172A',
                    'sidebarBgColorPriority' => '#EFF4F9',
                    'sidebarFontColorPriority' => '#0F172A',
                    'footerBgColorNormal' => '#FFFFFF',
                    'footerFontColorNormal' => '#0F172A',
                    'footerBgColorPriority' => '#FFFFFF',
                    'footerFontColorPriority' => '#0F172A',
                    'clockBgColorNormal' => '#E2ECF5',
                    'clockFontColorNormal' => '#0F172A',
                    'clockBgColorPriority' => '#E2ECF5',
                    'clockFontColorPriority' => '#0F172A',
                ],
            ],
            [
                'id' => 'health-mint-light',
                'name' => 'Clínico Verde Claro',
                'swatch' => ['#F8FAFC', '#ECFDF5'],
                'colors' => [
                    'pageBgColorNormal' => '#F8FAFC',
                    'pageFontColorNormal' => '#064E3B',
                    'pageBgColorPriority' => '#FEF2F2',
                    'pageFontColorPriority' => '#7F1D1D',
                    'featuredFontColorNormal' => '#064E3B',
                    'featuredFontColorPriority' => '#991B1B',
                    'historyFontColorNormal' => '#064E3B',
                    'historyFontColorPriority' => '#B91C1C',
                    'sidebarBgColorNormal' => '#ECFDF5',
                    'sidebarFontColorNormal' => '#064E3B',
                    'sidebarBgColorPriority' => '#ECFDF5',
                    'sidebarFontColorPriority' => '#064E3B',
                    'footerBgColorNormal' => '#FFFFFF',
                    'footerFontColorNormal' => '#064E3B',
                    'footerBgColorPriority' => '#FFFFFF',
                    'footerFontColorPriority' => '#064E3B',
                    'clockBgColorNormal' => '#D1FAE5',
                    'clockFontColorNormal' => '#064E3B',
                    'clockBgColorPriority' => '#D1FAE5',
                    'clockFontColorPriority' => '#064E3B',
                ],
            ],
            [
                'id' => 'clinical-mixed',
                'name' => 'Claro + Lateral Escura',
                'swatch' => ['#F5F7FA', '#0F172A'],
                'colors' => [
                    'pageBgColorNormal' => '#F5F7FA',
                    'pageFontColorNormal' => '#0F172A',
                    'pageBgColorPriority' => '#FEF2F2',
                    'pageFontColorPriority' => '#7F1D1D',
                    'featuredFontColorNormal' => '#0F172A',
                    'featuredFontColorPriority' => '#991B1B',
                    'historyFontColorNormal' => '#F8FAFC',
                    'historyFontColorPriority' => '#FBBF24',
                    'sidebarBgColorNormal' => '#0F172A',
                    'sidebarFontColorNormal' => '#F8FAFC',
                    'sidebarBgColorPriority' => '#0F172A',
                    'sidebarFontColorPriority' => '#F8FAFC',
                    'footerBgColorNormal' => '#FFFFFF',
                    'footerFontColorNormal' => '#0F172A',
                    'footerBgColorPriority' => '#FFFFFF',
                    'footerFontColorPriority' => '#0F172A',
                    'clockBgColorNormal' => '#1E293B',
                    'clockFontColorNormal' => '#F8FAFC',
                    'clockBgColorPriority' => '#1E293B',
                    'clockFontColorPriority' => '#F8FAFC',
                ],
            ],
        ];
    }
}
