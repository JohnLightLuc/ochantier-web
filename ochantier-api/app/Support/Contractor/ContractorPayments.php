<?php

namespace App\Support\Contractor;

use App\Enums\PaymentTransactionDirection;
use App\Enums\PaymentTransactionPurpose;
use App\Enums\PaymentTransactionStatus;
use App\Enums\TransactionStatusSource;
use App\Models\Contractor;
use App\Models\PaymentOperator;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Support\Payments\GatewayResult;
use App\Support\Payments\PaymentGateway;
use App\Support\Payments\PaymentHolds;
use App\Support\PhoneNumber;
use App\Support\Pricing\PricingRules;
use App\Support\Promoter\PromoterPayments;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Paiements Mobile Money de l’entrepreneur : acompte et échéances d’une recherche d’effectifs, abonnement.
 *
 * Comme pour le promoteur, la demande est enregistrée avant l’appel au prestataire et l’élément payé est retenu le
 * temps du paiement. Le paiement peut aboutir aussitôt (prestataire simulé), rester en attente de validation sur le
 * téléphone ou sur la page de l’opérateur, ou rester sans issue connue (prestataire injoignable) : il est alors
 * conclu par le webhook ou par la vérification planifiée. Ce qui est payé est décrit par sa cible (metadata.kind et
 * identifiants), revérifiée puis appliquée une seule fois à l’encaissement ; un encaissement qui ne peut plus être
 * appliqué est « réussi, non appliqué » et signalé pour remboursement.
 */
class ContractorPayments
{
    /**
     * Cibles d’un paiement : kind => identifiant retenu le temps du paiement [type de retenue, clé de metadata].
     *
     * @var array<string, array{0: string, 1: string|null}>
     */
    private const TARGETS = [
        'acompte' => ['staffing_request', 'staffing_request_id'],
        'echeance' => ['staffing_installment', 'staffing_installment_id'],
        'abonnement' => ['contractor_subscription', null],
    ];

    public function __construct(private PaymentGateway $gateway, private PricingRules $pricing, private PaymentHolds $holds) {}

    /**
     * Opérateurs proposés au paiement : actifs et ouverts à l’encaissement.
     *
     * @return list<array<string, mixed>>
     */
    public function operators(): array
    {
        return PaymentOperator::query()->where('is_active', true)->where('supports_collection', true)->orderBy('sort_order')->orderBy('created_at')->get()
            ->map(fn (PaymentOperator $operator) => $operator->forPayer())->values()->all();
    }

    public function operator(string $code): PaymentOperator
    {
        return PaymentOperator::query()->where('code', $code)->where('is_active', true)->where('supports_collection', true)->first()
            ?? throw ValidationException::withMessages(['operator_code' => 'Choisissez un opérateur Mobile Money.']);
    }

    /**
     * Détail du montant avec l’opérateur choisi.
     *
     * @param  list<array{label: string, amount: int}>  $lines
     * @return array{lines: list<array{label: string, amount: int}>, amount: int, fees: int, total: int, fee_percent: float}
     */
    public function quote(array $lines, int $amount, PaymentOperator $operator): array
    {
        $percent = (float) $operator->collection_fee_percent;
        $fees = $this->pricing->operatorFee($amount, $percent);

        return [
            'lines' => [...$lines, ['label' => 'Frais opérateur '.$operator->name.' '.rtrim(rtrim(number_format($percent, 2, ',', ''), '0'), ',').' %', 'amount' => $fees]],
            'amount' => $amount,
            'fees' => $fees,
            'total' => $amount + $fees,
            'fee_percent' => $percent,
        ];
    }

    /**
     * Paiement déjà demandé par ce compte avec cette clé d’idempotence, jamais celui d’un autre.
     */
    public function requested(Contractor $contractor, string $idempotencyKey): ?PaymentTransaction
    {
        return PaymentTransaction::query()
            ->where('idempotency_key', $idempotencyKey)
            ->where('payer_type', $contractor->getMorphClass())
            ->where('payer_id', $contractor->getKey())
            ->first();
    }

    /**
     * Refuse de préparer un paiement (facture…) si un autre paiement de cet élément est déjà en cours.
     *
     * @param  array{kind: string}&array<string, mixed>  $target
     */
    public function ensureNotInProgress(Contractor $contractor, array $target): void
    {
        if ($this->holds->isHeld(...$this->heldTarget($contractor, $target))) {
            throw ValidationException::withMessages(['payment' => 'Un paiement est déjà en cours pour cet élément. Patientez quelques instants avant de réessayer.']);
        }
    }

