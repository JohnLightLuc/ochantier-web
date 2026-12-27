<?php

namespace App\Support\Promoter;

use App\Enums\QuoteBidStatus;
use App\Enums\QuoteRequestStatus;
use App\Enums\QuoteRequestTradeStatus;
use App\Enums\QuoteVersionStatus;
use App\Enums\QuoteVisitConfirmation;
use App\Enums\QuoteVisitStatus;
use App\Enums\SiteStatus;
use App\Http\Resources\V1\DocumentResource;
use App\Models\Admin;
use App\Models\Contractor;
use App\Models\DocumentType;
use App\Models\PaymentTransaction;
use App\Models\QuoteBid;
use App\Models\QuoteRequest;
use App\Models\QuoteRequestTrade;
use App\Models\QuoteVersion;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\Contractor\ContractorNotifier;
use App\Support\Documents\BrandedPdf;
use App\Support\Documents\DocumentStore;
use App\Support\Media\MediaStore;
use App\Support\Payments\PaymentHolds;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Demande de devis d’une offre contractuelle (« Avez-vous un devis ? » → Non).
 *
 * « Rechercher un technicien » crée la demande (un corps de métier par ligne), passe le chantier au statut « devis »
 * et prévient les entrepreneurs du métier et de la ville. Chacun peut envoyer une proposition (frais de visite ou
 * d’étude, plus les frais de service O’CHANTIER, date et créneau de visite) jusqu’à la date limite : le promoteur
 * voit les BEST_BIDS meilleures par métier (note décroissante, puis prix croissant), en choisit une par métier ou
 * refuse le métier, et paie la « Commande des devis » en une fois. Le refus d’un métier est définitif pour la demande.
 *
 * Chaque proposition commandée devient une mission de visite ; l’entrepreneur peut proposer un report, que le
 * promoteur accepte ou refuse. Après la visite, il rédige le devis : chaque version envoyée est ajoutée aux
 * documents du chantier (PDF) et le promoteur en accuse réception. Quand chaque métier commandé a reçu son devis, le chantier
 * revient au brouillon avec « Oui » répondu à « Avez-vous un devis ? » : il reste à définir l’offre financière.
 */
class QuoteRequests
{
    /**
     * Offres affichées par corps de métier, par défaut (réglage pro.compared_offers).
     */
    public const BEST_BIDS = 3;

    /**
     * Offres de professionnels montrées au promoteur, par métier d’une demande de devis ou par offre contractuelle.
     */
    public static function comparedOffers(): int
    {
        return max(1, (int) (Setting::query()->whereKey('pro.compared_offers')->value('value') ?? self::BEST_BIDS));
    }

    /**
     * Durée de validité d’un devis réalisé par défaut (jours).
     */
    public const VALIDITY_DAYS = 30;

    /**
     * Créneaux de visite proposés.
     */
    public const SLOTS = ['08:00 – 10:00', '10:00 – 12:00', '12:00 – 14:00', '14:00 – 16:00', '16:00 – 18:00'];

    /**
     * Durées de visite proposées.
     */
    public const DURATIONS = ['1 h', '2 h', '3 h', 'Demi-journée', 'Journée'];

    /**
     * Frais de service O’CHANTIER par défaut (%), si le paramètre quotes.service_fee_percent manque.
     */
    public const DEFAULT_SERVICE_FEE = 10;

    /**
     * Taux de TVA proposé (%) pour la première version d’un devis.
     */
    public const DEFAULT_VAT_RATE = 18;

    /**
     * Raison affichée à l’entrepreneur qui a retiré sa proposition : le retrait est définitif pour cette demande.
     */
    public const WITHDRAWN_REASON = 'Vous avez retiré votre proposition : vous ne pouvez plus répondre à cette demande.';

    /**
     * Raison affichée à l’entrepreneur quand le promoteur a publié son offre : le devis ne peut plus changer.
     */
    public const QUOTE_LOCKED_REASON = 'Le promoteur a publié son offre à partir de vos devis : vous ne pouvez plus envoyer de version corrigée.';

    public function __construct(private OfferDraft $drafts, private DocumentStore $documents, private MediaStore $media) {}

    /**
     * « Rechercher un technicien » : crée la demande à partir du brouillon, lance la recherche et prévient les
     * entrepreneurs concernés.
     */
    public function submit(Site $site, User $author): QuoteRequest
    {
        if ($site->status !== SiteStatus::Brouillon) {
            throw ValidationException::withMessages(['site' => 'Ce chantier n’est plus un brouillon.']);
        }

        if ($errors = $this->drafts->publicationErrors($site)) {
            throw ValidationException::withMessages(['publication' => array_column($errors, 'label')]);
        }

        $request = DB::transaction(function () use ($site, $author): QuoteRequest {
            $request = $site->quoteRequests()->create([
                'reference' => sprintf('DV-%s-%04d', now()->format('Y'), DB::scalar("SELECT nextval('quote_request_reference_seq')")),
                'status' => QuoteRequestStatus::Recherche,
                'notes' => $site->offer_draft['contract']['quote_request']['notes'] ?? null,
                'requested_by_user_id' => $author->getKey(),
                'submitted_at' => now(),
                'response_deadline' => now()->addHours((int) (Setting::query()->whereKey('quotes.response_hours')->value('value') ?? 72)),
            ]);

            foreach ($this->drafts->quoteTrades($site) as $trade) {
                $request->trades()->create(['trade_id' => $trade->getKey(), 'status' => QuoteRequestTradeStatus::Recherche]);
            }

            $this->moveSite($site, SiteStatus::Devis, $author);

            return $request;
        });

        app(ContractorNotifier::class)->newQuoteRequest($request);

        return $request;
    }

    /**
     * Annule une demande encore en recherche (aucun paiement) : le chantier revient au brouillon et les
     * propositions ne sont pas retenues. Auteur : le promoteur, ou un administrateur (avec son motif).
     */
    public function cancel(Site $site, Model $author, ?string $reason = null): void
    {
        $request = $this->current($site) ?? throw $this->notCancellable();

        $bids = DB::transaction(function () use ($site, $request, $author): Collection {
            // L’annulation prend la même retenue que le paiement de la commande : l’un exclut l’autre, même
            // simultanés. Sans cela, un paiement en attente serait encaissé pour une demande annulée.
            $holds = app(PaymentHolds::class);
            $holder = $holds->holder($request->getMorphClass(), (string) $request->getKey(), 'annulation');

            try {
                $holds->acquire([['quote_request', (string) $request->getKey()]], $holder);
            } catch (HttpResponseException) {
                throw ValidationException::withMessages(['quote_request' => 'La commande des devis est en cours de paiement : attendez quelques minutes avant d’annuler la demande.']);
            }

            $locked = QuoteRequest::query()->lockForUpdate()->findOrFail($request->getKey());

            if ($locked->status !== QuoteRequestStatus::Recherche) {
                throw $this->notCancellable();
            }

            $bids = QuoteBid::query()->with('contractor.user')->whereHas('quoteRequestTrade', fn ($query) => $query->where('quote_request_id', $locked->getKey()))
                ->where('status', QuoteBidStatus::Proposee->value)->get();

            $locked->update(['status' => QuoteRequestStatus::Annule, 'cancelled_at' => now()]);
            QuoteBid::query()->whereKey($bids->modelKeys())->update(['status' => QuoteBidStatus::NonRetenue->value]);
            $this->moveSite($site, SiteStatus::Brouillon, $author);
            $holds->release($holder);

            return $bids;
        });

        foreach ($bids as $bid) {
            app(ContractorNotifier::class)->proposalEvent($bid, 'proposal.not_retained', 'Demande de devis annulée', $site->label.($reason ? ' : demande annulée par O’CHANTIER. '.$reason : ' : le promoteur a annulé sa demande de devis.'));
        }
    }

