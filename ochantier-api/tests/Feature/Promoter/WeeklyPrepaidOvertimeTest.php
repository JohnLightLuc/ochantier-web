<?php

namespace Tests\Feature\Promoter;

use App\Models\Mission;
use App\Models\PaymentSchedule;
use Carbon\CarbonImmutable;

/**
 * Heures supplémentaires d’une mission payée à la semaine d’avance : le dépassement du budget d’une semaine close
 * s’ajoute à la semaine suivante non payée, et un reste déjà déduit d’une semaine payée n’est jamais déduit deux fois.
 *
 * Vendredi 4 décembre 2026 : chantier du mercredi 9 au vendredi 25 (17 jours). Semaine 1 du 9 au 13 (5 jours),
 * semaine 2 du 14 au 20 (7 jours), semaine 3 du 21 au 25 (5 jours). Tarifs promoteur : Kouamé 25 000, Touré 26 000
 * (maçons), Serge 18 000 (peintre) ; commission Y 8 %. Maçons : budget 275 400, 385 560, 275 400.
 */
class WeeklyPrepaidOvertimeTest extends PromoterTestCase
{
    use ConfirmedSite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00'));
        $this->actingAsPromoter($this->promoter);
    }

    protected function siteDays(): int
    {
        return 17;
    }

    public function test_the_overtime_beyond_the_budget_is_added_to_the_next_week(): void
    {
        $this->confirmSite();

        foreach (range(0, 4) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 600, 'Touré Ali' => 600, 'Serge Aka' => 600]);
        }

        // Maçons : 51 000 × 1,25 × 5 = 318 750, + 8 % = 344 250 consommés sur 275 400 → 68 850 de dépassement.
        [$first, $second] = $this->weeks('macon');
        $this->assertSame(344250, $first->consumed_amount);
        $this->assertSame(68850, $second->adjustment_amount);
        $this->assertSame(385560 + 68850, $second->amount_due);

        // Peintre : 18 000 × 1,25 × 5 = 112 500, + 8 % = 121 500 consommés sur 97 200 → 24 300 de dépassement.
        [, $second] = $this->weeks('peintre');
        $this->assertSame(24300, $second->adjustment_amount);
        $this->assertSame(136080 + 24300, $second->amount_due);
    }

    public function test_a_remainder_already_deducted_from_a_paid_week_is_not_deducted_again(): void
    {
        $this->confirmSite();
        $this->workWeekOneAt(360);
        $this->payWeekTwo(385560 - 68850 + 136080 - 24300);

        foreach (range(5, 11) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 480, 'Touré Ali' => 480, 'Serge Aka' => 480]);
        }

        // La semaine 2 a consommé exactement son budget : rien à reporter sur la semaine 3.
        [, $second, $third] = $this->weeks('macon');
        $this->assertSame(385560, $second->consumed_amount);
        $this->assertSame(0, $third->adjustment_amount);
        $this->assertSame(275400, $third->amount_due);
    }

    public function test_a_remainder_and_an_overrun_offset_each_other(): void
    {
        $this->confirmSite();
        $this->workWeekOneAt(360);
        $this->payWeekTwo(385560 - 68850 + 136080 - 24300);

        foreach (range(5, 11) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 600, 'Touré Ali' => 600, 'Serge Aka' => 600]);
        }

        // Semaine 2 : 316 710 payés + 68 850 de reste de la semaine 1 = 385 560 à disposition ; 51 000 × 1,25 × 7 + 8 %
        // = 481 950 consommés → 96 390 ajoutés à la semaine 3.
        [, $second, $third] = $this->weeks('macon');
        $this->assertSame(481950, $second->consumed_amount);
        $this->assertSame(96390, $third->adjustment_amount);
        $this->assertSame(275400 + 96390, $third->amount_due);
    }

    public function test_an_overrun_known_after_the_next_week_was_paid_moves_to_the_week_after(): void
    {
        $this->confirmSite();

        foreach (range(0, 3) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 600, 'Touré Ali' => 600, 'Serge Aka' => 600]);
        }

        // Dimanche : 10 h pointées pour tous, journée pas encore validée ; le soir, la semaine 2 est payée sans
        // dépassement.
        $names = ['Kouamé Koffi', 'Touré Ali', 'Serge Aka'];
        $this->onWorkDay(4);
        foreach ($names as $name) {
            $this->point($this->assignmentOf($name))->assertCreated();
        }
        $this->onWorkDay(4, '19:00');
        foreach ($names as $name) {
            $this->point($this->assignmentOf($name), 'depart')->assertCreated();
        }
        $this->payWeekTwo(385560 + 136080);

        // Lundi, le dimanche est validé : le dépassement de la semaine 1 glisse sur la semaine 3.
        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:00'));
        $this->actingAsPromoter($this->promoter);
        $this->postJson("/api/v1/promoter/sites/{$this->site->id}/attendance/2026-12-13/validate")->assertOk();

        [, $second, $third] = $this->weeks('macon');
        $this->assertSame(0, $second->adjustment_amount);
        $this->assertSame(68850, $third->adjustment_amount);
        [, $second, $third] = $this->weeks('peintre');
        $this->assertSame(0, $second->adjustment_amount);
        $this->assertSame(24300, $third->adjustment_amount);
    }

    /**
     * Semaine 1 à $minutes par jour pour tous : à 360, reste maçons 68 850 et peintre 24 300.
     */
    private function workWeekOneAt(int $minutes): void
    {
        foreach (range(0, 4) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => $minutes, 'Touré Ali' => $minutes, 'Serge Aka' => $minutes]);
        }
    }

    /**
     * Le dimanche 13 au soir, le promoteur paie la semaine 2 des deux métiers.
     */
    private function payWeekTwo(int $expected): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 19:00'));
        $this->actingAsPromoter($this->promoter);
        $ids = PaymentSchedule::query()->where('sequence', 2)->pluck('id')->all();
        $this->assertSame($expected, (int) PaymentSchedule::query()->whereKey($ids)->sum('amount_due'));
        $this->postJson('/api/v1/promoter/payments', ['schedule_ids' => $ids, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345634'])->assertCreated();
    }

    /**
     * Échéances hebdomadaires de la mission du métier, par semaine.
     *
     * @return list<PaymentSchedule>
     */
    private function weeks(string $trade): array
    {
        $mission = Mission::query()->whereHas('need.trade', fn ($query) => $query->where('code', $trade))->sole();

        return $mission->paymentSchedules()->orderBy('sequence')->get()->all();
    }
}
