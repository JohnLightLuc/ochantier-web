<?php

namespace Tests\Feature\Contractor;

use App\Enums\AvailabilityStatus;
use App\Enums\ContractorKind;
use App\Enums\ContractorStatus;
use App\Enums\ContractorVerificationStatus;
use App\Enums\SkillLevel;
use App\Enums\SubscriptionStatus;
use App\Enums\WorkerVerificationStatus;
use App\Models\Commune;
use App\Models\Contractor;
use App\Models\Notification;
use App\Models\Offer;
use App\Models\QuoteRequestTrade;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Trade;
use App\Models\User;
use App\Models\Worker;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\CommercialOfferSeeder;
use Database\Seeders\PlatformRulesSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Base des tests où un promoteur publie des demandes de devis ou des offres contractuelles auxquelles répond
 * l’entrepreneur connecté (indépendant électricien d’Abidjan, dossier en brouillon).
 */
abstract class ContractorMarketTestCase extends ContractorTestCase
{
    protected User $promoter;

    protected Contractor $contractor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AdminAccessSeeder::class, PlatformRulesSeeder::class, CommercialOfferSeeder::class]);
        $this->promoter = User::factory()->promoter()->create(['first_name' => 'Awa', 'last_name' => 'Kouamé', 'dial_code' => '225', 'phone_number' => '0712349999']);

        $this->contractor = $this->user->contractor()->create([
            'reference' => 'ENT-10001',
            'kind' => ContractorKind::Independant,
            'name' => 'Yao Serge Koffi',
            'city_id' => $this->city('Abidjan'),
            'status' => ContractorStatus::Actif,
            'verification_status' => ContractorVerificationStatus::Brouillon,
        ]);
        $this->contractor->trades()->attach($this->trade('electricien'));
    }

    /**
     * @return $this
     */
    protected function asContractor(): static
    {
        return $this->actingAsContractor($this->user);
    }

    /**
     * @return $this
     */
    protected function asPromoter(): static
    {
        return $this->actingAsContractor($this->promoter);
    }

    /**
     * Chantier du promoteur, prêt à publier, dans la commune donnée.
     *
     * @return array<string, mixed>
     */
    protected function site(string $title, string $commune): array
    {
        $site = $this->asPromoter()->postJson('/api/v1/promoter/sites', ['title' => $title])->assertCreated()->json('data');
        $this->post("/api/v1/promoter/sites/{$site['id']}/photo", ['photo' => $this->image()], ['Accept' => 'application/json'])->assertOk();
        $this->patchJson("/api/v1/promoter/sites/{$site['id']}", [
            'address' => '12 Rue des Jardins',
            'commune_id' => Commune::query()->where('name', $commune)->value('id'),
            'description' => 'Villa de 5 pièces, gros œuvre achevé.',
            'access_instructions' => 'Accès par la piste latérale.',
            'planned_start_date' => now()->addDays(5)->toDateString(),
            'planned_end_date' => now()->addDays(34)->toDateString(),
        ])->assertOk();
        $this->post("/api/v1/promoter/sites/{$site['id']}/documents", ['document_type' => 'site_plan', 'file' => $this->pdf('Plan.pdf')], ['Accept' => 'application/json'])->assertCreated();

        return $site;
    }

    /**
     * Demande de devis envoyée (« Rechercher un technicien »).
     *
     * @param  list<string>  $trades
     * @return array<string, mixed>
     */
    protected function quoteRequest(string $title, string $commune, array $trades): array
    {
        $site = $this->site($title, $commune);
        $this->putJson("/api/v1/promoter/sites/{$site['id']}/offer", ['type' => 'contractuelle', 'contract' => ['has_quote' => false, 'quote_request' => [
            'trade_ids' => array_map(fn (string $code) => Trade::query()->where('code', $code)->value('id'), $trades),
            'notes' => 'Villa R+1 : tableau, prises et éclairage.',
        ]]])->assertOk();
        $this->postJson("/api/v1/promoter/sites/{$site['id']}/publish")->assertOk();

        return $site;
    }

    /**
     * Offre contractuelle publiée avec le devis du promoteur.
     */
    protected function publishedContract(string $title, string $commune): Offer
    {
        return $this->contractOn($this->site($title, $commune));
    }

    /**
     * @param  array<string, mixed>  $site
     */
    protected function contractOn(array $site): Offer
    {
        DB::table('quote_requests')->where('site_id', $site['id'])->update(['status' => 'recu']);
        DB::table('sites')->where('id', $site['id'])->update(['status' => 'brouillon']);

        $this->asPromoter()->post("/api/v1/promoter/sites/{$site['id']}/documents", ['document_type' => 'site_quote', 'file' => $this->pdf('Devis.pdf')], ['Accept' => 'application/json'])->assertCreated();
        $this->putJson("/api/v1/promoter/sites/{$site['id']}/offer", ['type' => 'contractuelle', 'contract' => ['has_quote' => true, 'amount' => 3300000, 'payment_mode' => 'par_etape']])->assertOk();
        $this->postJson("/api/v1/promoter/sites/{$site['id']}/publish")->assertOk();

        return Offer::query()->where('site_id', $site['id'])->sole();
    }

    /**
     * @param  array<string, mixed>  $site
     */
    protected function line(array $site, string $trade): QuoteRequestTrade
    {
        return QuoteRequestTrade::query()->whereHas('quoteRequest', fn ($query) => $query->where('site_id', $site['id']))->whereHas('trade', fn ($query) => $query->where('code', $trade))->sole();
    }

    /**
     * Ouvrier du catalogue (dossier validé par défaut), résidant à Cocody.
     */
    protected function worker(string $name, string $trade, int $rate, AvailabilityStatus $availability = AvailabilityStatus::Disponible, WorkerVerificationStatus $status = WorkerVerificationStatus::Valide): Worker
    {
        static $phone = 2000000;
        $commercial = User::factory()->commercial()->create()->commercialProfile;
        [$first, $last] = explode(' ', $name, 2);

        $worker = Worker::query()->create([
            'reference' => 'OUV-C'.$phone,
            'origin_commercial_id' => $commercial->id,
            'current_commercial_id' => $commercial->id,
            'first_name' => $first,
            'last_name' => $last,
            'dial_code' => '225',
            'phone_number' => '05'.str_pad((string) $phone++, 8, '0', STR_PAD_LEFT),
            'residence_commune_id' => Commune::query()->where('name', 'Cocody')->value('id'),
            'estimated_daily_rate' => $rate,
            'verification_status' => $status,
            'availability_status' => $availability,
            'rating_avg' => 4.5,
        ]);
        $worker->workerTrades()->create(['trade_id' => $this->trade($trade), 'is_primary' => true, 'years_experience' => 6, 'level' => SkillLevel::Confirme]);

        return $worker;
    }

    /**
     * Abonnement actif de l’entrepreneur connecté (Essentiel par défaut : 5 membres).
     */
    protected function subscribe(string $plan = 'entrepreneur_essentiel'): Subscription
    {
        return Subscription::query()->create([
            'reference' => 'ABO-TEST-'.random_int(100000, 999999),
            'contractor_id' => $this->contractor->id,
            'plan_id' => SubscriptionPlan::query()->where('code', $plan)->value('id'),
            'status' => SubscriptionStatus::Active,
            'started_at' => today()->toDateString(),
            'current_period_start' => today()->toDateString(),
            'current_period_end' => today()->addYear()->toDateString(),
            'auto_renew' => true,
        ]);
    }

    /**
     * Chantier avec ou sans coordonnées, et lien de localisation attendu à la fin du SMS (aucun sans coordonnées).
     *
     * @return array<string, array{0: array{latitude: float, longitude: float}|null, 1: string|null}>
     */
    public static function siteLocations(): array
    {
        return [
            'avec coordonnées' => [['latitude' => 5.3226517, 'longitude' => -4.0197512], 'https://maps.google.com/?q=5.3226517,-4.0197512'],
            'sans coordonnées' => [null, null],
        ];
    }

    /**
     * @param  array{latitude: float, longitude: float}|null  $location
     */
    protected function locate(string $siteId, ?array $location): void
    {
        Site::query()->findOrFail($siteId)->update(['location' => $location]);
    }

    /**
     * SMS « titre » reçu par l’entrepreneur connecté : il se termine par le lien de localisation entier quand le
     * chantier a des coordonnées, il n’en a aucun sinon. Le centre de notifications (et le push) ne l’affichent jamais.
     */
    protected function assertSmsSiteLink(?string $link, string $title, string $event): void
    {
        $sms = collect($this->sms->sent)->where('phone', '+2250712345678')->pluck('message')
            ->filter(fn (string $message) => str_starts_with($message, 'O’CHANTIER : '.$title.'. '))->sole();

        if ($link === null) {
            $this->assertStringNotContainsString('maps.google.com', $sms);
        } else {
            $this->assertStringEndsWith('. '.$link, $sms);
        }

        $this->assertStringNotContainsString('maps.google.com', Notification::query()->where('recipient_id', $this->user->id)->where('event_code', $event)->latest('created_at')->firstOrFail()->body);
    }
}