    private function notCancellable(): ValidationException
    {
        return ValidationException::withMessages(['quote_request' => 'Seule une demande de devis en recherche peut être annulée.']);
    }

    /**
     * Dernière demande non annulée du chantier.
     */
    public function current(Site $site): ?QuoteRequest
    {
        return $site->relationLoaded('openQuoteRequests') ? $site->openQuoteRequests->first() : $site->openQuoteRequests()->first();
    }

    /**
     * Le chantier a une commande de devis payée : il ne peut plus être supprimé.
     */
    public function hasOrder(Site $site): bool
    {
        $ordered = [QuoteRequestStatus::Commande, QuoteRequestStatus::Recu];

        return $site->relationLoaded('openQuoteRequests')
            ? $site->openQuoteRequests->contains(fn (QuoteRequest $request) => in_array($request->status, $ordered, true))
            : $site->quoteRequests()->whereIn('status', array_map(fn (QuoteRequestStatus $status) => $status->value, $ordered))->exists();
    }

    /**
     * Frais de service O’CHANTIER appliqués aux nouvelles propositions (%).
     */
    public function serviceFeePercent(): float
    {
        return (float) (Setting::query()->whereKey('quotes.service_fee_percent')->value('value') ?? self::DEFAULT_SERVICE_FEE);
    }

    /**
     * Prix d’une proposition : frais de l’entrepreneur, frais de service et total payé par le promoteur.
     *
     * @return array{fee: int, service_fee_percent: float, service_fee: int, total: int}
     */
    public function prices(int $fee, ?float $percent = null): array
    {
        $percent ??= $this->serviceFeePercent();
        $service = (int) round($fee * $percent / 100);

        return ['fee' => $fee, 'service_fee_percent' => $percent, 'service_fee' => $service, 'total' => $fee + $service];
    }

    /**
     * Proposition d’un entrepreneur pour un corps de métier encore en recherche (une par entrepreneur). La distance
     * est calculée entre l’entrepreneur et le chantier ; les frais de service sont figés à l’envoi.
     */
    public function addBid(QuoteRequestTrade $line, Contractor $contractor, int $fee, CarbonImmutable $visitDate, string $slot, ?string $duration = null, ?string $comment = null): QuoteBid
    {
        if ($line->status !== QuoteRequestTradeStatus::Recherche || $line->quoteRequest->status !== QuoteRequestStatus::Recherche) {
            throw ValidationException::withMessages(['quote_request' => 'Ce corps de métier n’attend plus de proposition.']);
        }

        if ($line->quoteRequest->response_deadline?->isPast()) {
            throw ValidationException::withMessages(['quote_request' => 'Le délai de réponse est expiré.']);
        }

        $existing = $line->bids()->where('contractor_id', $contractor->getKey())->first();

        if ($existing) {
            throw ValidationException::withMessages(['quote_request' => $existing->status === QuoteBidStatus::Retiree
                ? self::WITHDRAWN_REASON
                : 'Vous avez déjà envoyé une proposition pour cette demande.']);
        }

        $distance = DB::scalar('SELECT ST_Distance(c.location, s.location) / 1000 FROM contractors c, sites s WHERE c.id = ? AND s.id = ?', [$contractor->getKey(), $line->quoteRequest->site_id]);
        $prices = $this->prices($fee);

        $bid = DB::transaction(function () use ($line, $contractor, $prices, $visitDate, $slot, $duration, $comment, $distance): QuoteBid {
            // La commande verrouille la demande (voir order()) : une offre envoyée au même moment passe avant elle, ou
            // est refusée, mais n’arrive jamais sur un métier déjà commandé ou refusé.
            if (QuoteRequest::query()->sharedLock()->findOrFail($line->quote_request_id)->status !== QuoteRequestStatus::Recherche) {
                throw ValidationException::withMessages(['quote_request' => 'Ce corps de métier n’attend plus de proposition.']);
            }

            return $line->bids()->create([
                'contractor_id' => $contractor->getKey(),
                'amount' => $prices['total'],
                'fee_amount' => $prices['fee'],
                'service_fee_percent' => $prices['service_fee_percent'],
                'service_fee_amount' => $prices['service_fee'],
                'visit_date' => $visitDate->toDateString(),
                'visit_slot' => $slot,
                'visit_duration' => $duration,
                'comment' => $comment,
                'distance_km' => $distance !== null ? round((float) $distance, 1) : null,
                'status' => QuoteBidStatus::Proposee,
            ]);
        });

        DB::afterCommit(fn () => $this->notifyOffersReceived($line->quoteRequest));

        return $bid;
    }

    /**
     * « Offres de devis reçues » : prévient le promoteur, une seule fois par demande, dès que chaque corps de métier
     * a au moins une offre. Il peut commander avant, en refusant les métiers encore sans offre (voir action()).
     */
    private function notifyOffersReceived(QuoteRequest $request): void
    {
        if ($request->status !== QuoteRequestStatus::Recherche || ! $this->everyTradeHasOffer($request)) {
            return;
        }

        $site = $request->site;
        $trades = $request->trades()->count();

        app(PromoterNotifier::class)->notify($site->promoterProfile, 'quote.offers_received', 'Offres de devis reçues',
            $site->label.' : '.($trades > 1 ? 'chaque corps de métier a reçu au moins une offre' : 'une offre de devis est arrivée').'. Choisissez une offre par métier pour commander les devis.',
            $site, ['type' => 'quote_request', 'id' => $site->id], $request, 'quote.offers_received:'.$request->id);
    }

    /**
     * Meilleures propositions d’un corps de métier : note de l’entrepreneur décroissante, puis prix croissant.
     *
     * @return Collection<int, QuoteBid>
     */
    public function bestBids(QuoteRequestTrade $line): Collection
    {
        return $line->bids()
            ->with(['contractor.logoMedia', 'worker.photoMedia', 'worker.workerTrades'])
            ->where('quote_bids.status', QuoteBidStatus::Proposee->value)
            ->leftJoin('contractors', 'contractors.id', '=', 'quote_bids.contractor_id')
            ->leftJoin('workers', 'workers.id', '=', 'quote_bids.worker_id')
            ->orderByRaw('coalesce(contractors.rating_avg, workers.rating_avg) DESC NULLS LAST')
            ->orderBy('quote_bids.amount')
            ->orderBy('quote_bids.created_at')
            ->limit(self::comparedOffers())
            ->get(['quote_bids.*']);
    }

