<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\PaymentSchedule;
use App\Models\PaymentTransaction;
use App\Support\Auth\AdminSessions;
use App\Support\Auth\DeviceContext;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Promoter\ConfirmedSite;
use Tests\Feature\Promoter\PromoterTestCase;

/**
 * API du Back Office, module Paiements : encaissements, échéances et relance du promoteur.
 */
class PaymentAdminTest extends PromoterTestCase
{
    use ConfirmedSite;

    protected function setUp(): void
    {
        parent::setUp();

        // Échéancier à l’acompte X ; le paiement à la semaine d’avance a ses propres cas.
        config(['services.payments.weekly_prepaid' => false]);
    }

    private function asAdmin(string $role = 'finance'): static
    {
        return $this->withAccessToken(app(AdminSessions::class)->open(Admin::factory()->role($role)->create(), new DeviceContext('Chrome', null, 'web', null, '127.0.0.1', 'phpunit'))->accessToken);
    }

    private function nextWeekly(): PaymentSchedule
    {
        return PaymentSchedule::query()->where('schedule_type', 'hebdomadaire')->orderBy('due_date')->orderBy('reference')->firstOrFail();
    }

    public function test_the_list_shows_collections_with_their_totals(): void
    {
        $this->confirmSite();
        $transaction = PaymentTransaction::query()->sole();

        $this->asAdmin()->getJson('/api/v1/admin/payments')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.counts.statuses.reussie', 1)
            ->assertJsonPath('meta.counts.collected', $transaction->amount)
            ->assertJsonPath('meta.counts.fees', $transaction->fees_amount)
            ->assertJsonPath('data.0.reference', $transaction->reference)
            ->assertJsonPath('data.0.purpose.value', 'acompte')
            ->assertJsonPath('data.0.site.id', $this->site->id)
            ->assertJsonPath('data.0.operator', 'Orange Money')
            ->assertJsonPath('data.0.total_amount', $transaction->amount + $transaction->fees_amount);

        foreach (['status=reussie', 'purpose=acompte', 'search=Palmiers', 'search='.$transaction->reference, 'sort=amount', 'sort=status', 'operator_id='.$transaction->operator_id, 'site_id='.$this->site->id, 'date_from='.today()->toDateString().'&date_to='.today()->toDateString()] as $query) {
            $this->getJson('/api/v1/admin/payments?'.$query)->assertOk()->assertJsonPath('meta.total', 1);
        }

        $this->getJson('/api/v1/admin/payments?status=echouee')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/admin/payments?search=inconnu')->assertJsonPath('meta.total', 0);
    }

    public function test_a_failed_collection_is_counted_and_shows_its_reason(): void
    {
        $proposal = $this->acceptProposal();
        $this->postJson('/api/v1/promoter/payments', ['proposal_id' => $proposal->id, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712340000']);
        $transaction = PaymentTransaction::query()->sole();

        $this->asAdmin()->getJson('/api/v1/admin/payments')->assertJsonPath('meta.counts.failed', 1)->assertJsonPath('meta.counts.collected', 0);
        $this->getJson("/api/v1/admin/payments/{$transaction->id}")->assertOk()
            ->assertJsonPath('data.failure.code', 'solde_insuffisant')
            ->assertJsonPath('data.status.value', 'echouee')
            ->assertJsonPath('data.allocations', []);
    }

    public function test_a_collection_received_but_not_applied_is_listed_apart_for_refund(): void
    {
        $this->confirmSite();
        $transaction = PaymentTransaction::query()->sole();

        $this->asAdmin()->getJson('/api/v1/admin/payments?settlement=non_applique')->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.counts.unapplied', 0)
            ->assertJsonPath('meta.counts.unapplied_amount', 0);
        $this->getJson('/api/v1/admin/payments')->assertJsonPath('data.0.settlement', null);

        $transaction->forceFill(['metadata' => [...$transaction->metadata, 'settlement' => ['status' => 'non_applique', 'reason' => 'Ce poste n’est plus disponible.']]])->save();

        $this->getJson('/api/v1/admin/payments?settlement=non_applique')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.counts.unapplied', 1)
            ->assertJsonPath('meta.counts.unapplied_amount', $transaction->amount + $transaction->fees_amount)
            ->assertJsonPath('meta.counts.statuses.reussie', 1)
            ->assertJsonPath('data.0.reference', $transaction->reference)
            ->assertJsonPath('data.0.status.value', 'reussie')
            ->assertJsonPath('data.0.settlement.status', 'non_applique')
            ->assertJsonPath('data.0.settlement.label', 'Encaissé, non appliqué')
            ->assertJsonPath('data.0.settlement.reason', 'Ce poste n’est plus disponible.');
        $this->getJson("/api/v1/admin/payments/{$transaction->id}")->assertOk()->assertJsonPath('data.settlement.status', 'non_applique');
        $this->getJson('/api/v1/admin/payments?settlement=non_applique&payer=contractor')->assertJsonPath('meta.total', 0);
    }

    public function test_only_a_collection_not_applied_is_refunded_and_a_refused_refund_can_be_asked_again(): void
    {
        $this->confirmSite();
        $transaction = PaymentTransaction::query()->sole();
        $preparer = Admin::factory()->role('finance')->create();
        $approver = Admin::factory()->role('finance')->create();
        $as = fn (Admin $admin) => $this->withAccessToken(app(AdminSessions::class)->open($admin, new DeviceContext('Chrome', null, 'web', null, '127.0.0.1', 'phpunit'))->accessToken);

        $as($preparer)->postJson("/api/v1/admin/payments/{$transaction->id}/refund")->assertUnprocessable()
            ->assertJsonPath('errors.refund.0', 'Seul un paiement encaissé mais non appliqué peut être remboursé ici.');

        $transaction->forceFill(['metadata' => [...$transaction->metadata, 'settlement' => ['status' => 'non_applique', 'reason' => 'Le montant à régler a changé depuis la demande de paiement.']]])->save();
        $refund = $this->postJson("/api/v1/admin/payments/{$transaction->id}/refund")->assertCreated()
            ->assertJsonPath('data.amount', $transaction->amount + $transaction->fees_amount)
            ->assertJsonPath('data.mission', null)
            ->assertJsonPath('data.beneficiary.type', 'promoter')
            ->assertJsonPath('data.beneficiary.id', $transaction->payer_id)
            ->assertJsonPath('data.transaction.purpose.value', 'acompte')
            ->json('data.id');
        $this->assertTrue(AuditLog::query()->where('action', 'payments.refund_requested')->exists());

        $this->getJson('/api/v1/admin/refunds?origin=non_applique')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $refund)->assertJsonPath('data.0.beneficiary.label', 'Promoteur');
        $this->getJson('/api/v1/admin/refunds?origin=litige')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/admin/refunds?search='.$transaction->reference)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/admin/refunds/export')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $as($approver)->postJson("/api/v1/admin/refunds/{$refund}/refuse", ['reason' => 'Paiement appliqué à la main.'])->assertOk();
        $this->getJson('/api/v1/admin/payments?settlement=non_applique')->assertJsonPath('data.0.settlement.refund', null)->assertJsonPath('data.0.settlement.can_refund', true);
        $as($preparer)->postJson("/api/v1/admin/payments/{$transaction->id}/refund")->assertCreated();

        $this->asAdmin('operations')->postJson("/api/v1/admin/payments/{$transaction->id}/refund")->assertForbidden();
    }

