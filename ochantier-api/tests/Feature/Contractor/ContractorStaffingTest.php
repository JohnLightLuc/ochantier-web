<?php

namespace Tests\Feature\Contractor;

use App\Enums\AssignmentStatus;
use App\Enums\AvailabilityStatus;
use App\Enums\ContractorVerificationStatus;
use App\Enums\PaymentTransactionPurpose;
use App\Enums\PaymentTransactionStatus;
use App\Enums\StaffingRequestStatus;
use App\Enums\TransactionStatusSource;
use App\Models\Admin;
use App\Models\Assignment;
use App\Models\Notification;
use App\Models\Offer;
use App\Models\PaymentMethod;
use App\Models\PaymentOperator;
use App\Models\PaymentTransaction;
use App\Models\StaffingRequest;
use App\Support\Auth\AdminSessions;
use App\Support\Auth\DeviceContext;
use App\Support\Contractor\ContractorPayments;
use App\Support\Payments\GatewayResult;
use App\Support\Payments\PaymentHolds;
use Illuminate\Testing\TestResponse;

class ContractorStaffingTest extends ContractorMarketTestCase
{
    private Offer $offer;

    private string $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contractor->update(['verification_status' => ContractorVerificationStatus::Valide]);
        $this->subscribe();
        $this->offer = $this->publishedContract('Résidence Les Acacias', 'Cocody');
        $this->site = $this->offer->site_id;

