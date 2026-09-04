<?php

declare(strict_types=1);

namespace App\Services;

final class Code128Barcode
{
    /** @var list<string> */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    public function svgDataUri(string $value, int $height = 52): ?string
    {
        $symbols = $this->symbols(trim($value));

        if ($symbols === null) {
            return null;
        }

        $quietZone = 10;
        $x = $quietZone;
        $bars = '';

        foreach ($symbols as $symbol) {
            $pattern = self::PATTERNS[$symbol];

            foreach (str_split($pattern) as $index => $moduleWidth) {
                $width = (int) $moduleWidth;

                if ($index % 2 === 0) {
                    $bars .= sprintf('<rect x="%d" y="0" width="%d" height="%d"/>', $x, $width, $height);
                }

                $x += $width;
            }
        }

        $totalWidth = $x + $quietZone;
        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %d %d" preserveAspectRatio="none"><rect width="100%%" height="100%%" fill="#fff"/><g fill="#000">%s</g></svg>',
            $totalWidth,
            $height,
            $bars,
        );

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** @return list<int>|null */
    private function symbols(string $value): ?array
    {
        if ($value === '' || preg_match('/[^\x20-\x7E]/', $value)) {
            return null;
        }

        if (ctype_digit($value) && strlen($value) >= 4) {
            $symbols = [];

            if (strlen($value) % 2 === 0) {
                $start = 105;
                $symbols[] = $start;
            } else {
                $start = 104;
                $symbols[] = $start;
                $symbols[] = ord($value[0]) - 32;
                $symbols[] = 99;
                $value = substr($value, 1);
            }

            foreach (str_split($value, 2) as $pair) {
                $symbols[] = (int) $pair;
            }
        } else {
            $start = 104;
            $symbols = [$start];

            foreach (str_split($value) as $character) {
                $symbols[] = ord($character) - 32;
            }
        }

        $checksum = $start;

        foreach (array_slice($symbols, 1) as $position => $symbol) {
            $checksum += $symbol * ($position + 1);
        }

        $symbols[] = $checksum % 103;
        $symbols[] = 106;

        return $symbols;
    }
}
