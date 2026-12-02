<?php

namespace Tests\Unit;

use App\Support\Documents\BrandedPdf;
use Tests\TestCase;

class BrandedPdfTest extends TestCase
{
    public function test_a_quote_fits_on_one_page_with_the_logo(): void
    {
        $pdf = (new BrandedPdf)
            ->header('DEVIS', ['N° DV-2026-0001 — version 1', 'Statut : Envoyé'])
            ->parties(['title' => 'Professionnel', 'lines' => ['Yao Serge Koffi']], ['title' => 'Chantier', 'lines' => ['Villa R+1']])
            ->table([['label' => 'Désignation'], ['label' => 'Total', 'width' => 100, 'align' => 'right']], [['Design', "20\u{00A0}FCFA"]])
            ->totals([['Total TTC', "24\u{00A0}FCFA"]])
            ->box('Durée et conditions', ['Durée des travaux : 5 jours'])
            ->render();

        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('/Kids [3 0 R] /Count 1', $pdf);
        $this->assertStringContainsString('/XObject << /Logo 7 0 R >>', $pdf);
        $this->assertStringContainsString('/Filter /DCTDecode', $pdf);
        $this->assertStringContainsString('(DEVIS)', $pdf);
        $this->assertStringContainsString('(PROFESSIONNEL)', $pdf);
        $this->assertStringNotContainsString('(Page 1 / 1)', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
    }

    public function test_a_long_table_continues_on_a_new_page_with_its_header(): void
    {
        $pdf = (new BrandedPdf)->header('DEVIS')->table(
            [['label' => 'Désignation'], ['label' => 'Total', 'width' => 100, 'align' => 'right']],
            array_map(fn (int $i) => ['Ligne '.$i, $i.' FCFA'], range(1, 60)),
        )->render();

        $this->assertStringContainsString('/Kids [3 0 R 5 0 R] /Count 2', $pdf);
        $this->assertSame(2, substr_count($pdf, '(D'.mb_convert_encoding('é', 'Windows-1252', 'UTF-8').'signation)'));
        $this->assertStringContainsString('(Page 2 / 2)', $pdf);
        $this->assertStringContainsString('(Ligne 60)', $pdf);
    }

    public function test_long_text_wraps_inside_its_box(): void
    {
        $pdf = (new BrandedPdf)->box('Conditions', [str_repeat('Acompte de 30 % à la commande ', 12)])->render();

        // Le titre du cadre, puis au moins trois lignes de texte.
        $this->assertGreaterThanOrEqual(4, substr_count($pdf, ') Tj ET'));
        $this->assertStringContainsString('(CONDITIONS)', $pdf);
    }
}
