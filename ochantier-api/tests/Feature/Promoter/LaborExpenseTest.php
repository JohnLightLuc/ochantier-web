<?php

namespace Tests\Feature\Promoter;

use App\Enums\OrganizationMemberStatus;
use App\Enums\OrganizationRole;
use App\Enums\PaymentScheduleType;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RefundStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Admin;
use App\Models\IdempotencyKey;
use App\Models\PaymentSchedule;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\SiteStep;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Promoter\LaborExpenses;

class LaborExpenseTest extends PromoterTestCase
{
    use ConfirmedSite;

    private function url(string $path = ''): string
    {
        return "/api/v1/promoter/sites/{$this->site->id}/labor-expenses{$path}";
    }

    public function test_steps_list_today_timezone_template_and_enriched_steps(): void
    {
        $this->confirmSite();
        $this->postJson($this->url('/steps'), [
            'title' => 'Fondations',
            'description' => 'Semelles et longrines',
            'planned_start_date' => '2026-08-24',
            'planned_end_date' => '2026-09-12',
            'labor_budget' => 2200000,
        ])->assertCreated();
        // Les étapes de la chronologie existante sont les mêmes lignes.
        $this->postJson("/api/v1/promoter/sites/{$this->site->id}/steps", ['title' => 'Toiture'])->assertCreated();

        $this->getJson($this->url('/steps'))
            ->assertOk()
            ->assertJsonPath('data.today', now(LaborExpenses::TIMEZONE)->toDateString())
            ->assertJsonPath('data.timezone', 'Africa/Abidjan')
            ->assertJsonPath('data.timezone_label', 'GMT, Abidjan')
            ->assertJsonCount(13, 'data.template_titles')
            ->assertJsonPath('data.steps.0', [
                'id' => SiteStep::query()->where('title', 'Fondations')->value('id'),
                'title' => 'Fondations',
                'status' => 'a_faire',
                'description' => 'Semelles et longrines',
                'planned_start_date' => '2026-08-24',
                'planned_end_date' => '2026-09-12',
                'labor_budget' => 2200000,
                'workers_count' => 0,
            ])
            ->assertJsonPath('data.steps.1.title', 'Toiture')
            ->assertJsonPath('data.steps.1.labor_budget', null)
            ->assertJsonPath('data.steps.1.planned_start_date', null);

        $this->getJson("/api/v1/promoter/sites/{$this->site->id}/steps")->assertJsonPath('data.count_label', '0/2 étapes validées');
    }

    public function test_creating_a_step_checks_its_title_and_dates(): void
    {
        $this->confirmSite();
        $this->postJson($this->url('/steps'), ['title' => 'Fondations'])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Fondations')
            ->assertJsonPath('data.status', 'a_faire')
            ->assertJsonPath('data.workers_count', 0);

        $this->postJson($this->url('/steps'), ['title' => '  fONDATIONS '])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'step_title_taken')
            ->assertJsonValidationErrors(['title' => 'Une étape porte déjà ce nom sur ce chantier.']);
        $this->postJson($this->url('/steps'), ['title' => ''])->assertJsonValidationErrors(['title' => 'Donnez un nom à l’étape.']);
        $this->postJson($this->url('/steps'), ['title' => 'Toiture', 'planned_start_date' => '2026-09-12', 'planned_end_date' => '2026-09-01'])
            ->assertJsonValidationErrors(['planned_end_date' => 'La date de fin ne peut pas précéder la date de début.']);
        $this->postJson($this->url('/steps'), ['title' => 'Toiture', 'labor_budget' => 12.5])->assertJsonValidationErrors(['labor_budget']);

