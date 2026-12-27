<?php

namespace Tests\Feature\Contractor;

use App\Enums\ContractorVerificationStatus;
use App\Enums\QuoteRequestTradeStatus;
use App\Models\Commune;
use App\Models\Notification;
use App\Models\Offer;
use App\Models\Setting;
use App\Models\User;
use App\Support\Promoter\ContractorOffers;
use App\Support\Promoter\QuoteRequests;
use App\Support\Promoter\SiteCommunes;

class ContractorOpportunityTest extends ContractorMarketTestCase
{
    public function test_quote_requests_match_the_trades_and_the_zone(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien', 'plombier']);
        $this->quoteRequest('Duplex Bouaké', 'Bouaké', ['electricien']);
        $line = $this->line($site, 'electricien');

        $this->asContractor()->getJson('/api/v1/contractor/opportunities')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $line->id)
            ->assertJsonPath('data.0.kind.value', 'quote_request')
            ->assertJsonPath('data.0.trade.code', 'electricien')
            ->assertJsonPath('data.0.site.title', 'Villa Riviera')
            ->assertJsonPath('data.0.site.place', 'Cocody, Abidjan')
            ->assertJsonPath('data.0.deadline.expired', false)
            ->assertJsonPath('data.0.deadline.soon', false)
            ->assertJsonPath('data.0.documents_count', 1)
            ->assertJsonPath('meta.counts', ['quotes' => 1, 'offers' => 0])
            ->assertJsonPath('meta.excluded.quotes', 2)
            ->assertJsonPath('meta.profile.cities.0.name', 'Abidjan')
            ->assertJsonPath('meta.can_respond', false)
            ->assertJsonPath('meta.notice', 'Votre profil n’est pas encore vérifié : vous pouvez consulter les opportunités, mais pas y répondre.');

        $this->contractor->zones()->attach($this->city('Bouaké'));

