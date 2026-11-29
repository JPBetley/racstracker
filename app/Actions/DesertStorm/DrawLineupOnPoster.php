<?php

namespace App\Actions\DesertStorm;

use App\Enums\DesertStormSquad;
use App\Models\DesertStormMatch;
use Carbon\CarbonInterface;
use GdImage;
use RuntimeException;

/**
 * Draws a match's lineup under its squad's poster art, as a PNG ready to share.
 *
 * The art keeps a band across the top and fades into a dark panel that holds the
 * lineup, whose text grows or shrinks to fill it. All sizes scale off the poster's
 * width, so swapping in art of another resolution needs no changes here.
 */
class DrawLineupOnPoster
{
    /**
     * How much of the poster's height the art keeps above the lineup.
     */
    public const float ART_SHARE = 0.25;

    /**
     * The largest the lineup text may grow to fill a roomy panel, relative to its base size.
     */
    private const float MAX_TEXT_SCALE = 1.5;

    /**
     * Matches scripts the Latin face lacks, which are drawn with the Korean face instead.
     */
    private const string CJK_PATTERN = '/[\p{Hangul}\p{Han}\p{Hiragana}\p{Katakana}]/u';

    /**
     * @return string the finished image as PNG bytes
     */
    public function handle(DesertStormMatch $match): string
    {
        $squad = $match->squad;
        $matchOn = $match->match_on;
        $groups = $match->lineupGroups();

        $source = imagecreatefrompng($squad->posterPath());

        if (! $source instanceof GdImage) {
            throw new RuntimeException("The {$squad->label()} poster is not a PNG GD can read.");
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $unit = $width / 1000;

        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, true);
        imagefill($image, 0, 0, imagecolorallocate($image, 8, 8, 12));

        $bandBottom = (int) round($height * self::ART_SHARE);
        imagecopy($image, $source, 0, 0, 0, (int) round($height * $squad->posterArtOffset()), $width, $bandBottom);
        $this->fadeOut($image, $bandBottom, (int) round(140 * $unit));

        [$red, $green, $blue] = $squad->imageAccent();
        $accent = imagecolorallocate($image, $red, $green, $blue);
        $white = imagecolorallocate($image, 245, 245, 245);

        $margin = (int) round(40 * $unit);
        $panelTop = $bandBottom;
        $panelBottom = $height - $margin;

        imagefilledrectangle($image, $margin, $panelTop, $width - $margin, $panelTop + (int) round(8 * $unit), $accent);

        $padding = (int) round(36 * $unit);
        $left = $margin + $padding;
        $maxWidth = $width - 2 * ($margin + $padding);
        $available = $panelBottom - $panelTop - 2 * $padding;

        $scale = self::MAX_TEXT_SCALE;

        while ($scale > 0.5 && $this->layout($groups, $unit * $scale, $maxWidth, $squad, $matchOn)['height'] > $available) {
            $scale -= 0.05;
        }

        $layout = $this->layout($groups, $unit * $scale, $maxWidth, $squad, $matchOn);
        $y = $panelTop + $padding + (int) round(($available - $layout['height']) / 2);

        foreach ($layout['lines'] as $line) {
            $y += $line['ascent'];
            $x = $left;

            foreach ($line['runs'] as $run) {
                imagettftext($image, $run['size'], 0, (int) $x, (int) $y, $run['accent'] ? $accent : $white, $run['font'], $run['text']);
                $x += $run['width'];
            }

            $y += $line['after'];
        }

        ob_start();
        imagepng($image, null, 6);

        return (string) ob_get_clean();
    }

    /**
     * Fade the art band's lower edge into the panel's dark background.
     */
    private function fadeOut(GdImage $image, int $bottom, int $depth): void
    {
        $width = imagesx($image);

        for ($row = 0; $row < $depth; $row++) {
            $alpha = (int) round(127 * (1 - ($row + 1) / $depth));
            imageline($image, 0, $bottom - $depth + $row, $width - 1, $bottom - $depth + $row, imagecolorallocatealpha($image, 8, 8, 12, $alpha));
        }
    }

    /**
     * Break the lineup into drawable lines at a given scale, and measure how tall they stand.
     *
     * @param  array<string, list<string>>  $groups
     * @return array{height: float, lines: list<array{ascent: float, after: float, runs: list<array{text: string, font: string, size: float, width: float, accent: bool}>}>}
     */
    private function layout(array $groups, float $unit, int $maxWidth, DesertStormSquad $squad, CarbonInterface $matchOn): array
    {
        $titleSize = 64 * $unit;
        $subtitleSize = 26 * $unit;
        $headingSize = 30 * $unit;
        $nameSize = 25 * $unit;
        $separator = '   ·   ';

        $lines = [
            ['ascent' => $titleSize, 'after' => 14 * $unit, 'runs' => [$this->run(mb_strtoupper($squad->label()), $this->displayFont(), $titleSize, true)]],
            ['ascent' => $subtitleSize, 'after' => 34 * $unit, 'runs' => [$this->run('DESERT STORM  ·  '.mb_strtoupper($matchOn->format('D M j')), $this->displayFont(), $subtitleSize, false)]],
        ];

        foreach ($groups as $assignment => $players) {
            $lines[] = ['ascent' => $headingSize, 'after' => 12 * $unit, 'runs' => [$this->run(mb_strtoupper($assignment), $this->displayFont(), $headingSize, true)]];

            $runs = [];
            $lineWidth = 0.0;

            foreach ($players as $index => $player) {
                $name = $this->run($player, $this->fontFor($player), $nameSize, false);
                $gap = $index === 0 ? null : $this->run($separator, $this->textFont(), $nameSize, true);
                $needed = $name['width'] + ($gap['width'] ?? 0);

                if ($runs !== [] && $lineWidth + $needed > $maxWidth) {
                    $lines[] = ['ascent' => $nameSize, 'after' => 10 * $unit, 'runs' => $runs];
                    $runs = [];
                    $lineWidth = 0.0;
                    $gap = null;
                }

                if ($gap !== null) {
                    $runs[] = $gap;
                }

                $runs[] = $name;
                $lineWidth += $name['width'] + ($gap['width'] ?? 0);
            }

            $lines[] = ['ascent' => $nameSize, 'after' => 28 * $unit, 'runs' => $runs];
        }

        $lines[array_key_last($lines)]['after'] = 0;

        return [
            'height' => array_sum(array_map(fn (array $line): float => $line['ascent'] + $line['after'], $lines)),
            'lines' => $lines,
        ];
    }

    /**
     * @return array{text: string, font: string, size: float, width: float, accent: bool}
     */
    private function run(string $text, string $font, float $size, bool $accent): array
    {
        $box = imagettfbbox($size, 0, $font, $text);

        return ['text' => $text, 'font' => $font, 'size' => $size, 'width' => (float) ($box[2] - $box[0]), 'accent' => $accent];
    }

    private function fontFor(string $text): string
    {
        return preg_match(self::CJK_PATTERN, $text) === 1
            ? resource_path('fonts/NotoSansKR-Bold.otf')
            : $this->textFont();
    }

    private function textFont(): string
    {
        return resource_path('fonts/NotoSans-Bold.ttf');
    }

    private function displayFont(): string
    {
        return resource_path('fonts/Anton-Regular.ttf');
    }
}
