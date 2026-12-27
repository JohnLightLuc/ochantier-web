<?php

namespace Tests\Feature\Contractor;

use App\Enums\AssignmentStatus;
use App\Enums\AvailabilityStatus;
use App\Enums\ContractorVerificationStatus;
use App\Enums\PaymentTransactionPurpose;
use App\Enums\PaymentTransactionStatus;
use App\Enums\StaffingRequestStatus;
use App\Enums\TransactionStatusSource;
use App\Enums\WorkerVerificationStatus;
use App\Models\Admin;
use App\Models\Assignment;
use App\Models\Commune;
use App\Models\Notification;
use App\Models\Offer;
use App\Models\PaymentMethod;
use App\Models\PaymentOperator;
use App\Models\PaymentTransaction;
use App\Models\StaffingRequest;
use App\Models\Worker;
use App\Support\Auth\AdminSessions;
use App\Support\Auth\DeviceContext;
use App\Support\Contractor\ContractorPayments;
use App\Support\Contractor\ContractorTeam;
use App\Support\Payments\GatewayResult;
use App\Support\Payments\PaymentHolds;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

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

    public function test_the_back_office_pages_and_searches_the_requests_of_a_status(): void
    {
        $line = fn (string $trade) => [['trade_id' => $this->trade($trade), 'headcount' => 1, 'daily_rate' => 20000]];
        $late = $this->publish(['start_date' => $this->day(20), 'days' => 3, 'lines' => $line('macon')])->json('data.id');
        $early = $this->publish(['start_date' => $this->day(12), 'days' => 3, 'lines' => $line('plombier')])->json('data.id');
        $url = '/api/v1/admin/staffing-requests';

        $this->asAdmin();
        $this->getJson($url.'?per_page=1')->assertOk()
            ->assertJsonPath('data.*.id', [$early])
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.counts', ['recherche' => 2, 'offre' => 0, 'payee' => 0, 'refusee' => 0, 'annulee' => 0]);
        $this->getJson($url.'?per_page=1&page=2')->assertJsonPath('data.*.id', [$late])->assertJsonPath('meta.current_page', 2);

        foreach (['maçon' => 1, 'ACACIAS' => 2, 'yao serge' => 2, StaffingRequest::query()->findOrFail($late)->reference => 1, '100%' => 0] as $search => $total) {
            $this->getJson($url.'?'.http_build_query(['search' => $search]))->assertJsonPath('meta.total', $total)->assertJsonPath('meta.counts.recherche', 2);
        }

        // Une fois la recherche close, les plus récentes passent en premier.
        StaffingRequest::query()->update(['status' => StaffingRequestStatus::Annulee]);
        $this->getJson($url.'?status=annulee')->assertJsonPath('data.*.id', [$late, $early]);
        $this->getJson($url.'?per_page=101')->assertJsonValidationErrors('per_page');
    }

    public function test_the_back_office_opens_a_request_whatever_its_status(): void
    {
        $id = $this->offered();

        $this->asAdmin('support');
        $this->getJson("/api/v1/admin/staffing-requests/{$id}")
            ->assertOk()
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.status.value', 'offre')
            ->assertJsonPath('data.contractor.name', 'Yao Serge Koffi')
            ->assertJsonPath('data.site.title', 'Résidence Les Acacias');
        $this->getJson('/api/v1/admin/staffing-requests/01a1f40c-0000-7000-8000-0000000000ff')->assertNotFound();
    }

    public function test_the_back_office_lists_the_workers_really_free_for_each_need(): void
    {
        $far = $this->worker('Touré Ali', 'macon', 23600);
        $far->update(['residence_commune_id' => Commune::query()->where('city_id', '!=', Commune::query()->where('name', 'Cocody')->value('city_id'))->value('id'), 'rating_avg' => 5]);
        $local = $this->worker('Yao Koffi', 'macon', 20000);
        $best = $this->worker('Bamba Seydou', 'macon', 22000);
        $best->update(['rating_avg' => 4.9]);
        $this->assignedElsewhere($this->worker('Koné Moussa', 'macon', 20000));
        $this->worker('Ali Ouattara', 'macon', 20000, AvailabilityStatus::Indisponible);
        $this->worker('Serge Aka', 'macon', 20000, status: WorkerVerificationStatus::Soumis);
        $plumber = $this->worker('Yao Konan', 'plombier', 18200);
        $id = $this->publish()->json('data.id');

        $this->asAdmin();
        $data = $this->getJson("/api/v1/admin/staffing-requests/{$id}/candidates")->assertOk()->json('data');

        $lines = collect($data)->keyBy('trade.code');
        $this->assertSame([$best->id, $local->id, $far->id], array_column($lines['macon']['workers'], 'id'));
        $this->assertSame(3, $lines['macon']['total']);
        $this->assertSame([$plumber->id], array_column($lines['plombier']['workers'], 'id'));
        $this->assertSame(StaffingRequest::query()->findOrFail($id)->lines()->where('trade_id', $this->trade('macon'))->value('id'), $lines['macon']['line_id']);
        $this->assertSame('Bamba Seydou', $lines['macon']['workers'][0]['full_name']);
        $this->assertSame(22000, $lines['macon']['workers'][0]['daily_rate']);
        $this->assertSame('Cocody', $lines['macon']['workers'][0]['commune']['name']);
        $this->assertNotNull($lines['macon']['workers'][0]['phone']);
    }

    public function test_the_free_workers_are_only_listed_for_an_open_search_and_with_both_rights(): void
    {
        $id = $this->offered();

        $this->asAdmin();
        $this->getJson("/api/v1/admin/staffing-requests/{$id}/candidates")->assertUnprocessable()->assertJsonPath('errors.staffing_request.0', 'Cette recherche n’attend plus d’offre.');
        $this->getJson('/api/v1/admin/staffing-requests/01a1f40c-0000-7000-8000-0000000000ff/candidates')->assertNotFound();

        $this->asAdmin('support');
        $this->getJson("/api/v1/admin/staffing-requests/{$id}/candidates")->assertForbidden();
    }

    #[DataProvider('unsuitableWorkers')]
    public function test_an_unsuitable_worker_cannot_be_chosen(string $trade, AvailabilityStatus $availability, WorkerVerificationStatus $status): void
    {
        $worker = $this->worker('Yao Koffi', $trade, 20000, $availability, $status);

        $this->assertChoiceRefused(fn (string $line) => [['line_id' => $line, 'worker_id' => $worker->id]], 'Yao Koffi ne peut pas être proposé : dossier non validé, ouvrier indisponible ou d’un autre métier.');
    }

    /**
     * @return array<string, array{string, AvailabilityStatus, WorkerVerificationStatus}>
     */
    public static function unsuitableWorkers(): array
    {
        return [
            'autre métier' => ['plombier', AvailabilityStatus::Disponible, WorkerVerificationStatus::Valide],
            'dossier non validé' => ['macon', AvailabilityStatus::Disponible, WorkerVerificationStatus::Soumis],
            'indisponible' => ['macon', AvailabilityStatus::Indisponible, WorkerVerificationStatus::Valide],
        ];
    }

    public function test_a_worker_assigned_on_the_period_cannot_be_chosen(): void
    {
        $worker = $this->worker('Yao Koffi', 'macon', 20000);
        $this->assignedElsewhere($worker);

        $this->assertChoiceRefused(fn (string $line) => [['line_id' => $line, 'worker_id' => $worker->id]], 'Yao Koffi est déjà affecté sur cette période.');
    }

    public function test_an_unknown_worker_or_need_is_refused_instead_of_being_ignored(): void
    {
        $unknown = '01a1f40c-0000-7000-8000-0000000000ff';
        $worker = $this->worker('Yao Koffi', 'macon', 20000);

        $this->assertChoiceRefused(fn (string $line) => [['line_id' => $line, 'worker_id' => $worker->id], ['line_id' => $line, 'worker_id' => $unknown]], 'Un des ouvriers choisis est introuvable.');
        $this->assertChoiceRefused(fn (string $line) => [['line_id' => $unknown, 'worker_id' => $worker->id]], 'Un des besoins indiqués n’appartient pas à cette recherche.');
    }

    public function test_a_choice_cannot_exceed_the_headcount_nor_repeat_a_worker(): void
    {
        $workers = [$this->worker('Yao Koffi', 'macon', 20000), $this->worker('Bamba Seydou', 'macon', 22000), $this->worker('Touré Ali', 'macon', 22000)];

        $this->assertChoiceRefused(fn (string $line) => array_map(fn ($worker) => ['line_id' => $line, 'worker_id' => $worker->id], $workers), 'Trop d’ouvriers choisis pour le métier Maçon : 2 au plus.');
        $this->assertChoiceRefused(fn (string $line) => array_fill(0, 2, ['line_id' => $line, 'worker_id' => $workers[0]->id]), 'Un même ouvrier ne peut pas être proposé deux fois.');
    }

    /**
     * Le choix d’ouvriers est refusé avec ce message pour une recherche de 2 maçons, qui reste ouverte et sans ouvrier.
     *
     * @param  callable(string): list<array{line_id: string, worker_id: string}>  $workers
     */
    private function assertChoiceRefused(callable $workers, string $message): void
    {
        $this->asContractor();
        $id = $this->publish(['start_date' => $this->day(10), 'days' => 7, 'lines' => [['trade_id' => $this->trade('macon'), 'headcount' => 2, 'daily_rate' => 20000]]])->assertCreated()->json('data.id');
        $line = StaffingRequest::query()->findOrFail($id)->lines()->sole();

        $this->asAdmin();
        $this->postJson("/api/v1/admin/staffing-requests/{$id}/offer", ['workers' => $workers($line->id)])
            ->assertUnprocessable()
            ->assertJsonPath('errors.workers.0', $message);
        $this->assertSame(StaffingRequestStatus::Recherche, StaffingRequest::query()->findOrFail($id)->status);
        $this->assertSame(0, $line->workers()->count());
    }

    /**
     * Affecte l’ouvrier à l’équipe du chantier, du 12e au 14e jour.
     */
    private function assignedElsewhere(Worker $worker): void
    {
        app(ContractorTeam::class)->createAssignment($this->contractor, $this->offer->site, $this->user, $worker, 'Maçon', 20000, CarbonImmutable::parse($this->day(12)), CarbonImmutable::parse($this->day(14)));
    }

    private function asAdmin(string $role = 'operations'): void
    {
        $admin = Admin::factory()->role($role)->create();
        $this->withAccessToken(app(AdminSessions::class)->open($admin, new DeviceContext('Chrome', null, 'web', null, '127.0.0.1', 'phpunit'))->accessToken);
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