    /**
     * Ce que règle la « Commande des devis » : chaque corps de métier est choisi (une offre parmi les meilleures) ou
     * refusé, et au moins un est choisi. Seules les offres choisies sont payées.
     *
     * Le classement ne compte qu’avant de payer. Une fois le paiement demandé ($requested), l’offre choisie est honorée
     * tant qu’elle est en attente, même si de meilleures offres sont arrivées depuis : l’argent a pu être encaissé.
     *
     * @param  list<string>  $bidIds
     * @param  list<string>  $refusedTradeIds  Lignes de la demande (quote_request_trades) auxquelles le promoteur renonce.
     * @return array{kind: string, label: string, amount: int, site: Site, proposal: null, schedules: Collection<int, never>, lines: list<array{label: string, amount: int}>, done_text: string, quote_request: QuoteRequest, bids: Collection<int, QuoteBid>, refused_trades: Collection<int, QuoteRequestTrade>}
     */
    public function payable(User $user, array $bidIds, array $refusedTradeIds = [], bool $requested = false): array
    {
        /** @var Collection<int, QuoteBid> $bids */
        $bids = QuoteBid::query()->with(['quoteRequestTrade.quoteRequest.site', 'quoteRequestTrade.trade'])->whereKey($bidIds)->get();
        $request = $bids->first()?->quoteRequestTrade->quoteRequest;

        if (! $request || $bids->count() !== count(array_unique($bidIds)) || $bids->pluck('quoteRequestTrade.quote_request_id')->unique()->count() > 1
            || ! app(PromoterAccess::class)->scopeSites(Site::query(), $user)->whereKey($request->site_id)->exists()) {
            throw ValidationException::withMessages(['quote_bid_ids' => 'Offres de devis introuvables.']);
        }

        if ($request->status !== QuoteRequestStatus::Recherche) {
            throw ValidationException::withMessages(['quote_bid_ids' => 'Ces devis sont déjà commandés.']);
        }

        $lines = $request->trades()->with('trade')->get();
        $refused = $lines->whereIn('id', array_map(strtolower(...), $refusedTradeIds))->values();

        if ($refused->count() !== count($refusedTradeIds)) {
            throw ValidationException::withMessages(['refused_trade_ids' => 'Un corps de métier refusé ne fait pas partie de cette demande.']);
        }

        foreach ($lines as $line) {
            $chosen = $bids->where('quote_request_trade_id', $line->getKey());

            if ($refused->contains('id', $line->getKey())) {
                if ($chosen->isNotEmpty()) {
                    throw ValidationException::withMessages(['refused_trade_ids' => '« '.$line->trade->label.' » ne peut pas être à la fois choisi et refusé.']);
                }

                continue;
            }

            if ($chosen->count() !== 1) {
                throw ValidationException::withMessages(['quote_bid_ids' => $chosen->isEmpty() && $refused->isNotEmpty()
                    ? 'Choisissez une offre ou refusez « '.$line->trade->label.' ».'
                    : 'Choisissez une offre pour « '.$line->trade->label.' ».']);
            }

            $bid = $chosen->first();
            $available = $requested ? $bid->status === QuoteBidStatus::Proposee : $this->bestBids($line)->contains('id', $bid->getKey());

            if (! $available) {
                throw ValidationException::withMessages(['quote_bid_ids' => 'Cette offre n’est plus proposée pour « '.$line->trade->label.' ».']);
            }
        }

        $site = $request->site;
        $count = $bids->count();

        return [
            'kind' => 'commande_devis',
            'label' => 'Commande des devis · '.$count.' métier'.($count > 1 ? 's' : ''),
            'amount' => (int) $bids->sum('amount'),
            'site' => $site,
            'proposal' => null,
            'schedules' => collect(),
            'lines' => $bids->sortBy(fn (QuoteBid $bid) => $bid->quoteRequestTrade->trade->sort_order)
                ->map(fn (QuoteBid $bid) => ['label' => 'Devis '.mb_strtolower($bid->quoteRequestTrade->trade->label), 'amount' => $bid->amount])
                ->values()->all(),
            'done_text' => 'Vos devis sont commandés. Chaque devis sera ajouté au chantier dès sa réalisation.',
            'quote_request' => $request,
            'bids' => $bids,
            'refused_trades' => $refused,
        ];
    }

    /**
     * Paiement réussi : les offres choisies sont commandées (mission de visite planifiée), les autres ne sont pas
     * retenues. Les métiers refusés sont clos avec leurs offres. Les entrepreneurs en sont prévenus.
     *
     * @param  Collection<int, QuoteBid>  $bids
     * @param  Collection<int, QuoteRequestTrade>  $refusedTrades
     */
    public function order(QuoteRequest $request, Collection $bids, Collection $refusedTrades, PaymentTransaction $transaction, User $author): void
    {
        $request = QuoteRequest::query()->lockForUpdate()->findOrFail($request->getKey());

        if ($request->status !== QuoteRequestStatus::Recherche) {
            throw ValidationException::withMessages(['quote_bid_ids' => 'Ces devis sont déjà commandés.']);
        }

        $notRetained = collect();
        $renounced = collect();

        foreach ($request->trades as $line) {
            if ($refusedTrades->contains('id', $line->getKey())) {
                $pending = $line->bids()->where('status', QuoteBidStatus::Proposee->value);
                $renounced = $renounced->concat($pending->get());
                $pending->update(['status' => QuoteBidStatus::NonRetenue->value]);
                $line->update(['status' => QuoteRequestTradeStatus::Refuse]);

                continue;
            }

            $chosen = $bids->firstWhere('quote_request_trade_id', $line->getKey());
            $others = $line->bids()->whereKeyNot($chosen->getKey())->where('status', QuoteBidStatus::Proposee->value);
            $notRetained = $notRetained->concat($others->get());
            $others->update(['status' => QuoteBidStatus::NonRetenue->value]);
            $chosen->update(['status' => QuoteBidStatus::Choisie, 'visit_status' => $chosen->contractor_id ? QuoteVisitStatus::Planifiee : null]);
            $line->update(['status' => QuoteRequestTradeStatus::Commande, 'selected_bid_id' => $chosen->getKey()]);
        }

        $request->update([
            'status' => QuoteRequestStatus::Commande,
            'total_amount' => (int) $bids->sum('amount'),
            'payment_transaction_id' => $transaction->getKey(),
            'ordered_at' => now(),
        ]);

        DB::afterCommit(function () use ($bids, $notRetained, $renounced, $request): void {
            $notifier = app(ContractorNotifier::class);
            $title = $request->site->label;

            foreach ($bids as $bid) {
                $notifier->proposalEvent($bid, 'proposal.ordered', 'Proposition acceptée · mission confirmée', $title.' : visite le '.$bid->visit_date->format('d/m/Y').($bid->visit_slot ? ', créneau '.$bid->visit_slot : '').'.');
            }

            foreach ($notRetained as $bid) {
                $notifier->proposalEvent($bid, 'proposal.not_retained', 'Proposition non retenue', $title.' : le promoteur a retenu une autre proposition.');
            }

            foreach ($renounced as $bid) {
                $notifier->proposalEvent($bid, 'proposal.not_retained', 'Proposition non retenue', $title.' : le promoteur a renoncé au devis « '.$bid->quoteRequestTrade->trade->label.' ».');
            }
        });
    }

    /**
     * Retrait d’une proposition encore en attente de la décision du promoteur.
     */
    public function withdraw(QuoteBid $bid): QuoteBid
    {
        if ($bid->status !== QuoteBidStatus::Proposee || $bid->quoteRequestTrade->quoteRequest->status !== QuoteRequestStatus::Recherche) {
            throw ValidationException::withMessages(['proposal' => 'Seule une proposition en attente peut être retirée.']);
        }

        if ($this->isBeingOrdered($bid)) {
            throw ValidationException::withMessages(['proposal' => 'Le promoteur est en train de commander les devis : vous ne pouvez pas retirer votre proposition pour le moment.']);
        }

        $bid->update(['status' => QuoteBidStatus::Retiree, 'withdrawn_at' => now()]);
        $this->notifyOfferWithdrawn($bid);

        return $bid;
    }

