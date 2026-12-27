<?php

namespace App\Http\Requests\V1\Promoter;

use App\Http\Requests\V1\PhoneFields;
use App\Models\PaymentOperator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Paiement Mobile Money (« Payer ») ou son devis : ce qui est réglé (acompte d’une proposition, échéances, versement
 * d’un paiement flexible, formule d’abonnement ou facture de renouvellement), l’opérateur et, pour payer, le numéro
 * qui reçoit la demande de paiement. installments (2 ou 3) règle un acompte ou des échéances en plusieurs fois.
 * refused_trade_ids accompagne la commande des devis (quote_bid_ids) : les corps de métier auxquels le promoteur renonce.
 */
class PaymentRequest extends FormRequest
{
    use PhoneFields;

    private ?PaymentOperator $operatorModel = null;

    /**
     * Ce que l’on peut payer : une seule cible par paiement.
     */
    private const TARGETS = ['proposal_id', 'schedule_ids', 'installment_id', 'plan_code', 'subscription_invoice_id', 'quote_bid_ids', 'contractor_bid_id'];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $paying = $this->routeIs('*.payments.store');

        return [
            'proposal_id' => ['nullable', 'uuid'],
            'schedule_ids' => ['nullable', 'array', 'min:1', 'max:20'],
            'schedule_ids.*' => ['uuid', 'distinct'],
            'installment_id' => ['nullable', 'uuid'],
            'plan_code' => ['nullable', 'string', 'max:30'],
            'subscription_invoice_id' => ['nullable', 'uuid'],
            'contractor_bid_id' => ['nullable', 'uuid'],
            'quote_bid_ids' => ['nullable', 'array', 'min:1', 'max:20'],
            'quote_bid_ids.*' => ['uuid', 'distinct'],
            'refused_trade_ids' => ['nullable', 'array', 'max:20'],
            'refused_trade_ids.*' => ['uuid', 'distinct'],
            'installments' => ['sometimes', 'integer', 'in:1,2,3'],
            'operator_code' => ['required', 'string', Rule::exists('payment_operators', 'code')->where('is_active', true)->where('supports_collection', true)],
            ...($paying ? $this->phoneRules() : []),
            'remember_number' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $targets = collect(self::TARGETS)->filter(fn (string $key) => $this->filled($key));

                if ($this->refusedTradeIds() !== [] && (! $targets->contains('quote_bid_ids') || $this->input('quote_bid_ids') === [])) {
                    $validator->errors()->add('refused_trade_ids', $targets->diff(['quote_bid_ids'])->isEmpty()
                        ? 'Choisissez au moins un corps de métier. Pour tout refuser, annulez la demande de devis.'
                        : 'Seule une commande de devis peut refuser des corps de métier.');
                } elseif ($targets->count() !== 1) {
                    $validator->errors()->add($targets->first() ?? 'proposal_id', $targets->isEmpty()
                        ? 'Indiquez ce que vous payez : proposal_id (acompte), schedule_ids (échéances), installment_id (versement), plan_code (formule), subscription_invoice_id (facture d’abonnement) quote_bid_ids (commande des devis) ou contractor_bid_id (acompte de l’offre contractuelle).'
                        : 'Payez une seule chose à la fois.');
                }

                if ($this->installments() > 1 && ! $targets->intersect(['proposal_id', 'schedule_ids', 'contractor_bid_id'])->count()) {
                    $validator->errors()->add('installments', 'Seuls un acompte ou des échéances peuvent être réglés en plusieurs fois.');
                }

                $operator = $this->operator();
                $phone = $this->phoneNumber();

                if ($operator?->number_pattern && $phone?->dialCode === '225' && ! $validator->errors()->has('phone_number') && ! preg_match('/'.$operator->number_pattern.'/', $phone->number)) {
                    $validator->errors()->add('phone_number', 'Ce numéro n’est pas un numéro '.$operator->name.'.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->phoneMessages(),
            'installments.in' => 'Payez en 1, 2 ou 3 fois.',
            'installments.integer' => 'Payez en 1, 2 ou 3 fois.',
            'operator_code.required' => 'Choisissez un moyen de paiement.',
            'operator_code.exists' => 'Moyen de paiement indisponible.',
        ];
    }

    public function operator(): ?PaymentOperator
    {
        return $this->operatorModel ??= PaymentOperator::query()->where('code', (string) $this->input('operator_code'))->first();
    }

    /**
     * Ce qui est payé. Les métiers refusés n’y figurent que s’il y en a : ils sont ainsi gardés avec le paiement et
     * comptent dans son empreinte.
     *
     * @return array{proposal_id?: string, schedule_ids?: list<string>, installment_id?: string, plan_code?: string, subscription_invoice_id?: string, quote_bid_ids?: list<string>, refused_trade_ids?: list<string>, contractor_bid_id?: string}
     */
    public function target(): array
    {
        if ($this->filled('schedule_ids')) {
            return ['schedule_ids' => array_values((array) $this->input('schedule_ids'))];
        }

        if ($this->filled('quote_bid_ids')) {
            $refused = $this->refusedTradeIds();

            return ['quote_bid_ids' => array_values((array) $this->input('quote_bid_ids')), ...($refused === [] ? [] : ['refused_trade_ids' => $refused])];
        }

        $key = collect(self::TARGETS)->first(fn (string $key) => $this->filled($key));

        return [$key => (string) $this->input($key)];
    }

    /**
     * @return list<string>
     */
    private function refusedTradeIds(): array
    {
        return array_values((array) $this->input('refused_trade_ids'));
    }

    /**
     * Empreinte de la demande de paiement : ce qui est payé, l’opérateur, le numéro et le nombre de versements. Une
     * clé d’idempotence ne vaut que pour une même empreinte.
     */
    public function fingerprint(): string
    {
        $target = $this->target();

        foreach ($target as $key => $value) {
            if (is_array($value)) {
                sort($value);
                $target[$key] = $value;
            }
        }

        return hash('sha256', (string) json_encode([$target, (string) $this->input('operator_code'), $this->phoneNumber()?->e164(), $this->installments()]));
    }

    /**
     * Nombre de versements demandé (paiement flexible), 1 par défaut.
     */
    public function installments(): int
    {
        return (int) ($this->input('installments') ?: 1);
    }
}
