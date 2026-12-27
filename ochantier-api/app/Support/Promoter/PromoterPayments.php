<?php

namespace App\Support\Promoter;

use App\Enums\ContractorBidStatus;
use App\Enums\MissionStatus;
use App\Enums\OfferType;
use App\Enums\PaymentInstallmentStatus;
use App\Enums\PaymentMethodStatus;
use App\Enums\PaymentMethodType;
use App\Enums\PaymentScheduleStatus;
use App\Enums\PaymentScheduleType;
use App\Enums\PaymentTransactionDirection;
use App\Enums\PaymentTransactionPurpose;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PricingVariable;
use App\Enums\ProposalStatus;
use App\Enums\ReceiptType;
use App\Enums\TransactionStatusSource;
use App\Enums\WorkerReservationStatus;
use App\Models\ContractorBid;
use App\Models\Mission;
use App\Models\PaymentInstallment;
use App\Models\PaymentMethod;
use App\Models\PaymentOperator;
use App\Models\PaymentSchedule;
use App\Models\PaymentTransaction;
use App\Models\PromoterProfile;
use App\Models\Proposal;
use App\Models\Receipt;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\Contractor\ContractorNotifier;
use App\Support\Documents\BrandedPdf;
use App\Support\Media\MediaStore;
use App\Support\Payments\GatewayResult;
use App\Support\Payments\PaymentGateway;
use App\Support\Payments\PaymentHolds;
use App\Support\PhoneNumber;
use App\Support\Pricing\PricingRules;
use App\Support\Pricing\WeeklyPeriods;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Paiements du promoteur (« Paiements », « Payer ») : acompte d’une proposition acceptée, échéances des missions,
 * versements d’un paiement flexible et abonnement, par Mobile Money.
 *
 * Un paiement porte sur l’acompte d’une proposition (il crée alors les missions et leur échéancier), sur une
 * échéance (regroupant les missions d’une même réservation), sur un versement ou sur une formule d’abonnement. Un
 * abonné peut régler un acompte ou une échéance d’au moins FLEXIBLE_MIN en 2 ou 3 versements espacés de 7 jours ;
 * le 1er versement valide la réservation. Les frais de l’opérateur s’ajoutent au montant ; un reçu PDF est émis pour
 * chaque paiement réussi.
 */
class PromoterPayments
{
    /**
     * États affichés d’une ligne de paiement.
     *
     * @var array<string, string>
     */
    public const STATES = [
        'en_retard' => 'En retard',
        'a_payer' => 'À payer',
        'a_venir' => 'À venir',
        'effectue' => 'Effectué',
        'finalise' => 'Finalisé',
    ];

    /**
     * Montant minimal d’un paiement flexible (FCFA).
     */
    public const FLEXIBLE_MIN = 20000;

    /**
     * Statuts d’un paiement dont l’issue n’est pas encore connue.
     *
     * @var list<PaymentTransactionStatus>
     */
    public const OPEN = [PaymentTransactionStatus::Initiee, PaymentTransactionStatus::EnAttente];

    /**
     * Nombre de vérifications sans issue au-delà duquel un paiement ouvert est signalé.
     */
    public const CHECKS_BEFORE_ALERT = 8;

    public function __construct(
        private PricingRules $pricing,
        private MissionPlanner $planner,
        private PaymentGateway $gateway,
        private MediaStore $media,
        private PromoterSubscriptions $subscriptions,
        private PromoterAccess $access,
        private PaymentHolds $holds,
    ) {}

    /**
     * Opérateurs Mobile Money proposés au paiement.
     *
     * @return Collection<int, PaymentOperator>
     */
    public function operators(): Collection
    {
        return PaymentOperator::query()->where('is_active', true)->where('supports_collection', true)->orderBy('sort_order')->orderBy('created_at')->get();
    }

    /**
     * Ce que règle le paiement demandé : acompte d’une proposition acceptée, échéances non payées d’une même
     * réservation, versement d’un paiement flexible, formule ou facture d’abonnement. $requested : le paiement est déjà
     * demandé, on rétablit ce qu’il règle (voir QuoteRequests::payable()).
     *
     * @param  array{proposal_id?: string|null, schedule_ids?: list<string>|null, installment_id?: string, plan_code?: string, subscription_invoice_id?: string, quote_bid_ids?: list<string>, refused_trade_ids?: list<string>, contractor_bid_id?: string}  $target
     * @return array{kind: string, label: string, amount: int, site: Site|null, proposal: Proposal|null, schedules: Collection<int, PaymentSchedule>, lines: list<array{label: string, amount: int}>, done_text: string}
     */
    public function payable(User $user, array $target, bool $requested = false): array
    {
        return match (true) {
            isset($target['proposal_id']) => $this->deposit($user, $target['proposal_id']),
            isset($target['quote_bid_ids']) => app(QuoteRequests::class)->payable($user, $target['quote_bid_ids'], $target['refused_trade_ids'] ?? [], $requested),
            isset($target['contractor_bid_id']) => app(ContractorOffers::class)->payable($user, $target['contractor_bid_id']),
            isset($target['installment_id']) => $this->flexibleInstallment($user, $target['installment_id']),
            isset($target['plan_code']) || isset($target['subscription_invoice_id']) => $this->subscriptions->payable($this->access->profile($user), $target),
            default => $this->installments($user, $target['schedule_ids'] ?? []),
        };
    }

    /**
     * « Paiement flexible » : règle aujourd’hui le 1er de $count versements (arrondis à la centaine), les suivants
     * tous les 7 jours. Réservé aux abonnés, pour un acompte ou des échéances d’au moins FLEXIBLE_MIN.
     *
     * @param  array<string, mixed>  $payable
     * @return array<string, mixed>
     */
    public function split(array $payable, PromoterProfile $profile, int $count, bool $requested = false): array
    {
        if ($count <= 1) {
            return $payable;
        }

        if (! in_array($payable['kind'], ['acompte', 'echeance'], true)) {
            throw ValidationException::withMessages(['installments' => 'Seuls un acompte ou des échéances peuvent être réglés en plusieurs fois.']);
        }

        if ($payable['proposal']?->weekly_prepaid || collect($payable['schedules'] ?? [])->contains(fn (PaymentSchedule $schedule) => $schedule->mission?->weekly_prepaid)) {
            throw ValidationException::withMessages(['installments' => 'Une semaine payée d’avance se règle en une fois.']);
        }

        if (! $this->subscriptions->allowsFlexiblePayment($profile)) {
            throw ValidationException::withMessages(['installments' => 'Le paiement en plusieurs fois est réservé aux abonnés.']);
        }

        // Le seuil ne vaut qu’à la demande : un paiement déjà demandé n’est pas refusé parce que le réglage a changé.
        if (! $requested && $payable['amount'] < $this->flexibleMinimum()) {
            throw ValidationException::withMessages(['installments' => 'Le paiement en plusieurs fois est possible à partir de '.$this->money($this->flexibleMinimum()).'.']);
        }

        $total = (int) $payable['amount'];
        $first = (int) (round($total / $count / 100) * 100);
        $per = (int) (round(($total - $first) / ($count - 1) / 100) * 100);
        $today = CarbonImmutable::today();
        $plan = collect(range(1, $count))->map(fn (int $sequence) => [
            'sequence' => $sequence,
            'amount' => match ($sequence) {
                1 => $first,
                $count => $total - $first - $per * ($count - 2),
                default => $per,
            },
            'due_date' => $today->addDays(7 * ($sequence - 1))->toDateString(),
        ])->all();

        return [
            ...$payable,
            'amount' => $first,
            'total_amount' => $total,
            'installments' => $plan,
            'lines' => [
                ...$payable['lines'],
                ['label' => 'Versement 1/'.$count.' aujourd’hui', 'amount' => $first],
                ['label' => 'Reste en '.($count - 1).' versement'.($count > 2 ? 's' : '').' · tous les 7 jours', 'amount' => $total - $first],
            ],
            'done_text' => $payable['done_text'].' Prochain versement le '.$this->date($today->addDays(7)).'.',
        ];
    }

    /**
     * Montant à partir duquel un paiement peut être réglé en plusieurs fois (Paramètres).
     */
    public function flexibleMinimum(): int
    {
        return max(1, (int) (Setting::query()->whereKey('payments.flexible_min_amount')->value('value') ?? self::FLEXIBLE_MIN));
    }