    /**
     * Le promoteur paie en ce moment la commande de la demande : l’offre ne doit plus bouger, sinon le paiement
     * serait encaissé sans pouvoir être appliqué.
     */
    public function isBeingOrdered(QuoteBid $bid): bool
    {
        return app(PaymentHolds::class)->isHeld('quote_request', $bid->quoteRequestTrade->quote_request_id);
    }

    /**
     * « Offre de devis retirée » : prévient le promoteur qu’une offre ne peut plus être choisie, et qu’il n’en reste
     * aucune pour ce corps de métier s’il s’agissait de la dernière.
     */
    private function notifyOfferWithdrawn(QuoteBid $bid): void
    {
        $line = $bid->quoteRequestTrade;
        $site = $line->quoteRequest->site;
        $remaining = $line->bids()->where('status', QuoteBidStatus::Proposee->value)->count();

        app(PromoterNotifier::class)->notify($site->promoterProfile, 'quote.offer_withdrawn', 'Offre de devis retirée · '.$site->label,
            ($bid->contractor?->name ?? 'Le professionnel').' a retiré son offre « '.$line->trade->label.' ». '
            .($remaining > 0 ? $remaining.' offre'.($remaining > 1 ? 's restent' : ' reste').' à choisir pour ce métier.' : 'Pour l’instant, ce corps de métier n’a plus d’offre.'),
            $site, ['type' => 'quote_request', 'id' => $site->id], $bid, 'quote.offer_withdrawn:'.$bid->id);
    }

    /**
     * « Marquer la visite réalisée » : le devis peut ensuite être rédigé.
     */
    public function markVisited(QuoteBid $bid): QuoteBid
    {
        $this->ensureMission($bid);

        if ($bid->visit_status !== QuoteVisitStatus::Planifiee) {
            throw ValidationException::withMessages(['visit' => $bid->visit_status === QuoteVisitStatus::Realisee ? 'La visite est déjà réalisée.' : 'Un report est en attente de la décision du promoteur.']);
        }

        $bid->update(['visit_status' => QuoteVisitStatus::Realisee, 'visited_at' => now(), 'visit_confirmation' => null, 'visit_confirmed_at' => null]);

        $line = $bid->quoteRequestTrade;
        $site = $line->quoteRequest->site;
        app(PromoterNotifier::class)->notify($site->promoterProfile, 'quote.visit_done', 'Visite réalisée à confirmer',
            ($bid->contractor?->name ?? 'Le professionnel').' indique avoir fait la visite « '.$line->trade->label.' » de '.$site->label.'. Confirmez-la ou signalez qu’elle n’a pas eu lieu avant le '.$this->confirmationDeadline($bid)->format('d/m/Y').' ; sans réponse, elle sera confirmée.',
            $site, ['type' => 'quote_request', 'id' => $site->id], $bid, 'quote.visit_done:'.$bid->id.':'.$bid->visited_at->timestamp);

        return $bid;
    }

    /**
     * Jours laissés au promoteur pour confirmer une visite déclarée faite (réglage quotes.visit_confirmation_days).
     */
    public function confirmationDays(): int
    {
        return max(1, (int) (Setting::query()->whereKey('quotes.visit_confirmation_days')->value('value') ?? 3));
    }

    public function confirmationDeadline(QuoteBid $bid): CarbonImmutable
    {
        return CarbonImmutable::parse($bid->visited_at)->addDays($this->confirmationDays());
    }

    /**
     * Le promoteur confirme la visite déclarée faite (les frais de visite sont dus au professionnel), ou la conteste
     * avec un motif (les frais restent bloqués et le Back Office tranche).
     */
    public function confirmVisit(QuoteBid $bid, bool $confirmed, ?string $reason): QuoteBid
    {
        $this->ensureMission($bid);

        if ($bid->visit_status !== QuoteVisitStatus::Realisee) {
            throw ValidationException::withMessages(['visit' => 'Le professionnel n’a pas encore déclaré la visite faite.']);
        }

        if ($bid->visit_confirmation !== null) {
            throw ValidationException::withMessages(['visit' => $bid->visit_confirmation === QuoteVisitConfirmation::Contestee
                ? 'Vous avez signalé cette visite : le Back Office examine votre signalement.'
                : 'Cette visite est déjà confirmée.']);
        }

        $bid->update($confirmed
            ? ['visit_confirmation' => QuoteVisitConfirmation::Confirmee, 'visit_confirmed_at' => now()]
            : ['visit_confirmation' => QuoteVisitConfirmation::Contestee, 'visit_contest_reason' => $reason, 'visit_contested_at' => now()]);

        $site = $bid->quoteRequestTrade->quoteRequest->site;
        app(ContractorNotifier::class)->proposalEvent($bid, $confirmed ? 'visit.confirmed' : 'visit.contested',
            $confirmed ? 'Visite confirmée' : 'Visite contestée par le promoteur',
            $confirmed
                ? $site->label.' : le promoteur a confirmé votre visite. Vos frais de visite vous seront versés.'
                : $site->label.' : le promoteur indique que la visite n’a pas eu lieu ('.rtrim((string) $reason, '. ').'). Vos frais de visite sont suspendus le temps que O’CHANTIER examine la situation.');

        return $bid->refresh();
    }

    /**
     * Visites déclarées faites sans réponse du promoteur dans le délai : confirmées d’office. Renvoie leur nombre.
     */
    public function confirmOverdueVisits(): int
    {
        $count = 0;

        QuoteBid::query()
            ->where('visit_status', QuoteVisitStatus::Realisee->value)
            ->whereNull('visit_confirmation')
            ->where('visited_at', '<=', now()->subDays($this->confirmationDays()))
            ->with('quoteRequestTrade.quoteRequest.site')
            ->each(function (QuoteBid $bid) use (&$count): void {
                $bid->update(['visit_confirmation' => QuoteVisitConfirmation::Automatique, 'visit_confirmed_at' => now()]);
                app(ContractorNotifier::class)->proposalEvent($bid, 'visit.confirmed', 'Visite confirmée',
                    $bid->quoteRequestTrade->quoteRequest->site->label.' : sans signalement du promoteur, votre visite est confirmée. Vos frais de visite vous seront versés.');
                $count++;
            });

        return $count;
    }

