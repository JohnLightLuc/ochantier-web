<?php

namespace Tests\Feature\Promoter;

use App\Models\Mission;
use App\Models\PaymentSchedule;
use Carbon\CarbonImmutable;

/**
 * Semaine payée d’avance : le consommé suit les heures pointées (journée de 8 h), le reste d’une semaine close est
 * déduit de la semaine suivante non payée.
 *
 * Vendredi 4 décembre 2026 : chantier du mercredi 9 au vendredi 25 (17 jours). Semaine 1 du 9 au 13 (5 jours),
 * semaine 2 du 14 au 20 (7 jours), semaine 3 du 21 au 25 (5 jours). Tarifs promoteur : Kouamé 25 000, Touré 26 000
 * (maçons), Serge 18 000 (peintre) ; commission Y 8 %.
 */
class WeeklyBudgetTest extends PromoterTestCase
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

    public function test_late_arrivals_absences_and_long_days_leave_a_remainder_deducted_from_next_week(): void
    {
        $this->confirmSite();

        foreach (range(0, 3) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 360, 'Touré Ali' => 360, 'Serge Aka' => 360]);
        }
        // Dimanche : Touré absent, Serge 10 h comptées comme une journée.
        $this->workDay(4, ['Kouamé Koffi' => 480, 'Touré Ali' => null, 'Serge Aka' => 600]);

        // Maçons : 51 000 × 0,75 × 4 + 25 000 = 178 000, + 8 % = 192 240 consommés sur 275 400 → reste 83 160.
        [$first, $second] = $this->weeks('macon');
        $this->assertSame(192240, $first->consumed_amount);
        $this->assertSame(-83160, $second->adjustment_amount);
        $this->assertSame(385560 - 83160, $second->amount_due);

        // Peintre : 18 000 × 0,75 × 4 + 18 000 = 72 000, + 8 % = 77 760 consommés sur 97 200 → reste 19 440.
        [$first, $second] = $this->weeks('peintre');
        $this->assertSame(77760, $first->consumed_amount);
        $this->assertSame(-19440, $second->adjustment_amount);
        $this->assertSame(136080 - 19440, $second->amount_due);
    }

    public function test_full_days_leave_nothing_to_carry(): void
    {
        $this->confirmSite();

        foreach (range(0, 4) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 480, 'Touré Ali' => 540, 'Serge Aka' => 480]);
        }

        foreach (['macon', 'peintre'] as $trade) {
            [$first, $second] = $this->weeks($trade);
            $this->assertSame($first->amount_paid, $first->consumed_amount);
            $this->assertSame(0, $second->adjustment_amount);
            $this->assertSame($second->workers_amount + $second->promoter_commission_amount, $second->amount_due);
        }
    }

    public function test_a_day_validated_after_next_week_is_paid_moves_the_remainder_to_the_week_after(): void
    {
        $this->confirmSite();

        foreach (range(0, 3) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 480, 'Touré Ali' => 480, 'Serge Aka' => 480]);
        }

        // Dimanche soir, la journée n’est pas validée : la semaine 2 est payée en entier.
        $this->travelTo(CarbonImmutable::parse('2026-12-13 19:00'));
        $this->actingAsPromoter($this->promoter);
        $ids = PaymentSchedule::query()->where('sequence', 2)->pluck('id')->all();
        $this->assertSame(385560 + 136080, (int) PaymentSchedule::query()->whereKey($ids)->sum('amount_due'));
        $this->postJson('/api/v1/promoter/payments', ['schedule_ids' => $ids, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345634'])->assertCreated();

        // Lundi, le dimanche est validé (tout le monde absent) : son budget glisse sur la semaine 3.
        $this->workDay(4, ['Kouamé Koffi' => null, 'Touré Ali' => null, 'Serge Aka' => null], CarbonImmutable::parse('2026-12-14 08:00'));

        [, $second, $third] = $this->weeks('macon');
        $this->assertSame(0, $second->adjustment_amount);
        $this->assertSame(-55080, $third->adjustment_amount);
        [, $second, $third] = $this->weeks('peintre');
        $this->assertSame(0, $second->adjustment_amount);
        $this->assertSame(-19440, $third->adjustment_amount);
    }

    public function test_missions_with_a_deposit_are_left_untouched(): void
    {
        config(['services.payments.weekly_prepaid' => false]);
        $this->confirmSite();

        $this->workDay(0, ['Kouamé Koffi' => 360, 'Touré Ali' => 360, 'Serge Aka' => 360]);

        $this->assertSame(0, (int) PaymentSchedule::query()->sum('consumed_amount'));
        $this->assertSame(0, (int) PaymentSchedule::query()->sum('adjustment_amount'));
    }

    /**
     * Pointe et valide une journée du chantier (jour $offset depuis le démarrage). Minutes nettes par ouvrier, null
     * pour une absence. Le pointage se fait le jour même, sauf si $validatedAt est donné (absences seulement).
     *
     * @param  array<string, int|null>  $minutes
     */
    private function workDay(int $offset, array $minutes, ?CarbonImmutable $validatedAt = null): void
    {
        $date = $this->startDate->addDays($offset);
        $this->travelTo($validatedAt ?? $date->setTimeFromTimeString('08:00'));
        $this->actingAsPromoter($this->promoter);
        $present = array_filter($minutes, fn (?int $value) => $value !== null);
        asort($present);

        foreach (array_keys($present) as $name) {
            $this->point($this->assignmentOf($name))->assertCreated();
        }

        foreach ($present as $name => $net) {
            // La pause d’une heure est déduite au-delà de 4 h.
            $this->travelTo($date->setTimeFromTimeString('08:00')->addMinutes($net + ($net > 240 ? 60 : 0)));
            $this->actingAsPromoter($this->promoter);
            $this->point($this->assignmentOf($name), 'depart')->assertCreated();
        }

        foreach (array_keys(array_diff_key($minutes, $present)) as $name) {
            $this->postJson("/api/v1/promoter/sites/{$this->site->id}/attendance/absences", ['assignment_id' => $this->assignmentOf($name)->id, 'date' => $date->toDateString()])->assertOk();
        }

        $this->postJson("/api/v1/promoter/sites/{$this->site->id}/attendance/{$date->toDateString()}/validate")->assertOk();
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