    public function test_the_collection_page_shows_settled_schedules_receipt_and_history(): void
    {
        $this->confirmSite();
        $transaction = PaymentTransaction::query()->sole();

        $response = $this->asAdmin()->getJson("/api/v1/admin/payments/{$transaction->id}")->assertOk()
            ->assertJsonPath('data.reference', $transaction->reference)
            ->assertJsonPath('data.history.1.to.value', 'reussie')
            ->assertJsonPath('data.allocations.0.schedule.type.value', 'acompte');

        $this->assertNotEmpty($response->json('data.receipts.0.number'));
        $this->assertStringNotContainsString('0712345634', $response->getContent());
        $this->getJson('/api/v1/admin/payments/'.fake()->uuid())->assertNotFound();
    }

    public function test_schedules_show_their_state_of_the_day(): void
    {
        $this->confirmSite();
        $weekly = PaymentSchedule::query()->where('schedule_type', 'hebdomadaire')->count();
        $deposits = PaymentSchedule::query()->where('schedule_type', 'acompte')->count();

        $this->asAdmin()->getJson('/api/v1/admin/payments/schedules?per_page=100')->assertOk()
            ->assertJsonPath('meta.total', $weekly + $deposits)
            ->assertJsonPath('meta.counts.states.payee', $deposits)
            ->assertJsonPath('meta.counts.states.prevue', $weekly)
            ->assertJsonPath('meta.counts.states.en_retard', 0)
            ->assertJsonPath('meta.counts.paid_amount', (int) PaymentSchedule::query()->sum('amount_paid'));

        $schedule = $this->nextWeekly();
        $this->travelTo($schedule->due_date->copy()->addDay()->setTime(9, 0));
        $this->asAdmin();
        $late = PaymentSchedule::query()->where('schedule_type', 'hebdomadaire')->whereDate('due_date', '<', today())->get();

        $this->getJson('/api/v1/admin/payments/schedules?state=en_retard&per_page=100')->assertOk()
            ->assertJsonPath('meta.total', $late->count())
            ->assertJsonPath('meta.counts.late_amount', (int) $late->sum('amount_due'))
            ->assertJsonPath('data.0.state.value', 'en_retard')
            ->assertJsonPath('data.0.state.label', 'En retard');

        foreach (['type=hebdomadaire', 'search=Palmiers', 'search='.$schedule->reference, 'sort=amount&direction=desc', 'sort=state', 'site_id='.$this->site->id, 'date_from='.today()->subDays(30)->toDateString().'&date_to='.today()->toDateString()] as $query) {
            $this->getJson('/api/v1/admin/payments/schedules?'.$query)->assertOk();
        }

        $this->getJson('/api/v1/admin/payments/schedules?search='.$schedule->reference)->assertJsonPath('meta.total', 1);
    }