        $bid = $this->asContractor()->postJson("/api/v1/contractor/opportunities/offers/{$this->offer->id}/response", [
            'mode' => 'contre_proposition', 'amount' => 3000000, 'start_date' => $this->day(10), 'end_date' => $this->day(39), 'team_size' => 6,
        ])->json('data.id');
        $this->asPromoter()->postJson("/api/v1/promoter/sites/{$this->site}/contractor-offers/{$bid}/choose")->assertOk();
        $this->postJson('/api/v1/promoter/payments', ['contractor_bid_id' => $bid, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712349999'], ['Idempotency-Key' => 'acompte-effectifs'])->assertCreated();
        $this->asContractor();
    }

    public function test_a_partial_offer_is_paid_and_the_search_continues_for_the_missing_workers(): void
    {
        $this->worker('Yao Koffi', 'macon', 20000);
        $this->worker('Bamba Seydou', 'macon', 22000);
        $this->worker('Awa Traoré', 'plombier', 18000);
        $this->worker('Ali Ouattara', 'macon', 15000, AvailabilityStatus::Indisponible);

        $this->publish(['start_date' => $this->day(5), 'days' => 14, 'lines' => [['trade_id' => $this->trade('macon'), 'headcount' => 3, 'daily_rate' => 20000]]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.start_date.0', 'La période doit être comprise dans les dates du chantier ('.now()->addDays(10)->format('d/m/Y').' – '.now()->addDays(39)->format('d/m/Y').').');

        $id = $this->publish()
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'recherche')
            ->assertJsonPath('data.summary', '3 × Maçon, 1 × Plombier')
            ->assertJsonPath('data.wanted', 4)
            ->assertJsonPath('data.conditions.estimate', true)
            ->assertJsonPath('data.conditions.total', (3 * 20000 + 18000) * 14)
            ->assertJsonPath('data.actions.cancel', true)
            ->json('data.id');

        $this->artisan('ochantier:simulate-staffing')->assertSuccessful();
        $this->assertTrue(Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'staffing.offer')->exists());

        $total = (2 * 20000 + 18000) * 14;
        $detail = $this->getJson("/api/v1/contractor/sites/{$this->site}/staffing-requests/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'offre')
            ->assertJsonPath('data.found', 3)
            ->assertJsonPath('data.banner.title', 'Proposition partielle')
            ->assertJsonPath('data.lines.0.missing', 1)
            ->assertJsonPath('data.conditions.total', $total)
            ->assertJsonPath('data.conditions.service_fee_amount', (int) round($total * 5 / 100))
            ->assertJsonPath('data.tracking.2.state', 'current')
            ->json('data');
        $this->assertNotContains('Ali Ouattara', array_column($detail['lines'][0]['workers'], 'name'));

        $quote = $this->postJson("/api/v1/contractor/sites/{$this->site}/staffing-requests/{$id}/payment-quote", ['operator_code' => 'orange_money'])
            ->assertOk()
            ->assertJsonPath('data.amount', $detail['conditions']['deposit_amount'] + $detail['conditions']['service_fee_amount'])
            ->json('data');
        $this->assertGreaterThan($quote['amount'], $quote['total']);

        $this->pay($id)
            ->assertCreated()
            ->assertJsonPath('message', 'Acompte payé : les ouvriers ont rejoint votre équipe.')
            ->assertJsonPath('data.transaction.status.value', 'reussie')
            ->assertJsonPath('data.status.value', 'payee')
            ->assertJsonPath('data.payment.operator', 'Orange Money')
            ->assertJsonPath('data.installments.0.label', 'Semaine 1/2');
        $this->pay($id)->assertCreated();

        $transaction = PaymentTransaction::query()->where('purpose', PaymentTransactionPurpose::Effectifs->value)->sole();
        $this->assertSame('contractor', $transaction->payer_type);
        $this->assertSame(3, Assignment::query()->where('status', AssignmentStatus::Confirmee->value)->count());
        $this->assertTrue(Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'staffing.paid')->exists());

        $installments = StaffingRequest::query()->findOrFail($id)->installments;
        $this->assertSame($total - $detail['conditions']['deposit_amount'], (int) $installments->sum('amount'));

        $this->getJson("/api/v1/contractor/sites/{$this->site}/team")->assertJsonPath('data.count', 3);
        $list = $this->getJson("/api/v1/contractor/sites/{$this->site}/staffing-requests")->assertJsonPath('meta.count', 2)->json('data');
        $continuation = collect($list)->firstWhere('parent_request_id', $id);
        $this->assertSame('1 × Maçon', $continuation['summary']);
        $this->assertSame('recherche', $continuation['status']['value']);

        $due = $this->getJson('/api/v1/contractor/payments/installments')->assertOk()->assertJsonPath('meta.count', 2)->json('data');
        $installmentQuote = $this->postJson("/api/v1/contractor/payments/installments/{$due[0]['id']}/quote", ['operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345678'])
            ->assertOk()
            ->assertJsonPath('data.amount', $due[0]['amount'])
            ->json('data');
        $this->assertSame($installmentQuote['amount'] + $installmentQuote['fees'], $installmentQuote['total']);
        $this->postJson("/api/v1/contractor/payments/installments/{$due[0]['id']}/pay", ['operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345678'], ['Idempotency-Key' => 'semaine-1'])
            ->assertCreated()
            ->assertJsonPath('message', 'Échéance payée.');
        $this->postJson("/api/v1/contractor/payments/installments/{$due[0]['id']}/pay", ['operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345678'], ['Idempotency-Key' => 'semaine-1-bis'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.installment.0', 'Cette échéance est déjà payée.');
        $this->getJson('/api/v1/contractor/payments/installments')->assertJsonPath('meta.count', 1);

        $this->asPromoter()->getJson('/api/v1/promoter/payments')->assertJsonMissing(['label' => 'Semaine 1/2']);
    }

    public function test_an_offer_can_be_refused_and_a_search_cancelled(): void
    {
        $this->worker('Yao Koffi', 'macon', 20000);
        $id = $this->publish(['start_date' => $this->day(10), 'days' => 7, 'lines' => [['trade_id' => $this->trade('macon'), 'headcount' => 1, 'daily_rate' => 20000]]])->json('data.id');

        $this->postJson("/api/v1/contractor/sites/{$this->site}/staffing-requests/{$id}/refuse")
            ->assertUnprocessable()
            ->assertJsonPath('errors.staffing_request.0', 'Aucune offre n’est en attente pour cette recherche.');

        $this->artisan('ochantier:simulate-staffing', ['request' => $id])->assertSuccessful();
        $this->postJson("/api/v1/contractor/sites/{$this->site}/staffing-requests/{$id}/refuse")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'refusee')
            ->assertJsonPath('data.lines.0.workers.0.status', 'libere');
        $this->assertSame(0, Assignment::query()->count());

        $other = $this->publish(['start_date' => $this->day(12), 'days' => 3, 'lines' => [['trade_id' => $this->trade('plombier'), 'headcount' => 1, 'daily_rate' => 18000]]])->json('data.id');
        $this->artisan('ochantier:simulate-staffing', ['request' => $other])->assertSuccessful();
        $this->assertSame(StaffingRequestStatus::Recherche, StaffingRequest::query()->findOrFail($other)->status);
        $this->postJson("/api/v1/contractor/sites/{$this->site}/staffing-requests/{$other}/cancel")->assertOk()->assertJsonPath('data.status.value', 'annulee');
    }

    public function test_the_back_office_builds_the_offer_with_chosen_workers(): void
    {
        $first = $this->worker('Yao Koffi', 'macon', 20000);
        $chosen = $this->worker('Bamba Seydou', 'macon', 22000);
        $id = $this->publish(['start_date' => $this->day(10), 'days' => 7, 'lines' => [['trade_id' => $this->trade('macon'), 'headcount' => 1, 'daily_rate' => 20000]]])->json('data.id');
        $line = StaffingRequest::query()->findOrFail($id)->lines()->sole();

        $admin = Admin::factory()->role('operations')->create();
        $this->withAccessToken(app(AdminSessions::class)->open($admin, new DeviceContext('Chrome', null, 'web', null, '127.0.0.1', 'phpunit'))->accessToken);

        $this->getJson('/api/v1/admin/staffing-requests')->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.contractor.name', 'Yao Serge Koffi');
        $this->postJson("/api/v1/admin/staffing-requests/{$id}/offer", ['workers' => [['line_id' => $line->id, 'worker_id' => $chosen->id]]])
            ->assertOk()
            ->assertJsonPath('message', 'Offre envoyée à l’entrepreneur.')
            ->assertJsonPath('data.lines.0.workers.0.name', 'Bamba Seydou')
            ->assertJsonPath('data.banner.title', 'Proposition complète');
        $this->assertNotSame($first->id, $line->workers()->sole()->worker_id);
    }

    public function test_a_deposit_awaiting_validation_is_applied_once_the_provider_confirms_it(): void
    {
        $id = $this->offered();

        $this->pay($id, '0712341111')
            ->assertStatus(202)
            ->assertJsonPath('message', 'Validez le paiement sur votre téléphone.')
            ->assertJsonPath('data.transaction.status.value', 'en_attente')
            ->assertJsonPath('data.transaction.next_action.type', 'wait_push')
            ->assertJsonPath('data.transaction.target.kind', 'acompte')
            ->assertJsonPath('data.transaction.target.staffing_request_id', $id)
            ->assertJsonPath('data.status.value', 'offre');
        $transaction = $this->deposit($id);
        $this->pay($id, '0712341111')->assertStatus(202)->assertJsonPath('data.transaction.id', $transaction->id);
        $this->assertSame(StaffingRequestStatus::Offre, StaffingRequest::query()->findOrFail($id)->status);
        $this->assertSame(0, Assignment::query()->count());
        $this->assertSame(['type' => 'wait_push'], $transaction->metadata['next_action']);

        $this->pay($id, '0712345678', 'autre-cle')
            ->assertConflict()
            ->assertJsonPath('message', 'Un paiement est déjà en cours pour cet élément. Patientez quelques instants avant de réessayer.')
            ->assertJsonPath('code', 'payment_in_progress')
            ->assertJsonPath('data.transaction_id', $transaction->id);

        $payments = app(ContractorPayments::class);
        $payments->resolve($transaction, GatewayResult::succeeded('SIM-CONFIRME'), TransactionStatusSource::Rapprochement);
        $payments->resolve($transaction, GatewayResult::succeeded('SIM-CONFIRME'), TransactionStatusSource::Webhook);

        $transaction->refresh();
        $this->assertSame(PaymentTransactionStatus::Reussie, $transaction->status);
        $this->assertSame('SIM-CONFIRME', $transaction->provider_reference);
        $this->assertSame(StaffingRequestStatus::Payee, StaffingRequest::query()->findOrFail($id)->status);
        $this->assertSame($transaction->id, StaffingRequest::query()->findOrFail($id)->deposit_transaction_id);
        $this->assertSame(1, Assignment::query()->where('status', AssignmentStatus::Confirmee->value)->count());
        $this->assertSame(1, Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'staffing.paid')->count());
        $this->assertSame(['initiee', 'en_attente', 'reussie'], $transaction->statusHistories()->orderBy('created_at')->pluck('to_status')->map(fn ($status) => $status->value)->all());
    }

    public function test_an_unreachable_provider_leaves_the_deposit_open_for_verification(): void
    {
        $id = $this->offered();

        $this->pay($id, '0712343333')
            ->assertStatus(202)
            ->assertJsonPath('message', 'Paiement en cours de vérification. Vous serez notifié dès qu’il sera confirmé.')
            ->assertJsonPath('data.transaction.status.value', 'initiee')
            ->assertJsonPath('data.transaction.next_action', null);

        $transaction = $this->deposit($id);
        $this->assertNotNull($transaction->next_check_at);
        $this->assertSame(StaffingRequestStatus::Offre, StaffingRequest::query()->findOrFail($id)->status);
        $this->assertSame(0, Assignment::query()->count());

        // Le prestataire ne connaît pas la demande : la vérification la clôt et libère l’offre.
        $this->travel(3)->minutes();
        $this->artisan('ochantier:reconcile-payments')->assertSuccessful();
        $this->assertSame(PaymentTransactionStatus::Echouee, $this->deposit($id)->status);
        $this->assertFalse(app(PaymentHolds::class)->isHeld('staffing_request', $id));
    }

    public function test_the_scheduled_check_applies_a_deposit_validated_on_the_phone(): void
    {
        $id = $this->offered();
        $transaction = $this->pay($id, '0712341111')->json('data.transaction');
        $this->getJson("/api/v1/contractor/payments/transactions/{$transaction['id']}")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'en_attente')
            ->assertJsonPath('data.next_action.type', 'wait_push')
            ->assertJsonPath('data.settlement', null);
        $this->assertNotNull($transaction['expires_at']);

        $this->travel(2)->minutes();
        $this->artisan('ochantier:reconcile-payments')->assertSuccessful();
        $this->artisan('ochantier:reconcile-payments')->assertSuccessful();

        $this->getJson("/api/v1/contractor/payments/transactions/{$transaction['id']}")
            ->assertOk()
            ->assertJsonPath('message', 'Paiement réussi.')
            ->assertJsonPath('data.status.value', 'reussie')
            ->assertJsonPath('data.settlement', 'applique')
            ->assertJsonPath('data.next_action', null)
            ->assertJsonPath('data.expires_at', null);

        $this->assertSame(PaymentTransactionStatus::Reussie, $this->deposit($id)->status);
        $this->assertSame(StaffingRequestStatus::Payee, StaffingRequest::query()->findOrFail($id)->status);
        $this->assertSame(1, Assignment::query()->count());
        $this->assertSame(1, Notification::query()->where('event_code', 'staffing.paid')->count());
    }

