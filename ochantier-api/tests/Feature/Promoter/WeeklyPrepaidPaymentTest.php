<?php

namespace Tests\Feature\Promoter;

use App\Enums\PaymentScheduleStatus;
use App\Enums\PaymentScheduleType;
use App\Models\Mission;
use App\Models\PaymentSchedule;
use App\Support\Pricing\WeeklyPeriods;
use Carbon\CarbonImmutable;

/**
 * Offres journalières payées à la semaine, d’avance : la semaine 1 remplace l’acompte, chaque semaine suivante est due
 * la veille de son lundi.
 *
 * Vendredi 4 décembre 2026 : le chantier démarre le mercredi 9 pour 10 jours (jusqu’au vendredi 18). Semaine 1 du
 * mercredi 9 au dimanche 13 (5 jours), semaine 2 du lundi 14 au vendredi 18 (5 jours). Tarifs promoteur : maçons
 * 25 000 + 26 000, peintre 18 000 ; commission Y 8 %.
 */
class WeeklyPrepaidPaymentTest extends PromoterTestCase
{
    use ConfirmedSite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00'));
        $this->actingAsPromoter($this->promoter);
    }

    public function test_the_first_week_is_paid_in_advance_instead_of_a_deposit(): void
    {
        $proposal = $this->acceptProposal();

        $this->assertTrue($proposal->weekly_prepaid);
        // Maçons 51 000 × 5 + 8 % = 275 400 ; peintre 18 000 × 5 + 8 % = 97 200.
        $this->assertSame(372600, $proposal->deposit_amount);

        $this->postJson('/api/v1/promoter/payments/quote', ['proposal_id' => $proposal->id, 'operator_code' => 'orange_money'])
            ->assertOk()
            ->assertJsonPath('data.label', 'Semaine 1 · Résidence Les Palmiers')
            ->assertJsonPath('data.lines.*.label', [
                'Coût journalier des ouvriers · 3 ouvriers',
                'Coût des ouvriers · semaine 1 (5 jours, du 9 déc. au 13 déc.)',
                'Commission O’CHANTIER 8 %',
                'Semaine 1 à régler',
                'Frais opérateur Orange Money 1,5 %',
            ])
            ->assertJsonPath('data.lines.*.amount', [69000, 345000, 27600, 372600, 5589])
            ->assertJsonPath('data.amount', 372600);

        $this->getJson('/api/v1/promoter/payments')
            ->assertJsonPath('data.0.short', 'Semaine 1')
            ->assertJsonPath('data.0.amount', 372600);
    }

    public function test_paying_the_first_week_plans_the_following_weeks_due_the_sunday_before(): void
    {
        $this->confirmSite();

        $missions = Mission::query()->with(['paymentSchedules', 'pricingSnapshot'])->get();
        $this->assertCount(2, $missions);

        foreach ($missions as $mission) {
            $this->assertTrue($mission->weekly_prepaid);
            $schedules = $mission->paymentSchedules->sortBy('sequence')->values();
            $this->assertSame([PaymentScheduleType::Hebdomadaire, PaymentScheduleType::Hebdomadaire], $schedules->pluck('schedule_type')->all());
            $this->assertSame(['2026-12-09', '2026-12-14'], $schedules->map(fn (PaymentSchedule $schedule) => $schedule->period_start->toDateString())->all());
            $this->assertSame(['2026-12-13', '2026-12-18'], $schedules->map(fn (PaymentSchedule $schedule) => $schedule->period_end->toDateString())->all());
            $this->assertSame(['2026-12-04', '2026-12-13'], $schedules->map(fn (PaymentSchedule $schedule) => $schedule->due_date->toDateString())->all());
            $this->assertSame([PaymentScheduleStatus::Payee, PaymentScheduleStatus::Prevue], $schedules->pluck('status')->all());
            $this->assertSame(0, (int) $schedules->sum('deposit_deduction_amount'));
            $this->assertSame($mission->pricingSnapshot->total_promoter_amount, (int) $schedules->sum('amount_due'));
            $this->assertSame('avance', $schedules[1]->calculation_details['mode']);
        }

        $this->assertSame(372600, (int) PaymentSchedule::query()->where('sequence', 1)->sum('amount_paid'));
    }

    public function test_a_proposal_published_before_the_switch_keeps_the_deposit(): void
    {
        config(['services.payments.weekly_prepaid' => false]);
        $proposal = $this->acceptProposal();

        $this->assertFalse($proposal->weekly_prepaid);
        // Acompte X 30 % sur 10 jours, arrondi au millier par métier (maçons 165 000, peintre 58 000).
        $this->assertSame(223000, $proposal->deposit_amount);

        config(['services.payments.weekly_prepaid' => true]);
        $this->postJson('/api/v1/promoter/payments', ['proposal_id' => $proposal->id, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345634'])->assertCreated();

        $mission = Mission::query()->with('paymentSchedules')->first();
        $this->assertFalse($mission->weekly_prepaid);
        $this->assertNotNull($mission->paymentSchedules->firstWhere('schedule_type', PaymentScheduleType::Acompte));
    }

    public function test_a_week_paid_in_advance_cannot_be_split(): void
    {
        $proposal = $this->acceptProposal();

        $this->postJson('/api/v1/promoter/payments/quote', ['proposal_id' => $proposal->id, 'installments' => 2, 'operator_code' => 'orange_money'])
            ->assertJsonValidationErrors(['installments' => 'Une semaine payée d’avance se règle en une fois.']);
    }

    public function test_the_weeks_follow_the_calendar_from_monday_to_sunday(): void
    {
        $this->assertSame(
            [['2026-12-09', '2026-12-13', 5], ['2026-12-14', '2026-12-20', 7], ['2026-12-21', '2026-12-22', 2]],
            collect(app(WeeklyPeriods::class)->split(CarbonImmutable::parse('2026-12-09'), CarbonImmutable::parse('2026-12-22')))
                ->map(fn (array $week) => [$week['start']->toDateString(), $week['end']->toDateString(), $week['days']])->all(),
        );
        $this->assertSame(
            [['2026-12-13', '2026-12-13', 1]],
            collect(app(WeeklyPeriods::class)->split(CarbonImmutable::parse('2026-12-13'), CarbonImmutable::parse('2026-12-13')))
                ->map(fn (array $week) => [$week['start']->toDateString(), $week['end']->toDateString(), $week['days']])->all(),
        );
    }

    public function test_a_prepaid_week_shows_its_budget_the_carried_remainder_and_the_amount_to_pay(): void
    {
        $this->confirmSite();

        // Du mercredi au samedi, 6 h par jour : la semaine 1 n’est pas encore close, le montant de la semaine 2 est estimé.
        foreach (range(0, 3) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 360, 'Touré Ali' => 360, 'Serge Aka' => 360]);
        }

        $week = fn () => collect($this->getJson('/api/v1/promoter/payments')->assertOk()->json('data'))->firstWhere('short', 'Semaine 2');
        $row = $week();
        $this->assertSame('Semaine 2 · Résidence Les Palmiers', $row['title']);
        $this->assertSame(372600, $row['amount']);
        $this->assertSame('À régler avant le lundi 14 déc.', $row['when']);
        $this->assertSame(['number' => 2, 'budget_amount' => 372600, 'carried_amount' => 0, 'is_estimated' => true], $row['week']);

        // Dimanche validé : la semaine 1 est close. Reste maçons 55 080 + peintre 19 440 = 74 520.
        $this->workDay(4, ['Kouamé Koffi' => 480, 'Touré Ali' => 480, 'Serge Aka' => 480]);
        $row = $week();
        $this->assertSame(372600 - 74520, $row['amount']);
        $this->assertSame(['number' => 2, 'budget_amount' => 372600, 'carried_amount' => 74520, 'is_estimated' => false], $row['week']);

        $this->postJson('/api/v1/promoter/payments/quote', ['schedule_ids' => $row['target']['schedule_ids'], 'operator_code' => 'orange_money'])->assertOk()
            ->assertJsonPath('data.label', 'Semaine 2 · Résidence Les Palmiers')
            ->assertJsonPath('data.lines.*.label', [
                'Coût des ouvriers · semaine 2 (5 jours, du 14 déc. au 18 déc.)',
                'Commission O’CHANTIER 8 %',
                'Reste de la semaine précédente',
                'Montant à régler',
                'Frais opérateur Orange Money 1,5 %',
            ])
            ->assertJsonPath('data.lines.0.amount', 345000)
            ->assertJsonPath('data.lines.1.amount', 27600)
            ->assertJsonPath('data.lines.2.amount', -74520)
            ->assertJsonPath('data.lines.3.amount', 298080);
    }

    public function test_the_day_amount_of_a_prepaid_mission_follows_the_hours_pointed(): void
    {
        $this->confirmSite();
        $this->workDay(0, ['Kouamé Koffi' => 240, 'Touré Ali' => 480, 'Serge Aka' => null]);

        // Kouamé 4 h : 12 500 ; Touré 8 h : 26 000.
        $this->getJson("/api/v1/promoter/sites/{$this->site->id}/attendance?date={$this->startDate->toDateString()}")->assertOk()
            ->assertJsonPath('data.amount', 38500);
        $this->getJson("/api/v1/promoter/sites/{$this->site->id}/attendance/history")->assertOk()
            ->assertJsonPath('data.0.amount', 38500);
    }
}
