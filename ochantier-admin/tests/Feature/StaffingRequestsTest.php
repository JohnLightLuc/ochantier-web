<?php

namespace Tests\Feature;

use App\Support\Api\ApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Recherches d’effectifs des professionnels, branchées sur l’API (api/v1/admin/staffing-requests) : liste par statut,
 * fiche et envoi de l’offre.
 */
class StaffingRequestsTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'http://localhost:8001/api/v1/admin';

    private const ID = '01a1f40c-0000-7000-8000-0000000000f1';

    private const LINE = '01a1f40c-0000-7000-8000-0000000000f2';

    private const WORKER = '01a1f40c-0000-7000-8000-0000000000f3';

    private const PAGE = '/recherches-effectifs/'.self::ID;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.ochantier_api.url' => self::API]);
        $this->withSession([]);
        $this->startSession();
        $this->signIn(['missions.read', 'missions.update', 'workers.read']);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function signIn(array $permissions): void
    {
        app(ApiTokens::class)->store([
            'access_token' => 'access-1',
            'refresh_token' => 'refresh-1',
            'expires_in' => 900,
            'session_id' => '9a0e0000-0000-4000-8000-000000000001',
            'admin' => ['id' => '1', 'full_name' => 'Awa Koné', 'email' => 'a.kone@ochantier.ci', 'roles' => [], 'permissions' => $permissions, 'must_change_password' => false],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function staffing(array $overrides = []): array
    {
        return [
            'id' => self::ID, 'reference' => 'EF-2026-0007', 'status' => ['value' => 'recherche', 'label' => 'Recherche en cours'], 'summary' => '2 × Maçon',
            'start_date' => '2027-01-10', 'end_date' => '2027-01-16', 'days' => 7, 'wanted' => 2, 'found' => 0, 'progress_label' => 'Recherche…', 'parent_request_id' => null, 'created_at' => '2026-12-26T10:00:00+00:00',
            'lines' => [['id' => self::LINE, 'trade' => ['id' => 't1', 'code' => 'macon', 'label' => 'Maçon'], 'headcount' => 2, 'daily_rate' => 20000, 'found' => 0, 'missing' => 2, 'workers' => []]],
            'conditions' => ['daily_cost' => 40000, 'total' => 280000, 'deposit_percent' => 30, 'deposit_amount' => 84000, 'balance_amount' => 196000, 'service_fee_percent' => 5, 'service_fee_amount' => 14000, 'estimate' => true, 'calculation' => ''],
            'payment' => null, 'installments' => [],
            'contractor' => ['id' => 'c1', 'reference' => 'ENT-00012', 'name' => 'BATI-CI Construction'],
            'site' => ['id' => 's1', 'reference' => 'CH-0001', 'title' => 'Villa Riviera'],
            ...$overrides,
        ];
    }

    /**
     * L’API répond la recherche dans son statut, et une liste vide pour les autres.
     *
     * @param  array<string, mixed>  $staffing
     */
    private function fakeApi(array $staffing): void
    {
        Http::fake([
            self::API.'/staffing-requests/*' => Http::response(['message' => 'Offre envoyée à l’entrepreneur.', 'data' => []]),
            self::API.'/staffing-requests?*' => fn (ClientRequest $r) => Http::response(['data' => $r->data()['status'] === $staffing['status']['value'] ? [$staffing] : [], 'meta' => []]),
            self::API.'/workers?*' => Http::response(['data' => [[
                'id' => self::WORKER, 'reference' => 'OUV-0001', 'full_name' => 'Yao Koffi', 'phone' => '+225 07 12 34 56 78', 'daily_rate' => 22000, 'rating' => ['average' => 4.5, 'count' => 3], 'commune' => ['id' => 'co1', 'name' => 'Cocody'],
            ]], 'meta' => ['total' => 1]]),
        ]);
    }

    public function test_the_list_opens_on_the_requests_to_handle_and_can_be_searched(): void
    {
        $this->fakeApi($this->staffing());

        $this->get('/recherches-effectifs')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Staffing/Index')
            ->where('status', 'recherche')
            ->where('requests.0.status', ['value' => 'recherche', 'label' => 'À traiter', 'tone' => 'a'])
            ->where('requests.0.contractor', 'BATI-CI Construction')
            ->where('requests.0.wanted', 2)
            ->where('tabs.0.count', 1)
            ->where('tabs.1.count', null));
        $this->get('/recherches-effectifs?q=RIVIERA')->assertInertia(fn (Assert $page) => $page->has('requests', 1));
        $this->get('/recherches-effectifs?q=plombier')->assertInertia(fn (Assert $page) => $page->has('requests', 0)->where('tabs.0.count', 1));
        $this->get('/recherches-effectifs?statut=payee')->assertInertia(fn (Assert $page) => $page->has('requests', 0)->where('status', 'payee'));
    }

    public function test_the_fiche_of_an_open_request_lists_the_available_workers_of_each_trade(): void
    {
        $this->fakeApi($this->staffing());

        $this->get(self::PAGE)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Staffing/Show')
            ->where('staffing.lines.0.rate', 20000)
            ->where('candidates.t1.total', 1)
            ->where('candidates.t1.workers.0', ['id' => self::WORKER, 'name' => 'Yao Koffi', 'reference' => 'OUV-0001', 'phone' => '+225 07 12 34 56 78', 'commune' => 'Cocody', 'rating' => 4.5, 'rate' => 22000])
            ->where('can.update', true));

        Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), '/workers?') && $r->data()['trade_id'] === 't1' && $r->data()['status'] === 'valide' && $r->data()['availability'] === 'disponible');
    }

    public function test_the_fiche_is_found_after_the_status_has_changed(): void
    {
        $this->fakeApi($this->staffing([
            'status' => ['value' => 'payee', 'label' => 'Réservation confirmée'], 'found' => 1,
            'lines' => [['id' => self::LINE, 'trade' => ['id' => 't1', 'code' => 'macon', 'label' => 'Maçon'], 'headcount' => 2, 'daily_rate' => 20000, 'found' => 1, 'missing' => 1, 'workers' => [['id' => self::WORKER, 'name' => 'Yao Koffi', 'initials' => 'YK', 'photo_url' => null, 'rating' => 4.5, 'status' => 'retenu', 'assignment_id' => 'a1']]]],
            'payment' => ['reference' => 'PAY-2026-000060', 'amount' => 50000, 'deposit' => 42000, 'service_fee' => 7000, 'operator_fee' => 1000, 'operator' => 'Orange Money', 'phone' => null, 'paid_at' => '2026-12-27T10:00:00+00:00'],
            'installments' => [['id' => 'i1', 'sequence' => 1, 'label' => 'Semaine 1/1', 'due_date' => '2027-01-16', 'amount' => 98000, 'state' => ['value' => 'a_payer', 'label' => 'À payer'], 'paid_at' => null]],
        ]));

        $this->get(self::PAGE.'?statut=recherche')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('staffing.status.value', 'payee')
            ->where('staffing.lines.0.workers.0.status', ['label' => 'Réservé', 'tone' => 'g'])
            ->where('staffing.payment.amount', 50000)
            ->where('staffing.installments.0.status.tone', 'a')
            ->where('candidates', null));
        $this->get('/recherches-effectifs/01a1f40c-0000-7000-8000-0000000000ff')->assertNotFound();
    }

    public function test_the_offer_is_sent_with_the_chosen_workers_or_by_automatic_search(): void
    {
        $this->fakeApi($this->staffing());
        $workers = [['line_id' => self::LINE, 'worker_id' => self::WORKER]];

        $this->from(self::PAGE)->post(self::PAGE.'/offre', ['mode' => 'choix', 'workers' => $workers])->assertRedirect(self::PAGE)->assertSessionHas('inertia.flash_data.toast', 'Offre envoyée à l’entrepreneur.');
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), self::ID.'/offer') && $r->data() === ['workers' => $workers]);

        $this->from(self::PAGE)->post(self::PAGE.'/offre', ['mode' => 'auto'])->assertSessionHas('inertia.flash_data.toast');
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), self::ID.'/offer') && $r->data() === []);
    }

    public function test_an_empty_or_duplicated_choice_never_reaches_the_api(): void
    {
        $this->fakeApi($this->staffing());
        $row = ['line_id' => self::LINE, 'worker_id' => self::WORKER];

        $this->post(self::PAGE.'/offre', ['mode' => 'choix', 'workers' => []])->assertSessionHasErrors('workers');
        $this->post(self::PAGE.'/offre', ['mode' => 'choix', 'workers' => [$row, $row]])->assertSessionHasErrors('workers.0.worker_id');
        Http::assertNotSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/offer'));
    }

    public function test_a_refusal_of_the_api_becomes_an_error_notification(): void
    {
        Http::fake([self::API.'/staffing-requests/*' => Http::response(['message' => 'x', 'errors' => ['workers' => ['Yao Koffi est déjà affecté sur cette période.']]], 422)]);

        $this->from(self::PAGE)->post(self::PAGE.'/offre', ['mode' => 'choix', 'workers' => [['line_id' => self::LINE, 'worker_id' => self::WORKER]]])
            ->assertRedirect(self::PAGE)
            ->assertSessionHas('inertia.flash_data.toastError', 'Yao Koffi est déjà affecté sur cette période.');
    }

    public function test_choosing_workers_needs_the_rights(): void
    {
        $this->signIn(['missions.read', 'workers.read']);
        $this->fakeApi($this->staffing());

        $this->get(self::PAGE)->assertInertia(fn (Assert $page) => $page->where('can.update', false)->where('candidates', null));
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), '/workers'));
    }
}