    /**
     * Demande le paiement. Une même clé d’idempotence renvoie le paiement déjà demandé ; un second paiement du même
     * élément est refusé tant que le premier n’a pas abouti, échoué ou expiré.
     *
     * @param  list<array{label: string, amount: int}>  $lines
     * @param  array{kind: string}&array<string, mixed>  $target  Ce qui est payé (kind : acompte, echeance, abonnement) et ses identifiants.
     * @param  array<string, mixed>  $attributes  Colonnes du paiement (facture d’abonnement…).
     */
    public function pay(Contractor $contractor, User $user, string $label, array $lines, int $amount, PaymentOperator $operator, PhoneNumber $phone, string $idempotencyKey, array $target, PaymentTransactionPurpose $purpose = PaymentTransactionPurpose::Effectifs, array $attributes = []): PaymentTransaction
    {
        if ($existing = $this->requested($contractor, $idempotencyKey)) {
            return $existing;
        }

        $quote = $this->quote($lines, $amount, $operator);
        $holder = $this->holds->holder($contractor->getMorphClass(), (string) $contractor->getKey(), $idempotencyKey);
        $this->holds->acquire([$this->heldTarget($contractor, $target)], $holder);

        try {
            $transaction = DB::transaction(fn (): PaymentTransaction => $this->initiate($contractor, $user, $label, $quote, $operator, $phone, $idempotencyKey, $target, $purpose, $attributes));
        } catch (UniqueConstraintViolationException $exception) {
            $this->holds->release($holder);

            if (! str_contains($exception->getMessage(), 'payment_transactions_idempotency_key_unique')) {
                throw $exception;
            }

            // La même clé vient d’être enregistrée par une requête simultanée de ce compte, ou appartient à un autre.
            return $this->requested($contractor, $idempotencyKey)
                ?? throw ValidationException::withMessages(['idempotency_key' => 'Cette clé d’idempotence est déjà utilisée.']);
        } catch (Throwable $exception) {
            $this->holds->release($holder);

            throw $exception;
        }

        $this->holds->attach($holder, $transaction);

        try {
            $result = $this->gateway->collect($operator, $phone, $quote['total'], $transaction->reference);
        } catch (Throwable $exception) {
            // Issue inconnue, jamais un échec : le paiement reste ouvert, retenu, et sera vérifié auprès du prestataire.
            report($exception);

            return $transaction->refresh();
        }

        return $this->resolve($transaction, $result, TransactionStatusSource::Api, $user);
    }