    public function test_a_deposit_never_validated_expires_and_frees_the_offer(): void
    {
        $id = $this->offered();
        $this->pay($id, '0712342222');

        $this->travel(5)->minutes();
        $this->artisan('ochantier:reconcile-payments')->assertSuccessful();
        $this->assertSame(PaymentTransactionStatus::EnAttente, $this->deposit($id)->status);

        $this->travel(10)->minutes();
        $this->artisan('ochantier:reconcile-payments')->assertSuccessful();

        $transaction = $this->deposit($id);
        $this->assertSame(PaymentTransactionStatus::Expiree, $transaction->status);
        $this->assertNull($transaction->next_check_at);
        $this->assertSame(StaffingRequestStatus::Offre, StaffingRequest::query()->findOrFail($id)->status);
        $this->assertFalse(app(PaymentHolds::class)->isHeld('staffing_request', $id));
    }

    public function test_a_signed_webhook_applies_a_pending_deposit_exactly_once(): void
    {
        config(['services.payments.simulation_webhook_secret' => 'secret-de-test']);
        $id = $this->offered();
        $this->pay($id, '0712341111');
        $transaction = $this->deposit($id);
        $payload = ['event_id' => 'evt-pro-1', 'reference' => $transaction->reference, 'status' => 'reussie', 'amount' => $transaction->amount + $transaction->fees_amount, 'currency' => 'XOF'];

        $this->webhook($payload)->assertOk()->assertJsonPath('message', 'Notification traitée.');
        $this->webhook($payload)->assertOk()->assertJsonPath('message', 'Notification déjà reçue.');

        $this->assertSame(PaymentTransactionStatus::Reussie, $this->deposit($id)->status);
        $this->assertSame(1, Assignment::query()->count());
        $this->assertSame(1, Notification::query()->where('event_code', 'staffing.paid')->count());
        $this->assertSame('webhook', $this->deposit($id)->statusHistories()->where('to_status', 'reussie')->sole()->source->value);
    }

