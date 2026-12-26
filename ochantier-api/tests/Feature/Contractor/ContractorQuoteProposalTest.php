<?php

namespace Tests\Feature\Contractor;

use App\Enums\ContractorKind;
use App\Enums\ContractorStatus;
use App\Enums\ContractorVerificationStatus;
use App\Enums\QuoteBidStatus;
use App\Enums\QuoteRequestStatus;
use App\Enums\SiteStatus;
use App\Models\Contractor;
use App\Models\Notification;
use App\Models\QuoteBid;
use App\Models\QuoteRequest;
use App\Models\QuoteRequestTrade;
use App\Models\QuoteVersion;
use App\Models\Site;
use App\Models\User;
use App\Support\Payments\PaymentHolds;
use App\Support\Promoter\QuoteRequests;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

class ContractorQuoteProposalTest extends ContractorMarketTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->contractor->update(['verification_status' => ContractorVerificationStatus::Valide, 'experience_years' => 8]);
    }

    public function test_a_verified_contractor_sends_a_proposal_with_the_service_fee(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        $line = $this->line($site, 'electricien');

        $this->asContractor()->postJson("/api/v1/contractor/opportunities/quotes/{$line->id}/proposal", ['fee_amount' => 0, 'visit_date' => now()->toDateString(), 'visit_slot' => '07:00'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.fee_amount.0', 'Indiquez un montant positif.')
            ->assertJsonPath('errors.visit_date.0', 'La date de visite doit être future.')
            ->assertJsonPath('errors.visit_slot.0', 'Choisissez un créneau.');

        $proposal = $this->propose($line->id)
            ->assertCreated()
            ->assertJsonPath('message', 'Proposition envoyée au promoteur.')
            ->assertJsonPath('data.money', ['fee_amount' => 25000, 'service_fee_percent' => 10, 'service_fee_amount' => 2500, 'total_amount' => 27500, 'net_amount' => 25000, 'paid' => false])
            ->assertJsonPath('data.display_status', ['value' => 'proposee', 'label' => 'En attente'])
            ->assertJsonPath('data.tracking.1.state', 'current')
            ->assertJsonPath('data.mission', null)
            ->assertJsonPath('data.actions.withdraw', true)
            ->assertJsonPath('data.withdraw_warning', 'Retirer cette proposition est définitif : vous ne pourrez plus répondre à cette demande de devis.')
            ->assertJsonPath('data.options.vat_rate', 18)
            ->assertJsonPath('data.options.units', ['u', 'm', 'm²', 'ml', 'm³', 'h', 'jour', 'forfait', 'kg', 'L'])
            ->assertJsonCount(10, 'data.options.unit_options')
            ->assertJsonPath('data.options.unit_options.2', ['code' => 'm²', 'label' => 'Mètre carré', 'symbol' => 'm²'])
            ->assertJsonPath('data.options.unit_options.9', ['code' => 'L', 'label' => 'Litre', 'symbol' => 'L'])
            ->json('data');

        $this->propose($line->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.proposal.0', 'Vous avez déjà répondu : consultez votre proposition.');
        $this->getJson("/api/v1/contractor/opportunities/quotes/{$line->id}")
            ->assertJsonPath('data.my_response.amount', 27500)
            ->assertJsonPath('data.response.action', 'Voir ma proposition');
        $this->getJson('/api/v1/contractor/quote-proposals')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $proposal['id'])
            ->assertJsonPath('meta.tabs.0', ['key' => 'en_attente', 'label' => 'En attente', 'count' => 1]);

        $this->asPromoter()->getJson("/api/v1/promoter/sites/{$site['id']}/quote-request")
            ->assertJsonPath('data.trades.0.offers.0.id', $proposal['id'])
            ->assertJsonPath('data.trades.0.offers.0.amount', 27500)
            ->assertJsonPath('data.trades.0.offers.0.technician.name', 'Yao Serge Koffi')
            ->assertJsonPath('data.trades.0.offers.0.technician.experience_years', 8)
            ->assertJsonPath('data.trades.0.offers.0.visit_slot', '10:00 – 12:00')
            ->assertJsonPath('data.ready_to_order', true);

        $this->asContractor()->postJson("/api/v1/contractor/quote-proposals/{$proposal['id']}/withdraw")
            ->assertOk()
            ->assertJsonPath('data.status.value', 'retiree')
            ->assertJsonPath('data.tracking.1.state', 'failed')
            ->assertJsonPath('data.actions.withdraw', false)
            ->assertJsonPath('data.withdraw_warning', null)
            ->assertJsonPath('data.notice', 'Vous avez retiré cette proposition : vous ne pouvez plus répondre à cette demande. Elle reste consultable.');
        $this->getJson("/api/v1/contractor/opportunities/quotes/{$line->id}")
            ->assertJsonPath('data.my_response.status.value', 'retiree')
            ->assertJsonPath('data.response.can_respond', false)
            ->assertJsonPath('data.response.action', 'Voir ma proposition')
            ->assertJsonPath('data.response.reason', 'Vous avez retiré votre proposition : vous ne pouvez plus répondre à cette demande.');
        $this->propose($line->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.proposal.0', 'Vous avez retiré votre proposition : vous ne pouvez plus répondre à cette demande.');
        $this->asPromoter()->getJson("/api/v1/promoter/sites/{$site['id']}/quote-request")->assertJsonPath('data.trades.0.offers', []);

        $notification = Notification::query()->where('recipient_id', $this->promoter->id)->where('event_code', 'quote.offer_withdrawn')->where('channel', 'in_app')->sole();
        $this->assertSame('Offre de devis retirée · Villa Riviera', $notification->title);
        $this->assertStringContainsString('ce corps de métier n’a plus d’offre', $notification->body);
    }

    public function test_an_unverified_contractor_cannot_propose(): void
    {
        $this->contractor->update(['verification_status' => ContractorVerificationStatus::Soumis]);
        $line = $this->line($this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']), 'electricien');

        $this->asContractor()->propose($line->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.proposal.0', 'Vérification du profil requise pour répondre.');
    }

    public function test_the_ordered_proposal_becomes_a_visit_then_a_versioned_quote(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        $line = $this->line($site, 'electricien');
        $proposal = $this->asContractor()->propose($line->id)->json('data.id');
        $other = $this->otherProposal($line->id, 40000);

        $this->asPromoter()->postJson('/api/v1/promoter/payments', ['quote_bid_ids' => [$proposal], 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712349999'], ['Idempotency-Key' => 'devis-entrepreneur'])
            ->assertCreated()
            ->assertJsonPath('data.amount', 27500);

        $this->assertSame(QuoteBidStatus::NonRetenue, $other->refresh()->status);
        $this->assertTrue(Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'proposal.ordered')->exists());
        $this->assertTrue(Notification::query()->where('recipient_id', $other->contractor->user_id)->where('event_code', 'proposal.not_retained')->exists());

        $this->asContractor()->getJson("/api/v1/contractor/quote-proposals/{$proposal}")
            ->assertJsonPath('data.display_status.value', 'visite_planifiee')
            ->assertJsonPath('data.money.paid', true)
            ->assertJsonPath('data.mission.status.value', 'planifiee')
            ->assertJsonPath('data.mission.address', '12 Rue des Jardins')
            ->assertJsonPath('data.mission.promoter', ['name' => 'Awa Kouamé', 'phone' => '+225 07 12 34 99 99'])
            ->assertJsonPath('data.actions.mark_visited', true)
            ->assertJsonPath('data.actions.create_quote', false);

        $newDate = now()->addDays(6)->toDateString();
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/visit/reschedule", ['reason' => 'Matériel en panne', 'date' => $newDate, 'slot' => '14:00 – 16:00'])
            ->assertOk()
            ->assertJsonPath('data.mission.reschedule.date', $newDate)
            ->assertJsonPath('data.actions.mark_visited', false);
        $this->assertTrue(Notification::query()->where('recipient_id', $this->promoter->id)->where('event_code', 'quote.reschedule_requested')->exists());

        $this->asPromoter()->postJson("/api/v1/promoter/sites/{$site['id']}/quote-request/visits/{$proposal}/reschedule", ['decision' => 'accepter'])
            ->assertOk()
            ->assertJsonPath('message', 'Report de visite accepté')
            ->assertJsonPath('data.trades.0.visit.date', $newDate)
            ->assertJsonPath('data.trades.0.visit.slot', '14:00 – 16:00')
            ->assertJsonPath('data.trades.0.visit.reschedule', null);

        $this->asContractor()->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes")
            ->assertUnprocessable()
            ->assertJsonPath('errors.quote.0', 'Marquez d’abord la visite réalisée.');
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/visit/done")
            ->assertOk()
            ->assertJsonPath('data.display_status.value', 'devis_a_rediger')
            ->assertJsonPath('data.actions.create_quote', true);

        $version = $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes")
            ->assertCreated()
            ->assertJsonPath('data.versions.0.version', 1)
            ->assertJsonPath('data.versions.0.status.value', 'brouillon')
            ->json('data.version_id');

        $this->patchJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$version}", [
            'items' => [['designation' => 'Gravier', 'unit' => 't', 'quantity' => 2, 'unit_price' => 30000]],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['items.0.unit' => ['Unité non proposée.']]);
        $this->patchJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$version}", [
            'items' => [
                ['designation' => 'Ciment', 'unit' => 'kg', 'quantity' => 50, 'unit_price' => 100],
                ['designation' => 'Peinture', 'unit' => 'L', 'quantity' => 20, 'unit_price' => 2500],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.versions.0.total_ht', 55000);
        $this->assertSame(['kg', 'L'], array_column(QuoteVersion::query()->findOrFail($version)->items, 'unit'));

        $this->patchJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$version}", [
            'items' => [
                ['designation' => 'Tableau électrique', 'unit' => 'u', 'quantity' => 1, 'unit_price' => 350000],
                ['designation' => 'Câblage', 'unit' => 'ml', 'quantity' => 120.5, 'unit_price' => 1500],
            ],
            'vat_applied' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.versions.0.total_ht', 530750)
            ->assertJsonPath('data.versions.0.vat_amount', 95535)
            ->assertJsonPath('data.versions.0.total_ttc', 626285)
            ->assertJsonPath('data.actions.edit_draft_id', $version);

        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$version}/send", [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.signed.0', 'Signez le devis avant de l’envoyer.');
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$version}/send", ['signed' => true])
            ->assertUnprocessable()
            ->assertJsonPath('errors.works_duration.0', 'Indiquez la durée des travaux.');

        $this->patchJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$version}", ['works_duration' => '10 jours', 'validity_days' => 60])->assertOk();
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$version}/send", ['signed' => true])
            ->assertOk()
            ->assertJsonPath('data.display_status.value', 'devis_envoye')
            ->assertJsonPath('data.versions.0.status.value', 'envoye')
            ->assertJsonPath('data.versions.0.document.type.code', 'site_quote')
            ->assertJsonPath('data.tracking.4.label', 'Devis remis (v1)');

        $this->assertSame(QuoteRequestStatus::Recu, QuoteRequest::query()->sole()->status);
        $this->assertSame(SiteStatus::Brouillon, Site::query()->whereKey($site['id'])->sole()->status);
        $this->assertTrue(Notification::query()->where('recipient_id', $this->promoter->id)->where('event_code', 'quote.sent')->exists());
        $allReceived = fn () => Notification::query()->where('recipient_id', $this->promoter->id)->where('event_code', 'quote.all_received')->where('channel', 'in_app');
        $notification = $allReceived()->sole();
        $this->assertSame('Tous vos devis sont arrivés · Villa Riviera', $notification->title);
        $this->assertStringStartsWith('Le devis est disponible dans les documents du chantier (626', $notification->body);
        $this->assertStringEndsWith('Définissez votre offre financière pour publier le chantier.', $notification->body);
        $this->assertEquals(['type' => 'site', 'id' => $site['id']], $notification->data['target']);
        $this->patchJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$version}", ['works_duration' => '12 jours'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.quote.0', 'Cette version est envoyée : créez une version corrigée.');

        $this->asPromoter()->getJson("/api/v1/promoter/sites/{$site['id']}/quote-request")
            ->assertJsonPath('data.status.value', 'recu')
            ->assertJsonPath('data.quotes_total_amount', 626285)
            ->assertJsonPath('data.trades.0.quote.version', 1)
            ->assertJsonPath('data.trades.0.quote.works_duration', '10 jours')
            ->assertJsonPath('data.trades.0.versions.0.id', $version);
        $this->postJson("/api/v1/promoter/sites/{$site['id']}/quote-request/quotes/{$version}/acknowledge")
            ->assertOk()
            ->assertJsonPath('data.trades.0.versions.0.status.value', 'recu');
        $this->postJson("/api/v1/promoter/sites/{$site['id']}/quote-request/quotes/{$version}/acknowledge")->assertUnprocessable();
        $this->assertTrue(Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'quote.received')->exists());

        $second = $this->asContractor()->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes")
            ->assertCreated()
            ->assertJsonPath('data.versions.1.version', 2)
            ->assertJsonPath('data.versions.1.total_ttc', 626285)
            ->json('data.version_id');
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes")->assertUnprocessable();
        $this->patchJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$second}", ['vat_applied' => false])->assertJsonPath('data.versions.1.total_ttc', 530750);
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$second}/send", ['signed' => true])->assertOk();

        $this->assertSame(['DE', 'DE'], QuoteVersion::query()->pluck('number')->map(fn ($number) => substr($number, 0, 2))->all());
        $this->asPromoter()->getJson("/api/v1/promoter/sites/{$site['id']}/quote-request")
            ->assertJsonPath('data.trades.0.quote.version', 2)
            ->assertJsonPath('data.trades.0.quote.total_amount', 530750)
            ->assertJsonCount(2, 'data.trades.0.versions');
        $this->assertSame(1, $allReceived()->count());

        $third = $this->asContractor()->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes")->assertCreated()->json('data.version_id');
        Site::query()->whereKey($site['id'])->update(['status' => SiteStatus::Recherche]);

        $this->getJson("/api/v1/contractor/quote-proposals/{$proposal}")
            ->assertJsonPath('data.actions.create_quote', false)
            ->assertJsonPath('data.actions.edit_draft_id', null)
            ->assertJsonPath('data.notice', 'Le promoteur a publié son offre à partir de vos devis : vous ne pouvez plus envoyer de version corrigée.');
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes/{$third}/send", ['signed' => true])
            ->assertUnprocessable()
            ->assertJsonPath('errors.quote.0', 'Le promoteur a publié son offre à partir de vos devis : vous ne pouvez plus envoyer de version corrigée.');
        QuoteVersion::query()->whereKey($third)->delete();
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/quotes")
            ->assertUnprocessable()
            ->assertJsonPath('errors.quote.0', 'Le promoteur a publié son offre à partir de vos devis : vous ne pouvez plus envoyer de version corrigée.');
        $this->asPromoter()->getJson("/api/v1/promoter/sites/{$site['id']}/quote-request")->assertJsonPath('data.trades.0.quote.version', 2);
    }

    /**
     * Mission commandée : l’API expose le point (mission.location) ; le SMS reste sans lien (il gagnerait un segment).
     */
    public function test_the_ordered_mission_sms_has_no_site_link(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        $this->locate($site['id'], self::SITE_POINT);
        $proposal = $this->asContractor()->propose($this->line($site, 'electricien')->id)->json('data.id');
        $this->sms->sent = [];

        $this->asPromoter()->postJson('/api/v1/promoter/payments', ['quote_bid_ids' => [$proposal], 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712349999'], ['Idempotency-Key' => 'devis-lien-chantier'])
            ->assertCreated();

        $this->assertSmsWithoutSiteLink('Proposition acceptée · mission confirmée', 'proposal.ordered');
    }

    public function test_the_reschedule_sms_links_to_the_site_location_without_an_extra_segment(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        Site::query()->findOrFail($site['id'])->update(['location' => ['latitude' => 5.3226517, 'longitude' => -4.0197512]]);
        $proposal = $this->asContractor()->propose($this->line($site, 'electricien')->id)->json('data.id');
        $this->artisan('ochantier:simulate-quote-promoter', ['proposal' => $proposal, 'action' => 'commander'])->assertSuccessful();

        $this->getJson("/api/v1/contractor/quote-proposals/{$proposal}")
            ->assertJsonPath('data.mission.address', '12 Rue des Jardins')
            ->assertJsonPath('data.mission.location', ['latitude' => 5.3226517, 'longitude' => -4.0197512]);

        $newDate = now()->addDays(9);
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/visit/reschedule", ['reason' => 'Empêchement', 'date' => $newDate->toDateString(), 'slot' => '14:00 – 16:00'])->assertOk();
        $this->sms->sent = [];
        $this->artisan('ochantier:simulate-quote-promoter', ['proposal' => $proposal, 'action' => 'accepter-report'])->assertSuccessful();

        $sms = collect($this->sms->sent)->where('phone', '+2250712345678')->pluck('message')->sole();
        $withoutLink = 'O’CHANTIER : Report validé. Nouvelle date de visite : '.$newDate->format('d/m/Y').', 14:00 – 16:00.';
        $this->assertSame($withoutLink.' https://maps.google.com/?q=5.3226517,-4.0197512', $sms);
        $this->assertSame($this->ucs2Segments($withoutLink), $this->ucs2Segments($sms));
        $this->assertLessThanOrEqual(2, $this->ucs2Segments($sms));

        $notification = Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'visit.reschedule_accepted')->sole();
        $this->assertStringNotContainsString('maps.google.com', $notification->body);
    }

    /**
     * Segments d’un SMS O’CHANTIER : l’apostrophe typographique du préfixe impose l’UCS-2 (70 caractères seuls,
     * 67 par segment au-delà).
     */
    private function ucs2Segments(string $message): int
    {
        $length = mb_strlen($message);

        return $length <= 70 ? 1 : (int) ceil($length / 67);
    }

    public function test_a_refused_reschedule_keeps_the_agreed_date(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        $proposal = $this->asContractor()->propose($this->line($site, 'electricien')->id)->json('data.id');
        $agreed = QuoteBid::query()->findOrFail($proposal)->visit_date->toDateString();
        $this->artisan('ochantier:simulate-quote-promoter', ['proposal' => $proposal, 'action' => 'commander'])->assertSuccessful();

        $this->asContractor()->postJson("/api/v1/contractor/quote-proposals/{$proposal}/visit/reschedule", ['reason' => 'Empêchement', 'date' => now()->addDays(9)->toDateString(), 'slot' => '08:00 – 10:00'])->assertOk();
        $this->sms->sent = [];
        $this->artisan('ochantier:simulate-quote-promoter', ['proposal' => $proposal, 'action' => 'refuser-report'])->assertSuccessful();

        $this->getJson("/api/v1/contractor/quote-proposals/{$proposal}")
            ->assertJsonPath('data.mission.date', $agreed)
            ->assertJsonPath('data.mission.status.value', 'planifiee')
            ->assertJsonPath('data.mission.location', null);
        $this->assertSame(
            ['O’CHANTIER : Report refusé. La visite reste prévue le '.CarbonImmutable::parse($agreed)->format('d/m/Y').', 10:00 – 12:00.'],
            collect($this->sms->sent)->where('phone', '+2250712345678')->pluck('message')->all(),
        );
        $this->assertTrue(Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'visit.reschedule_refused')->exists());

        $this->artisan('ochantier:simulate-quote-promoter', ['proposal' => $proposal, 'action' => 'accuser-reception'])
            ->expectsOutputToContain('Aucun devis envoyé')
            ->assertFailed();
    }

    public function test_a_proposal_cannot_be_withdrawn_while_the_promoter_pays_the_order(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        $line = $this->line($site, 'electricien');
        $proposal = $this->asContractor()->propose($line->id)->json('data.id');

        app(PaymentHolds::class)->acquire([['quote_request', $line->quote_request_id]], 'commande-en-cours');

        $this->getJson("/api/v1/contractor/quote-proposals/{$proposal}")
            ->assertJsonPath('data.actions.withdraw', false)
            ->assertJsonPath('data.withdraw_warning', null);
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/withdraw")
            ->assertUnprocessable()
            ->assertJsonPath('errors.proposal.0', 'Le promoteur est en train de commander les devis : vous ne pouvez pas retirer votre proposition pour le moment.');
        $this->assertSame(QuoteBidStatus::Proposee, QuoteBid::query()->findOrFail($proposal)->status);

        $this->travel(PaymentHolds::HOLD_MINUTES + 1)->minutes();

        $this->getJson("/api/v1/contractor/quote-proposals/{$proposal}")->assertJsonPath('data.actions.withdraw', true);
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/withdraw")->assertOk()->assertJsonPath('data.status.value', 'retiree');
    }

    public function test_cancelling_the_request_closes_the_pending_proposals(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        $proposal = $this->asContractor()->propose($this->line($site, 'electricien')->id)->json('data.id');

        $this->asPromoter()->deleteJson("/api/v1/promoter/sites/{$site['id']}/quote-request")->assertOk();

        $this->asContractor()->getJson("/api/v1/contractor/quote-proposals/{$proposal}")
            ->assertJsonPath('data.status.value', 'non_retenue')
            ->assertJsonPath('data.notice', 'Le promoteur a annulé sa demande de devis. Cette fiche reste consultable.');
        $this->getJson('/api/v1/contractor/quote-proposals?tab=refusees')->assertJsonCount(1, 'data');
    }

    public function test_a_refused_trade_closes_its_proposals_with_its_own_message(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien', 'plombier']);
        $line = $this->line($site, 'electricien');
        $proposal = $this->asContractor()->propose($line->id)->json('data.id');
        $plumber = $this->contractorAccount('Plomberie Ivoire', 'plombier', 'Abidjan');
        $chosen = app(QuoteRequests::class)->addBid($this->line($site, 'plombier'), $plumber, 20000, CarbonImmutable::today()->addDays(2), '08:00 – 10:00');
        $withdrawn = $this->otherProposalOn($line, 30000);
        app(QuoteRequests::class)->withdraw($withdrawn);

        $this->asPromoter()->postJson('/api/v1/promoter/payments', ['quote_bid_ids' => [$chosen->id], 'refused_trade_ids' => [$line->id], 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712349999'])->assertCreated();

        $notification = Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'proposal.not_retained')->sole();
        $this->assertSame('Proposition non retenue', $notification->title);
        $this->assertSame('Villa Riviera : le promoteur a renoncé au devis « '.$line->trade->label.' ».', $notification->body);
        $this->assertEquals(['type' => 'quote_proposal', 'id' => $proposal], $notification->data['target']);
        $this->assertFalse(Notification::query()->where('recipient_id', $withdrawn->contractor->user_id)->where('event_code', 'proposal.not_retained')->exists());
        $this->assertSame(QuoteBidStatus::Retiree, $withdrawn->refresh()->status);

        $this->asContractor()->getJson("/api/v1/contractor/quote-proposals/{$proposal}")
            ->assertJsonPath('data.status', ['value' => 'non_retenue', 'label' => 'Non retenue'])
            ->assertJsonPath('data.notice', 'Le promoteur a renoncé à ce devis. Cette fiche reste consultable.')
            ->assertJsonPath('data.actions.withdraw', false);
        $this->getJson('/api/v1/contractor/quote-proposals?tab=refusees')->assertJsonPath('data.0.id', $proposal);
        $this->postJson("/api/v1/contractor/quote-proposals/{$proposal}/withdraw")
            ->assertUnprocessable()
            ->assertJsonPath('errors.proposal.0', 'Seule une proposition en attente peut être retirée.');
        $this->getJson('/api/v1/contractor/opportunities')->assertJsonCount(0, 'data');
    }

    public function test_nobody_can_propose_on_a_refused_trade(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien', 'plombier']);
        $line = $this->line($site, 'electricien');
        $chosen = app(QuoteRequests::class)->addBid($this->line($site, 'plombier'), $this->contractorAccount('Plomberie Ivoire', 'plombier', 'Abidjan'), 20000, CarbonImmutable::today()->addDays(2), '08:00 – 10:00');
        $this->asPromoter()->postJson('/api/v1/promoter/payments', ['quote_bid_ids' => [$chosen->id], 'refused_trade_ids' => [$line->id], 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712349999'])->assertCreated();

        $this->asContractor()->propose($line->id)
            ->assertUnprocessable()
            ->assertJsonPath('errors.proposal.0', 'Cette opportunité n’attend plus de réponse.');
        $this->assertSame(0, $line->bids()->count());
    }

    public function test_eligible_contractors_are_told_about_new_opportunities(): void
    {
        $plumber = $this->contractorAccount('Plomberie Akwaba', 'plombier', 'Abidjan');
        $farAway = $this->contractorAccount('Électricité Bouaké', 'electricien', 'Bouaké');

        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        $notification = Notification::query()->where('event_code', 'opportunity.quote')->sole();

        $this->assertSame($this->user->id, $notification->recipient_id);
        $this->assertSame('Nouvelle demande de devis · Électricien', $notification->title);
        $this->assertEquals(['type' => 'quote_opportunity', 'id' => $this->line($site, 'electricien')->id], $notification->data['target']);

        $this->publishedContract('Résidence Les Acacias', 'Cocody');

        $recipients = Notification::query()->where('event_code', 'opportunity.offer')->pluck('recipient_id')->all();
        $this->assertEqualsCanonicalizing([$this->user->id, $plumber->user_id], $recipients);
        $this->assertNotContains($farAway->user_id, $recipients);
    }

    private function propose(string $lineId): TestResponse
    {
        return $this->postJson("/api/v1/contractor/opportunities/quotes/{$lineId}/proposal", [
            'fee_amount' => 25000,
            'visit_date' => now()->addDays(3)->toDateString(),
            'visit_slot' => '10:00 – 12:00',
            'visit_duration' => '2 h',
            'comment' => 'Je passerai avec un apprenti.',
        ]);
    }

    /**
     * Proposition d’un autre entrepreneur vérifié, avec un compte.
     */
    private function otherProposal(string $lineId, int $fee): QuoteBid
    {
        return $this->otherProposalOn($this->line(['id' => QuoteRequest::query()->sole()->site_id], 'electricien'), $fee);
    }

    private function otherProposalOn(QuoteRequestTrade $line, int $fee): QuoteBid
    {
        return app(QuoteRequests::class)->addBid($line, $this->contractorAccount('Ivoire Élec', 'electricien', 'Abidjan'), $fee, CarbonImmutable::today()->addDays(2), '08:00 – 10:00');
    }

    private function contractorAccount(string $name, string $trade, string $city): Contractor
    {
        $contractor = User::factory()->contractor()->create()->contractor()->create([
            'reference' => 'ENT-'.random_int(20000, 99999),
            'kind' => ContractorKind::Entreprise,
            'name' => $name,
            'city_id' => $this->city($city),
            'status' => ContractorStatus::Actif,
            'verification_status' => ContractorVerificationStatus::Valide,
        ]);
        $contractor->trades()->attach($this->trade($trade));

        return $contractor;
    }

    public function test_the_refused_reschedule_sms_links_to_the_site_location_within_two_segments(): void
    {
        $site = $this->quoteRequest('Villa Riviera', 'Cocody', ['electricien']);
        $this->locate($site['id'], self::SITE_POINT);
        $proposal = $this->asContractor()->propose($this->line($site, 'electricien')->id)->json('data.id');
        $agreed = QuoteBid::query()->findOrFail($proposal)->visit_date->format('d/m/Y');
        $this->artisan('ochantier:simulate-quote-promoter', ['proposal' => $proposal, 'action' => 'commander'])->assertSuccessful();

        $this->asContractor()->postJson("/api/v1/contractor/quote-proposals/{$proposal}/visit/reschedule", ['reason' => 'Empêchement', 'date' => now()->addDays(9)->toDateString(), 'slot' => '08:00 – 10:00'])->assertOk();
        $this->sms->sent = [];
        $this->artisan('ochantier:simulate-quote-promoter', ['proposal' => $proposal, 'action' => 'refuser-report'])->assertSuccessful();

        $sms = collect($this->sms->sent)->where('phone', '+2250712345678')->pluck('message')->sole();
        $withoutLink = 'O’CHANTIER : Report refusé. La visite reste prévue le '.$agreed.', 10:00 – 12:00.';
        $this->assertSame($withoutLink.' https://maps.google.com/?q=5.3226517,-4.0197512', $sms);
        $this->assertLessThanOrEqual(2, $this->ucs2Segments($sms));
        $this->assertStringNotContainsString('maps.google.com', Notification::query()->where('recipient_id', $this->user->id)->where('event_code', 'visit.reschedule_refused')->sole()->body);
    }
}
