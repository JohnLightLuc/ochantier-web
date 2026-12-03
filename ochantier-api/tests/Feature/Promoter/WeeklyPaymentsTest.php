<?php

namespace Tests\Feature\Promoter;

use App\Models\Admin;
use App\Models\Mission;
use App\Models\Notification;
use App\Models\PaymentSchedule;
use App\Support\Admin\SiteOperations;
use App\Support\Promoter\WeeklyPayments;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Semaine payée d’avance : rappels du jeudi au dimanche, pause du chantier le lundi si la semaine n’est pas réglée,
 * reprise au paiement pendant le délai de grâce (2 jours), arrêt ensuite.
 *
 * Vendredi 4 décembre 2026 : chantier du mercredi 9 au vendredi 18. Semaine 1 (9 → 13) réglée à la confirmation,
 * semaine 2 (14 → 18) due le dimanche 13.
 */
class WeeklyPaymentsTest extends PromoterTestCase
{
    use ConfirmedSite;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00'));
        $this->actingAsPromoter($this->promoter);
        $this->confirmSite();
        $this->sms->sent = [];
    }

    private function at(string $moment): CarbonImmutable
    {
        $this->travelTo(CarbonImmutable::parse($moment));
        $this->actingAsPromoter($this->promoter);

        return CarbonImmutable::today();
    }

    private function remind(string $day): int
    {
        return app(WeeklyPayments::class)->remind($this->at($day.' 08:00'));
    }

    private function payWeek(int $sequence): void
    {
        $ids = PaymentSchedule::query()->where('schedule_type', 'hebdomadaire')->where('sequence', $sequence)->pluck('id')->all();
        $this->postJson('/api/v1/promoter/payments', ['schedule_ids' => $ids, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345634'])->assertCreated();
    }

    private function runCommand(string $moment, string $output): void
    {
        $this->at($moment);
        $this->artisan('ochantier:weekly-payments')->expectsOutput($output)->assertSuccessful();
    }

    /**
     * @return list<string>
     */
    private function smsContaining(string $text): array
    {
        return collect($this->sms->sent)->pluck('message')->filter(fn (string $message) => str_contains($message, $text))->values()->all();
    }

    public function test_reminders_start_on_thursday_once_a_day_until_paid(): void
    {
        $this->assertSame(0, $this->remind('2026-12-09'));
        $this->assertSame('prevue', PaymentSchedule::query()->where('sequence', 2)->firstOrFail()->status->value);

        $this->assertSame(1, $this->remind('2026-12-10'));
        $this->assertSame(0, $this->remind('2026-12-10'));
        $this->assertSame(['exigible'], PaymentSchedule::query()->where('sequence', 2)->pluck('status')->map->value->unique()->values()->all());

        $reminder = Notification::query()->where('event_code', 'payment.week')->firstOrFail();
        $amount = (int) PaymentSchedule::query()->where('sequence', 2)->sum('amount_due');
        $this->assertSame('Semaine à régler avant lundi · Résidence Les Palmiers', $reminder->title);
        $this->assertStringStartsWith(number_format($amount, 0, ',', "\u{00A0}")."\u{00A0}FCFA à régler avant le lundi 14 déc.", $reminder->body);

        $this->assertSame(1, $this->remind('2026-12-11'));

        $this->payWeek(2);
        $this->assertSame(0, $this->remind('2026-12-12'));
        $this->assertSame(2, Notification::query()->where('event_code', 'payment.week')->distinct()->count('dedup_key'));
    }

    public function test_the_reminder_says_the_amount_is_estimated_until_the_week_is_validated(): void
    {
        $this->remind('2026-12-10');
        $this->assertStringContainsString('(montant estimé, ajusté selon les heures pointées de la semaine)', Notification::query()->where('event_code', 'payment.week')->latest('created_at')->firstOrFail()->body);

        foreach (range(0, 4) as $day) {
            $this->workDay($day, ['Kouamé Koffi' => 480, 'Touré Ali' => 480, 'Serge Aka' => 480]);
        }

        $this->remind('2026-12-13');
        $last = Notification::query()->where('event_code', 'payment.week')->where('dedup_key', 'like', '%:2026-12-13:%')->firstOrFail();
        $this->assertStringNotContainsString('estimé', $last->body);
    }

    public function test_an_unpaid_week_pauses_the_site_on_monday_and_tells_the_workers(): void
    {
        $this->runCommand('2026-12-13 23:00', '0 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');
        $this->runCommand('2026-12-14 00:05', '1 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');
        $this->runCommand('2026-12-14 00:10', '0 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');

        $this->assertSame(['suspendue'], Mission::query()->pluck('status')->map->value->unique()->values()->all());
        $this->assertSame(0, Mission::query()->whereNull('payment_paused_at')->count());
        $this->assertSame('suspendu', $this->site->refresh()->status->value);
        $this->assertSame(['en_retard'], PaymentSchedule::query()->where('sequence', 2)->pluck('status')->map->value->unique()->values()->all());
        $this->assertSame('Chantier en pause · Résidence Les Palmiers', Notification::query()->where('event_code', 'payment.paused')->firstOrFail()->title);
        $this->assertCount(3, $this->smsContaining('en pause : ne vous présentez pas à partir du 14/12/2026'));

        $this->at('2026-12-14 08:00');
        $this->point($this->assignmentOf('Kouamé Koffi'))->assertUnprocessable()->assertJsonPath('errors.assignment_id.0', 'Ce chantier est suspendu : le pointage reprendra à sa réouverture.');
    }

    public function test_a_week_paid_before_monday_never_pauses_the_site(): void
    {
        $this->at('2026-12-13 20:00');
        $this->payWeek(2);

        $this->runCommand('2026-12-14 00:05', '0 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');
        $this->assertSame('confirme', $this->site->refresh()->status->value);
        $this->assertSame([], $this->smsContaining('en pause'));
    }

    public function test_paying_during_the_grace_period_resumes_the_site(): void
    {
        $this->runCommand('2026-12-14 00:05', '1 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');

        $this->at('2026-12-15 10:00');
        $this->payWeek(2);

        $this->assertSame(['confirmee'], Mission::query()->pluck('status')->map->value->unique()->values()->all());
        $this->assertSame(0, Mission::query()->whereNotNull('payment_paused_at')->count());
        $this->assertSame('confirme', $this->site->refresh()->status->value);
        $this->assertSame('Chantier repris · Résidence Les Palmiers', Notification::query()->where('event_code', 'site.resumed')->firstOrFail()->title);
        $this->assertCount(3, $this->smsContaining('reprend le 16/12/2026'));

        $this->runCommand('2026-12-17 00:05', '0 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');
        $this->assertSame('confirme', $this->site->refresh()->status->value);
    }

    public function test_the_site_is_stopped_after_the_grace_period(): void
    {
        $this->runCommand('2026-12-14 00:05', '1 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');
        $this->runCommand('2026-12-15 00:05', '0 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');
        $this->runCommand('2026-12-16 00:05', '0 chantier(s) mis en pause, 1 chantier(s) arrêté(s).');

        $this->assertSame(['terminee'], Mission::query()->pluck('status')->map->value->unique()->values()->all());
        $this->assertSame('termine', $this->site->refresh()->status->value);
        $this->assertSame(['annulee'], PaymentSchedule::query()->where('sequence', 2)->pluck('status')->map->value->unique()->values()->all());
        $this->assertSame(['payee'], PaymentSchedule::query()->where('sequence', 1)->pluck('status')->map->value->unique()->values()->all());
        $this->assertCount(3, $this->smsContaining('est arrêté'));
    }

    public function test_a_site_suspended_by_the_back_office_is_not_resumed_by_a_payment(): void
    {
        $this->at('2026-12-13 10:00');
        app(SiteOperations::class)->suspend($this->site->refresh(), Admin::factory()->role('operations')->create(), 'Contrôle de sécurité.', Request::create('/'));

        $this->runCommand('2026-12-14 00:05', '1 chantier(s) mis en pause, 0 chantier(s) arrêté(s).');
        $this->at('2026-12-14 10:00');
        $this->payWeek(2);

        $this->assertSame(0, Mission::query()->whereNotNull('payment_paused_at')->count());
        $this->assertSame('suspendu', $this->site->refresh()->status->value);
        $this->assertSame([], $this->smsContaining('reprend le'));
    }
}