    /**
     * Détail du montant à payer avec l’opérateur choisi (« Montant à régler », « Frais opérateur », total).
     *
     * @param  array{amount: int, lines: list<array{label: string, amount: int}>}  $payable
     * @return array{lines: list<array{label: string, amount: int}>, amount: int, fees: int, total: int, fee_percent: float}
     */
    public function quote(array $payable, PaymentOperator $operator): array
    {
        if ($operator->min_amount !== null && $payable['amount'] < $operator->min_amount) {
            throw ValidationException::withMessages(['operator_code' => $operator->name.' n’accepte pas de paiement inférieur à '.$this->money($operator->min_amount).'.']);
        }

        if ($operator->max_amount !== null && $payable['amount'] > $operator->max_amount) {
            throw ValidationException::withMessages(['operator_code' => $operator->name.' n’accepte pas de paiement supérieur à '.$this->money($operator->max_amount).'. Choisissez un autre moyen de paiement.']);
        }

        $percent = (float) $operator->collection_fee_percent;
        $fees = $this->pricing->operatorFee($payable['amount'], $percent);

        return [
            'lines' => [...$payable['lines'], ['label' => 'Frais opérateur '.$operator->name.' '.$this->percent($percent), 'amount' => $fees]],
            'amount' => $payable['amount'],
            'fees' => $fees,
            'total' => $payable['amount'] + $fees,
            'fee_percent' => $percent,
        ];
    }

    /**
     * Paie par Mobile Money. Une même clé d’idempotence renvoie le paiement déjà demandé par ce compte, jamais celui
     * d’un autre. Les éléments payés sont retenus le temps du paiement : un second paiement du même élément est
     * refusé tant que le premier n’a pas abouti ou échoué. $target (ce que l’on paie, tel que reçu) fait revérifier
     * l’élément une fois retenu, pour ne pas encaisser ce qu’un paiement concurrent vient de régler.
     *
     * @param  array<string, mixed>  $payable
     * @param  array<string, mixed>|null  $target
     */
    public function pay(User $user, PromoterProfile $profile, array $payable, PaymentOperator $operator, PhoneNumber $phone, string $idempotencyKey, bool $remember = false, ?array $target = null, int $installments = 1, ?string $requestHash = null): PaymentTransaction
    {
        if ($existing = $this->requested($profile, $idempotencyKey)) {
            return $existing;
        }

        $holder = $this->holds->holder($profile->getMorphClass(), (string) $profile->getKey(), $idempotencyKey);
        $this->holds->acquire($this->heldTargets($payable, $profile), $holder, $profile);

        try {
            if ($target !== null) {
                $payable = $this->split($this->payable($user, $target), $profile, $installments);
            }

            $transaction = DB::transaction(fn (): PaymentTransaction => $this->initiate($user, $profile, $payable, $operator, $phone, $idempotencyKey, $remember, $requestHash, $target));
        } catch (UniqueConstraintViolationException $exception) {
            $this->holds->release($holder);

            if (! str_contains($exception->getMessage(), 'payment_transactions_idempotency_key_unique')) {
                throw $exception;
            }

            // La même clé vient d’être enregistrée par une requête simultanée de ce compte, ou appartient à un autre.
            $existing = $this->requested($profile, $idempotencyKey)
                ?? throw ValidationException::withMessages(['idempotency_key' => 'Cette clé d’idempotence est déjà utilisée.']);

            if ($existing->request_hash !== null && $requestHash !== null && ! hash_equals($existing->request_hash, $requestHash)) {
                throw ValidationException::withMessages(['idempotency_key' => 'Cette clé d’idempotence a déjà servi à un autre paiement.']);
            }

            return $existing;
        } catch (Throwable $exception) {
            $this->holds->release($holder);

            throw $exception;
        }

        $this->holds->attach($holder, $transaction);
        $quote = $this->quote($payable, $operator);

        try {
            $result = $this->gateway->collect($operator, $phone, $quote['total'], $transaction->reference);
        } catch (Throwable $exception) {
            // Issue inconnue, jamais un échec : le paiement reste ouvert, retenu, et sera vérifié auprès du prestataire.
            report($exception);

            return $transaction->refresh();
        }

        return $this->resolve($transaction, $result, TransactionStatusSource::Api, $user, $payable);
    }

