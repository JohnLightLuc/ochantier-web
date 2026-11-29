<?php

namespace App\Http\Resources\V1\Contractor;

use App\Enums\PaymentTransactionStatus;
use App\Http\Resources\V1\Resource;
use App\Models\PaymentTransaction;
use Illuminate\Http\Request;

/**
 * Paiement Mobile Money de l’application Pro (acompte, échéance, abonnement) : statut, montants, ce que le payeur
 * doit faire tant qu’il est en attente (next_action), et ce qui est payé pour y revenir.
 *
 * @mixin PaymentTransaction
 */
class PaymentTransactionResource extends Resource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $succeeded = $this->status === PaymentTransactionStatus::Reussie;
        $open = in_array($this->status, [PaymentTransactionStatus::Initiee, PaymentTransactionStatus::EnAttente], true);

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'purpose' => $this->status($this->purpose),
            'status' => $this->status($this->status),
            'label' => $this->metadata['label'] ?? null,
            'amount' => $this->amount,
            'fees_amount' => $this->fees_amount,
            'total' => $this->amount + $this->fees_amount,
            'lines' => $this->metadata['lines'] ?? [],
            'operator' => $this->operator?->only(['code', 'name']),
            'phone' => $this->metadata['phone'] ?? null,
            'failure_message' => $this->failure_message,
            'message' => self::message($this->resource),
            'next_action' => $this->status === PaymentTransactionStatus::EnAttente ? ($this->metadata['next_action'] ?? null) : null,
            'settlement' => $this->metadata['settlement']['status'] ?? ($succeeded ? 'applique' : null),
            'expires_at' => $open ? $this->expires_at?->toIso8601String() : null,
            'target' => [
                'kind' => $this->metadata['kind'] ?? null,
                'site_id' => $this->metadata['site_id'] ?? null,
                'staffing_request_id' => $this->metadata['staffing_request_id'] ?? null,
                'staffing_installment_id' => $this->metadata['staffing_installment_id'] ?? null,
                'subscription_invoice_id' => $this->metadata['subscription_invoice_id'] ?? null,
            ],
            'initiated_at' => $this->initiated_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }

    /**
     * Message à afficher : $done pour un paiement réussi et appliqué, $failed pour un paiement refusé.
     */
    public static function message(PaymentTransaction $transaction, ?string $done = null, ?string $failed = null): string
    {
        return match ($transaction->status) {
            PaymentTransactionStatus::Reussie => isset($transaction->metadata['settlement'])
                ? 'Paiement reçu, mais il n’a pas pu être appliqué. Notre équipe vous contacte pour le remboursement.'
                : ($done ?? 'Paiement réussi.'),
            PaymentTransactionStatus::EnAttente => ($transaction->metadata['next_action']['type'] ?? null) === 'open_url'
                ? 'Terminez le paiement sur la page de votre opérateur.'
                : 'Validez le paiement sur votre téléphone.',
            PaymentTransactionStatus::Initiee => 'Paiement en cours de vérification. Vous serez notifié dès qu’il sera confirmé.',
            PaymentTransactionStatus::Expiree => 'La demande de paiement a expiré. Vous n’avez pas été débité.',
            default => $failed ?? $transaction->failure_message ?? 'Le paiement n’a pas abouti. Vous pouvez réessayer.',
        };
    }

    /**
     * Code HTTP de la réponse à une demande de paiement : 201 réussi, 202 en attente ou en vérification, 200 sinon.
     */
    public static function httpStatus(PaymentTransaction $transaction): int
    {
        return match ($transaction->status) {
            PaymentTransactionStatus::Reussie => 201,
            PaymentTransactionStatus::Initiee, PaymentTransactionStatus::EnAttente => 202,
            default => 200,
        };
    }
}
