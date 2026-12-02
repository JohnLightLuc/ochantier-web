<?php

namespace Tests\Feature\Promoter;

use App\Models\Assignment;
use App\Models\Proposal;
use App\Models\Setting;
use App\Models\User;
use App\Models\Worker;
use App\Support\Sms\SmsGateway;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;

/**
 * Détails du chantier envoyés aux ouvriers (SMS, et e-mail s’ils en ont un) quand le promoteur paie l’acompte.
 */
class WorkerMissionBriefingTest extends PromoterTestCase
{
    use ConfirmedSite;

    private function payDeposit(): void
    {
        $proposal = $this->acceptProposal();
        $this->site->update(['work_start_time' => '07:30', 'work_end_time' => '17:00', 'access_instructions' => 'Portail bleu, demander le gardien']);
        Setting::query()->updateOrCreate(['key' => 'support.phone'], ['value' => '+225 27 22 00 00 00']);
        $this->sms->sent = [];

        $this->postJson('/api/v1/promoter/payments', ['proposal_id' => $proposal->id, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345634'])->assertCreated();
    }

    /**
     * @return list<string>
     */
    private function smsTo(Worker $worker): array
    {
        return collect($this->sms->sent)->where('phone', '+225'.$worker->phone_number)->pluck('message')->values()->all();
    }

    /**
     * @return list<SentMessage>
     */
    private function emails(): array
    {
        return iterator_to_array(Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function test_each_confirmed_worker_receives_the_site_details_by_sms(): void
    {
        $this->payDeposit();

        $kouame = Worker::query()->where('first_name', 'Kouamé')->sole();
        $assignment = Assignment::query()->where('worker_id', $kouame->id)->sole();
        $messages = $this->smsTo($kouame);

        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('O’CHANTIER : mission confirmée.', $messages[0]);
        foreach ([
            'Chantier : Résidence Les Palmiers (Maçon).',
            'Dates : du '.$assignment->planned_start_date->format('d/m/Y').' au '.$assignment->planned_end_date->format('d/m/Y').'.',
            'Horaires : 07:30 - 17:00.',
            'Lieu : Angré, Abidjan, Cocody.',
            'Itinéraire : https://www.google.com/maps/search/?api=1&query=5.37214,-3.95823.',
            'Accès : Portail bleu, demander le gardien.',
            'Contact chantier : +2250712345634.',
            'Support O’CHANTIER : +225 27 22 00 00 00.',
        ] as $line) {
            $this->assertStringContainsString($line, $messages[0]);
        }

        $this->assertCount(3, collect($this->sms->sent)->filter(fn (array $sms) => str_contains($sms['message'], 'mission confirmée')));
        $this->assertSame([], $this->emails());
    }

    public function test_the_site_manager_is_the_contact_and_a_worker_with_an_email_receives_it_too(): void
    {
        $manager = User::factory()->promoter()->create(['first_name' => 'Awa', 'last_name' => 'Diallo', 'dial_code' => '225', 'phone_number' => '0102030405']);
        $this->publishedSite();
        $this->site->update(['responsible_user_id' => $manager->id]);
        Worker::query()->where('first_name', 'Serge')->update(['email' => 'serge.aka@example.com']);

        $this->artisan('ochantier:simulate-matching')->assertSuccessful();
        $proposal = Proposal::query()->sole();
        $this->postJson("/api/v1/promoter/proposals/{$proposal->id}/accept")->assertOk();
        $this->postJson('/api/v1/promoter/payments', ['proposal_id' => $proposal->id, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345634'])->assertCreated();

        $serge = Worker::query()->where('first_name', 'Serge')->sole();
        $this->assertStringContainsString('Contact chantier : Awa Diallo +2250102030405.', $this->smsTo($serge)[0]);

        $emails = $this->emails();
        $this->assertCount(1, $emails);
        $email = $emails[0]->getOriginalMessage();
        $this->assertSame('serge.aka@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame('Mission confirmée · Résidence Les Palmiers', $email->getSubject());
        $this->assertStringContainsString('Bonjour Serge,', $email->getTextBody());
        $this->assertStringContainsString('Chantier : Résidence Les Palmiers (Peintre)', $email->getTextBody());
        $this->assertStringContainsString('Itinéraire : https://www.google.com/maps/search/?api=1&query=5.37214,-3.95823', $email->getTextBody());
    }

    public function test_the_chosen_replacement_receives_the_site_details_from_the_handover_date(): void
    {
        $this->payDeposit();
        $this->onWorkDay(2);
        $kouame = $this->assignmentOf('Kouamé Koffi');
        $replacementId = $this->postJson("/api/v1/promoter/assignments/{$kouame->id}/replacement", ['reason_code' => 'qualite'])->json('data.id');
        $bamba = $this->worker('Bamba Issa', 'macon', 21000, rating: 4.6);
        $bamba->update(['email' => 'bamba.issa@example.com']);
        $this->artisan('ochantier:simulate-replacement')->assertSuccessful();
        $suggestion = $this->getJson("/api/v1/promoter/replacements/{$replacementId}")->json('data.candidates.0.suggestion_id');
        $this->sms->sent = [];

        $this->postJson("/api/v1/promoter/replacements/{$replacementId}/accept", ['suggestion_id' => $suggestion])->assertOk();

        $new = Assignment::query()->where('worker_id', $bamba->id)->sole();
        $messages = $this->smsTo($bamba);
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('O’CHANTIER : remplacement confirmé. Chantier : Résidence Les Palmiers (Maçon).', $messages[0]);
        $this->assertStringContainsString('Dates : du '.today()->addDay()->format('d/m/Y').' au '.$new->planned_end_date->format('d/m/Y').'.', $messages[0]);
        $this->assertStringContainsString('Itinéraire : https://www.google.com/maps/search/?api=1&query=5.37214,-3.95823.', $messages[0]);
        $this->assertSame([], $this->smsTo($kouame->worker));

        $email = collect($this->emails())->map->getOriginalMessage()->first(fn ($message) => $message->getTo()[0]->getAddress() === 'bamba.issa@example.com');
        $this->assertSame('Remplacement confirmé · Résidence Les Palmiers', $email->getSubject());
        $this->assertStringContainsString('Vous le rejoignez à partir du '.today()->addDay()->format('d/m/Y').'.', $email->getTextBody());
    }

    public function test_a_failed_sms_does_not_affect_the_payment(): void
    {
        $this->app->instance(SmsGateway::class, new class implements SmsGateway
        {
            public function send(string $phone, string $message): void
            {
                throw new RuntimeException('Fournisseur indisponible');
            }
        });

        $this->confirmSite();

        $this->assertSame(3, Assignment::query()->where('status', 'confirmee')->count());
        $this->assertSame('confirme', $this->site->status->value);
    }
}
