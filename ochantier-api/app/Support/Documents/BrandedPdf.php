<?php

namespace App\Support\Documents;

/**
 * PDF A4 aux couleurs d’O’Chantier pour les devis, factures et reçus : logo, titre vert, cadres arrondis, tableau à
 * en-tête vert, totaux alignés à droite. Sans dépendance externe ; une nouvelle page commence quand la précédente est
 * pleine (l’en-tête d’un tableau coupé est répété).
 *
 * Le texte est encodé en Windows-1252 (accents français, apostrophe typographique, espace insécable) ; les largeurs
 * viennent des métriques Helvetica, pour l’alignement à droite et le retour à la ligne.
 */
class BrandedPdf
{
    private const WIDTH = 595;

    private const HEIGHT = 842;

    private const LEFT = 48;

    private const RIGHT = 547;

    private const TOP = 794;

    private const BOTTOM = 60;

    private const GREEN = [0.118, 0.557, 0.353];

    private const GREEN_LIGHT = [0.863, 0.949, 0.898];

    private const INK = [0.122, 0.161, 0.216];

    private const MUTED = [0.420, 0.447, 0.502];

    private const BORDER = [0.851, 0.871, 0.890];

    /**
     * Largeurs Helvetica / Helvetica-Bold (millièmes d’em) des caractères 32 à 126.
     */
    private const REGULAR = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    private const BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];

    /**
     * Largeurs des caractères accentués et typographiques courants (Windows-1252) : [normal, gras].
     */
    private const EXTENDED = [
        0x91 => [222, 278], 0x92 => [222, 278], 0x93 => [333, 500], 0x94 => [333, 500], 0x95 => [350, 350], 0x96 => [556, 556], 0x97 => [1000, 1000],
        0xA0 => [278, 278], 0xAB => [556, 556], 0xB0 => [400, 400], 0xB7 => [278, 278], 0xBB => [556, 556], 0xD7 => [584, 584],
        0xC0 => [667, 722], 0xC7 => [722, 722], 0xC9 => [667, 667], 0xC8 => [667, 667], 0xCA => [667, 667],
        0xE0 => [556, 556], 0xE2 => [556, 556], 0xE7 => [500, 556], 0xE8 => [556, 556], 0xE9 => [556, 556], 0xEA => [556, 556],
        0xEB => [556, 556], 0xEE => [278, 278], 0xEF => [278, 278], 0xF4 => [556, 611], 0xF9 => [556, 611], 0xFB => [556, 611],
    ];

    /**
     * @var list<string> flux de contenu de chaque page
     */
    private array $pages = [''];

    private float $y = self::TOP;

    /**
     * Logo à gauche ; à droite le titre du document en vert puis ses références, en gris.
     *
     * @param  list<string>  $meta
     */
    public function header(string $title, array $meta = []): static
    {
        $logo = $this->logo();
        $height = 17;
        $this->draw(sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /Logo Do Q\n", $height * $logo['width'] / $logo['height'], $height, self::LEFT, self::TOP - 16));
        $this->rightText(self::RIGHT, self::TOP - 14, 20, true, self::GREEN, $title);

        $y = self::TOP - 32;

        foreach ($meta as $line) {
            $this->rightText(self::RIGHT, $y, 8.5, false, self::MUTED, $line);
            $y -= 11;
        }

        $this->y = $y - 12;

        return $this;
    }

    /**
     * Deux cadres côte à côte (émetteur et destinataire, professionnel et chantier…), de même hauteur.
     *
     * @param  array{title: string, lines: list<string>}  $left
     * @param  array{title: string, lines: list<string>}  $right
     */
    public function parties(array $left, array $right): static
    {
        $width = (self::RIGHT - self::LEFT - 12) / 2;
        $left['lines'] = $this->wrapAll($left['lines'], 8.5, false, $width - 18);
        $right['lines'] = $this->wrapAll($right['lines'], 8.5, false, $width - 18);
        $height = 27 + max(count($left['lines']), count($right['lines']), 1) * 11;

        $this->ensureRoom($height);
        $this->panel(self::LEFT, $width, $height, $left['title'], $left['lines']);
        $this->panel(self::LEFT + $width + 12, $width, $height, $right['title'], $right['lines']);
        $this->y -= $height + 16;

        return $this;
    }

    /**
     * Tableau à en-tête vert. La première colonne se répartit la largeur restante et passe à la ligne ; les
     * autres ont une largeur fixe.
     *
     * @param  list<array{label: string, width?: float, align?: 'left'|'right'}>  $columns
     * @param  list<list<string>>  $rows
     */
    public function table(array $columns, array $rows): static
    {
        $fixed = array_sum(array_map(fn (array $column) => $column['width'] ?? 0, array_slice($columns, 1)));
        $columns[0]['width'] = self::RIGHT - self::LEFT - $fixed;
        $top = $this->tableHeader($columns);

        foreach ($rows as $index => $row) {
            $lines = $this->wrap((string) $row[0], 8.5, false, $columns[0]['width'] - 16);
            $height = 9 + count($lines) * 11;

            if ($this->y - $height < self::BOTTOM) {
                $this->roundedRect(self::LEFT, $this->y, self::RIGHT - self::LEFT, $top - $this->y, stroke: self::BORDER);
                $this->newPage();
                $top = $this->tableHeader($columns);
            }

            $x = self::LEFT;

            foreach ($columns as $i => $column) {
                $cell = $i === 0 ? $lines : [(string) ($row[$i] ?? '')];

                foreach ($cell as $n => $text) {
                    $baseline = $this->y - 13 - $n * 11;
                    ($column['align'] ?? 'left') === 'right'
                        ? $this->rightText($x + $column['width'] - 8, $baseline, 8.5, false, self::INK, $text)
                        : $this->text($x + 8, $baseline, 8.5, false, self::INK, $text);
                }

                $x += $column['width'];
            }

            $this->y -= $height;

            if ($index < count($rows) - 1) {
                $this->line(self::LEFT, $this->y, self::RIGHT, $this->y);
            }
        }

        $this->roundedRect(self::LEFT, $this->y, self::RIGHT - self::LEFT, $top - $this->y, stroke: self::BORDER);
        $this->y -= 12;

        return $this;
    }

    /**
     * Totaux alignés à droite, sous le tableau ; la dernière ligne (le total dû) est en vert.
     *
     * @param  list<array{0: string, 1: string}>  $rows
     */
    public function totals(array $rows): static
    {
        $this->ensureRoom(count($rows) * 15);

        foreach (array_values($rows) as $index => [$label, $value]) {
            $last = $index === count($rows) - 1;
            $this->text(self::RIGHT - 220, $this->y - 9, 9, true, self::INK, $label);
            $this->rightText(self::RIGHT - 8, $this->y - 9, $last ? 10 : 9, true, $last ? self::GREEN : self::INK, $value);
            $this->y -= 15;
        }

        $this->y -= 12;

        return $this;
    }

    /**
     * Cadre pleine largeur : titre en petites capitales puis lignes (conditions, mode de paiement…).
     *
     * @param  list<string>  $lines
     */
    public function box(string $title, array $lines): static
    {
        $lines = $this->wrapAll(array_values(array_filter($lines, fn (string $line) => $line !== '')), 8.5, false, self::RIGHT - self::LEFT - 18);
        $height = 27 + max(count($lines), 1) * 11;

        $this->ensureRoom($height);
        $this->panel(self::LEFT, self::RIGHT - self::LEFT, $height, $title, $lines);
        $this->y -= $height + 14;

        return $this;
    }

    /**
     * Paragraphe pleine largeur, en gris s’il est secondaire.
     */
    public function paragraph(string $text, float $size = 8.5, bool $muted = false): static
    {
        foreach ($this->wrap($text, $size, false, self::RIGHT - self::LEFT) as $line) {
            $this->ensureRoom($size + 4);
            $this->text(self::LEFT, $this->y - $size, $size, false, $muted ? self::MUTED : self::INK, $line);
            $this->y -= $size + 4;
        }

        $this->y -= 4;

        return $this;
    }

    public function space(float $height = 10): static
    {
        $this->y -= $height;

        return $this;
    }

    public function render(): string
    {
        $count = count($this->pages);
        $fonts = 3 + 2 * $count;
        $image = $fonts + 2;
        $kids = implode(' ', array_map(fn (int $i) => (3 + 2 * $i).' 0 R', array_keys($this->pages)));
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids ['.$kids.'] /Count '.$count.' >>',
        ];

        foreach ($this->pages as $i => $content) {
            if ($count > 1) {
                $content .= $this->textOperator(self::RIGHT - $this->width('Page '.($i + 1).' / '.$count, 7.5, false), 32, 7.5, false, self::MUTED, 'Page '.($i + 1).' / '.$count);
            }

            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 '.self::WIDTH.' '.self::HEIGHT.'] /Contents '.(4 + 2 * $i).' 0 R '
                .'/Resources << /Font << /F1 '.$fonts.' 0 R /F2 '.($fonts + 1).' 0 R >> /XObject << /Logo '.$image.' 0 R >> >> >>';
            $objects[] = '<< /Length '.strlen($content)." >>\nstream\n".$content.'endstream';
        }

        $logo = $this->logo();
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[] = '<< /Type /XObject /Subtype /Image /Width '.$logo['width'].' /Height '.$logo['height']
            .' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '.strlen($logo['data'])." >>\nstream\n".$logo['data']."\nendstream";

        $pdf = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    /**
     * @param  list<array{label: string, width: float, align?: string}>  $columns
     * @return float haut du tableau sur la page
     */
    private function tableHeader(array $columns): float
    {
        $this->ensureRoom(40);
        $top = $this->y;
        $this->roundedRect(self::LEFT, $this->y - 20, self::RIGHT - self::LEFT, 20, fill: self::GREEN_LIGHT, radius: 4, flatBottom: true);
        $x = self::LEFT;

        foreach ($columns as $column) {
            ($column['align'] ?? 'left') === 'right'
                ? $this->rightText($x + $column['width'] - 8, $this->y - 13, 8.5, true, self::INK, $column['label'])
                : $this->text($x + 8, $this->y - 13, 8.5, true, self::INK, $column['label']);
            $x += $column['width'];
        }

        $this->y -= 20;

        return $top;
    }

    /**
     * @param  list<string>  $lines
     */
    private function panel(float $x, float $width, float $height, string $title, array $lines): void
    {
        $top = $this->y;
        $this->roundedRect($x, $top - $height, $width, $height, stroke: self::BORDER);
        $this->text($x + 9, $top - 15, 7.5, true, self::MUTED, mb_strtoupper($title));

        foreach ($lines as $n => $line) {
            $this->text($x + 9, $top - 28 - $n * 11, 8.5, false, self::INK, $line);
        }
    }

    private function newPage(): void
    {
        $this->pages[] = '';
        $this->y = self::TOP;
    }

    private function ensureRoom(float $height): void
    {
        if ($this->y - $height < self::BOTTOM) {
            $this->newPage();
        }
    }

    private function draw(string $operators): void
    {
        $this->pages[array_key_last($this->pages)] .= $operators;
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $color
     */
    private function text(float $x, float $y, float $size, bool $bold, array $color, string $text): void
    {
        $this->draw($this->textOperator($x, $y, $size, $bold, $color, $text));
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $color
     */
    private function rightText(float $right, float $y, float $size, bool $bold, array $color, string $text): void
    {
        $this->text($right - $this->width($text, $size, $bold), $y, $size, $bold, $color, $text);
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $color
     */
    private function textOperator(float $x, float $y, float $size, bool $bold, array $color, string $text): string
    {
        return sprintf("BT %.3F %.3F %.3F rg /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", ...[...$color, $bold ? 'F2' : 'F1', $size, $x, $y, $this->escape($text)]);
    }

    private function line(float $x1, float $y1, float $x2, float $y2): void
    {
        $this->draw(sprintf("%.3F %.3F %.3F RG 0.6 w %.2F %.2F m %.2F %.2F l S\n", ...[...self::BORDER, $x1, $y1, $x2, $y2]));
    }

    /**
     * Rectangle aux coins arrondis, rempli ou tracé ; $flatBottom garde les coins du bas droits (en-tête de tableau).
     *
     * @param  array{0: float, 1: float, 2: float}|null  $fill
     * @param  array{0: float, 1: float, 2: float}|null  $stroke
     */
    private function roundedRect(float $x, float $y, float $width, float $height, ?array $fill = null, ?array $stroke = null, float $radius = 5, bool $flatBottom = false): void
    {
        $r = min($radius, $height / 2, $width / 2);
        $k = 0.5523 * $r;
        $bottom = $flatBottom ? 0 : $r;
        $kb = $flatBottom ? 0 : $k;
        $path = sprintf('%.2F %.2F m %.2F %.2F l ', $x + $bottom, $y, $x + $width - $bottom, $y)
            .sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x + $width - $bottom + $kb, $y, $x + $width, $y + $bottom - $kb, $x + $width, $y + $bottom)
            .sprintf('%.2F %.2F l ', $x + $width, $y + $height - $r)
            .sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x + $width, $y + $height - $r + $k, $x + $width - $r + $k, $y + $height, $x + $width - $r, $y + $height)
            .sprintf('%.2F %.2F l ', $x + $r, $y + $height)
            .sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c ', $x + $r - $k, $y + $height, $x, $y + $height - $r + $k, $x, $y + $height - $r)
            .sprintf('%.2F %.2F l ', $x, $y + $bottom)
            .sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c h ', $x, $y + $bottom - $kb, $x + $bottom - $kb, $y, $x + $bottom, $y);

        if ($fill) {
            $this->draw(sprintf('%.3F %.3F %.3F rg ', ...$fill).$path."f\n");
        }

        if ($stroke) {
            $this->draw(sprintf('%.3F %.3F %.3F RG 0.8 w ', ...$stroke).$path."S\n");
        }
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function wrapAll(array $lines, float $size, bool $bold, float $width): array
    {
        return array_merge(...array_map(fn (string $line) => $this->wrap($line, $size, $bold, $width), $lines ?: ['']));
    }

    /**
     * Coupe le texte aux espaces pour tenir dans $width ; l’espace insécable ne coupe jamais.
     *
     * @return list<string>
     */
    private function wrap(string $text, float $size, bool $bold, float $width): array
    {
        $lines = [];

        foreach (preg_split('/\R/u', $text) as $paragraph) {
            $current = '';

            foreach (explode(' ', $paragraph) as $word) {
                $candidate = $current === '' ? $word : $current.' '.$word;

                if ($current !== '' && $this->width($candidate, $size, $bold) > $width) {
                    $lines[] = $current;
                    $current = $word;
                } else {
                    $current = $candidate;
                }
            }

            $lines[] = $current;
        }

        return $lines;
    }

    private function width(string $text, float $size, bool $bold): float
    {
        $total = 0;

        foreach (str_split($this->encode($text)) as $char) {
            $code = ord($char);
            $total += match (true) {
                $code >= 32 && $code <= 126 => ($bold ? self::BOLD : self::REGULAR)[$code - 32],
                isset(self::EXTENDED[$code]) => self::EXTENDED[$code][$bold ? 1 : 0],
                default => 556,
            };
        }

        return $total * $size / 1000;
    }

    private function encode(string $text): string
    {
        return mb_convert_encoding(str_replace(['→', '≥'], ['->', '>='], $text), 'Windows-1252', 'UTF-8');
    }

    private function escape(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $this->encode($text));
    }

    /**
     * @return array{data: string, width: int, height: int}
     */
    private function logo(): array
    {
        static $logo = null;

        if ($logo === null) {
            $path = resource_path('pdf/logo.jpg');
            [$width, $height] = getimagesize($path);
            $logo = ['data' => (string) file_get_contents($path), 'width' => $width, 'height' => $height];
        }

        return $logo;
    }
}