    /**
     * Applique à un paiement l’issue annoncée par le prestataire (réponse à la demande, webhook ou vérification) :
     * réussi, il est appliqué une seule fois ; en attente, il reste ouvert ; échoué, il est clos. Un paiement déjà
     * clos ne change plus, sauf un paiement expiré ou échoué que le prestataire confirme avoir encaissé.
     *
     * @param  array<string, mixed>|null  $payable  ce qui est payé, s’il vient d’être établi ; sinon il est rétabli
     */
    public function resolve(PaymentTransaction $transaction, GatewayResult $result, TransactionStatusSource $source, ?User $actor = null, ?array $payable = null, ?string $webhookEventId = null): PaymentTransaction
    {
        return DB::transaction(function () use ($transaction, $result, $source, $actor, $payable, $webhookEventId): PaymentTransaction {
            $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());
            $from = $locked->status;
            $status = PaymentTransactionStatus::from($result->status);
            $late = in_array($from, [PaymentTransactionStatus::Expiree, PaymentTransactionStatus::Echouee], true) && $status === PaymentTransactionStatus::Reussie;

            if (! in_array($from, self::OPEN, true) && ! $late) {
                return $locked;
            }

            return match ($status) {
                PaymentTransactionStatus::Reussie => $this->confirm($locked, $from, $result, $source, $actor, $payable, $webhookEventId),
                PaymentTransactionStatus::EnAttente => $this->wait($locked, $from, $result, $source, $webhookEventId),
                default => $this->close($locked, $from, PaymentTransactionStatus::Echouee, $source, $result, $webhookEventId),
            };
        });
    }

    /**
     * Vérifie auprès du prestataire les paiements ouverts dont l’heure de vérification est passée, puis expire ceux
     * qu’il dit toujours en attente après leur date d’expiration. Deux exécutions simultanées ne prennent pas les
     * mêmes paiements.
     *
     * @return array{checked: int, succeeded: int, failed: int, expired: int, pending: int}
     */
    public function reconcile(int $limit = 50): array
    {
        $ids = DB::transaction(function () use ($limit): array {
            $due = PaymentTransaction::query()
                ->where('direction', PaymentTransactionDirection::Encaissement)
                ->where('payer_type', (new PromoterProfile)->getMorphClass())
                ->whereIn('status', self::OPEN)
                ->whereNotNull('next_check_at')
                ->where('next_check_at', '<=', now())
                ->orderBy('next_check_at')
                ->limit($limit)
                ->lock('for update skip locked')
                ->get();

            foreach ($due as $transaction) {
                $transaction->forceFill([
                    'next_check_at' => now()->addMinutes(min(15, 2 ** min($transaction->check_attempts, 4))),
                    'check_attempts' => $transaction->check_attempts + 1,
                ])->save();
            }

            return $due->modelKeys();
        });

        $counts = ['checked' => count($ids), 'succeeded' => 0, 'failed' => 0, 'expired' => 0, 'pending' => 0];

        foreach ($ids as $id) {
            try {
                $key = match ($this->check(PaymentTransaction::query()->findOrFail($id))->status) {
                    PaymentTransactionStatus::Reussie => 'succeeded',
                    PaymentTransactionStatus::Echouee => 'failed',
                    PaymentTransactionStatus::Expiree => 'expired',
                    default => 'pending',
                };
            } catch (Throwable $exception) {
                // Un paiement qui ne peut pas être traité ne bloque pas les suivants : il reste ouvert et sera revérifié.
                report($exception);
                $key = 'pending';
            }

            $counts[$key]++;
        }

        return $counts;
    }

    /**
     * Demande au prestataire l’état d’un paiement ouvert. S’il ne répond pas, rien ne change : l’issue reste inconnue.
     */
    public function check(PaymentTransaction $transaction): PaymentTransaction
    {
        if ($transaction->check_attempts >= self::CHECKS_BEFORE_ALERT) {
            Log::critical('Paiement toujours sans issue après plusieurs vérifications', ['reference' => $transaction->reference, 'statut' => $transaction->status->value, 'verifications' => $transaction->check_attempts]);
        }

        try {
            $result = $this->gateway->status($transaction);
        } catch (Throwable $exception) {
            report($exception);

            return $transaction;
        }

        if ($result->status === PaymentTransactionStatus::EnAttente->value && $transaction->expires_at?->isPast()) {
            return DB::transaction(function () use ($transaction): PaymentTransaction {
                $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

                return in_array($locked->status, self::OPEN, true)
                    ? $this->close($locked, $locked->status, PaymentTransactionStatus::Expiree, TransactionStatusSource::Rapprochement)
                    : $locked;
            });
        }

        return $this->resolve($transaction, $result, TransactionStatusSource::Rapprochement);
    }

    /**
     * Paiement encaissé : il est appliqué. S’il ne peut plus l’être (réservation expirée, élément déjà réglé, montant
     * modifié), l’argent a quand même été reçu : le paiement est « réussi », marqué non appliqué et signalé pour
     * remboursement.
     *
     * @param  array<string, mixed>|null  $payable
     */
    private function confirm(PaymentTransaction $transaction, PaymentTransactionStatus $from, GatewayResult $result, TransactionStatusSource $source, ?User $actor, ?array $payable, ?string $webhookEventId): PaymentTransaction
    {
        // Le compte payeur est verrouillé : deux encaissements du même compte ne s’appliquent jamais en même temps,
        // et ce qui est payé est toujours revérifié juste avant d’être appliqué.
        $profile = PromoterProfile::query()->lockForUpdate()->find($transaction->payer_id);
        $user = $actor ?? User::query()->find($transaction->initiated_by_id);

        try {
            if (! $profile || ! $user) {
                throw ValidationException::withMessages(['payment' => 'Le compte qui a payé est introuvable.']);
            }

            $payable = isset($transaction->metadata['target']) ? $this->payableOf($transaction, $user, $profile) : ($payable ?? $this->payableOf($transaction, $user, $profile));

            if ((int) $payable['amount'] !== (int) $transaction->amount) {
                throw ValidationException::withMessages(['payment' => 'Le montant à régler a changé depuis la demande de paiement.']);
            }

            $settled = $this->settle($transaction, $payable, $user, $profile, $result, $from, $source, $webhookEventId);
        } catch (ValidationException $exception) {
            $reason = (string) collect($exception->errors())->flatten()->first();
            $transaction->forceFill([
                'status' => PaymentTransactionStatus::Reussie,
                'provider_reference' => $result->providerReference ?? $transaction->provider_reference,
                'completed_at' => now(),
                'next_check_at' => null,
                'metadata' => [...$transaction->metadata, 'settlement' => ['status' => 'non_applique', 'reason' => $reason]],
            ])->save();
            $this->history($transaction, $from, PaymentTransactionStatus::Reussie, null, $source, $webhookEventId);
            $this->holds->releaseFor($transaction);
            Log::critical('Paiement encaissé non appliqué : remboursement à traiter', ['reference' => $transaction->reference, 'montant' => $transaction->amount + $transaction->fees_amount, 'raison' => $reason]);

            return $transaction;
        }

        $settled->forceFill(['next_check_at' => null])->save();
        $this->holds->releaseFor($settled);

        return $settled;
    }

    /**
     * Paiement en attente de validation sur le téléphone : il reste ouvert et retenu jusqu’à son expiration.
     */
    private function wait(PaymentTransaction $transaction, PaymentTransactionStatus $from, GatewayResult $result, TransactionStatusSource $source, ?string $webhookEventId): PaymentTransaction
    {
        $expiresAt = $result->expiresAt ?? $transaction->expires_at ?? now()->addMinutes(PaymentHolds::HOLD_MINUTES);

        $transaction->forceFill([
            'status' => PaymentTransactionStatus::EnAttente,
            'provider_reference' => $result->providerReference ?? $transaction->provider_reference,
            'expires_at' => $expiresAt,
            'next_check_at' => $from === PaymentTransactionStatus::EnAttente && $transaction->next_check_at ? $transaction->next_check_at : now()->addMinute(),
            'metadata' => [...$transaction->metadata, 'next_action' => $result->nextAction ?? ($transaction->metadata['next_action'] ?? null)],
        ])->save();

        if ($from !== PaymentTransactionStatus::EnAttente) {
            $this->history($transaction, $from, PaymentTransactionStatus::EnAttente, null, $source, $webhookEventId);
        }

        $this->holds->extend($transaction, $expiresAt->copy()->addMinutes(5));

        return $transaction;
    }

    /**
     * Clôt un paiement ouvert sans encaissement (échoué ou expiré) et libère ce qu’il retenait.
     */
    private function close(PaymentTransaction $transaction, PaymentTransactionStatus $from, PaymentTransactionStatus $to, TransactionStatusSource $source, ?GatewayResult $result = null, ?string $webhookEventId = null): PaymentTransaction
    {
        $transaction->forceFill([
            'status' => $to,
            'provider_reference' => $result?->providerReference ?? $transaction->provider_reference,
            'failure_code' => $result?->failureCode,
            'failure_message' => $result?->failureMessage,
            'next_check_at' => null,
        ])->save();
        $this->history($transaction, $from, $to, null, $source, $webhookEventId);
        $this->holds->releaseFor($transaction);

        return $transaction;
    }

    /**
     * Ce que règle un paiement déjà demandé, rétabli à partir de sa demande et revérifié.
     *
     * @return array<string, mixed>
     */
    private function payableOf(PaymentTransaction $transaction, User $user, PromoterProfile $profile): array
    {
        $target = $transaction->metadata['target'] ?? null;

        if (! is_array($target) || $target === []) {
            throw ValidationException::withMessages(['payment' => 'Ce paiement ne peut pas être appliqué automatiquement.']);
        }

        return $this->split($this->payable($user, $target, true), $profile, (int) ($transaction->metadata['installments'] ?? 1), true);
    }

    /**
     * Paiement déjà demandé par ce compte avec cette clé d’idempotence.
     */
    public function requested(PromoterProfile $profile, string $idempotencyKey): ?PaymentTransaction
    {
        return PaymentTransaction::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('payer_type', $profile->getMorphClass())
            ->where('payer_id', $profile->getKey())
            ->first();
    }

    /**
     * Éléments retenus le temps du paiement : [type, identifiant].
     *
     * @param  array<string, mixed>  $payable
     * @return list<array{0: string, 1: string}>
     */
    private function heldTargets(array $payable, PromoterProfile $profile): array
    {
        return match (true) {
            $payable['kind'] === 'abonnement' => [['promoter_subscription', (string) $profile->getKey()]],
            $payable['kind'] === 'commande_devis' => [['quote_request', (string) $payable['quote_request']->getKey()]],
            $payable['kind'] === 'versement' => [['payment_installment', (string) $payable['installment']->getKey()]],
            isset($payable['contractor_bid']) => [['contractor_bid', (string) $payable['contractor_bid']->getKey()]],
            $payable['kind'] === 'acompte' => [['proposal', (string) $payable['proposal']->getKey()]],
            default => collect($this->keys($payable['schedules']))->sort()->map(fn (string $id) => ['payment_schedule', $id])->values()->all(),
        };
    }

    /**
     * Enregistre la demande de paiement, avant tout appel au prestataire. Elle sera vérifiée auprès de lui si son
     * issue n’est pas connue aussitôt.
     *
     * @param  array<string, mixed>  $payable
     * @param  array<string, mixed>|null  $target
     */
    private function initiate(User $user, PromoterProfile $profile, array $payable, PaymentOperator $operator, PhoneNumber $phone, string $idempotencyKey, bool $remember, ?string $requestHash, ?array $target): PaymentTransaction
    {
        $quote = $this->quote($payable, $operator);
        $method = $remember ? $this->rememberNumber($profile, $user, $operator, $phone) : null;

        $transaction = PaymentTransaction::query()->create([
            'reference' => sprintf('PAY-%s-%06d', now()->format('Y'), DB::scalar("SELECT nextval('payment_transaction_reference_seq')")),
            'direction' => PaymentTransactionDirection::Encaissement,
            'purpose' => match ($payable['kind']) {
                'acompte' => PaymentTransactionPurpose::Acompte,
                'abonnement' => PaymentTransactionPurpose::Abonnement,
                'commande_devis' => PaymentTransactionPurpose::CommandeDevis,
                default => PaymentTransactionPurpose::Echeance,
            },
            'payer_type' => $profile->getMorphClass(),
            'payer_id' => $profile->getKey(),
            'payee_type' => 'plateforme',
            'payment_schedule_id' => $payable['schedules']->count() === 1 ? $payable['schedules']->first()->getKey() : null,
            'subscription_invoice_id' => ($payable['invoice'] ?? null)?->getKey(),
            'payment_method_id' => $method?->getKey(),
            'operator_id' => $operator->getKey(),
            'provider' => $operator->provider,
            'idempotency_key' => $idempotencyKey,
            'request_hash' => $requestHash,
            'amount' => $quote['amount'],
            'fees_amount' => $quote['fees'],
            'status' => PaymentTransactionStatus::Initiee,
            'expires_at' => now()->addMinutes(PaymentHolds::HOLD_MINUTES),
            'next_check_at' => now()->addMinutes(2),
            'initiated_by_type' => $user->getMorphClass(),
            'initiated_by_id' => $user->getKey(),
            'metadata' => [
                'allocations' => [],
                'target' => $target,
                'label' => $payable['label'],
                'site_id' => $payable['site']?->getKey(),
                'proposal_id' => $payable['proposal']?->getKey(),
                'contractor_bid_id' => ($payable['contractor_bid'] ?? null)?->getKey(),
                'installment_id' => ($payable['installment'] ?? null)?->getKey(),
                'installments' => isset($payable['installments']) ? count($payable['installments']) : null,
                'plan_code' => ($payable['plan'] ?? null)?->code,
                'quote_request_id' => ($payable['quote_request'] ?? null)?->getKey(),
                'quote_bid_ids' => isset($payable['bids']) ? $payable['bids']->modelKeys() : null,
                'schedule_ids' => $this->keys($payable['schedules']),
                'phone' => $phone->masked(),
                'lines' => $quote['lines'],
                'done_text' => $payable['done_text'],
            ],
        ]);
        $this->history($transaction, null, PaymentTransactionStatus::Initiee, $user);

        return $transaction;
    }

    /**
     * Applique un paiement encaissé : missions, échéances, versements, abonnement ou commande, puis reçu.
     *
     * @param  array<string, mixed>  $payable
     */
    private function settle(PaymentTransaction $transaction, array $payable, User $user, PromoterProfile $profile, GatewayResult $result, PaymentTransactionStatus $from, TransactionStatusSource $source, ?string $webhookEventId = null): PaymentTransaction
    {
        return DB::transaction(function () use ($transaction, $payable, $user, $profile, $result, $from, $source, $webhookEventId): PaymentTransaction {
            if ($payable['kind'] === 'abonnement') {
                $invoice = $this->subscriptions->settle($transaction, $profile, $user, $payable);
                $transaction->forceFill(['status' => PaymentTransactionStatus::Reussie, 'provider_reference' => $result->providerReference ?? $transaction->provider_reference, 'completed_at' => now(), 'subscription_invoice_id' => $invoice->getKey()])->save();
                $this->history($transaction, $from, PaymentTransactionStatus::Reussie, $source === TransactionStatusSource::Api ? $user : null, $source, $webhookEventId);
                $this->issueReceipt($transaction, $profile, null, $invoice);
                app(PromoterNotifier::class)->paymentSucceeded($transaction, $profile, null);

                return $transaction->refresh();
            }

            if ($payable['kind'] === 'commande_devis') {
                app(QuoteRequests::class)->order($payable['quote_request'], $payable['bids'], $payable['refused_trades'], $transaction, $user);
                $transaction->forceFill(['status' => PaymentTransactionStatus::Reussie, 'provider_reference' => $result->providerReference ?? $transaction->provider_reference, 'completed_at' => now()])->save();
                $this->history($transaction, $from, PaymentTransactionStatus::Reussie, $source === TransactionStatusSource::Api ? $user : null, $source, $webhookEventId);
                $this->issueReceipt($transaction, $profile, $payable['site'], $payable['site']);
                app(PromoterNotifier::class)->paymentSucceeded($transaction, $profile, $payable['site']);

                return $transaction->refresh();
            }

            $schedules = match (true) {
                isset($payable['contractor_bid']) => app(ContractorOffers::class)->confirm($payable['contractor_bid'], $user),
                $payable['kind'] === 'acompte' => $this->planner->confirm(Proposal::query()->lockForUpdate()->findOrFail($payable['proposal']->getKey()), $user),
                default => $payable['schedules'],
            };

            if (isset($payable['installments']) || $payable['kind'] === 'versement') {
                $this->allocate($transaction, $schedules, $transaction->amount);
                $payable['kind'] === 'versement'
                    ? $payable['installment']->update(['status' => PaymentInstallmentStatus::Payee, 'transaction_id' => $transaction->getKey(), 'paid_at' => now()])
                    : $this->createInstallments($transaction, $profile, $payable, $schedules);
            } else {
                foreach ($schedules as $schedule) {
                    $due = $schedule->amount_due - $schedule->amount_paid;
                    $schedule->forceFill(['amount_paid' => $schedule->amount_due, 'status' => PaymentScheduleStatus::Payee])->save();
                    $transaction->allocations()->create(['payment_schedule_id' => $schedule->getKey(), 'amount' => $due]);
                }
            }

            // Semaines payées d’avance : le reste des semaines closes se reporte sur celles qui restent à payer.
            foreach ($schedules->pluck('mission')->filter()->unique('id') as $mission) {
                app(WeeklyBudget::class)->refresh($mission);
                // Mission en pause faute de paiement : la semaine réglée la fait reprendre.
                app(WeeklyPayments::class)->resume($mission);
            }

            $transaction->forceFill([
                'status' => PaymentTransactionStatus::Reussie,
                'provider_reference' => $result->providerReference ?? $transaction->provider_reference,
                'completed_at' => now(),
                'payment_schedule_id' => $schedules->count() === 1 ? $schedules->first()->getKey() : null,
                'metadata' => [...$transaction->metadata, 'allocations' => $this->keys($schedules)],
            ])->save();
            $this->history($transaction, $from, PaymentTransactionStatus::Reussie, $source === TransactionStatusSource::Api ? $user : null, $source, $webhookEventId);
            $this->issueReceipt($transaction, $profile, $payable['site'], $payable['site']);
            app(PromoterNotifier::class)->paymentSucceeded($transaction, $profile, $payable['site']);

            if ($payable['kind'] === 'acompte') {
                app(PromoterNotifier::class)->siteConfirmed($payable['site']->refresh());
                // Les ouvriers n’ont pas d’application : détails du chantier par SMS (et e-mail), une fois le paiement enregistré.
                if (! isset($payable['contractor_bid'])) {
                    DB::afterCommit(fn () => app(WorkerMissionBriefing::class)->missions($schedules->pluck('mission_id')));
                }
            }

            if (! isset($payable['contractor_bid'])) {
                DB::afterCommit(fn () => app(ContractorNotifier::class)->paymentReceived($schedules));
            }

            return $transaction->refresh();
        });
    }

    /**
     * Lignes de « Paiements » : acomptes à payer des propositions acceptées, puis échéances des missions regroupées
     * par réservation, de la plus urgente à la plus ancienne.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(User $user, ?string $siteId = null): Collection
    {
        $mine = fn (Builder $query) => $this->access->scopeSites($query, $user)
            ->when($siteId, fn (Builder $query) => $query->whereKey($siteId));

        $deposits = Proposal::query()
            ->where('status', ProposalStatus::Acceptee)
            ->whereHas('site', $mine)
            ->whereDoesntHave('suggestions.need.missions')
            ->with(['site', 'offer'])
            ->get()
            ->map(fn (Proposal $proposal) => $this->depositRow($proposal))
            ->concat(ContractorBid::query()
                ->where('status', ContractorBidStatus::Choisie)
                ->whereHas('offer.site', $mine)
                ->with(['offer.site', 'contractor'])
                ->get()
                ->map(fn (ContractorBid $bid) => $this->contractorDepositRow($bid)));

        $flexible = PaymentInstallment::query()
            ->whereIn('group_id', PaymentInstallment::query()->where('status', PaymentInstallmentStatus::APayer)->whereHas('site', $mine)->select('group_id'))
            ->with(['site', 'proposal', 'transaction.operator', 'transaction.receipts.mediaFile'])
            ->orderBy('sequence')
            ->get();
        $covered = $flexible->pluck('schedule_ids')->flatten()->unique()->values()->all();
        $nextOf = $flexible->where('status', PaymentInstallmentStatus::APayer)->groupBy('group_id')->map(fn (Collection $group) => $group->min('sequence'));
        $versements = $flexible->map(fn (PaymentInstallment $installment) => $this->installmentRow($installment, $nextOf->get($installment->group_id) === $installment->sequence));

        $schedules = PaymentSchedule::query()
            ->whereHas('mission.site', $mine)
            ->whereKeyNot($covered)
            ->where('status', '!=', PaymentScheduleStatus::Annulee)
            ->where(fn (Builder $query) => $query->where('schedule_type', '!=', PaymentScheduleType::Regularisation)->orWhere('amount_due', '>', 0))
            ->with(['mission.site', 'mission.need', 'mission.assignments', 'allocations.transaction.operator', 'allocations.transaction.receipts.mediaFile'])
            ->get()
            ->groupBy(fn (PaymentSchedule $schedule) => implode('|', [$schedule->mission->need->offer_id, $schedule->schedule_type->value, $schedule->sequence, $schedule->due_date?->toDateString()]))
            ->map(fn (Collection $group) => $this->scheduleRow($group));

        $order = array_flip(array_keys(self::STATES));

        return $deposits->concat($schedules->values())->concat($versements)
            ->sortBy([fn (array $a, array $b) => $order[$a['status']['value']] <=> $order[$b['status']['value']], fn (array $a, array $b) => strcmp((string) $a['due_date'], (string) $b['due_date'])])
            ->values();
    }

    /**
     * Ligne d’une échéance et de celles de la même réservation, de la même semaine.
     *
     * @return array<string, mixed>
     */
    public function scheduleGroup(PaymentSchedule $schedule): array
    {
        $group = PaymentSchedule::query()
            ->where('schedule_type', $schedule->schedule_type)
            ->where('sequence', $schedule->sequence)
            ->where('due_date', $schedule->due_date)
            ->whereHas('mission.need', fn (Builder $query) => $query->where('offer_id', $schedule->mission->need->offer_id))
            ->with(['mission.site', 'mission.need', 'mission.assignments', 'allocations.transaction.operator', 'allocations.transaction.receipts.mediaFile'])
            ->get();

        return $this->scheduleRow($group);
    }

    /**
     * Montant total, déjà réglé et restant de la réservation d’une échéance (« 120 000 réglés sur 672 000 »).
     *
     * @return array{total: int, paid: int, rest: int}
     */
    public function contractProgress(PaymentSchedule $schedule): array
    {
        return $this->reservationProgress($schedule->mission->need->offer_id);
    }

    /**
     * « Détail paiement » d’une ligne de « Paiements » par sa clé (proposal:…, schedule:…, installment:…), avec le
     * résumé du contrat de sa réservation : contract_amount, paid_amount, remaining_amount. L’acompte d’une
     * proposition déjà payé est rendu par son échéance d’acompte. Hors du compte (ou des chantiers du technicien) :
     * introuvable.
     *
     * @return array<string, mixed>
     */
    public function detail(User $user, string $key): array
    {
        [$type, $id] = explode(':', $key, 2);
        $mine = fn (Builder $query) => $this->access->scopeSites($query, $user);

        [$row, $progress] = match ($type) {
            'proposal' => $this->proposalDetail($id, $mine),
            'schedule' => $this->scheduleDetail(PaymentSchedule::query()->whereKey($id)->whereHas('mission.site', $mine)->with('mission.need')->firstOrFail()),
            'installment' => $this->installmentDetail($id, $mine),
        };
        $transaction = $row['transaction_reference'] ? PaymentTransaction::query()->where('reference', $row['transaction_reference'])->first() : null;

        return [
            ...$row,
            'contract_amount' => $progress['total'],
            'paid_amount' => $progress['paid'],
            'remaining_amount' => $progress['rest'],
            'lines' => $transaction?->metadata['lines'] ?? null,
            'total_paid' => $transaction ? $transaction->amount + $transaction->fees_amount : null,
        ];
    }

    /**
     * Acompte à payer d’une proposition acceptée ; une fois payé, son échéance d’acompte.
     *
     * @param  Closure(Builder): Builder  $mine
     * @return array{0: array<string, mixed>, 1: array{total: int, paid: int, rest: int}}
     */
    private function proposalDetail(string $id, Closure $mine): array
    {
        $proposal = Proposal::query()->whereKey($id)->whereHas('site', $mine)->with(['site', 'offer'])->firstOrFail();
        $deposit = PaymentSchedule::query()
            ->where('schedule_type', PaymentScheduleType::Acompte)
            ->whereHas('mission.need', fn (Builder $query) => $query->where('offer_id', $proposal->offer_id))
            ->with('mission.need')
            ->orderBy('reference')
            ->first();

        if ($deposit) {
            return $this->scheduleDetail($deposit);
        }

        if ($proposal->status !== ProposalStatus::Acceptee) {
            throw (new ModelNotFoundException)->setModel(Proposal::class, [$id]);
        }

        return [$this->depositRow($proposal), ['total' => $proposal->total_amount, 'paid' => 0, 'rest' => $proposal->total_amount]];
    }

    /**
     * @return array{0: array<string, mixed>, 1: array{total: int, paid: int, rest: int}}
     */
    private function scheduleDetail(PaymentSchedule $schedule): array
    {
        return [$this->scheduleGroup($schedule), $this->contractProgress($schedule)];
    }

    /**
     * Versement d’un paiement flexible ; seul le prochain à régler est payable.
     *
     * @param  Closure(Builder): Builder  $mine
     * @return array{0: array<string, mixed>, 1: array{total: int, paid: int, rest: int}}
     */
    private function installmentDetail(string $id, Closure $mine): array
    {
        $installment = PaymentInstallment::query()
            ->whereKey($id)
            ->whereHas('site', $mine)
            ->with(['site', 'proposal', 'transaction.operator', 'transaction.receipts.mediaFile'])
            ->firstOrFail();
        $next = PaymentInstallment::query()->where('group_id', $installment->group_id)->where('status', PaymentInstallmentStatus::APayer)->min('sequence');
        $offerId = PaymentSchedule::query()->whereKey($installment->schedule_ids)->with('mission.need')->first()?->mission->need->offer_id
            ?? $installment->proposal?->offer_id;

        return [$this->installmentRow($installment, $next === $installment->sequence), $this->reservationProgress($offerId)];
    }

    /**
     * Montant total facturé, déjà réglé et restant des missions d’une réservation.
     *
     * @return array{total: int, paid: int, rest: int}
     */
    private function reservationProgress(?string $offerId): array
    {
        $missions = Mission::query()->whereHas('need', fn (Builder $query) => $query->where('offer_id', $offerId))->with('pricingSnapshot', 'paymentSchedules')->get();
        $total = (int) $missions->sum(fn (Mission $mission) => $mission->billedAmount());
        $paid = (int) $missions->sum(fn (Mission $mission) => $mission->paymentSchedules->sum('amount_paid'));

        return ['total' => $total, 'paid' => $paid, 'rest' => max(0, $total - $paid)];
    }

    public function percent(float $value): string
    {
        return str_replace('.', ',', (string) (float) $value).' %';
    }

    public function money(int $amount): string
    {
        return number_format($amount, 0, ',', "\u{00A0}")."\u{00A0}FCFA";
    }

    /**
     * @return array<string, mixed>
     */
    private function deposit(User $user, string $proposalId): array
    {
        $proposal = Proposal::query()
            ->whereKey($proposalId)
            ->whereHas('site', fn (Builder $query) => $this->access->scopeSites($query, $user))
            ->with(['site', 'suggestions.need.workerReservations'])
            ->first() ?? throw ValidationException::withMessages(['proposal_id' => 'Proposition introuvable.']);

        if ($proposal->status !== ProposalStatus::Acceptee) {
            throw ValidationException::withMessages(['proposal_id' => $proposal->status === ProposalStatus::AValider
                ? 'Acceptez d’abord la proposition.'
                : 'Cette proposition ne peut plus être payée.']);
        }

        if ($proposal->suggestions->contains(fn ($suggestion) => $suggestion->need->missions()->exists())) {
            throw ValidationException::withMessages(['proposal_id' => 'L’acompte de cette proposition est déjà payé.']);
        }

        $expired = $proposal->suggestions->pluck('need')->unique('id')->flatMap->workerReservations
            ->contains(fn ($reservation) => $reservation->status !== WorkerReservationStatus::Active || $reservation->expires_at->isPast());

        if ($expired) {
            throw ValidationException::withMessages(['proposal_id' => 'Le délai de paiement de l’acompte est dépassé : les ouvriers ne sont plus réservés. Une nouvelle proposition vous sera faite.']);
        }

        $count = $proposal->proposed_count;

        if ($proposal->weekly_prepaid) {
            $week = app(WeeklyPeriods::class)->first(CarbonImmutable::parse($proposal->offer->start_date), CarbonImmutable::parse($proposal->offer->end_date ?? $proposal->offer->start_date));
            $workers = $proposal->daily_amount * $week['days'];

            return [
                'kind' => 'acompte',
                'label' => 'Semaine 1 · '.$proposal->site->label,
                'amount' => $proposal->deposit_amount,
                'site' => $proposal->site,
                'proposal' => $proposal,
                'schedules' => collect(),
                'lines' => [
                    ...($proposal->is_partial ? [['label' => 'Ouvriers trouvés · '.$count.' sur '.$proposal->requested_count.' demandés', 'amount' => 0]] : []),
                    ['label' => 'Coût journalier des ouvriers · '.$count.' ouvrier'.($count > 1 ? 's' : ''), 'amount' => $proposal->daily_amount],
                    ['label' => 'Coût des ouvriers · semaine 1 ('.$week['days'].' jour'.($week['days'] > 1 ? 's' : '').', du '.$this->shortDate($week['start']).' au '.$this->shortDate($week['end']).')', 'amount' => $workers],
                    ['label' => 'Commission O’CHANTIER '.$this->percent($this->pricing->value(PricingVariable::Y)), 'amount' => $proposal->deposit_amount - $workers],
                    ['label' => 'Semaine 1 à régler', 'amount' => $proposal->deposit_amount],
                ],
                'done_text' => 'Équipe confirmée. Démarrage prévu le '.$this->date(CarbonImmutable::parse($proposal->offer->start_date)).'.',
            ];
        }

        return [
            'kind' => 'acompte',
            'label' => 'Acompte '.$this->percent($this->pricing->value(PricingVariable::X)).' · '.$proposal->site->label,
            'amount' => $proposal->deposit_amount,
            'site' => $proposal->site,
            'proposal' => $proposal,
            'schedules' => collect(),
            'lines' => [
                ...($proposal->is_partial ? [['label' => 'Ouvriers trouvés · '.$count.' sur '.$proposal->requested_count.' demandés', 'amount' => 0]] : []),
                ['label' => 'Coût journalier des ouvriers · '.$count.' ouvrier'.($count > 1 ? 's' : ''), 'amount' => $proposal->daily_amount],
                ['label' => 'Coût des ouvriers ('.$proposal->days.' jours)', 'amount' => $proposal->workers_amount],
                ['label' => 'Commission O’CHANTIER '.$this->percent($this->pricing->value(PricingVariable::Y)), 'amount' => $proposal->commission_amount],
                ['label' => 'Total de la réservation', 'amount' => $proposal->total_amount],
                ['label' => 'Acompte '.$this->percent($this->pricing->value(PricingVariable::X)), 'amount' => $proposal->deposit_amount],
            ],
            'done_text' => 'Équipe confirmée. Démarrage prévu le '.$this->date(CarbonImmutable::parse($proposal->offer->start_date)).'.',
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private function installments(User $user, array $ids): array
    {
        $schedules = PaymentSchedule::query()
            ->whereKey($ids)
            ->whereHas('mission.site', fn (Builder $query) => $this->access->scopeSites($query, $user))
            ->with(['mission.site', 'mission.need'])
            ->get();

        if ($schedules->count() !== count(array_unique($ids)) || $schedules->isEmpty()) {
            throw ValidationException::withMessages(['schedule_ids' => 'Échéance introuvable.']);
        }

        if ($schedules->contains(fn (PaymentSchedule $schedule) => $schedule->status === PaymentScheduleStatus::Payee)) {
            throw ValidationException::withMessages(['schedule_ids' => 'Cette échéance est déjà payée.']);
        }

        if ($schedules->pluck('mission.need.offer_id')->unique()->count() > 1) {
            throw ValidationException::withMessages(['schedule_ids' => 'Payez les échéances d’une réservation à la fois.']);
        }

        $first = $schedules->first();
        $row = $this->scheduleRow($schedules);

        return [
            'kind' => 'echeance',
            'label' => $row['title'],
            'amount' => (int) $schedules->sum(fn (PaymentSchedule $schedule) => $schedule->amount_due - $schedule->amount_paid),
            'site' => $first->mission->site,
            'proposal' => null,
            'schedules' => $schedules,
            'lines' => [
                ...match (true) {
                    $schedules->contains('schedule_type', PaymentScheduleType::Regularisation) => [
                        ['label' => 'Écart entre le coût réel et ce qui a été réglé', 'amount' => (int) $schedules->sum('amount_due')],
                    ],
                    $row['week'] !== null => array_values(array_filter([
                        ['label' => 'Coût des ouvriers · semaine '.$first->sequence.' ('.$this->weekSpan($first).')', 'amount' => (int) $schedules->sum('workers_amount')],
                        ['label' => 'Commission O’CHANTIER '.$this->percent((float) $first->mission->pricingSnapshot->y_rate), 'amount' => (int) $schedules->sum('promoter_commission_amount')],
                        // Reste déduit (carried_amount > 0) ou heures supplémentaires ajoutées (carried_amount < 0).
                        match (true) {
                            $row['week']['carried_amount'] > 0 => ['label' => 'Reste de la semaine précédente', 'amount' => -$row['week']['carried_amount']],
                            $row['week']['carried_amount'] < 0 => ['label' => 'Heures supplémentaires de la semaine précédente', 'amount' => -$row['week']['carried_amount']],
                            default => null,
                        },
                    ])),
                    default => [
                        ['label' => 'Coût des ouvriers', 'amount' => (int) $schedules->sum('workers_amount')],
                        ['label' => 'Commission O’CHANTIER '.$this->percent($this->pricing->value(PricingVariable::Y)), 'amount' => (int) $schedules->sum('promoter_commission_amount')],
                        ['label' => 'Part de l’acompte déduite', 'amount' => -(int) $schedules->sum('deposit_deduction_amount')],
                    ],
                },
                ['label' => 'Montant à régler', 'amount' => (int) $schedules->sum(fn (PaymentSchedule $schedule) => $schedule->amount_due - $schedule->amount_paid)],
            ],
            'done_text' => $row['week'] !== null ? $row['short'].' réglée : l’équipe continue.' : $row['short'].' du '.$this->date(CarbonImmutable::parse($first->due_date)).' réglée.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function depositRow(Proposal $proposal): array
    {
        $count = $proposal->proposed_count;

        return [
            'key' => 'proposal:'.$proposal->id,
            'target' => ['proposal_id' => $proposal->id],
            'kind' => ['value' => 'acompte', 'label' => 'Acompte'],
            'short' => $proposal->weekly_prepaid ? 'Semaine 1' : 'Acompte ('.$this->percent($this->pricing->value(PricingVariable::X)).')',
            'title' => ($proposal->weekly_prepaid ? 'Semaine 1 · ' : 'Acompte · ').$proposal->site->label,
            'site' => ['id' => $proposal->site->id, 'title' => $proposal->site->label],
            'reservation_id' => $proposal->offer_id,
            'who' => $count.' ouvrier'.($count > 1 ? 's' : ''),
            'amount' => $proposal->deposit_amount,
            'status' => ['value' => 'a_payer', 'label' => self::STATES['a_payer']],
            'due_date' => null,
            'when' => 'À régler pour valider l’offre',
            'contract_amount' => $proposal->total_amount,
            'paid_at' => null,
            'method' => null,
            'transaction_reference' => null,
            'receipt' => null,
            'can_pay' => true,
        ];
    }

    /**
     * Acompte de l’offre d’entrepreneur choisie.
     *
     * @return array<string, mixed>
     */
    private function contractorDepositRow(ContractorBid $bid): array
    {
        $prices = app(ContractorOffers::class)->prices($bid);
        $site = $bid->offer->site;

        return [
            'key' => 'contractor_bid:'.$bid->id,
            'target' => ['contractor_bid_id' => $bid->id],
            'kind' => ['value' => 'acompte', 'label' => 'Acompte'],
            'short' => 'Acompte ('.$this->percent($this->pricing->value(PricingVariable::X)).')',
            'title' => 'Acompte · '.$site->label,
            'site' => ['id' => $site->id, 'title' => $site->label],
            'reservation_id' => $bid->offer_id,
            'who' => $bid->contractor->name,
            'amount' => $prices['deposit'],
            'status' => ['value' => 'a_payer', 'label' => self::STATES['a_payer']],
            'due_date' => null,
            'when' => 'À régler pour confirmer l’entrepreneur',
            'contract_amount' => $prices['total'],
            'paid_at' => null,
            'method' => null,
            'transaction_reference' => null,
            'receipt' => null,
            'can_pay' => true,
        ];
    }

    /**
     * @param  Collection<int, PaymentSchedule>  $group
     * @return array<string, mixed>
     */
    private function scheduleRow(Collection $group): array
    {
        /** @var PaymentSchedule $first */
        $first = $group->sortBy('reference')->first();
        $site = $first->mission->site;
        $paid = $group->every(fn (PaymentSchedule $schedule) => $schedule->status === PaymentScheduleStatus::Payee);
        $transaction = $group->flatMap->allocations->pluck('transaction')->filter(fn ($t) => $t?->status === PaymentTransactionStatus::Reussie)->sortByDesc('completed_at')->first();
        $receipt = $transaction?->receipts->first();
        $today = CarbonImmutable::today();
        $due = $first->due_date ? CarbonImmutable::parse($first->due_date) : null;
        $workers = (int) $group->sum(fn (PaymentSchedule $schedule) => $schedule->mission->assignments->count());
        $deposit = $first->schedule_type === PaymentScheduleType::Acompte;
        $count = PaymentSchedule::query()->where('mission_id', $first->mission_id)->where('schedule_type', $first->schedule_type)->count();
        $regularisation = $first->schedule_type === PaymentScheduleType::Regularisation;
        $prepaid = $first->schedule_type === PaymentScheduleType::Hebdomadaire && $first->mission->weekly_prepaid;
        $short = match (true) {
            $deposit => 'Acompte ('.$this->percent($this->pricing->value(PricingVariable::X)).')',
            $regularisation => 'Régularisation de fin de mission',
            $prepaid => 'Semaine '.$first->sequence,
            default => 'Échéance '.$first->sequence.'/'.$count,
        };

        $state = match (true) {
            $paid && $group->every(fn (PaymentSchedule $schedule) => $schedule->mission->status === MissionStatus::Terminee) => 'finalise',
            $paid => 'effectue',
            $due && $due->lessThan($today) => 'en_retard',
            $first->status === PaymentScheduleStatus::Exigible || ($due && $due->equalTo($today)) => 'a_payer',
            default => 'a_venir',
        };

        return [
            'key' => 'schedule:'.$first->id,
            'target' => ['schedule_ids' => $this->keys($group)],
            'kind' => $deposit ? ['value' => 'acompte', 'label' => 'Acompte'] : ['value' => 'echeance', 'label' => match (true) {
                $regularisation => 'Régularisation',
                $first->schedule_type === PaymentScheduleType::Jalon => 'Échéance par étape',
                default => 'Échéance hebdomadaire',
            }],
            'short' => $short,
            'title' => $short.' · '.$site->label,
            'site' => ['id' => $site->id, 'title' => $site->label],
            'reservation_id' => $first->mission->need->offer_id,
            'who' => $first->mission->need->offer_type === OfferType::Contractuelle
                ? (string) $first->mission->need->role_label
                : $workers.' ouvrier'.($workers > 1 ? 's' : ''),
            'amount' => (int) $group->sum('amount_due'),
            'status' => ['value' => $state, 'label' => self::STATES[$state]],
            'due_date' => $due?->toDateString(),
            'period' => $first->period_start ? ['start' => $first->period_start->toDateString(), 'end' => $first->period_end->toDateString()] : null,
            'when' => match ($state) {
                'effectue', 'finalise' => 'Payé le '.$this->date(CarbonImmutable::parse($transaction?->completed_at ?? now())),
                'en_retard' => 'En retard · échéance du '.$this->date($due),
                default => match (true) {
                    $prepaid && $due !== null => 'À régler avant le '.$due->addDay()->locale('fr')->translatedFormat('l j M'),
                    $due !== null => 'Échéance du '.$this->date($due),
                    default => null,
                },
            },
            'week' => $prepaid ? $this->week($group, $first->sequence, $paid) : null,
            'paid_at' => $transaction?->completed_at?->toIso8601String(),
            'method' => $transaction?->operator?->name,
            'transaction_reference' => $transaction?->reference,
            'receipt' => $receipt ? ['number' => $receipt->number, 'url' => $receipt->mediaFile ? $this->media->temporaryUrl($receipt->mediaFile) : null] : null,
            'can_pay' => ! $paid,
        ];
    }

    /**
     * Semaine payée d’avance : budget (ouvriers et commission), reste de la semaine précédente déduit, et montant
     * estimé tant que la semaine précédente n’est pas close (son reste peut encore changer).
     *
     * @param  Collection<int, PaymentSchedule>  $group
     * @return array{number: int, budget_amount: int, carried_amount: int, is_estimated: bool}
     */
    private function week(Collection $group, int $number, bool $paid): array
    {
        $budget = app(WeeklyBudget::class);
        $estimated = ! $paid && $number > 1 && $group->contains(function (PaymentSchedule $schedule) use ($budget): bool {
            $previous = PaymentSchedule::query()->where('mission_id', $schedule->mission_id)->where('schedule_type', PaymentScheduleType::Hebdomadaire)->where('sequence', $schedule->sequence - 1)->first();

            return $previous !== null && ! $budget->isClosed($previous);
        });

        return [
            'number' => $number,
            'budget_amount' => (int) $group->sum(fn (PaymentSchedule $schedule) => $schedule->workers_amount + $schedule->promoter_commission_amount),
            'carried_amount' => -(int) $group->sum('adjustment_amount'),
            'is_estimated' => $estimated,
        ];
    }

    /**
     * Reçu de paiement PDF, adressé au promoteur ; $subject est le chantier ou la facture d’abonnement réglés.
     */
    private function issueReceipt(PaymentTransaction $transaction, PromoterProfile $profile, ?Site $site, Model $subject): Receipt
    {
        $number = sprintf('REC-%s-%06d', now()->format('Y'), DB::scalar("SELECT nextval('receipt_number_seq')"));
        $user = $profile->user;
        $company = $user->ownedOrganizations()->value('legal_name');
        $metadata = $transaction->metadata;

        $issued = CarbonImmutable::now()->timezone('Africa/Abidjan')->locale('fr');
        $phone = PhoneNumber::of($user);

        $pdf = (new BrandedPdf)
            ->header('REÇU', [
                'N° '.$number,
                'Date : '.$issued->translatedFormat('j M Y').' à '.$issued->format('H:i'),
                'Statut : Payé',
            ])
            ->parties(
                ['title' => 'Émetteur', 'lines' => ['O’Chantier', 'Abidjan, Côte d’Ivoire']],
                ['title' => 'Payé par', 'lines' => array_values(array_filter([
                    $company,
                    trim($user->first_name.' '.$user->last_name),
                    $phone?->formatted(),
                    $site ? 'Chantier : '.$site->label.' ('.$site->reference.')' : null,
                ]))],
            )
            ->table(
                [['label' => 'Désignation'], ['label' => 'Montant', 'width' => 120, 'align' => 'right']],
                array_map(fn (array $line) => [$line['label'], $this->money((int) $line['amount'])], $metadata['lines']),
            )
            ->totals([['Total payé', $this->money($transaction->amount + $transaction->fees_amount)]])
            ->box('Paiement', [
                'Objet : '.$metadata['label'],
                'Moyen de paiement : '.$transaction->operator->name.' · '.$metadata['phone'],
                'Référence du paiement : '.$transaction->reference,
                $transaction->provider_reference ? 'Référence opérateur : '.$transaction->provider_reference : '',
            ])
            ->paragraph('Reçu émis par O’Chantier pour un paiement Mobile Money confirmé par l’opérateur.', 7.5, true);

        $file = $this->media->storeContent($pdf->render(), $number.'.pdf', 'application/pdf', 'recu', $user);

        return $transaction->receipts()->create([
            'number' => $number,
            'receipt_type' => ReceiptType::Recu,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'issued_to_type' => $profile->getMorphClass(),
            'issued_to_id' => $profile->getKey(),
            'amount' => $transaction->amount + $transaction->fees_amount,
            'media_file_id' => $file->getKey(),
        ]);
    }

    /**
     * Numéro enregistré pour les prochains paiements (« Se souvenir de ce numéro »).
     */
    private function rememberNumber(PromoterProfile $profile, User $user, PaymentOperator $operator, PhoneNumber $phone): PaymentMethod
    {
        $existing = $profile->paymentMethods()->where('operator_id', $operator->getKey())->where('account_number_masked', $phone->masked())->first();

        if ($existing) {
            return $existing;
        }

        $profile->paymentMethods()->update(['is_default' => false]);

        return $profile->paymentMethods()->create([
            'method_type' => PaymentMethodType::MobileMoney,
            'operator_id' => $operator->getKey(),
            'account_holder_name' => trim($user->first_name.' '.$user->last_name) ?: $phone->formatted(),
            'account_number_encrypted' => $phone->e164(),
            'account_number_masked' => $phone->masked(),
            'is_default' => true,
            'status' => PaymentMethodStatus::Actif,
            'created_by_type' => $user->getMorphClass(),
            'created_by_id' => $user->getKey(),
        ]);
    }

    /**
     * Versement suivant d’un paiement flexible, dans l’ordre des versements.
     *
     * @return array<string, mixed>
     */
    private function flexibleInstallment(User $user, string $id): array
    {
        $installment = PaymentInstallment::query()
            ->whereKey($id)
            ->where('promoter_profile_id', $this->access->profile($user)?->getKey())
            ->with('site')
            ->first() ?? throw ValidationException::withMessages(['installment_id' => 'Versement introuvable.']);

        if ($installment->status !== PaymentInstallmentStatus::APayer) {
            throw ValidationException::withMessages(['installment_id' => $installment->status === PaymentInstallmentStatus::Payee ? 'Ce versement est déjà réglé.' : 'Ce versement est annulé.']);
        }

        $previous = PaymentInstallment::query()
            ->where('group_id', $installment->group_id)
            ->where('sequence', '<', $installment->sequence)
            ->where('status', PaymentInstallmentStatus::APayer)
            ->orderBy('sequence')
            ->first();

        if ($previous) {
            throw ValidationException::withMessages(['installment_id' => 'Réglez d’abord le versement '.$previous->sequence.'/'.$previous->installments_count.'.']);
        }

        $short = 'Versement '.$installment->sequence.'/'.$installment->installments_count;

        return [
            'kind' => 'versement',
            'label' => $installment->label.' · '.mb_strtolower($short),
            'amount' => $installment->amount,
            'site' => $installment->site,
            'proposal' => null,
            'schedules' => PaymentSchedule::query()->whereKey($installment->schedule_ids)->orderBy('reference')->get(),
            'installment' => $installment,
            'lines' => [['label' => $short, 'amount' => $installment->amount]],
            'done_text' => $short.' réglé.',
        ];
    }

    /**
     * Répartit $amount sur les échéances, dans l’ordre : une échéance couverte en partie est « partiellement payée ».
     *
     * @param  Collection<int, PaymentSchedule>  $schedules
     */
    private function allocate(PaymentTransaction $transaction, Collection $schedules, int $amount): void
    {
        foreach ($schedules->sortBy('reference') as $schedule) {
            $part = min($amount, $schedule->amount_due - $schedule->amount_paid);

            if ($part <= 0) {
                continue;
            }

            $paid = $schedule->amount_paid + $part;
            $schedule->forceFill(['amount_paid' => $paid, 'status' => $paid >= $schedule->amount_due ? PaymentScheduleStatus::Payee : PaymentScheduleStatus::PartiellementPayee])->save();
            $transaction->allocations()->create(['payment_schedule_id' => $schedule->getKey(), 'amount' => $part]);
            $amount -= $part;
        }
    }

    /**
     * Versements d’un paiement flexible dont le 1er vient d’être réglé.
     *
     * @param  array<string, mixed>  $payable
     * @param  Collection<int, PaymentSchedule>  $schedules
     */
    private function createInstallments(PaymentTransaction $transaction, PromoterProfile $profile, array $payable, Collection $schedules): void
    {
        $group = (string) Str::uuid();

        foreach ($payable['installments'] as $row) {
            $first = $row['sequence'] === 1;

            PaymentInstallment::query()->create([
                'group_id' => $group,
                'promoter_profile_id' => $profile->getKey(),
                'site_id' => $payable['site']->getKey(),
                'kind' => $payable['kind'],
                'proposal_id' => $payable['proposal']?->getKey(),
                'schedule_ids' => $this->keys($schedules),
                'label' => $payable['label'],
                'sequence' => $row['sequence'],
                'installments_count' => count($payable['installments']),
                'amount' => $row['amount'],
                'due_date' => $row['due_date'],
                'status' => $first ? PaymentInstallmentStatus::Payee : PaymentInstallmentStatus::APayer,
                'transaction_id' => $first ? $transaction->getKey() : null,
                'paid_at' => $first ? now() : null,
            ]);
        }
    }

    /**
     * Ligne « Versement 2/3 » de « Paiements » ; seul le prochain versement à régler est payable.
     *
     * @return array<string, mixed>
     */
    private function installmentRow(PaymentInstallment $installment, bool $isNext): array
    {
        $paid = $installment->status === PaymentInstallmentStatus::Payee;
        $due = CarbonImmutable::parse($installment->due_date);
        $today = CarbonImmutable::today();
        $transaction = $installment->transaction;
        $receipt = $transaction?->receipts->first();
        $short = 'Versement '.$installment->sequence.'/'.$installment->installments_count;
        $state = match (true) {
            $paid => 'effectue',
            $due->lessThan($today) => 'en_retard',
            $due->equalTo($today) => 'a_payer',
            default => 'a_venir',
        };

        return [
            'key' => 'installment:'.$installment->id,
            'target' => ['installment_id' => $installment->id],
            'kind' => ['value' => 'versement', 'label' => 'Versement'],
            'short' => $short,
            'title' => $short.' · '.$installment->site->label,
            'site' => ['id' => $installment->site->id, 'title' => $installment->site->label],
            'reservation_id' => $installment->proposal?->offer_id,
            'who' => $installment->label,
            'amount' => $installment->amount,
            'status' => ['value' => $state, 'label' => self::STATES[$state]],
            'due_date' => $due->toDateString(),
            'when' => $paid ? 'Payé le '.$this->date(CarbonImmutable::parse($installment->paid_at)) : 'Échéance le '.$this->date($due),
            'installment' => ['group_id' => $installment->group_id, 'sequence' => $installment->sequence, 'count' => $installment->installments_count],
            'paid_at' => $installment->paid_at?->toIso8601String(),
            'method' => $transaction?->operator?->name,
            'transaction_reference' => $transaction?->reference,
            'receipt' => $receipt ? ['number' => $receipt->number, 'url' => $receipt->mediaFile ? $this->media->temporaryUrl($receipt->mediaFile) : null] : null,
            'can_pay' => ! $paid && $isNext,
        ];
    }

    private function history(PaymentTransaction $transaction, ?PaymentTransactionStatus $from, PaymentTransactionStatus $to, ?User $user, TransactionStatusSource $source = TransactionStatusSource::Api, ?string $webhookEventId = null): void
    {
        $transaction->statusHistories()->create(['from_status' => $from, 'to_status' => $to, 'source' => $source, 'webhook_event_id' => $webhookEventId, 'actor_id' => $user?->getKey()]);
    }

    /**
     * @param  Collection<int, PaymentSchedule>  $schedules
     * @return list<string>
     */
    private function keys(Collection $schedules): array
    {
        return $schedules->map(fn (PaymentSchedule $schedule) => $schedule->getKey())->values()->all();
    }

    /**
     * « 5 jours, du 14 déc. au 18 déc. »
     */
    private function weekSpan(PaymentSchedule $schedule): string
    {
        $start = CarbonImmutable::parse($schedule->period_start);
        $end = CarbonImmutable::parse($schedule->period_end);
        $days = (int) $start->diffInDays($end) + 1;

        return $days.' jour'.($days > 1 ? 's' : '').', du '.$this->shortDate($start).' au '.$this->shortDate($end);
    }

    private function shortDate(CarbonImmutable $date): string
    {
        return $date->locale('fr')->translatedFormat('j M');
    }

    private function date(CarbonImmutable $date): string
    {
        return $date->locale('fr')->translatedFormat('j M Y');
    }
}