    public function test_a_webhook_with_another_amount_is_ignored(): void
    {
        config(['services.payments.simulation_webhook_secret' => 'secret-de-test']);
        $id = $this->offered();
        $this->pay($id, '0712341111');
        $transaction = $this->deposit($id);

        $this->webhook(['event_id' => 'evt-pro-2', 'reference' => $transaction->reference, 'status' => 'reussie', 'amount' => 100, 'currency' => 'XOF'])
            ->assertOk()
            ->assertJsonPath('message', 'Notification ignorée.');

        $this->assertSame(PaymentTransactionStatus::EnAttente, $this->deposit($id)->status);
        $this->assertSame(0, Assignment::query()->count());
    }

    public function test_a_refused_deposit_frees_the_offer_for_another_attempt(): void
    {
        $id = $this->offered();

        $this->pay($id, '0712340000', 'essai-1')
            ->assertOk()
            ->assertJsonPath('message', 'Le paiement n’a pas abouti. Vous pouvez réessayer.')
            ->assertJsonPath('data.transaction.status.value', 'echouee')
            ->assertJsonPath('data.transaction.failure_message', 'Solde insuffisant sur ce compte Orange Money.');
        $this->assertSame(StaffingRequestStatus::Offre, StaffingRequest::query()->findOrFail($id)->status);

        $this->pay($id, '0712345678', 'essai-2')->assertCreated()->assertJsonPath('data.transaction.status.value', 'reussie');
        $this->assertSame(1, Assignment::query()->count());
    }