    /**
     * Applique à un paiement l’issue annoncée par le prestataire (réponse à la demande, webhook ou vérification) :
     * réussi, il est appliqué une seule fois ; en attente, il reste ouvert ; échoué, il est clos. Un paiement déjà
     * clos ne change plus, sauf un paiement expiré ou échoué que le prestataire confirme avoir encaissé.
     */
    public function resolve(PaymentTransaction $transaction, GatewayResult $result, TransactionStatusSource $source, ?User $actor = null, ?string $webhookEventId = null): PaymentTransaction
    {
        return DB::transaction(function () use ($transaction, $result, $source, $actor, $webhookEventId): PaymentTransaction {
            $locked = PaymentTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());
            $from = $locked->status;
            $status = PaymentTransactionStatus::from($result->status);
            $late = in_array($from, [PaymentTransactionStatus::Expiree, PaymentTransactionStatus::Echouee], true) && $status === PaymentTransactionStatus::Reussie;

            if (! in_array($from, PromoterPayments::OPEN, true) && ! $late) {
                return $locked;
            }

            return match ($status) {
                PaymentTransactionStatus::Reussie => $this->confirm($locked, $from, $result, $source, $actor, $webhookEventId),
                PaymentTransactionStatus::EnAttente => $this->wait($locked, $from, $result, $source, $webhookEventId),
                default => $this->close($locked, $from, PaymentTransactionStatus::Echouee, $source, $result, $webhookEventId),
            };
        });
    }

    /**
     * Vérifie auprès du prestataire les paiements ouverts des entrepreneurs dont l’heure de vérification est passée,
     * puis expire ceux qu’il dit toujours en attente après leur date d’expiration. Deux exécutions simultanées ne
     * prennent pas les mêmes paiements.
     *
     * @return array{checked: int, succeeded: int, failed: int, expired: int, pending: int}
     */
    public function reconcile(int $limit = 50): array
    {
        $ids = DB::transaction(function () use ($limit): array {
            $due = PaymentTransaction::query()
                ->where('direction', PaymentTransactionDirection::Encaissement)
                ->where('payer_type', (new Contractor)->getMorphClass())
                ->whereIn('status', PromoterPayments::OPEN)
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
        if ($transaction->check_attempts >= PromoterPayments::CHECKS_BEFORE_ALERT) {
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

                return in_array($locked->status, PromoterPayments::OPEN, true)
                    ? $this->close($locked, $locked->status, PaymentTransactionStatus::Expiree, TransactionStatusSource::Rapprochement)
                    : $locked;
            });
        }

        return $this->resolve($transaction, $result, TransactionStatusSource::Rapprochement);
    }

    /**
     * Paiement encaissé : ce qui est payé est revérifié puis appliqué. S’il ne peut plus l’être (offre déjà réglée,
     * ouvrier réservé ailleurs, facture modifiée), l’argent a quand même été reçu : le paiement est « réussi », marqué
     * non appliqué et signalé pour remboursement.
     */
    private function confirm(PaymentTransaction $transaction, PaymentTransactionStatus $from, GatewayResult $result, TransactionStatusSource $source, ?User $actor, ?string $webhookEventId): PaymentTransaction
    {
        $user = $actor ?? User::query()->find($transaction->initiated_by_id);
        $completed = [
            'status' => PaymentTransactionStatus::Reussie,
            'provider_reference' => $result->providerReference ?? $transaction->provider_reference,
            'completed_at' => now(),
            'next_check_at' => null,
        ];

        try {
            DB::transaction(function () use ($transaction, $user, $completed, $from, $source, $webhookEventId): void {
                if (! $user) {
                    throw ValidationException::withMessages(['payment' => 'Le compte qui a payé est introuvable.']);
                }

                $this->settle($transaction, $user);
                $transaction->forceFill($completed)->save();
                $this->history($transaction, $from, PaymentTransactionStatus::Reussie, $source === TransactionStatusSource::Api ? $user : null, $source, $webhookEventId);
            });
        } catch (ValidationException $exception) {
            $reason = (string) collect($exception->errors())->flatten()->first();
            $transaction->forceFill([...$completed, 'metadata' => [...$transaction->metadata, 'settlement' => ['status' => 'non_applique', 'reason' => $reason]]])->save();
            $this->history($transaction, $from, PaymentTransactionStatus::Reussie, null, $source, $webhookEventId);
            Log::critical('Paiement encaissé non appliqué : remboursement à traiter', ['reference' => $transaction->reference, 'montant' => $transaction->amount + $transaction->fees_amount, 'raison' => $reason]);
        }

        $this->holds->releaseFor($transaction);

        return $transaction->refresh();
    }

    /**
     * Applique ce qui est payé, d’après la cible enregistrée avec la demande.
     */
    private function settle(PaymentTransaction $transaction, User $user): void
    {
        match ($transaction->metadata['kind'] ?? null) {
            'acompte' => app(ContractorStaffing::class)->settleDeposit($transaction, $user),
            'echeance' => app(ContractorStaffing::class)->settleInstallment($transaction),
            'abonnement' => app(ContractorSubscriptions::class)->settlePayment($transaction),
            default => throw ValidationException::withMessages(['payment' => 'Ce paiement ne peut pas être appliqué automatiquement.']),
        };
    }

    /**
     * Paiement en attente de validation : il reste ouvert et retenu jusqu’à son expiration.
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
     * Enregistre la demande de paiement, avant tout appel au prestataire. Elle sera vérifiée auprès de lui si son
     * issue n’est pas connue aussitôt.
     *
     * @param  array{lines: list<array{label: string, amount: int}>, amount: int, fees: int, total: int, fee_percent: float}  $quote
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $attributes
     */
    private function initiate(Contractor $contractor, User $user, string $label, array $quote, PaymentOperator $operator, PhoneNumber $phone, string $idempotencyKey, array $target, PaymentTransactionPurpose $purpose, array $attributes): PaymentTransaction
    {
        $transaction = PaymentTransaction::query()->create([
            'reference' => sprintf('PAY-%s-%06d', now()->format('Y'), DB::scalar("SELECT nextval('payment_transaction_reference_seq')")),
            'direction' => PaymentTransactionDirection::Encaissement,
            'purpose' => $purpose,
            ...$attributes,
            'payer_type' => $contractor->getMorphClass(),
            'payer_id' => $contractor->getKey(),
            'payee_type' => 'plateforme',
            'operator_id' => $operator->getKey(),
            'provider' => $operator->provider,
            'idempotency_key' => $idempotencyKey,
            'amount' => $quote['amount'],
            'fees_amount' => $quote['fees'],
            'status' => PaymentTransactionStatus::Initiee,
            'expires_at' => now()->addMinutes(PaymentHolds::HOLD_MINUTES),
            'next_check_at' => now()->addMinutes(2),
            'initiated_by_type' => $user->getMorphClass(),
            'initiated_by_id' => $user->getKey(),
            'metadata' => [...$target, 'label' => $label, 'phone' => $phone->masked(), 'lines' => $quote['lines']],
        ]);
        $this->history($transaction, null, PaymentTransactionStatus::Initiee, $user);

        return $transaction;
    }

    /**
     * Élément retenu le temps du paiement : [type, identifiant]. L’abonnement est retenu pour tout le compte, afin
     * que deux formules ne soient pas payées en même temps.
     *
     * @param  array<string, mixed>  $target
     * @return array{0: string, 1: string}
     */
    private function heldTarget(Contractor $contractor, array $target): array
    {
        [$type, $key] = self::TARGETS[$target['kind'] ?? ''] ?? throw ValidationException::withMessages(['payment' => 'Ce paiement ne peut pas être demandé.']);

        return [$type, (string) ($key === null ? $contractor->getKey() : $target[$key])];
    }

    private function history(PaymentTransaction $transaction, ?PaymentTransactionStatus $from, PaymentTransactionStatus $to, ?User $user, TransactionStatusSource $source = TransactionStatusSource::Api, ?string $webhookEventId = null): void
    {
        $transaction->statusHistories()->create(['from_status' => $from, 'to_status' => $to, 'source' => $source, 'webhook_event_id' => $webhookEventId, 'actor_id' => $user?->getKey()]);
    }
}
