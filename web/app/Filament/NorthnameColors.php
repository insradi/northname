<?php

namespace App\Filament;

use Filament\Support\Colors\Color;

/**
 * The admin's colours (P45), built from the storefront's tokens in resources/css/storefront.css, so the admin looks
 * like the rest of Northname. Filament picks the shades for text on coloured backgrounds to meet WCAG AA itself.
 *
 * - gray: the storefront's greens-and-slates. 50 is the light page (--ground), 200 the light lines (--line), 600 light
 *   muted text, 400 dark muted text, 800 dark lines, 900 dark cards (--surface) and 950 the dark page.
 * - primary: the accent. 600 is the light one (#1F5E8C), 400 the dark one, 100 and 900 its soft backgrounds.
 * - success: "ok", danger: "taken", each light at 600 and dark at 400.
 *
 * Buttons are solid 600 with near-white text, like the storefront's, only while 500 (their hover) also takes light
 * text; otherwise Filament falls back to a pale 400 with dark text. So 500 is kept dark enough that none of the dark
 * shades (800-950) reaches AA contrast on it: an in-between red (#C4654F) was just light enough for 950 to, which
 * made every danger button pale, hence #AE4F3A. AdminDesignTest checks all three.
 */
final class NorthnameColors
{
    public const GRAY = [
        50 => '#EDF1EF',
        100 => '#E1E7E5',
        200 => '#CAD4D2',
        300 => '#ADBBB9',
        400 => '#8FA1A4',
        500 => '#5F7075',
        600 => '#56676C',
        700 => '#3A4A50',
        800 => '#23343B',
        900 => '#121E24',
        950 => '#0C151A',
    ];

    public const PRIMARY = [
        50 => '#EEF4F9',
        100 => '#DCE8F0',
        200 => '#BCD4E7',
        300 => '#9CC4E3',
        400 => '#86BAE0',
        500 => '#2B6DA2',
        600 => '#1F5E8C',
        700 => '#1A4F76',
        800 => '#164161',
        900 => '#18303F',
        950 => '#0E2231',
    ];

    public const SUCCESS = [
        50 => '#EEF7F2',
        100 => '#DDEEE5',
        200 => '#BCE0CD',
        300 => '#9BD2B6',
        400 => '#7CC6A1',
        500 => '#2F7F5B',
        600 => '#2C7A57',
        700 => '#1F6446',
        800 => '#1A4F38',
        900 => '#15302A',
        950 => '#0E211C',
    ];

    public const DANGER = [
        50 => '#FAF1EE',
        100 => '#F2E1DC',
        200 => '#EBC4B8',
        300 => '#E7AE9E',
        400 => '#E39A86',
        500 => '#AE4F3A',
        600 => '#9B4332',
        700 => '#82372A',
        800 => '#6A2C22',
        900 => '#35201B',
        950 => '#26150F',
    ];

    /**
     * @return array<string, array<int, string>>
     */
    public static function all(): array
    {
        return [
            'gray' => self::GRAY,
            'primary' => self::PRIMARY,
            'info' => self::PRIMARY,
            'success' => self::SUCCESS,
            'danger' => self::DANGER,
            // The storefront has no amber; waiting and "needs a look" stay Filament's.
            'warning' => Color::Amber,
        ];
    }
}