    public function test_an_installment_awaiting_validation_is_paid_once_collected(): void
    {
        $id = $this->offered();
        $this->pay($id)->assertCreated();
        $installment = StaffingRequest::query()->findOrFail($id)->installments()->orderBy('sequence')->firstOrFail();

        $this->postJson("/api/v1/contractor/payments/installments/{$installment->id}/pay", ['operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712341111'], ['Idempotency-Key' => 'semaine-attente'])
            ->assertJsonPath('data.transaction.status.value', 'en_attente');
        $this->assertSame('a_payer', $installment->refresh()->status);

        $transaction = PaymentTransaction::query()->where('idempotency_key', 'semaine-attente')->sole();
        app(ContractorPayments::class)->resolve($transaction, GatewayResult::succeeded('SIM-SEMAINE'), TransactionStatusSource::Rapprochement);

        $this->assertSame('payee', $installment->refresh()->status);
        $this->assertSame($transaction->id, $installment->payment_transaction_id);
    }

    public function test_a_deposit_collected_when_the_offer_is_no_longer_payable_is_flagged_for_refund(): void
    {
        $id = $this->offered();
        $this->pay($id, '0712341111');
        StaffingRequest::query()->findOrFail($id)->update(['status' => StaffingRequestStatus::Annulee]);

        app(ContractorPayments::class)->resolve($this->deposit($id), GatewayResult::succeeded('SIM-TARDIF'), TransactionStatusSource::Webhook);

        $transaction = $this->deposit($id);
        $this->assertSame(PaymentTransactionStatus::Reussie, $transaction->status);
        $this->assertEquals(['status' => 'non_applique', 'reason' => 'Cette offre n’est plus en attente de paiement.'], $transaction->metadata['settlement']);
        $this->assertSame(0, Assignment::query()->count());
        $this->assertFalse(Notification::query()->where('event_code', 'staffing.paid')->exists());
        $this->getJson("/api/v1/contractor/payments/transactions/{$transaction->id}")
            ->assertOk()
            ->assertJsonPath('data.settlement', 'non_applique')
            ->assertJsonPath('message', 'Paiement reçu, mais il n’a pas pu être appliqué. Notre équipe vous contacte pour le remboursement.');
        $this->assertFalse(app(PaymentHolds::class)->isHeld('staffing_request', $id));
    }

