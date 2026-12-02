<?php

namespace Tests\Feature\Promoter;

use App\Enums\ContractorKind;
use App\Enums\ContractorStatus;
use App\Models\Contractor;
use App\Models\Offer;
use App\Support\Promoter\ContractorOffers;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * La liste des chantiers et l’accueil ne relisent pas la base pour chaque chantier : le nombre de requêtes ne
 * dépend pas du nombre de chantiers (la base est distante, chaque requête coûte un aller-retour réseau).
 */
class SiteListQueriesTest extends PromoterTestCase
{
    use ConfirmedSite;

    private int $round = 0;

    public function test_the_site_list_and_the_home_do_not_query_once_per_site(): void
    {
        Storage::fake(config('filesystems.media'));
        $this->confirmSite();
        $this->addSites();

        $list = $this->queries('/api/v1/promoter/sites');
        $home = $this->queries('/api/v1/promoter/home');

        $this->addSites();
        $this->addSites();

        $this->getJson('/api/v1/promoter/sites')->assertOk()->assertJsonCount(10, 'data');
        $this->assertSame($list, $this->queries('/api/v1/promoter/sites'), 'Liste des chantiers : requêtes par chantier.');
        $this->assertSame($home, $this->queries('/api/v1/promoter/home'), 'Accueil : requêtes par chantier.');
        $this->assertLessThanOrEqual(33, $list);
        $this->assertLessThanOrEqual(45, $home);
    }

    /**
     * Un brouillon en offre journalière, une demande de devis et une offre contractuelle publiée avec une offre
     * d’entrepreneur.
     */
    private function addSites(): void
    {
        $this->round++;

        $draft = $this->postJson('/api/v1/promoter/sites', ['title' => 'Brouillon '.$this->round])->assertCreated()->json('data');
        $this->putJson("/api/v1/promoter/sites/{$draft['id']}/offer", ['type' => 'journaliere', 'needs' => [
            ['trade_id' => $this->trade('macon')->id, 'headcount' => 2, 'daily_rate' => 25000],
        ]])->assertOk();

        $quote = $this->postJson('/api/v1/promoter/sites', ['title' => 'Devis '.$this->round])->assertCreated()->json('data');
        $this->patchJson("/api/v1/promoter/sites/{$quote['id']}", ['address' => 'Riviera 3, Abidjan', 'commune_id' => $this->commune()])->assertOk();
        $this->putJson("/api/v1/promoter/sites/{$quote['id']}/offer", ['type' => 'contractuelle', 'contract' => ['has_quote' => false, 'quote_request' => [
            'trade_ids' => [$this->trade('macon')->id, $this->trade('plombier')->id],
        ]]])->assertOk();
        $this->postJson("/api/v1/promoter/sites/{$quote['id']}/publish")->assertOk();

        $contract = $this->postJson('/api/v1/promoter/sites', ['title' => 'Contrat '.$this->round])->assertCreated()->json('data');
        $this->post("/api/v1/promoter/sites/{$contract['id']}/photo", ['photo' => $this->image()], ['Accept' => 'application/json'])->assertOk();
        $this->patchJson("/api/v1/promoter/sites/{$contract['id']}", [
            'address' => 'Angré, Abidjan',
            'commune_id' => $this->commune(),
            'planned_start_date' => now()->addDays(5)->toDateString(),
            'planned_end_date' => now()->addDays(34)->toDateString(),
        ])->assertOk();
        $this->post("/api/v1/promoter/sites/{$contract['id']}/documents", ['document_type' => 'site_quote', 'file' => $this->pdf('Devis.pdf')], ['Accept' => 'application/json'])->assertCreated();
        $this->putJson("/api/v1/promoter/sites/{$contract['id']}/offer", ['type' => 'contractuelle', 'contract' => ['has_quote' => true, 'amount' => 3300000, 'payment_mode' => 'par_etape']])->assertOk();
        $this->postJson("/api/v1/promoter/sites/{$contract['id']}/publish")->assertOk();

        $contractor = Contractor::query()->create([
            'reference' => sprintf('ENT-%05d', DB::scalar("SELECT nextval('contractor_reference_seq')")),
            'kind' => ContractorKind::Entreprise,
            'name' => 'Bâtisseurs '.$this->round,
            'rating_avg' => 4.5,
            'status' => ContractorStatus::Actif,
        ]);
        app(ContractorOffers::class)->addBid(Offer::query()->where('site_id', $contract['id'])->sole(), $contractor, 3000000, 30, 8);
    }

    private function queries(string $url): int
    {
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });

        $this->getJson($url)->assertOk();
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $count;
    }
}
