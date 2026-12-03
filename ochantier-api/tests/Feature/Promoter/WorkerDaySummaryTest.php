<?php

namespace Tests\Feature\Promoter;

use App\Enums\WorkDayStatus;
use App\Models\Setting;
use App\Models\WorkDay;
use App\Support\Promoter\PromoterPayments;
use App\Support\Sms\SmsGateway;
use RuntimeException;

/**
 * Résumé de la journée envoyé par SMS à l’ouvrier quand le promoteur pointe son départ : horaires, heures
 * supplémentaires ou manquantes, montant prévu (sa part) et contact du support pour contester.
 *
 * Tarifs nets des ouvriers : Kouamé 22 700, Touré 23 600. Une pause d’une heure est déduite au-delà de 4 h.
 */
class WorkerDaySummaryTest extends PromoterTestCase
{
    use ConfirmedSite;

    protected function setUp(): void
    {
        parent::setUp();

        Setting::query()->updateOrCreate(['key' => 'support.phone'], ['value' => '+225 27 22 00 00 00']);
    }

    public function test_the_worker_receives_a_summary_with_the_overtime_when_his_departure_is_pointed(): void
    {
        $this->confirmSite();
        $this->onWorkDay();
        $this->point($this->assignmentOf('Kouamé Koffi'))->assertCreated();
        $this->assertSame([], $this->smsTo('Kouamé Koffi'));

        $this->travelTo(now()->setTimeFromTimeString('17:34'));
        $this->point($this->assignmentOf('Kouamé Koffi'), 'depart')->assertCreated();

        // 8 h 35 nettes : 22 700 × 515 / 480.
        $this->assertSame(['O’CHANTIER · Journée du '.$this->day().' : 08:00 → 17:34 (8 h 35), dont 35 min d’heures sup. Montant prévu : '.$this->money(24355).', en attente de validation. Une erreur ? Support : +225 27 22 00 00 00'], $this->smsTo('Kouamé Koffi'));
    }

    public function test_the_missing_hours_are_announced(): void
    {
        $this->confirmSite();
        $this->departAt('Touré Ali', '16:00');

        // 7 h nettes : 23 600 × 420 / 480.
        $this->assertSame(['O’CHANTIER · Journée du '.$this->day().' : 08:00 → 16:00 (7 h 00), 1 h manquante (retard ou départ anticipé). Montant prévu : '.$this->money(20650).', en attente de validation. Une erreur ? Support : +225 27 22 00 00 00'], $this->smsTo('Touré Ali'));
    }

    public function test_missing_minutes_below_an_hour_are_counted_in_minutes(): void
    {
        $this->confirmSite();
        $this->departAt('Touré Ali', '16:35');

        // 7 h 35 nettes : 23 600 × 455 / 480.
        $this->assertStringContainsString('(7 h 35), 25 min manquantes (retard ou départ anticipé). Montant prévu : '.$this->money(22371).',', $this->smsTo('Touré Ali')[0]);
    }

    public function test_a_normal_day_has_no_hours_line(): void
    {
        $this->confirmSite();
        $this->departAt('Kouamé Koffi', '17:00');

        $this->assertSame(['O’CHANTIER · Journée du '.$this->day().' : 08:00 → 17:00 (8 h 00). Montant prévu : '.$this->money(22700).', en attente de validation. Une erreur ? Support : +225 27 22 00 00 00'], $this->smsTo('Kouamé Koffi'));
    }

    public function test_a_mission_with_a_deposit_announces_the_full_day(): void
    {
        config(['services.payments.weekly_prepaid' => false]);
        $this->confirmSite();
        $this->departAt('Kouamé Koffi', '19:00');

        $this->assertSame(['O’CHANTIER · Journée du '.$this->day().' : 08:00 → 19:00 (10 h 00). Montant prévu : '.$this->money(22700).', en attente de validation. Une erreur ? Support : +225 27 22 00 00 00'], $this->smsTo('Kouamé Koffi'));
    }

    public function test_a_replayed_departure_sends_no_second_sms(): void
    {
        $this->confirmSite();
        $this->onWorkDay();
        $kouame = $this->assignmentOf('Kouamé Koffi');
        $this->point($kouame)->assertCreated();

        $this->travelTo(now()->setTimeFromTimeString('17:00'));
        $proof = $this->proof($kouame, 'depart');
        $this->post("/api/v1/promoter/sites/{$this->site->id}/attendance/events", $proof, ['Accept' => 'application/json'])->assertCreated();
        $this->post("/api/v1/promoter/sites/{$this->site->id}/attendance/events", [...$this->proof($kouame, 'depart'), 'client_uuid' => $proof['client_uuid']], ['Accept' => 'application/json'])->assertOk();

        $this->assertCount(1, $this->smsTo('Kouamé Koffi'));
    }

    public function test_without_support_phone_the_contact_sentence_is_left_out(): void
    {
        $this->confirmSite();
        Setting::query()->where('key', 'support.phone')->delete();
        $this->departAt('Kouamé Koffi', '17:00');

        $this->assertStringEndsWith('Montant prévu : '.$this->money(22700).', en attente de validation.', $this->smsTo('Kouamé Koffi')[0]);
    }

    public function test_a_failing_sms_provider_does_not_block_the_departure(): void
    {
        $this->confirmSite();
        $this->app->instance(SmsGateway::class, new class implements SmsGateway
        {
            public function send(string $phone, string $message): void
            {
                throw new RuntimeException('panne');
            }
        });

        $this->departAt('Kouamé Koffi', '17:00');

        $this->assertSame(WorkDayStatus::AValider, WorkDay::query()->where('assignment_id', $this->assignmentOf('Kouamé Koffi')->id)->sole()->status);
    }

    /**
     * Arrivée à 08:00 le jour du démarrage, départ à l’heure donnée ; les SMS déjà envoyés sont oubliés.
     */
    private function departAt(string $name, string $time): void
    {
        $this->onWorkDay();
        $this->point($this->assignmentOf($name))->assertCreated();
        $this->travelTo(now()->setTimeFromTimeString($time));
        $this->actingAsPromoter($this->promoter);
        $this->point($this->assignmentOf($name), 'depart')->assertCreated();
    }

    /**
     * SMS reçus par l’ouvrier depuis la confirmation du chantier (le SMS de mission confirmée est écarté).
     *
     * @return list<string>
     */
    private function smsTo(string $name): array
    {
        $phone = '+225'.$this->assignmentOf($name)->worker->phone_number;

        return collect($this->sms->sent)
            ->where('phone', $phone)
            ->pluck('message')
            ->reject(fn (string $message) => str_starts_with($message, 'O’CHANTIER : mission confirmée.'))
            ->values()
            ->all();
    }

    private function day(): string
    {
        return today()->locale('fr')->translatedFormat('j M');
    }

    private function money(int $amount): string
    {
        return app(PromoterPayments::class)->money($amount);
    }
}