    /**
     * Décision du Back Office sur une visite contestée : confirmée (les frais sont dus), ou annulée (la visite est à
     * refaire et le professionnel devra de nouveau la déclarer). Le promoteur et le professionnel sont prévenus.
     */
    public function decideContestedVisit(QuoteBid $bid, bool $confirmed, string $reason, Admin $admin): QuoteBid
    {
        if ($bid->visit_confirmation !== QuoteVisitConfirmation::Contestee) {
            throw ValidationException::withMessages(['visit' => 'Cette visite n’est pas contestée.']);
        }

        $bid->update($confirmed
            ? ['visit_confirmation' => QuoteVisitConfirmation::Confirmee, 'visit_confirmed_at' => now(), 'visit_decided_by_admin_id' => $admin->getKey()]
            : ['visit_status' => QuoteVisitStatus::Planifiee, 'visited_at' => null, 'visit_confirmation' => null, 'visit_confirmed_at' => null, 'visit_decided_by_admin_id' => $admin->getKey()]);

        $line = $bid->quoteRequestTrade;
        $site = $line->quoteRequest->site;
        $detail = rtrim($reason, '. ').'.';
        app(ContractorNotifier::class)->proposalEvent($bid, 'visit.contest_decided',
            $confirmed ? 'Visite confirmée par O’CHANTIER' : 'Visite à refaire',
            $confirmed
                ? $site->label.' : après examen, votre visite est confirmée. Vos frais de visite vous seront versés. '.$detail
                : $site->label.' : après examen, la visite est considérée comme non réalisée. Convenez d’une visite avec le promoteur puis déclarez-la de nouveau. '.$detail);
        app(PromoterNotifier::class)->notify($site->promoterProfile, 'quote.visit_decided',
            $confirmed ? 'Visite confirmée par O’CHANTIER' : 'Visite à refaire',
            ($confirmed
                ? 'Après examen de votre signalement, la visite « '.$line->trade->label.' » de '.$site->label.' est confirmée. '
                : 'Après examen de votre signalement, la visite « '.$line->trade->label.' » de '.$site->label.' doit être refaite par le professionnel. ').$detail,
            $site, ['type' => 'quote_request', 'id' => $site->id], $bid);

        return $bid->refresh();
    }

    /**
     * « Signaler un empêchement » : nouvelle date et créneau proposés au promoteur, avec le motif.
     */
    public function requestReschedule(QuoteBid $bid, CarbonImmutable $date, string $slot, string $reason): QuoteBid
    {
        $this->ensureMission($bid);

        if ($bid->visit_status !== QuoteVisitStatus::Planifiee) {
            throw ValidationException::withMessages(['visit' => $bid->visit_status === QuoteVisitStatus::Realisee ? 'La visite est déjà réalisée.' : 'Un report est déjà en attente de la décision du promoteur.']);
        }

        $bid->update([
            'visit_status' => QuoteVisitStatus::ReportPropose,
            'reschedule_date' => $date->toDateString(),
            'reschedule_slot' => $slot,
            'reschedule_reason' => $reason,
            'reschedule_requested_at' => now(),
        ]);

        $site = $bid->quoteRequestTrade->quoteRequest->site;
        app(PromoterNotifier::class)->notify($site->promoterProfile, 'quote.reschedule_requested', 'Report de visite proposé',
            $bid->quoteRequestTrade->trade->label.' : '.$reason.' Nouvelle date proposée : '.$date->format('d/m/Y').', '.$slot.'.',
            $site, ['type' => 'quote_request', 'id' => $site->id], $bid);

        return $bid;
    }

    /**
     * Décision du promoteur sur le report proposé : accepté, la visite prend la nouvelle date ; refusé, elle garde la
     * date convenue. Le SMS au professionnel porte le lien de localisation du chantier : de longueur fixe (date et
     * créneau), il reste sur le même nombre de segments.
     */
    public function decideReschedule(QuoteBid $bid, bool $accepted): QuoteBid
    {
        if ($bid->visit_status !== QuoteVisitStatus::ReportPropose) {
            throw ValidationException::withMessages(['visit' => 'Aucun report de visite n’est en attente.']);
        }

        $date = $bid->reschedule_date;
        $bid->update([
            ...($accepted ? ['visit_date' => $bid->reschedule_date, 'visit_slot' => $bid->reschedule_slot] : []),
            'visit_status' => QuoteVisitStatus::Planifiee,
            'reschedule_date' => null,
            'reschedule_slot' => null,
            'reschedule_reason' => null,
            'reschedule_requested_at' => null,
        ]);

        app(ContractorNotifier::class)->proposalEvent($bid, $accepted ? 'visit.reschedule_accepted' : 'visit.reschedule_refused',
            $accepted ? 'Report validé' : 'Report refusé',
            $accepted ? 'Nouvelle date de visite : '.$date->format('d/m/Y').', '.$bid->visit_slot.'.' : 'La visite reste prévue le '.$bid->visit_date->format('d/m/Y').', '.$bid->visit_slot.'.',
            ContractorNotifier::mapLink($bid->quoteRequestTrade->quoteRequest->site->location));

        return $bid->refresh();
    }

    /**
     * Brouillon de devis : première version, ou version corrigée reprenant la dernière envoyée.
     */
    public function draftVersion(QuoteBid $bid): QuoteVersion
    {
        $this->ensureMission($bid);

        if ($bid->visit_status !== QuoteVisitStatus::Realisee) {
            throw ValidationException::withMessages(['quote' => 'Marquez d’abord la visite réalisée.']);
        }

        if (! $this->isRevisable($bid)) {
            throw ValidationException::withMessages(['quote' => self::QUOTE_LOCKED_REASON]);
        }

        $line = $bid->quoteRequestTrade;
        $last = $line->versions()->orderByDesc('version')->first();

        if ($last?->status === QuoteVersionStatus::Brouillon) {
            throw ValidationException::withMessages(['quote' => 'Un brouillon de devis est déjà en cours (v'.$last->version.').']);
        }

        return $line->versions()->create([
            'quote_bid_id' => $bid->getKey(),
            'number' => $last?->number ?? sprintf('DE-%s-%05d', now()->format('Y'), DB::scalar("SELECT nextval('site_quote_number_seq')")),
            'version' => ($last?->version ?? 0) + 1,
            'status' => QuoteVersionStatus::Brouillon,
            'items' => $last?->items ?? [],
            'vat_applied' => $last?->vat_applied ?? false,
            'vat_rate' => $last?->vat_rate ?? self::DEFAULT_VAT_RATE,
            'total_ht' => $last?->total_ht ?? 0,
            'vat_amount' => $last?->vat_amount ?? 0,
            'total_ttc' => $last?->total_ttc ?? 0,
            'works_duration' => $last?->works_duration,
            'conditions' => $last?->conditions ?? 'Acompte à la commande, solde à la réception des travaux.',
            'validity_days' => $last?->validity_days ?? self::VALIDITY_DAYS,
            'observations' => $last?->observations,
        ]);
    }