        $this->getJson('/api/v1/contractor/opportunities')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/contractor/opportunities?search=riviera')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/contractor/opportunities?search=Bouaké')->assertJsonCount(1, 'data')->assertJsonPath('data.0.site.title', 'Duplex Bouaké');
        $this->getJson('/api/v1/contractor/opportunities?kind=chantiers')->assertUnprocessable();
    }

    public function test_quote_requests_are_paginated_by_nearest_deadline(): void
    {
        $first = $this->line($this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']), 'electricien');
        $this->travel(1)->hours();
        $second = $this->line($this->quoteRequest('Duplex Angré', 'Cocody', ['electricien']), 'electricien');
        $this->travel(1)->hours();
        $third = $this->line($this->quoteRequest('Immeuble Palmeraie', 'Cocody', ['electricien']), 'electricien');

        $this->asContractor()->getJson('/api/v1/contractor/opportunities?kind=quotes')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.per_page', 3)
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/v1/contractor/opportunities?kind=quotes&per_page=2')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.counts', ['quotes' => 3, 'offers' => 0]);

        $this->getJson('/api/v1/contractor/opportunities?kind=quotes&per_page=2&page=2')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $third->id)
            ->assertJsonPath('meta.current_page', 2);

        $this->getJson('/api/v1/contractor/opportunities?kind=quotes&page=1')
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.per_page', 20);
        $this->getJson('/api/v1/contractor/opportunities?kind=quotes&limit=1&page=3')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $third->id);
        $this->getJson('/api/v1/contractor/opportunities?kind=quotes&per_page=2&page=5')
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 3);
        $this->getJson('/api/v1/contractor/opportunities?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }

    public function test_the_quote_request_detail_hides_the_exact_address_until_the_order(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien', 'plombier']);
        $line = $this->line($site, 'electricien');

        $detail = $this->asContractor()->getJson('/api/v1/contractor/opportunities/quotes/'.$line->id)
            ->assertOk()
            ->assertJsonPath('data.need', 'Villa R+1 : tableau, prises et éclairage.')
            ->assertJsonPath('data.site.description', 'Villa de 5 pièces, gros œuvre achevé.')
            ->assertJsonPath('data.site.constraints', 'Accès par la piste latérale.')
            ->assertJsonPath('data.site.promoter', 'Coordonnées masquées jusqu’à la commande')
            ->assertJsonPath('data.other_trades.0.code', 'plombier')
            ->assertJsonPath('data.site.documents.0.type.code', 'site_plan')
            ->assertJsonPath('data.response.can_respond', false)
            ->assertJsonPath('data.response.reason', 'Vérification du profil requise pour répondre.')
            ->assertJsonPath('data.proposal_options', ['service_fee_percent' => 10, 'slots' => QuoteRequests::SLOTS, 'durations' => QuoteRequests::DURATIONS])
            ->json('data');

        Setting::query()->updateOrCreate(['key' => 'quotes.service_fee_percent'], ['value' => '15']);
        $this->getJson('/api/v1/contractor/opportunities/quotes/'.$line->id)->assertJsonPath('data.proposal_options.service_fee_percent', 15);

        $this->assertArrayNotHasKey('address', $detail['site']);
        $this->assertStringNotContainsString('Rue des Jardins', json_encode($detail));

        $this->contractor->update(['verification_status' => ContractorVerificationStatus::Valide]);
        $this->getJson('/api/v1/contractor/opportunities/quotes/'.$line->id)
            ->assertJsonPath('data.response', ['can_respond' => true, 'action' => 'Proposer ma prestation de devis', 'reason' => null, 'eligible' => true, 'answered' => false]);

        $this->getJson('/api/v1/contractor/opportunities/quotes/'.$this->line($site, 'plombier')->id)
            ->assertOk()
            ->assertJsonPath('data.response.action', 'Non éligible')
            ->assertJsonPath('data.response.reason', 'Cette opportunité ne correspond pas à votre profil : métier non exercé.');

        $this->travel(73)->hours();

        $this->getJson('/api/v1/contractor/opportunities')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/contractor/opportunities/quotes/'.$line->id)
            ->assertJsonPath('data.deadline.expired', true)
            ->assertJsonPath('data.status.value', 'fermee')
            ->assertJsonPath('data.response.reason', 'Le délai de réponse est expiré.');
    }

    public function test_contractual_offers_are_listed_by_zone(): void
    {
        $this->contractor->update(['verification_status' => ContractorVerificationStatus::Valide]);
        $this->publishedContract('Résidence Les Acacias', 'Cocody');
        $this->publishedContract('Entrepôt Bouaké', 'Bouaké');
        $offer = Offer::query()->where('title', 'Résidence Les Acacias')->sole();

        $this->asContractor()->getJson('/api/v1/contractor/opportunities?kind=offers')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $offer->id)
            ->assertJsonPath('data.0.kind.value', 'contractor_offer')
            ->assertJsonPath('data.0.amount', 3300000)
            ->assertJsonPath('data.0.period.days', 30)
            ->assertJsonPath('data.0.trades', [])
            ->assertJsonPath('data.0.my_response', null)
            ->assertJsonPath('meta.counts', ['quotes' => 0, 'offers' => 1])
            ->assertJsonPath('meta.excluded.offers', 1);

        $this->getJson('/api/v1/contractor/opportunities/offers/'.$offer->id)
            ->assertOk()
            ->assertJsonPath('data.payment_mode.value', 'par_etape')
            ->assertJsonPath('data.quote_document.type.code', 'site_quote')
            ->assertJsonPath('data.site.photos.0.url', fn ($url) => is_string($url))
            ->assertJsonPath('data.response.can_respond', true)
            ->assertJsonPath('data.response.action', 'Répondre à l’offre');

        $this->assertNotEmpty($this->getJson('/api/v1/contractor/opportunities/offers/'.$offer->id)->json('data.milestones'));

        app(ContractorOffers::class)->addBid($offer, $this->contractor, 3000000, 30, 6);
        $this->getJson('/api/v1/contractor/opportunities?kind=offers')
            ->assertJsonPath('data.0.my_response.amount', 3000000)
            ->assertJsonPath('data.0.my_response.status.value', 'proposee');

        $this->travel(73)->hours();
        $this->getJson('/api/v1/contractor/opportunities?kind=offers')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/contractor/opportunities/offers/'.$offer->id)
            ->assertJsonPath('data.deadline.expired', true)
            ->assertJsonPath('data.response.reason', 'Vous avez déjà répondu : consultez votre proposition.');
    }

    public function test_a_contractual_offer_after_a_quote_request_targets_its_trades(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['plombier']);
        $offer = $this->contractOn($site);

        $this->asContractor()->getJson('/api/v1/contractor/opportunities?kind=offers')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/contractor/opportunities/offers/'.$offer->id)
            ->assertJsonPath('data.trades.0.code', 'plombier')
            ->assertJsonPath('data.response.reason', 'Cette opportunité ne correspond pas à votre profil : métier non exercé.');

        $this->contractor->trades()->attach($this->trade('plombier'));
        $this->getJson('/api/v1/contractor/opportunities?kind=offers')->assertJsonCount(1, 'data');
    }

    public function test_a_trade_refused_with_the_quotes_is_left_out_of_the_contractual_offer(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien', 'plombier']);
        $this->line($site, 'electricien')->update(['status' => QuoteRequestTradeStatus::Refuse]);
        $offer = $this->contractOn($site);

        $this->assertSame(0, Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'opportunity.offer')->count());
        $this->asContractor()->getJson('/api/v1/contractor/opportunities?kind=offers')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/contractor/opportunities/offers/'.$offer->id)
            ->assertJsonPath('data.trades.*.code', ['plombier'])
            ->assertJsonPath('data.response.eligible', false);

        app(SiteCommunes::class)->notifyOpenRequests($offer->site);
        $this->assertSame(0, Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'opportunity.offer')->count());
    }

    public function test_unknown_opportunities_and_missing_profiles_are_not_found(): void
    {
        $this->asContractor()->getJson('/api/v1/contractor/opportunities/quotes/'.fake()->uuid())->assertNotFound();
        $this->getJson('/api/v1/contractor/opportunities/offers/not-a-uuid')->assertNotFound();

        $this->actingAsContractor(User::factory()->contractor()->create());
        $this->getJson('/api/v1/contractor/opportunities')->assertNotFound();
    }

    /**
     * Avant la commande, le point exact du chantier n’est jamais exposé : le détail ne donne que site.area, le centre
     * de la commune (localisation approximative), et les cartes de la liste n’ont aucun point.
     */
    public function test_opportunities_only_expose_the_commune_area(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        Commune::query()->where('name', 'Cocody')->update(['location' => ['latitude' => 5.3599517, 'longitude' => -3.9810350]]);
        $this->locate($site['id'], self::SITE_POINT);
        $line = $this->line($site, 'electricien');

        $detail = $this->asContractor()->getJson('/api/v1/contractor/opportunities/quotes/'.$line->id)
            ->assertOk()
            ->assertJsonPath('data.site.area', ['latitude' => 5.3599517, 'longitude' => -3.981035])
            ->json('data.site');
        $this->assertArrayNotHasKey('location', $detail);
        $this->assertArrayNotHasKey('address', $detail);
        $this->assertStringNotContainsString('5.3226517', json_encode($detail));

        $card = $this->getJson('/api/v1/contractor/opportunities')->assertJsonPath('data.0.id', $line->id)->json('data.0.site');
        $this->assertArrayNotHasKey('area', $card);
        $this->assertArrayNotHasKey('location', $card);
    }
}