    public function test_a_deposit_not_applied_is_refunded_to_the_contractor_from_the_back_office(): void
    {
        $id = $this->offered();
        $this->pay($id, '0712341111');
        StaffingRequest::query()->findOrFail($id)->update(['status' => StaffingRequestStatus::Annulee]);
        app(ContractorPayments::class)->resolve($this->deposit($id), GatewayResult::succeeded('SIM-TARDIF'), TransactionStatusSource::Webhook);
        $transaction = $this->deposit($id);
        $total = $transaction->amount + $transaction->fees_amount;

        $preparer = Admin::factory()->role('finance')->create();
        $approver = Admin::factory()->role('finance')->create();
        $as = fn (Admin $admin) => $this->withAccessToken(app(AdminSessions::class)->open($admin, new DeviceContext('Chrome', null, 'web', null, '127.0.0.1', 'phpunit'))->accessToken);

        $as($preparer)->getJson('/api/v1/admin/payments?settlement=non_applique&payer=contractor')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.payer.type', 'contractor')
            ->assertJsonPath('data.0.settlement.can_refund', true)
            ->assertJsonPath('data.0.settlement.refund', null);

        $refund = $this->postJson("/api/v1/admin/payments/{$transaction->id}/refund")->assertCreated()
            ->assertJsonPath('message', 'Remboursement demandé : il doit être validé par une autre personne.')
            ->assertJsonPath('data.origin.value', 'non_applique')
            ->assertJsonPath('data.status.value', 'demande')
            ->assertJsonPath('data.amount', $total)
            ->assertJsonPath('data.mission', null)
            ->assertJsonPath('data.site', null)
            ->assertJsonPath('data.beneficiary.type', 'contractor')
            ->assertJsonPath('data.beneficiary.name', $this->contractor->name)
            ->assertJsonPath('data.promoter.full_name', $this->contractor->name)
            ->assertJsonPath('data.transaction.reference', $transaction->reference)
            ->assertJsonPath('data.reason', 'Paiement '.$transaction->reference.' encaissé mais non appliqué : Cette offre n’est plus en attente de paiement.')
            ->json('data.id');
        $this->postJson("/api/v1/admin/payments/{$transaction->id}/refund")->assertUnprocessable()->assertJsonPath('errors.refund.0', 'Un remboursement est déjà demandé pour ce paiement.');
        $this->getJson('/api/v1/admin/payments?settlement=non_applique')->assertJsonPath('data.0.settlement.refund.id', $refund)->assertJsonPath('data.0.settlement.can_refund', false);
        $this->getJson('/api/v1/admin/refunds?search='.urlencode((string) $this->contractor->name))->assertOk()->assertJsonPath('meta.total', 1);

        $operator = PaymentOperator::query()->where('code', 'orange_money')->firstOrFail();
        $this->postJson("/api/v1/admin/refunds/{$refund}/number", ['operator_id' => $operator->id, 'dial_code' => '225', 'phone_number' => '0712345678'])->assertOk()
            ->assertJsonPath('data.can_approve', false);
        $this->assertSame('contractor', PaymentMethod::query()->where('owner_id', $this->contractor->id)->sole()->owner_type);

        $as($approver)->postJson("/api/v1/admin/refunds/{$refund}/approve")->assertOk()
            ->assertJsonPath('message', 'Remboursement envoyé.')
            ->assertJsonPath('data.status.value', 'execute');
        $this->assertTrue(Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'payment.refunded')->exists());
    }

    public function test_a_payment_of_another_account_is_not_found(): void
    {
        $other = PaymentTransaction::query()->where('payer_type', 'promoter_profile')->firstOrFail();

        $this->getJson("/api/v1/contractor/payments/transactions/{$other->id}")->assertNotFound();
        $this->getJson('/api/v1/contractor/payments/transactions/pas-un-uuid')->assertNotFound();
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    private function publish(?array $data = null): TestResponse
    {
        return $this->postJson("/api/v1/contractor/sites/{$this->site}/staffing-requests", $data ?? [
            'start_date' => $this->day(10),
            'days' => 14,
            'lines' => [
                ['trade_id' => $this->trade('macon'), 'headcount' => 3, 'daily_rate' => 20000],
                ['trade_id' => $this->trade('plombier'), 'headcount' => 1, 'daily_rate' => 18000],
            ],
        ]);
    }

    private function pay(string $id, string $phone = '0712345678', ?string $key = null): TestResponse
    {
        return $this->postJson("/api/v1/contractor/sites/{$this->site}/staffing-requests/{$id}/pay", ['operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => $phone], ['Idempotency-Key' => $key ?? 'effectifs-'.$id]);
    }

    /**
     * Recherche d’un maçon, avec l’offre construite par la simulation.
     */
    private function offered(): string
    {
        $this->worker('Yao Koffi', 'macon', 20000);
        $id = $this->publish(['start_date' => $this->day(10), 'days' => 7, 'lines' => [['trade_id' => $this->trade('macon'), 'headcount' => 1, 'daily_rate' => 20000]]])->assertCreated()->json('data.id');
        $this->artisan('ochantier:simulate-staffing')->assertSuccessful();
        $this->assertSame(StaffingRequestStatus::Offre, StaffingRequest::query()->findOrFail($id)->status);

        return $id;
    }

    private function deposit(string $id): PaymentTransaction
    {
        return PaymentTransaction::query()->where('purpose', PaymentTransactionPurpose::Effectifs->value)->where('metadata->staffing_request_id', $id)->latest()->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhook(array $payload): TestResponse
    {
        $body = (string) json_encode($payload);

        return $this->call('POST', '/api/v1/webhooks/payments/simulation', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_SIMULATION_SIGNATURE' => hash_hmac('sha256', $body, 'secret-de-test'),
        ], $body);
    }

    private function day(int $days): string
    {
        return now()->addDays($days)->toDateString();
    }
}
