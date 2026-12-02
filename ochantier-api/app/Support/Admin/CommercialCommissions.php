<?php

namespace App\Support\Admin;

use App\Enums\CommercialEarningEvent;
use App\Enums\EarningCalculation;
use App\Enums\ParameterStatus;
use App\Models\Admin;
use App\Models\CommercialEarningRule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Commission du commercial par ouvrier validé (montant fixe), réglée dans les Paramètres du Back Office.
 *
 * Comme les taux : un montant se propose avec une date d’effet et se valide par une autre personne. La règle en place
 * s’arrête à la date d’effet de la nouvelle. Une commission déjà estimée garde son montant.
 */
class CommercialCommissions
{
    /**
     * @return array{current: int|null, pending: list<array<string, mixed>>, history: list<array<string, mixed>>}
     */
    public function overview(): array
    {
        $now = now();
        $rows = $this->rules()->with(['createdByAdmin', 'approvedByAdmin'])->latest('effective_from')->latest('created_at')->get();
        $current = $rows->first(fn (CommercialEarningRule $rule) => $rule->status === ParameterStatus::Actif && $rule->effective_from <= $now && ($rule->effective_to === null || $rule->effective_to > $now));
        $row = fn (CommercialEarningRule $rule) => [
            'id' => $rule->id,
            'amount' => (int) $rule->amount,
            'status' => ['value' => $rule->status->value, 'label' => $rule->status->label()],
            'effective_from' => $rule->effective_from?->toIso8601String(),
            'effective_to' => $rule->effective_to?->toIso8601String(),
            'reason' => $rule->reason,
            'by' => $rule->createdByAdmin?->fullName(),
            'by_id' => $rule->created_by_admin_id,
            'approved_by' => $rule->approvedByAdmin?->fullName(),
        ];

        return [
            'current' => $current ? (int) $current->amount : null,
            'pending' => $rows->where('status', ParameterStatus::EnAttenteApprobation)->map($row)->values()->all(),
            'history' => $rows->where('status', '!=', ParameterStatus::EnAttenteApprobation)->take(20)->map($row)->values()->all(),
        ];
    }

    /**
     * @param  array{amount: int|string, effective_from: string, reason: string}  $data
     */
    public function propose(array $data, Admin $admin, Request $request): CommercialEarningRule
    {
        return DB::transaction(function () use ($data, $admin, $request): CommercialEarningRule {
            $this->ensure(! $this->rules()->where('status', ParameterStatus::EnAttenteApprobation)->lockForUpdate()->exists(), 'Une proposition attend déjà sa validation pour la commission des commerciaux.');

            $rule = CommercialEarningRule::query()->create([
                'event_type' => CommercialEarningEvent::OuvrierValide,
                'calculation' => EarningCalculation::MontantFixe,
                'amount' => (int) $data['amount'],
                'effective_from' => CarbonImmutable::parse($data['effective_from'])->startOfDay(),
                'reason' => $data['reason'],
                'status' => ParameterStatus::EnAttenteApprobation,
                'created_by_admin_id' => $admin->getKey(),
            ]);
            AdminAudit::record($admin, 'settings', 'settings.commercial_commission_proposed', $request, $rule, null, ['amount' => $rule->amount, 'effective_from' => $data['effective_from'], 'reason' => $data['reason']]);

            return $rule;
        });
    }

    /**
     * Une date d’effet déjà passée s’applique dès la validation.
     */
    public function approve(CommercialEarningRule $rule, Admin $admin, Request $request): void
    {
        DB::transaction(function () use ($rule, $admin, $request): void {
            $rule = $this->rules()->lockForUpdate()->findOrFail($rule->getKey());
            $this->ensure($rule->status === ParameterStatus::EnAttenteApprobation, 'Cette proposition est déjà traitée.');
            $this->ensure($rule->created_by_admin_id !== $admin->getKey(), 'Une autre personne doit valider cette commission.');

            $from = CarbonImmutable::parse($rule->effective_from)->max(now());
            $previous = $this->rules()->where('status', ParameterStatus::Actif)->whereNull('effective_to')->lockForUpdate()->latest('effective_from')->first();
            $this->ensure($previous === null || CarbonImmutable::parse($previous->effective_from)->lessThan($from), 'Une commission plus récente est déjà programmée.');

            $previous?->update(['effective_to' => $from]);
            $rule->update(['status' => ParameterStatus::Actif, 'effective_from' => $from, 'approved_by_admin_id' => $admin->getKey()]);
            AdminAudit::record($admin, 'settings', 'settings.commercial_commission_approved', $request, $rule, ['amount' => $previous?->amount], ['amount' => $rule->amount, 'effective_from' => $from->toIso8601String()]);
        });
    }

    public function refuse(CommercialEarningRule $rule, string $reason, Admin $admin, Request $request): void
    {
        $this->ensure($rule->status === ParameterStatus::EnAttenteApprobation, 'Cette proposition est déjà traitée.');

        $rule->update(['status' => ParameterStatus::Refuse]);
        AdminAudit::record($admin, 'settings', 'settings.commercial_commission_refused', $request, $rule, null, ['amount' => $rule->amount, 'reason' => $reason]);
    }

    /**
     * @return Builder<CommercialEarningRule>
     */
    private function rules(): Builder
    {
        return CommercialEarningRule::query()->where('event_type', CommercialEarningEvent::OuvrierValide);
    }

    /**
     * Refus métier sous la clé « pricing », affiché en message par le Back Office comme ceux des taux.
     */
    private function ensure(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['pricing' => $message]);
        }
    }
}