    public function test_a_schedule_covered_by_a_flexible_payment_follows_its_next_installment(): void
    {
        $this->confirmSite();
        $schedule = $this->nextWeekly();
        $profile = $this->site->promoterProfile;
        $installmentDue = $schedule->due_date->copy()->addDays(20)->toDateString();
        DB::table('payment_installments')->insert([
            'id' => fake()->uuid(), 'group_id' => fake()->uuid(), 'promoter_profile_id' => $profile->id, 'site_id' => $this->site->id, 'kind' => 'echeance', 'schedule_ids' => json_encode([$schedule->id]),
            'label' => 'Versement', 'sequence' => 2, 'installments_count' => 2, 'amount' => 1000, 'due_date' => $installmentDue, 'status' => 'a_payer',
        ]);
        $this->travelTo($schedule->due_date->copy()->addDay()->setTime(9, 0));

        $this->asAdmin()->getJson('/api/v1/admin/payments/schedules/'.$schedule->id)->assertOk()
            ->assertJsonPath('data.state.value', 'prevue')
            ->assertJsonPath('data.due_date', $installmentDue)
            ->assertJsonPath('data.is_flexible', true)
            ->assertJsonPath('data.installments.0.sequence', 2)
            ->assertJsonPath('data.installments.0.is_open', true);
    }

    public function test_the_schedule_page_details_the_amount_and_the_days_of_the_period(): void
    {
        $this->confirmSite();
        $deposit = PaymentSchedule::query()->where('schedule_type', 'acompte')->firstOrFail();
        $schedule = $this->nextWeekly();

        $this->asAdmin()->getJson("/api/v1/admin/payments/schedules/{$schedule->id}")->assertOk()
            ->assertJsonPath('data.workers_amount', $schedule->workers_amount)
            ->assertJsonPath('data.promoter_commission_amount', $schedule->promoter_commission_amount)
            ->assertJsonPath('data.deposit_deduction_amount', $schedule->deposit_deduction_amount)
            ->assertJsonPath('data.days.validated', 0)
            ->assertJsonPath('data.payments', [])
            ->assertJsonPath('data.can.remind', false);

        $this->getJson("/api/v1/admin/payments/schedules/{$deposit->id}")->assertOk()
            ->assertJsonPath('data.days', null)
            ->assertJsonPath('data.payments.0.transaction.status.value', 'reussie');
    }

    public function test_a_due_schedule_can_be_reminded_once_a_day(): void
    {
        $this->confirmSite();
        $schedule = $this->nextWeekly();

        $this->asAdmin()->postJson("/api/v1/admin/payments/schedules/{$schedule->id}/remind")->assertUnprocessable()->assertJsonValidationErrors('payment');

        $this->travelTo($schedule->due_date->copy()->addDay()->setTime(9, 0));
        $this->asAdmin()->postJson("/api/v1/admin/payments/schedules/{$schedule->id}/remind")->assertOk()
            ->assertJsonPath('message', 'Promoteur relancé.');

        $this->assertSame(1, Notification::query()->where('event_code', 'payment.late')->count());
        $this->assertTrue(AuditLog::query()->where('action', 'payments.reminded')->where('subject_id', $schedule->id)->exists());
        $this->assertNotNull($schedule->refresh()->last_reminder_at);

        $this->postJson("/api/v1/admin/payments/schedules/{$schedule->id}/remind")->assertUnprocessable()->assertJsonValidationErrors('payment');
        $this->assertSame(1, Notification::query()->where('event_code', 'payment.late')->count());
    }

    public function test_exports_are_audited(): void
    {
        $this->confirmSite();
        $transaction = PaymentTransaction::query()->sole();

        $collections = $this->asAdmin()->get('/api/v1/admin/payments/export')->assertOk();
        $this->assertStringContainsString($transaction->reference, $collections->streamedContent());

        $schedules = $this->get('/api/v1/admin/payments/schedules/export?type=acompte')->assertOk();
        $this->assertStringContainsString('Acompte', $schedules->streamedContent());
        $this->assertSame(2, AuditLog::query()->whereIn('action', ['payments.exported', 'payments.schedules_exported'])->count());
    }

    public function test_permissions_are_enforced(): void
    {
        $this->confirmSite();
        $schedule = $this->nextWeekly();

        $this->asAdmin('operations')->getJson('/api/v1/admin/payments')->assertForbidden();
        $this->getJson('/api/v1/admin/payments/schedules')->assertForbidden();
        $this->postJson("/api/v1/admin/payments/schedules/{$schedule->id}/remind")->assertForbidden();
    }

    public function test_unknown_filters_are_refused(): void
    {
        $this->seed(AdminAccessSeeder::class);
        $this->asAdmin()->getJson('/api/v1/admin/payments?status=inconnu')->assertUnprocessable();
        $this->getJson('/api/v1/admin/payments?settlement=applique')->assertUnprocessable();
        $this->getJson('/api/v1/admin/payments/schedules?state=inconnu')->assertUnprocessable();
    }
}
