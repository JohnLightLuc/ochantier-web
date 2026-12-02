<?php

namespace App\Http\Controllers\Api\V1\Admin\Settings;

use App\Enums\PricingVariable;
use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Admin\Promoter\PromoterReasonRequest;
use App\Models\CommercialEarningRule;
use App\Models\PricingParameter;
use App\Models\Trade;
use App\Support\Admin\CommercialCommissions;
use App\Support\Admin\PlatformSettings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Paramètres : réglages, commissions (taux et commission des commerciaux), barème de matching, métiers et état des connexions.
 */
class SettingsController extends Controller
{
    /**
     * Métier : libellé et tarif journalier de référence (FCFA, commission ouvrier incluse), facultatif.
     */
    private const TRADE_RULES = [
        'label' => ['required', 'string', 'max:120'],
        'reference_rate' => ['nullable', 'integer', 'min:1000', 'max:1000000'],
    ];

    private const TRADE_MESSAGES = [
        'label.required' => 'Indiquez le métier.',
        'reference_rate.integer' => 'Saisissez un montant en FCFA, sans espace ni décimale.',
        'reference_rate.min' => 'Le tarif de référence doit être d’au moins 1 000 FCFA.',
        'reference_rate.max' => 'Le tarif de référence ne peut pas dépasser 1 000 000 FCFA.',
    ];

    public function __construct(private PlatformSettings $settings, private CommercialCommissions $commissions) {}

    public function show(): JsonResponse
    {
        return ApiResponse::success($this->settings->overview());
    }

    public function saveValue(PromoterReasonRequest $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', Rule::in(array_keys(PlatformSettings::FIELDS))], 'value' => ['required']], ['value.required' => 'Saisissez une valeur.']);
        $this->settings->saveValue($data['key'], $data['value'], $request->reason(), $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Réglage enregistré.');
    }

    public function proposeRate(PromoterReasonRequest $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', Rule::enum(PricingVariable::class)],
            'value' => ['required', 'numeric', 'min:0', 'max:100'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ], ['value.*' => 'Saisissez un pourcentage entre 0 et 100.', 'effective_from.*' => 'Choisissez une date à venir.']);

        $this->settings->proposeRate([...$data, 'reason' => $request->reason()], $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Taux proposé : une autre personne doit le valider.', 201);
    }

    public function approveRate(Request $request, string $rateId): JsonResponse
    {
        $this->settings->approveRate(PricingParameter::query()->findOrFail($rateId), $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Taux validé. Les missions déjà confirmées gardent leur taux figé.');
    }

    public function refuseRate(PromoterReasonRequest $request, string $rateId): JsonResponse
    {
        $this->settings->refuseRate(PricingParameter::query()->findOrFail($rateId), $request->reason(), $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Proposition refusée.');
    }

    /**
     * Commission du commercial par ouvrier validé (FCFA, montant fixe).
     */
    public function proposeCommission(PromoterReasonRequest $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:100', 'max:10000000'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ], ['amount.*' => 'Saisissez un montant en FCFA entre 100 et 10 000 000, sans espace ni décimale.', 'effective_from.*' => 'Choisissez une date à venir.']);

        $this->commissions->propose([...$data, 'reason' => $request->reason()], $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Commission proposée : une autre personne doit la valider.', 201);
    }

    public function approveCommission(Request $request, string $ruleId): JsonResponse
    {
        $this->commissions->approve(CommercialEarningRule::query()->findOrFail($ruleId), $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Commission validée. Les dossiers déjà soumis gardent leur montant.');
    }

    public function refuseCommission(PromoterReasonRequest $request, string $ruleId): JsonResponse
    {
        $this->commissions->refuse(CommercialEarningRule::query()->findOrFail($ruleId), $request->reason(), $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Proposition refusée.');
    }

    public function saveMatching(PromoterReasonRequest $request): JsonResponse
    {
        $data = $request->validate([
            'weights' => ['required', 'array'],
            'weights.*' => ['required', 'integer', 'min:0', 'max:100'],
            'radius' => ['required', 'integer', 'min:1', 'max:500'],
            'radius_max' => ['required', 'integer', 'min:1', 'max:500'],
            'tolerance_max' => ['required', 'integer', 'min:0', 'max:100'],
        ]);

        $this->settings->saveMatching([...$data, 'reason' => $request->reason()], $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Nouveau barème en place pour les prochains matchings.');
    }

    public function storeTrade(Request $request): JsonResponse
    {
        $data = $request->validate(self::TRADE_RULES, self::TRADE_MESSAGES);
        $this->settings->createTrade($data['label'], $this->rate($data), $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Métier ajouté.', 201);
    }

    public function updateTrade(Request $request, string $tradeId): JsonResponse
    {
        $data = $request->validate(self::TRADE_RULES, self::TRADE_MESSAGES);
        $this->settings->updateTrade(Trade::query()->findOrFail($tradeId), $data['label'], $this->rate($data), array_key_exists('reference_rate', $data), $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Métier mis à jour.');
    }

    public function toggleTrade(Request $request, string $tradeId): JsonResponse
    {
        $this->settings->toggleTrade(Trade::query()->findOrFail($tradeId), $request->user(), $request);

        return ApiResponse::success($this->settings->overview(), 'Métier mis à jour.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function rate(array $data): ?int
    {
        return isset($data['reference_rate']) && $data['reference_rate'] !== '' ? (int) $data['reference_rate'] : null;
    }
}
