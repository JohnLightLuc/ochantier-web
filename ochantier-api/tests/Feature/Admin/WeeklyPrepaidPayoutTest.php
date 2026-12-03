<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Mission;
use App\Models\PaymentOperator;
use App\Models\Refund;
use App\Models\WorkerPayout;
use App\Support\Auth\AdminSessions;
use App\Support\Auth\DeviceContext;
use App\Support\Promoter\SiteClosure;
use Carbon\CarbonImmutable;
use Tests\Feature\Promoter\ConfirmedSite;
use Tests\Feature\Promoter\PromoterTestCase;

/**
 * Mission payée à la semaine d’avance : les ouvriers sont reversés au prorata des heures pointées (journée de 8 h) et
 * le reste final de la mission est remboursé à la régularisation.
 *
 * Vendredi 4 décembre 2026 : chantier à partir du mercredi 9, semaine 1 réglée à la confirmation. Kouamé : tarif
 * promoteur 25 000, net 22 700 ; Touré : 26 000 ; commission Y 8 %.
 */
class WeeklyPrepaidPayoutTest extends PromoterTestCase
{
    use ConfirmedSite;

    private Admin $preparer;

    private Admin $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00'));
        $this->actingAsPromoter($this->promoter);
        $this->preparer = Admin::factory()->role('finance')->create();
        $this->approver = Admin::factory()->role('finance')->create();
    }

    private function as(Admin $admin): static
    {
        return $this->withAccessToken(app(AdminSessions::class)->open($admin, new DeviceContext('Chrome', null, 'web', null, '127.0.0.1', 'phpunit'))->accessToken);
    }

    public function test_a_worker_of_a_prepaid_mission_is_paid_for_the_hours_worked(): void
    {
        $this->confirmSite();
        $this->workDay(0, ['Kouamé Koffi' => 240, 'Touré Ali' => 480, 'Serge Aka' => 480]);
        $this->workDay(1, ['Kouamé Koffi' => 480, 'Touré Ali' => 480, 'Serge Aka' => 480]);

        // 4 h puis 8 h : 12 500 + 25 000 facturés, 11 350 + 22 700 reversés.
        $this->as($this->preparer)->getJson('/api/v1/admin/payouts/payable?search=Kouamé')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.days', 2)
            ->assertJsonPath('data.0.worked_minutes', 720)
            ->assertJsonPath('data.0.gross_amount', 12500 + 25000)
            ->assertJsonPath('data.0.net_amount', 11350 + 22700)
            ->assertJsonPath('data.0.commission_amount', 37500 - 34050);

        $worker = $this->assignmentOf('Kouamé Koffi')->worker;
        $operator = PaymentOperator::query()->where('code', 'orange_money')->sole();
        $this->as($this->preparer)->postJson("/api/v1/admin/workers/{$worker->id}/payment-method", ['operator_id' => $operator->id, 'dial_code' => '225', 'phone_number' => '0712345678'])->assertCreated();
        $method = $worker->paymentMethods()->whereNull('verified_at')->sole();
        $this->as($this->approver)->postJson("/api/v1/admin/workers/{$worker->id}/payment-method/{$method->id}/approve")->assertOk();

        $row = $this->as($this->preparer)->getJson('/api/v1/admin/payouts/payable?search=Kouamé')->json('data.0');
        $this->as($this->preparer)->postJson('/api/v1/admin/payouts/batches', ['items' => [['schedule_id' => $row['schedule_id'], 'assignment_id' => $row['assignment_id']]]])->assertCreated();

        $payout = WorkerPayout::query()->sole();
        $this->assertSame(34050, $payout->net_amount);
        $this->assertSame(37500, $payout->gross_amount);
    }

    public function test_overtime_is_paid_to_the_worker(): void
    {
        $this->confirmSite();
        $this->workDay(0, ['Kouamé Koffi' => 600, 'Touré Ali' => 480, 'Serge Aka' => 480]);

        // 10 h : 25 000 × 600 / 480 facturés, 22 700 × 600 / 480 reversés.
        $this->as($this->preparer)->getJson('/api/v1/admin/payouts/payable?search=Kouamé')->assertOk()
            ->assertJsonPath('data.0.worked_minutes', 600)
            ->assertJsonPath('data.0.gross_amount', 31250)
            ->assertJsonPath('data.0.net_amount', 28375);
    }

    public function test_the_final_remainder_of_a_prepaid_mission_becomes_a_refund(): void
    {
        $this->confirmSite();
        $this->workDay(0, ['Kouamé Koffi' => 240, 'Touré Ali' => 480, 'Serge Aka' => 480]);
        app(SiteClosure::class)->close($this->site->refresh(), 'Chantier arrêté.');
        $mission = $this->assignmentOf('Kouamé Koffi')->mission;

        // Semaine 1 des maçons réglée : 275 400. Consommé : 12 500 + 26 000 = 38 500, + 8 % = 41 580.
        $this->as($this->preparer)->getJson('/api/v1/admin/regularisations?state=a_faire&search='.$mission->reference)->assertOk()
            ->assertJsonPath('data.0.workers_amount', 38500)
            ->assertJsonPath('data.0.total', 41580)
            ->assertJsonPath('data.0.paid', 275400)
            ->assertJsonPath('data.0.balance', 41580 - 275400);

        $this->as($this->preparer)->postJson("/api/v1/admin/regularisations/{$mission->id}")->assertOk();

        $schedule = Mission::query()->findOrFail($mission->id)->paymentSchedules()->where('schedule_type', 'regularisation')->sole();
        $this->assertSame(0, $schedule->amount_due);
        $this->assertSame('payee', $schedule->status->value);
        $this->assertSame(0, $mission->paymentSchedules()->where('schedule_type', 'hebdomadaire')->where('amount_paid', 0)->where('status', '!=', 'annulee')->count());
        $this->assertSame(275400 - 41580, Refund::query()->sole()->amount);
    }

    public function test_an_overrun_at_the_end_of_the_mission_becomes_a_complement_to_pay(): void
    {
        $this->confirmSite();

        foreach (range(0, 4) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 600, 'Touré Ali' => 600, 'Serge Aka' => 600]);
        }

        app(SiteClosure::class)->close($this->site->refresh(), 'Chantier arrêté.');
        $mission = $this->assignmentOf('Kouamé Koffi')->mission;

        // Maçons : 51 000 × 1,25 × 5 = 318 750, + 8 % = 344 250 pour 275 400 réglés.
        $this->as($this->preparer)->getJson('/api/v1/admin/regularisations?state=a_faire&search='.$mission->reference)->assertOk()
            ->assertJsonPath('data.0.workers_amount', 318750)
            ->assertJsonPath('data.0.total', 344250)
            ->assertJsonPath('data.0.paid', 275400)
            ->assertJsonPath('data.0.balance', 68850);

        $this->postJson("/api/v1/admin/regularisations/{$mission->id}")->assertOk();

        $schedule = Mission::query()->findOrFail($mission->id)->paymentSchedules()->where('schedule_type', 'regularisation')->sole();
        $this->assertSame(68850, $schedule->amount_due);
        $this->assertSame(0, Refund::query()->count());
    }

    public function test_the_schedule_detail_shows_what_was_consumed_and_carried(): void
    {
        $this->confirmSite();

        foreach (range(0, 4) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 360, 'Touré Ali' => 360, 'Serge Aka' => 480]);
        }

        // Maçons : 51 000 × 0,75 × 5 = 191 250, + 8 % = 206 550 consommés sur 275 400 → reste 68 850.
        $mission = $this->assignmentOf('Kouamé Koffi')->mission;
        [$first, $second] = $mission->paymentSchedules()->orderBy('sequence')->get()->all();

        $this->as($this->preparer)->getJson("/api/v1/admin/payments/schedules/{$first->id}")->assertOk()
            ->assertJsonPath('data.mode', 'avance')
            ->assertJsonPath('data.consumed_amount', 206550)
            ->assertJsonPath('data.carried_amount', 0);
        $this->getJson("/api/v1/admin/payments/schedules/{$second->id}")->assertOk()
            ->assertJsonPath('data.mode', 'avance')
            ->assertJsonPath('data.consumed_amount', 0)
            ->assertJsonPath('data.carried_amount', 68850)
            ->assertJsonPath('data.amount_due', 275400 - 68850);
    }
}
