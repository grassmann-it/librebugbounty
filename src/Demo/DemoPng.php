<?php

declare(strict_types=1);

namespace App\Demo;

/** Draw a dummy browser capture entirely from local pixels. */
final class DemoPng
{
    public static function render(array $accent): string
    {
        $width = 1440;
        $height = 900;
        $rows = array_fill(0, $height, str_repeat("\xf2\xf5\xf8", $width));
        $rect = static function (int $x, int $y, int $w, int $h, string $pixel) use (&$rows): void {
            $strip = str_repeat($pixel, $w);
            for ($row = $y; $row < $y + $h; ++$row) {
                $rows[$row] = substr_replace($rows[$row], $strip, $x * 3, $w * 3);
            }
        };
        $blue = pack('C3', ...$accent);
        $ink = "\x24\x32\x44";
        $paper = "\xff\xff\xff";
        $rect(0, 0, 1440, 65, $ink);
        $rect(24, 20, 16, 16, $blue);
        $rect(65, 17, 1345, 31, "\x43\x53\x64");
        $rect(0, 66, 1440, 70, $paper);
        $rect(48, 90, 148, 22, $blue);
        $rect(0, 137, 214, 763, "\xe3\xea\xf1");
        foreach ([170, 218, 266, 314, 362] as $y) {
            $rect(38, $y, 134, 13, "\xa9\xb8\xc8");
        }
        foreach ([287, 481, 675] as $y) {
            $rect(267, $y, 680, 148, $paper);
            $rect(978, $y, 342, 148, $paper);
        }
        $rect(404, 305, 632, 258, $ink);
        $rect(404, 305, 632, 13, $blue);
        $rect(547, 459, 346, 13, "\xa9\xb8\xc8");
        $rect(651, 501, 138, 30, $blue);
        $letters = ['1110010100101001010011100', '1111110000111101000011111',
            '1000111011101011000110001', '0111010001100011000101110'];
        foreach ($letters as $letter => $pixels) {
            for ($i = 0; $i < 25; ++$i) {
                if ($pixels[$i] === '1') {
                    $rect(609 + $letter * 58 + ($i % 5) * 9, 370 + intdiv($i, 5) * 9, 9, 9, $paper);
                }
            }
        }
        $chunk = static fn (string $kind, string $data): string => pack('N', strlen($data)).$kind.$data.pack('N', crc32($kind.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress("\0".implode("\0", $rows), 7))
            .$chunk('IEND', '');
    }
}