    /**
     * Enregistre les champs envoyés du brouillon et recalcule les totaux.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateVersion(QuoteVersion $version, array $data): QuoteVersion
    {
        if ($version->status !== QuoteVersionStatus::Brouillon) {
            throw ValidationException::withMessages(['quote' => 'Cette version est envoyée : créez une version corrigée.']);
        }

        if (array_key_exists('items', $data)) {
            $data['items'] = array_map(fn (array $item) => [
                'designation' => trim((string) $item['designation']),
                'unit' => $item['unit'] ?? 'u',
                'quantity' => (float) $item['quantity'],
                'unit_price' => (int) $item['unit_price'],
                'total' => (int) round((float) $item['quantity'] * (int) $item['unit_price']),
            ], array_values($data['items']));
        }

        $version->fill($data);
        $version->fill($this->totals($version->items ?? [], (bool) $version->vat_applied, (float) $version->vat_rate));
        $version->save();

        return $version;
    }

    /**
     * Envoie la version signée : PDF ajouté aux documents du chantier, devis du corps de métier mis à jour, promoteur
     * prévenu. Le premier devis de chaque métier fait avancer la demande ; les métiers refusés n’en attendent pas.
     */
    public function sendVersion(QuoteVersion $version, Model $author): QuoteVersion
    {
        if ($version->status !== QuoteVersionStatus::Brouillon) {
            throw ValidationException::withMessages(['quote' => 'Cette version est déjà envoyée.']);
        }

        if (! $this->isRevisable($version->quoteBid)) {
            throw ValidationException::withMessages(['quote' => self::QUOTE_LOCKED_REASON]);
        }

        $errors = [];

        if (($version->items ?? []) === []) {
            $errors['items'] = 'Ajoutez au moins une ligne de travaux.';
        }

        foreach ($version->items ?? [] as $index => $item) {
            if (blank($item['designation']) || $item['quantity'] <= 0 || $item['unit_price'] <= 0) {
                $errors['items.'.$index] = 'Ligne '.($index + 1).' : désignation, quantité et prix unitaire obligatoires.';
            }
        }

        if (blank($version->works_duration)) {
            $errors['works_duration'] = 'Indiquez la durée des travaux.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($version, $author): QuoteVersion {
            $line = $version->quoteRequestTrade;
            $bid = $version->quoteBid;
            $request = $line->quoteRequest;
            $site = $request->site;

            $version->forceFill(['status' => QuoteVersionStatus::Envoye, 'signed_at' => now(), 'sent_at' => now()])->save();
            $document = $this->attachPdf($site, $bid, $line, $version, $author);
            $version->forceFill(['document_id' => $document->getKey()])->save();

            $first = $line->status !== QuoteRequestTradeStatus::Realise;
            $line->forceFill([
                'quote_number' => $version->number,
                'quote_items' => $version->items,
                'quote_total_amount' => $version->total_ttc,
                'visited_on' => ($bid->visited_at ?? $bid->visit_date)->toDateString(),
                'issued_on' => today()->toDateString(),
                'valid_until' => today()->addDays($version->validity_days)->toDateString(),
                'quote_document_id' => $document->getKey(),
                'status' => QuoteRequestTradeStatus::Realise,
                'completed_at' => $line->completed_at ?? now(),
            ])->save();

            if ($first && ! $request->trades()->whereNotIn('status', [QuoteRequestTradeStatus::Realise->value, QuoteRequestTradeStatus::Refuse->value])->exists()) {
                $request->update(['status' => QuoteRequestStatus::Recu, 'received_at' => now()]);
                $draft = $site->offer_draft ?? [];
                $draft['type'] = OfferDraft::CONTRACT;
                $draft['contract'] = [...($draft['contract'] ?? []), 'has_quote' => true];
                $site->forceFill(['offer_draft' => $draft]);
                $this->moveSite($site, SiteStatus::Brouillon, $author);
                DB::afterCommit(fn () => $this->notifyAllReceived($request, $site));
            }

            DB::afterCommit(fn () => app(PromoterNotifier::class)->notify($site->promoterProfile, 'quote.sent', 'Devis reçu',
                'Devis '.$version->number.' v'.$version->version.' ('.mb_strtolower($line->trade->label).') : '.$this->money($version->total_ttc).'. Il est disponible dans les documents du chantier.',
                $site, ['type' => 'quote_request', 'id' => $site->id], $version));

            return $version->refresh();
        });
    }

    /**
     * Le devis peut encore être rédigé ou corrigé : le chantier est en demande de devis, ou revenu au brouillon pour
     * que le promoteur définisse son offre. Une fois l’offre publiée, elle repose sur les devis reçus, qui ne bougent
     * plus.
     */
    public function isRevisable(QuoteBid $bid): bool
    {
        return in_array($bid->quoteRequestTrade->quoteRequest->site->status, [SiteStatus::Devis, SiteStatus::Brouillon], true);
    }

    /**
     * « Tous vos devis sont arrivés » : le dernier corps de métier vient de recevoir son devis, le promoteur peut
     * définir son offre financière.
     */
    private function notifyAllReceived(QuoteRequest $request, Site $site): void
    {
        $lines = $request->trades()->where('status', QuoteRequestTradeStatus::Realise->value)->get();
        $total = $this->money((int) $lines->sum('quote_total_amount'));
        $count = $lines->count();

        app(PromoterNotifier::class)->notify($site->promoterProfile, 'quote.all_received', 'Tous vos devis sont arrivés · '.$site->label,
            ($count > 1 ? 'Les '.$count.' devis sont disponibles dans les documents du chantier (total : '.$total.').' : 'Le devis est disponible dans les documents du chantier ('.$total.').')
            .' Définissez votre offre financière pour publier le chantier.',
            $site, ['type' => 'site', 'id' => $site->id], $request, 'quote.all_received:'.$request->id);
    }

    /**
     * Accusé de réception du promoteur sur une version envoyée.
     */
    public function acknowledge(QuoteVersion $version): QuoteVersion
    {
        if ($version->status !== QuoteVersionStatus::Envoye) {
            throw ValidationException::withMessages(['quote' => $version->status === QuoteVersionStatus::Recu ? 'La réception de ce devis est déjà confirmée.' : 'Ce devis n’est pas encore envoyé.']);
        }

        $version->update(['status' => QuoteVersionStatus::Recu, 'received_at' => now()]);
        app(ContractorNotifier::class)->proposalEvent($version->quoteBid, 'quote.received', 'Accusé de réception', 'Le promoteur a reçu le devis '.$version->number.' v'.$version->version.'.');

        return $version;
    }

    /**
     * Devis réalisé d’un coup (simulation) : visite marquée réalisée, première version rédigée et envoyée.
     *
     * @param  list<array{designation: string, unit_price: int, quantity: float|int, unit?: string}>  $items
     */
    public function complete(QuoteRequestTrade $line, array $items, CarbonImmutable $visitedOn): QuoteRequestTrade
    {
        if ($line->status !== QuoteRequestTradeStatus::Commande) {
            throw ValidationException::withMessages(['quote_request' => 'Ce devis n’est pas commandé ou est déjà réalisé.']);
        }

        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'Le devis doit comporter au moins une ligne.']);
        }

        $bid = $line->selectedBid;
        $bid->update(['visit_status' => QuoteVisitStatus::Realisee, 'visited_at' => $visitedOn, 'visit_confirmation' => QuoteVisitConfirmation::Confirmee, 'visit_confirmed_at' => now()]);
        $version = $this->updateVersion($this->draftVersion($bid), ['items' => $items, 'works_duration' => '15 jours']);
        $this->sendVersion($version, $bid->contractor ?? $bid->worker);

        return $line->refresh();
    }

    /**
     * Action de la carte du chantier : « Choisir les offres de devis » dès qu’un corps de métier a reçu une offre (les
     * autres peuvent être refusés), « Définir l’offre financière » une fois les devis reçus.
     *
     * @return array{value: string, label: string}|null
     */
    public function action(QuoteRequest $request, ?Site $site = null): ?array
    {
        return match (true) {
            $request->status === QuoteRequestStatus::Recherche && $this->someTradeHasOffer($request) => ['value' => 'choisir_devis', 'label' => 'Choisir les offres de devis'],
            $request->status === QuoteRequestStatus::Recu && ($site ?? $request->site)->status === SiteStatus::Brouillon => ['value' => 'definir_offre', 'label' => 'Définir l’offre financière'],
            default => null,
        };
    }

    /**
     * Au moins un corps de métier de la demande a une offre de devis en attente. Pour une liste de chantiers, les
     * métiers sont chargés d’avance avec has_proposed_bid (voir SiteController::listRelations()).
     */
    private function someTradeHasOffer(QuoteRequest $request): bool
    {
        if ($request->relationLoaded('trades') && $request->trades->every(fn (QuoteRequestTrade $trade) => array_key_exists('has_proposed_bid', $trade->getAttributes()))) {
            return $request->trades->contains(fn (QuoteRequestTrade $trade) => (bool) $trade->has_proposed_bid);
        }

        return $request->trades()->whereHas('bids', fn ($query) => $query->where('status', QuoteBidStatus::Proposee->value))->exists();
    }

    /**
     * Chaque corps de métier de la demande a au moins une offre de devis en attente.
     */
    private function everyTradeHasOffer(QuoteRequest $request): bool
    {
        return $request->trades()->whereDoesntHave('bids', fn ($query) => $query->where('status', QuoteBidStatus::Proposee->value))->doesntExist();
    }

    /**
     * Pourquoi la commande des devis n’est pas encore possible : aucun corps de métier n’a d’offre. Null si la demande
     * n’est plus en recherche ou si au moins un métier a une offre à choisir (les autres peuvent être refusés).
     *
     * @param  Collection<int, array<string, mixed>>  $trades
     */
    private function orderBlockedReason(bool $searching, Collection $trades): ?string
    {
        if (! $searching || $trades->contains(fn (array $line) => $line['orderable'])) {
            return null;
        }

        return 'En attente d’une offre pour '.$trades->map(fn (array $line) => '« '.$line['trade']['label'].' »')->join(', ', ' et ').'.';
    }

    /**
     * « Offres de devis », « Devis commandé », « Devis reçu » du détail chantier.
     *
     * @return array<string, mixed>
     */
    public function summary(QuoteRequest $request): array
    {
        $lines = $request->trades()->with(['trade', 'selectedBid.contractor.logoMedia', 'selectedBid.worker.photoMedia', 'selectedBid.worker.workerTrades', 'quoteDocument.documentType', 'quoteDocument.files', 'versions.document.documentType', 'versions.document.files'])->get()
            ->sortBy(fn (QuoteRequestTrade $line) => $line->trade->sort_order)->values();
        $searching = $request->status === QuoteRequestStatus::Recherche;

        $trades = $lines->map(function (QuoteRequestTrade $line) use ($searching): array {
            $bids = $searching ? $this->bestBids($line) : collect();

            return [
                'id' => $line->id,
                'trade' => $line->trade->only(['id', 'code', 'label']),
                'status' => ['value' => $line->status->value, 'label' => $line->status->label()],
                'offers' => $bids->values()->map(fn (QuoteBid $bid, int $rank) => [...$this->bid($bid, $line), 'is_best' => $rank === 0])->all(),
                'orderable' => $searching && $bids->isNotEmpty(),
                'refusable' => $searching,
                'selected' => $line->selectedBid ? $this->bid($line->selectedBid, $line) : null,
                'visit' => $line->selectedBid ? $this->visit($line->selectedBid) : null,
                'versions' => $line->versions->where('status', '!=', QuoteVersionStatus::Brouillon)->sortBy('version')->map(fn (QuoteVersion $version) => $this->version($version))->values()->all(),
                'quote' => $line->status === QuoteRequestTradeStatus::Realise ? $this->sheet($line) : null,
            ];
        });

        return [
            'id' => $request->id,
            'reference' => $request->reference,
            'status' => ['value' => $request->status->value, 'label' => $request->status->label()],
            'notes' => $request->notes,
            'trades' => $trades->all(),
            'offers_count' => $trades->sum(fn (array $line) => count($line['offers'])),
            'refused_trades_count' => $lines->where('status', QuoteRequestTradeStatus::Refuse)->count(),
            'ready_to_order' => $trades->contains(fn (array $line) => $line['orderable']),
            'order_blocked_reason' => $this->orderBlockedReason($searching, $trades),
            'total_amount' => $request->total_amount,
            'quotes_total_amount' => $request->status === QuoteRequestStatus::Recu ? (int) $lines->sum('quote_total_amount') : null,
            'can_cancel' => $searching,
            'response_deadline' => $request->response_deadline?->toIso8601String(),
            'submitted_at' => $request->submitted_at?->toIso8601String(),
            'ordered_at' => $request->ordered_at?->toIso8601String(),
            'received_at' => $request->received_at?->toIso8601String(),
        ];
    }

    /**
     * Volet « Devis » : dernière version du devis réalisé par l’entrepreneur, présentée comme une page PDF.
     *
     * @return array<string, mixed>
     */
    public function sheet(QuoteRequestTrade $line): array
    {
        $site = $line->quoteRequest->site;
        $version = $line->versions->where('status', '!=', QuoteVersionStatus::Brouillon)->sortByDesc('version')->first();

        return [
            'number' => $line->quote_number,
            'version' => $version?->version,
            'issued_on' => $line->issued_on?->toDateString(),
            'valid_until' => $line->valid_until?->toDateString(),
            'technician' => [...$this->technician($line->selectedBid, $line), 'visited_on' => $line->visited_on?->toDateString(), 'distance_km' => $line->selectedBid->distance_km],
            'site' => ['label' => $site->label, 'location' => $site->address, 'trade' => $line->trade->label],
            'items' => $line->quote_items,
            'total_ht' => $version?->total_ht,
            'vat_amount' => $version?->vat_amount,
            'total_amount' => $line->quote_total_amount,
            'works_duration' => $version?->works_duration,
            'conditions' => $version?->conditions,
            'status' => ['value' => 'effectue', 'label' => 'Effectué'],
            'document' => $line->quoteDocument ? DocumentResource::make($line->quoteDocument->loadMissing(['documentType', 'files']))->resolve() : null,
        ];
    }

    /**
     * Version de devis, telle que la voient l’entrepreneur et le promoteur.
     *
     * @return array<string, mixed>
     */
    public function version(QuoteVersion $version): array
    {
        return [
            'id' => $version->id,
            'number' => $version->number,
            'version' => $version->version,
            'status' => ['value' => $version->status->value, 'label' => $version->status->label()],
            'items' => $version->items,
            'vat_applied' => $version->vat_applied,
            'vat_rate' => $version->vat_rate,
            'total_ht' => $version->total_ht,
            'vat_amount' => $version->vat_amount,
            'total_ttc' => $version->total_ttc,
            'works_duration' => $version->works_duration,
            'conditions' => $version->conditions,
            'validity_days' => $version->validity_days,
            'observations' => $version->observations,
            'signed_at' => $version->signed_at?->toIso8601String(),
            'sent_at' => $version->sent_at?->toIso8601String(),
            'received_at' => $version->received_at?->toIso8601String(),
            'document' => $version->document ? DocumentResource::make($version->document->loadMissing(['documentType', 'files']))->resolve() : null,
            'created_at' => $version->created_at?->toIso8601String(),
        ];
    }

    /**
     * Mission de visite d’une proposition commandée, et report en attente.
     *
     * @return array<string, mixed>|null
     */
    public function visit(QuoteBid $bid): ?array
    {
        if (! $bid->visit_status) {
            return null;
        }

        return [
            'status' => ['value' => $bid->visit_status->value, 'label' => $bid->visit_status->label()],
            'date' => $bid->visit_date->toDateString(),
            'slot' => $bid->visit_slot,
            'duration' => $bid->visit_duration,
            'visited_at' => $bid->visited_at?->toIso8601String(),
            'confirmation' => $bid->visit_status === QuoteVisitStatus::Realisee ? [
                'status' => $bid->visit_confirmation
                    ? ['value' => $bid->visit_confirmation->value, 'label' => $bid->visit_confirmation->label()]
                    : ['value' => 'a_confirmer', 'label' => 'À confirmer par le promoteur'],
                'deadline' => $bid->visit_confirmation ? null : $this->confirmationDeadline($bid)->toIso8601String(),
                'confirmed_at' => $bid->visit_confirmed_at?->toIso8601String(),
                'contest_reason' => $bid->visit_contest_reason,
                'can_confirm' => $bid->visit_confirmation === null,
            ] : null,
            'reschedule' => $bid->visit_status === QuoteVisitStatus::ReportPropose ? [
                'date' => $bid->reschedule_date?->toDateString(),
                'slot' => $bid->reschedule_slot,
                'reason' => $bid->reschedule_reason,
                'requested_at' => $bid->reschedule_requested_at?->toIso8601String(),
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bid(QuoteBid $bid, QuoteRequestTrade $line): array
    {
        return [
            'id' => $bid->id,
            'technician' => $this->technician($bid, $line),
            'trade' => $line->trade->label,
            'visit_date' => $bid->visit_date->toDateString(),
            'visit_slot' => $bid->visit_slot,
            'visit_duration' => $bid->visit_duration,
            'comment' => $bid->comment,
            'distance_km' => $bid->distance_km,
            'amount' => $bid->amount,
        ];
    }

    /**
     * Auteur de l’offre : entrepreneur (ou ancien ouvrier simulé).
     *
     * @return array<string, mixed>
     */
    private function technician(QuoteBid $bid, QuoteRequestTrade $line): array
    {
        if ($contractor = $bid->contractor) {
            return [
                'contractor_id' => $contractor->id,
                'kind' => ['value' => $contractor->kind->value, 'label' => $contractor->kind->label()],
                'name' => $contractor->name,
                'photo_url' => $contractor->logoMedia ? $this->media->temporaryUrl($contractor->logoMedia) : null,
                'rating' => ['average' => $contractor->rating_avg !== null ? (float) $contractor->rating_avg : null, 'count' => (int) $contractor->rating_count],
                'experience_years' => $contractor->experience_years,
            ];
        }

        $worker = $bid->worker;

        return [
            'contractor_id' => null,
            'kind' => null,
            'name' => trim($worker->first_name.' '.$worker->last_name),
            'photo_url' => $worker->photoMedia ? $this->media->temporaryUrl($worker->photoMedia) : null,
            'rating' => ['average' => $worker->rating_avg !== null ? (float) $worker->rating_avg : null, 'count' => (int) $worker->rating_count],
            'experience_years' => $worker->workerTrades->firstWhere('trade_id', $line->trade_id)?->years_experience,
        ];
    }

    private function ensureMission(QuoteBid $bid): void
    {
        if ($bid->status !== QuoteBidStatus::Choisie || $bid->quoteRequestTrade->selected_bid_id !== $bid->getKey()) {
            throw ValidationException::withMessages(['proposal' => 'Cette proposition n’est pas commandée.']);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{total_ht: int, vat_amount: int, total_ttc: int}
     */
    private function totals(array $items, bool $vat, float $rate): array
    {
        $ht = (int) array_sum(array_column($items, 'total'));
        $tax = $vat ? (int) round($ht * $rate / 100) : 0;

        return ['total_ht' => $ht, 'vat_amount' => $tax, 'total_ttc' => $ht + $tax];
    }

    /**
     * PDF de la version du devis, enregistré comme « Devis estimatif » du chantier.
     */
    private function attachPdf(Site $site, QuoteBid $bid, QuoteRequestTrade $line, QuoteVersion $version, Model $author): Model
    {
        $contractor = $bid->contractor;
        $name = $contractor?->name ?? trim($bid->worker->first_name.' '.$bid->worker->last_name);
        $issued = CarbonImmutable::parse($version->sent_at ?? now())->locale('fr');
        $phone = $contractor ? PhoneNumber::of($contractor) : ($bid->worker ? PhoneNumber::of($bid->worker) : null);
        $vat = rtrim(rtrim(number_format((float) $version->vat_rate, 2, ',', ''), '0'), ',');

        $pdf = (new BrandedPdf)
            ->header('DEVIS', [
                'N° '.$version->number.' — version '.$version->version,
                'Date : '.$issued->translatedFormat('j M Y'),
                'Validité : '.$version->validity_days.' jours',
                'Statut : '.$version->status->label(),
            ])
            ->parties(
                ['title' => 'Professionnel', 'lines' => array_values(array_filter([
                    $name,
                    $contractor ? $contractor->kind->label().($contractor->rccm ? ' · RCCM '.$contractor->rccm : '') : null,
                    $contractor?->address,
                    $contractor ? collect([$contractor->commune?->name, $contractor->city?->name])->filter()->implode(', ') : null,
                    $phone?->formatted(),
                ]))],
                ['title' => 'Chantier', 'lines' => array_values(array_filter([
                    $site->label,
                    'Réf. '.$site->reference,
                    'Métier : '.$line->trade->label,
                    (string) $site->address,
                    ($visit = $bid->visited_at ?? $bid->visit_date) ? 'Visite du '.CarbonImmutable::parse($visit)->locale('fr')->translatedFormat('j M Y') : null,
                ]))],
            )
            ->table(
                [['label' => 'Désignation'], ['label' => 'Qté', 'width' => 60, 'align' => 'right'], ['label' => 'P.U.', 'width' => 95, 'align' => 'right'], ['label' => 'Total', 'width' => 100, 'align' => 'right']],
                array_map(fn (array $item) => [$item['designation'], $item['quantity'].' '.($item['unit'] ?? 'u'), $this->money($item['unit_price']), $this->money($item['total'])], $version->items),
            )
            ->totals($version->vat_applied
                ? [['Total HT', $this->money($version->total_ht)], ['TVA '.$vat.' %', $this->money($version->vat_amount)], ['Total TTC', $this->money($version->total_ttc)]]
                : [['Montant total', $this->money($version->total_ttc)]])
            ->box('Durée et conditions', [
                'Durée des travaux : '.$version->works_duration,
                (string) $version->conditions,
                $version->observations ? 'Observations : '.$version->observations : '',
            ])
            ->paragraph('Signé électroniquement par '.$name.' le '.$issued->translatedFormat('j M Y').' à '.$issued->format('H:i').'.')
            ->paragraph('Devis établi et transmis via O’Chantier.', 7.5, true);

        $media = $this->media->storeContent($pdf->render(), 'Devis '.$line->trade->label.' '.$version->number.' v'.$version->version.'.pdf', 'application/pdf', 'document', $author);

        return $this->documents->attachGenerated($site, $author, DocumentType::query()->where('code', OfferDraft::QUOTE_DOCUMENT)->firstOrFail(), $media,
            'Devis '.mb_strtolower($line->trade->label).($version->version > 1 ? ' (v'.$version->version.')' : ''));
    }

    private function moveSite(Site $site, SiteStatus $to, Model $actor): void
    {
        $from = $site->status;
        $site->forceFill(['status' => $to, 'lock_version' => $site->lock_version + 1])->save();
        $site->statusHistories()->create(['from_status' => $from, 'to_status' => $to, 'actor_type' => $actor->getMorphClass(), 'actor_id' => $actor->getKey()]);
    }

    private function money(int $amount): string
    {
        return number_format($amount, 0, ',', "\u{00A0}")."\u{00A0}FCFA";
    }
}