        $this->assertSame(1, SiteStep::query()->count());
    }

    public function test_the_same_idempotency_key_replays_the_creation(): void
    {
        $this->confirmSite();
        $first = $this->postJson($this->url('/steps'), ['title' => 'Fondations'], ['Idempotency-Key' => 'cle-1'])->assertCreated()->json('data');

        $this->postJson($this->url('/steps'), ['title' => 'Fondations'], ['Idempotency-Key' => 'cle-1'])
            ->assertCreated()
            ->assertJsonPath('data.id', $first['id']);
        // Même contenu (l’ordre des clés JSON rejouées n’est pas garanti).
        $this->assertEquals($first, $this->postJson($this->url('/steps'), ['title' => 'Fondations'], ['Idempotency-Key' => 'cle-1'])->json('data'));
        $this->postJson($this->url('/steps'), ['title' => 'Toiture'], ['Idempotency-Key' => 'cle-1'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'idempotency_key_reused');

        $this->assertSame(1, SiteStep::query()->count());

        // Une création refusée ne consomme pas la clé.
        $this->postJson($this->url('/steps'), ['title' => 'fondations'], ['Idempotency-Key' => 'cle-2'])->assertJsonPath('code', 'step_title_taken');
        $this->assertSame(0, IdempotencyKey::query()->where('key', 'cle-2')->count());
        $this->postJson($this->url('/steps'), ['title' => 'Toiture'], ['Idempotency-Key' => 'cle-2'])->assertCreated();
    }

    public function test_the_template_adds_only_the_missing_titles(): void
    {
        $this->confirmSite();
        $this->postJson($this->url('/steps'), ['title' => 'FONDATIONS'])->assertCreated();

        $this->postJson($this->url('/steps/template'), [], ['Idempotency-Key' => 'liste-type'])
            ->assertOk()
            ->assertJsonPath('data.added_count', 12)
            ->assertJsonCount(13, 'data.steps')
            ->assertJsonPath('data.steps.0.title', 'FONDATIONS')
            ->assertJsonPath('data.steps.1.title', 'Installation de chantier')
            ->assertJsonPath('data.timezone', 'Africa/Abidjan');

        $this->postJson($this->url('/steps/template'), [], ['Idempotency-Key' => 'liste-type'])->assertJsonPath('data.added_count', 12);
        $this->postJson($this->url('/steps/template'))->assertOk()->assertJsonPath('data.added_count', 0);
        $this->assertSame(13, SiteStep::query()->count());
    }

    public function test_steps_cannot_be_added_before_the_deposit_is_paid(): void
    {
        $this->publishedSite();

        $this->postJson($this->url('/steps'), ['title' => 'Fondations'])
            ->assertJsonValidationErrors(['step' => 'La chronologie sera disponible après le paiement de l’acompte.']);
        $this->postJson($this->url('/steps/template'))->assertJsonValidationErrors(['step']);
        $this->getJson($this->url('/steps'))->assertOk()->assertJsonCount(0, 'data.steps');
    }

    public function test_reading_needs_finance_view_and_writing_needs_steps_manage(): void
    {
        $this->confirmSite();
        $step = $this->postJson($this->url('/steps'), ['title' => 'Fondations'])->json('data.id');

        // Chef de chantier : gère les étapes mais ne voit pas les finances.
        $this->collaborator(OrganizationRole::ChefProjet);
        $this->postJson($this->url('/steps'), ['title' => 'Toiture'])->assertCreated();
        $this->getJson($this->url('/steps'))->assertForbidden();
        $this->getJson($this->url("?step_id={$step}"))->assertForbidden();
        $this->get($this->url("/report.pdf?step_id={$step}"))->assertForbidden();

        // Lecteur : voit les finances, ne crée rien.
        $this->collaborator(OrganizationRole::Lecteur);
        $this->getJson($this->url('/steps'))->assertOk();
        $this->getJson($this->url("?step_id={$step}"))->assertOk();
        $this->postJson($this->url('/steps'), ['title' => 'Plomberie'])->assertForbidden();
        $this->postJson($this->url('/steps/template'))->assertForbidden();

        // Responsable financier : lecture seule également.
        $this->collaborator(OrganizationRole::ResponsableFinancier);
        $this->getJson($this->url('/steps'))->assertOk();
        $this->postJson($this->url('/steps'), ['title' => 'Plomberie'])->assertForbidden();
    }

    public function test_other_accounts_and_other_sites_are_out_of_reach(): void
    {
        $this->confirmSite();
        $step = $this->postJson($this->url('/steps'), ['title' => 'Fondations'])->json('data.id');
        $other = $this->postJson('/api/v1/promoter/sites', ['title' => 'Villa Riviera'])->json('data.id');

        // Étape d’un autre chantier du même compte : introuvable.
        $this->getJson("/api/v1/promoter/sites/{$other}/labor-expenses?step_id={$step}")->assertNotFound();
        $this->getJson($this->url('?step_id=6f1d3c1e-0000-4000-8000-000000000000'))->assertNotFound();

        $this->actingAsPromoter(User::factory()->promoter()->create());
        $this->getJson($this->url('/steps'))->assertNotFound();
        $this->postJson($this->url('/steps'), ['title' => 'Toiture'])->assertNotFound();
        $this->getJson($this->url("?step_id={$step}"))->assertNotFound();
        $this->get($this->url("/report.pdf?step_id={$step}"))->assertNotFound();
    }

    public function test_the_as_of_date_is_checked(): void
    {
        $this->confirmSite();
        $step = $this->postJson($this->url('/steps'), ['title' => 'Fondations'])->json('data.id');
        $tomorrow = now(LaborExpenses::TIMEZONE)->addDay()->toDateString();

        $this->getJson($this->url("?step_id={$step}&as_of={$tomorrow}"))
            ->assertJsonValidationErrors(['as_of' => 'La date de situation ne peut pas être dans le futur.']);
        $this->getJson($this->url("?step_id={$step}&as_of=02/10/2026"))->assertJsonValidationErrors(['as_of']);
        $this->getJson($this->url('?as_of=2026-10-02'))->assertJsonValidationErrors(['step_id']);
    }

    public function test_a_step_without_work_returns_no_worker(): void
    {
        $this->confirmSite();
        $step = $this->postJson($this->url('/steps'), ['title' => 'Fondations'])->json('data.id');

        $this->getJson($this->url("?step_id={$step}"))
            ->assertOk()
            ->assertJsonPath('data', ['step_id' => $step, 'as_of' => now(LaborExpenses::TIMEZONE)->toDateString(), 'workers' => []]);

        $pdf = $this->get($this->url("/report.pdf?step_id={$step}"))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('Aucune d', $pdf->getContent());
    }

    /**
     * Fondations démarrée au jour 1, validée au jour 2 où « Élévation des murs » démarre. Journées validées : Kouamé
     * J0 (hors étape), J1 (Fondations), J2 (Élévation, jour charnière) ; Touré J0 (hors étape) ; Serge J2 (Élévation).
     * Touré J3 pointé mais pas encore validé. La 1ʳᵉ échéance hebdomadaire des maçons est payée au jour 3.
     */
    public function test_due_paid_pending_unassigned_and_advances_per_worker(): void
    {
        [$foundations, $walls] = $this->workedSite();
        [$kouame, $toure, $serge] = [$this->assignmentOf('Kouamé Koffi'), $this->assignmentOf('Touré Ali'), $this->assignmentOf('Serge Aka')];
        $day = fn (int $offset) => $this->startDate->addDays($offset)->toDateString();

        $before = $this->getJson($this->url("?step_id={$foundations}&as_of={$day(2)}"))->assertOk()->json('data');
        $this->assertSame([$kouame->worker_id], array_column(array_column($before['workers'], 'worker'), 'id'));
        $this->assertSame(['id' => $kouame->worker_id, 'name' => 'Kouamé Koffi', 'avatar_url' => null], $before['workers'][0]['worker']);
        $this->assertSame(['code' => 'macon', 'label' => 'Maçon'], $before['workers'][0]['trade']);
        $this->assertSame([0, []], [$before['workers'][0]['paid_amount'], $before['workers'][0]['payments']]);
        $advanceBefore = $before['workers'][0]['unimputed_advance_amount'];
        $this->assertGreaterThan(0, $advanceBefore);

        $this->payFirstMasonWeek(3);

        $k = $this->getJson($this->url("?step_id={$foundations}&as_of={$day(3)}"))->assertOk()->json('data.workers.0');
        $this->assertSame([$day(1), $day(1)], [$k['period_start'], $k['period_end']]);
        $this->assertSame([['unit' => 'day', 'quantity' => 1, 'rate' => $kouame->promoter_daily_rate]], $k['rates']);
        $this->assertSame($kouame->promoter_daily_rate, $k['due_amount']);
        $this->assertSame(0, $k['pending_count']);
        $this->assertSame([[
            'kind' => 'week', 'date' => $this->startDate->addDay()->startOfWeek()->toDateString(), 'label' => null,
            'quantity' => 1, 'unit' => 'day', 'amount' => $kouame->promoter_daily_rate, 'validated' => true,
        ]], $k['interventions']);

        // Ventilation de la part main-d’œuvre de l’échéance (paiement + acompte imputé) au coût des journées validées
        // de la semaine : Kouamé J0, J1, J2 et Touré J0.
        $schedule = $this->firstMasonWeek()->refresh();
        $ratio = $schedule->workers_amount / ($schedule->workers_amount + $schedule->promoter_commission_amount);
        $labor = (int) round($schedule->amount_due * $ratio) + (int) round($schedule->deposit_deduction_amount * $ratio);
        $weight = 3 * $kouame->promoter_daily_rate + $toure->promoter_daily_rate;
        $this->assertEqualsWithDelta($labor * $kouame->promoter_daily_rate / $weight, $k['paid_amount'], 2);
        $this->assertSame(['payment', 'advance_imputation'], array_column($k['payments'], 'kind'));
        $this->assertSame($k['paid_amount'], array_sum(array_column($k['payments'], 'amount')));
        $this->assertSame(['orange_money', 'succeeded', $day(3), null], [$k['payments'][0]['method'], $k['payments'][0]['status'], $k['payments'][0]['date'], $k['payments'][0]['cancelled_at']]);
        $this->assertSame($schedule->amount_due, $k['payments'][0]['total_amount']);
        $this->assertSame([null, null], [$k['payments'][0]['advance_date'], $k['payments'][0]['advance_amount']]);
        $this->assertNotNull($k['payments'][1]['advance_date']);
        $this->assertGreaterThan(0, $k['payments'][1]['advance_amount']);
        $this->assertLessThan($advanceBefore, $k['unimputed_advance_amount']);
        // Journée hors étape (J0) : dépense à affecter.
        $this->assertEqualsWithDelta($labor * $kouame->promoter_daily_rate / $weight, $k['unassigned_amount'], 2);

        $walls_ = $this->getJson($this->url("?step_id={$walls}&as_of={$day(3)}"))->assertOk()->json('data.workers');
        $this->assertSame([$kouame->worker_id, $toure->worker_id, $serge->worker_id], array_column(array_column($walls_, 'worker'), 'id'));
        [$kw, $tw, $sw] = $walls_;
        $this->assertSame([$kouame->promoter_daily_rate, 0], [$kw['due_amount'], $kw['pending_count']]);
        $this->assertSame([0, [], 1, false, 0], [$tw['due_amount'], $tw['rates'], $tw['pending_count'], $tw['interventions'][0]['validated'], $tw['paid_amount']]);
        $this->assertEqualsWithDelta($labor * $toure->promoter_daily_rate / $weight, $tw['unassigned_amount'], 2);
        $this->assertSame([$serge->promoter_daily_rate, 0, 'peintre'], [$sw['due_amount'], $sw['paid_amount'], $sw['trade']['code']]);

        // Conservation : chaque franc de la part main-d’œuvre est sur une étape ou à affecter.
        $this->assertSame($labor, $k['paid_amount'] + $k['unassigned_amount'] + $kw['paid_amount'] + $tw['unassigned_amount']);

        // Nombre d’ouvriers par étape (journées validées ou en attente).
        $this->getJson($this->url('/steps'))->assertJsonPath('data.steps.0.workers_count', 1)->assertJsonPath('data.steps.1.workers_count', 3);
    }

    public function test_a_cancelled_payment_counts_until_its_cancellation_and_refunds_are_deducted(): void
    {
        [$foundations] = $this->workedSite();
        $day = fn (int $offset) => $this->startDate->addDays($offset)->toDateString();
        $transaction = $this->payFirstMasonWeek(3);
        $paid = $this->getJson($this->url("?step_id={$foundations}&as_of={$day(3)}"))->json('data.workers.0.paid_amount');
        $this->assertGreaterThan(0, $paid);

        // Remboursement exécuté au jour 4 : déduit à partir du jour 4.
        $this->onWorkDay(4);
        Refund::query()->create([
            'reference' => 'RMB-TEST-0001',
            'mission_id' => $this->firstMasonWeek()->mission_id,
            'original_transaction_id' => $transaction->id,
            'beneficiary_type' => 'promoter_profile',
            'beneficiary_id' => $this->promoter->promoterProfile->id,
            'amount' => intdiv($transaction->amount, 2),
            'reason' => 'Trop-perçu',
            'status' => RefundStatus::Execute,
            'requested_by_admin_id' => Admin::query()->value('id'),
            'executed_at' => now(),
        ]);
        $worker = $this->getJson($this->url("?step_id={$foundations}&as_of={$day(4)}"))->json('data.workers.0');
        $refund = collect($worker['payments'])->firstWhere('kind', 'refund');
        $this->assertLessThan(0, $refund['amount']);
        $this->assertSame($paid + $refund['amount'], $worker['paid_amount']);
        $this->assertSame($paid, $this->getJson($this->url("?step_id={$foundations}&as_of={$day(3)}"))->json('data.workers.0.paid_amount'));

        // Paiement annulé au jour 5 : compté au jour 4, listé « annulé » et non compté au jour 5.
        Refund::query()->delete();
        $this->onWorkDay(5);
        $transaction->statusHistories()->create(['from_status' => 'reussie', 'to_status' => PaymentTransactionStatus::Annulee->value, 'source' => 'admin', 'created_at' => now()]);

        $this->assertSame($paid, $this->getJson($this->url("?step_id={$foundations}&as_of={$day(4)}"))->json('data.workers.0.paid_amount'));
        $worker = $this->getJson($this->url("?step_id={$foundations}&as_of={$day(5)}"))->json('data.workers.0');
        $this->assertSame(0, $worker['paid_amount']);
        $this->assertSame(['cancelled', $day(5)], [$worker['payments'][0]['status'], $worker['payments'][0]['cancelled_at']]);
    }

    public function test_the_pdf_follows_the_filters_shown_in_the_app(): void
    {
        [, $walls] = $this->workedSite();
        $this->payFirstMasonWeek(3);
        $asOf = $this->startDate->addDays(3)->toDateString();

        $all = $this->get($this->url("/report.pdf?step_id={$walls}&as_of={$asOf}"))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="Depenses_MO_Residence_Les_Palmiers_Elevation_des_murs_'.$asOf.'.pdf"');
        $this->assertStringStartsWith('%PDF', $all->getContent());
        $this->assertStringContainsString('Kouam', $all->getContent());
        $this->assertStringContainsString('Serge Aka', $all->getContent());

        $painters = $this->get($this->url("/report.pdf?step_id={$walls}&as_of={$asOf}&trades=peintre"))->assertOk()->getContent();
        $this->assertStringContainsString('Serge Aka', $painters);
        $this->assertStringNotContainsString('Kouam', $painters);
    }

    /**
     * @return array{0: string, 1: string} Fondations, Élévation des murs
     */
    private function workedSite(): array
    {
        $this->confirmSite();
        $foundations = $this->postJson($this->url('/steps'), ['title' => 'Fondations', 'labor_budget' => 500000])->json('data.id');
        $walls = $this->postJson($this->url('/steps'), ['title' => 'Élévation des murs'])->json('data.id');
        $steps = "/api/v1/promoter/sites/{$this->site->id}/steps";

        $this->onWorkDay(1, '07:00');
        $this->postJson("{$steps}/{$foundations}/start")->assertOk();
        $this->onWorkDay(2, '10:00');
        $this->postJson("{$steps}/{$foundations}/complete")->assertOk();
        $this->postJson("{$steps}/{$walls}/start")->assertOk();

        $this->workDay(0, present: ['Kouamé Koffi', 'Touré Ali'], absent: ['Serge Aka']);
        $this->workDay(1, present: ['Kouamé Koffi'], absent: ['Touré Ali', 'Serge Aka']);
        $this->workDay(2, present: ['Kouamé Koffi', 'Serge Aka'], absent: ['Touré Ali']);
        $this->workDay(3, present: ['Touré Ali'], validate: false);
        $this->onWorkDay(3, '18:00');

        return [$foundations, $walls];
    }

    /**
     * Pointage réel de la journée (arrivée 11:00, départ 17:00), absences, puis validation par le promoteur.
     *
     * @param  list<string>  $present
     * @param  list<string>  $absent
     */
    private function workDay(int $offset, array $present, array $absent = [], bool $validate = true): void
    {
        $this->onWorkDay($offset, '11:00');

        foreach ($present as $name) {
            $this->point($this->assignmentOf($name))->assertCreated();
        }

        $this->travelTo(now()->setTimeFromTimeString('17:00'));

        foreach ($present as $name) {
            $this->point($this->assignmentOf($name), 'depart')->assertCreated();
        }

        foreach ($absent as $name) {
            $this->postJson("/api/v1/promoter/sites/{$this->site->id}/attendance/absences", ['assignment_id' => $this->assignmentOf($name)->id])->assertOk();
        }

        if ($validate) {
            $this->postJson("/api/v1/promoter/sites/{$this->site->id}/attendance/".today()->toDateString().'/validate')->assertOk();
        }
    }

    private function firstMasonWeek(): PaymentSchedule
    {
        return PaymentSchedule::query()
            ->where('mission_id', $this->assignmentOf('Kouamé Koffi')->mission_id)
            ->where('schedule_type', PaymentScheduleType::Hebdomadaire)
            ->where('sequence', 1)
            ->sole();
    }

    private function payFirstMasonWeek(int $offset): PaymentTransaction
    {
        $this->onWorkDay($offset, '12:00');
        $id = $this->postJson('/api/v1/promoter/payments', ['schedule_ids' => [$this->firstMasonWeek()->id], 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345634'])
            ->assertCreated()
            ->assertJsonPath('data.status.value', 'reussie')
            ->json('data.id');
        $this->onWorkDay($offset, '18:00');

        return PaymentTransaction::query()->findOrFail($id);
    }

    private function collaborator(OrganizationRole $role): User
    {
        Subscription::query()->firstOrCreate(['reference' => 'ABO-TEST-0001'], [
            'promoter_profile_id' => $this->promoter->promoterProfile->id,
            'plan_id' => SubscriptionPlan::query()->where('code', 'pro')->value('id'),
            'status' => SubscriptionStatus::Active,
            'started_at' => today(),
            'current_period_start' => today(),
            'current_period_end' => today()->addMonth()->subDay(),
        ]);
        $organization = $this->promoter->ownedOrganizations()->first() ?? $this->promoter->ownedOrganizations()->create(['legal_name' => 'ADJEMIN']);
        $user = User::factory()->create(['user_type' => 'promoter', 'first_name' => 'Awa', 'last_name' => $role->value]);
        $organization->members()->create(['user_id' => $user->id, 'role' => $role, 'status' => OrganizationMemberStatus::Actif, 'joined_at' => now()]);
        $this->actingAsPromoter($user);

        return $user;
    }
}
