<?php

namespace App\Support\Pricing;

use App\Enums\ParameterStatus;
use App\Enums\PricingParameterScope;
use App\Enums\PricingVariable;
use App\Enums\WorkerVerificationStatus;
use App\Models\PricingParameter;
use App\Models\Setting;
use App\Models\Trade;
use App\Support\RequestMemo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Paramètres financiers en vigueur (acompte X, commission ouvrier Z…) et tarifs de référence des métiers.
 */
class PricingRules
{
    /**
     * Valeurs par défaut si un paramètre n’est pas encore saisi par le Back office.
     *
     * @var array<string, float>
     */
    private const DEFAULTS = ['X' => 30, 'Y' => 8, 'Z' => 10, 'R' => 50];

    /**
     * Nombre d’ouvriers validés à partir duquel le tarif moyen constaté remplace le tarif de référence.
     */
    public const MIN_WORKERS_FOR_AVERAGE = 3;

    /**
     * Valeur globale en vigueur d’un paramètre (en %).
     */
    public function value(PricingVariable $variable): float
    {
        return RequestMemo::remember('pricing.'.$variable->value, fn () => (float) (PricingParameter::query()
            ->where('code', $variable)
            ->where('scope', PricingParameterScope::Global)
            ->where('status', ParameterStatus::Actif)
            ->where('effective_from', '<=', now())
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', now()))
            ->latest('effective_from')
            ->value('value') ?? self::DEFAULTS[$variable->value]));
    }

    /**
     * Tarif journalier affiché au promoteur : tarif net déclaré par l’ouvrier augmenté de la commission Z, arrondi
     * à la centaine.
     */
    public function promoterDailyRate(?int $netRate): ?int
    {
        return $netRate ? (int) (round($netRate * (1 + $this->value(PricingVariable::Z) / 100) / 100) * 100) : null;
    }

    /**
     * Commission promoteur (Y) sur un coût ouvriers, arrondie au franc.
     */
    public function commission(int $workersAmount): int
    {
        return (int) round($workersAmount * $this->value(PricingVariable::Y) / 100);
    }

    /**
     * Prix d’un besoin ou d’une équipe : coût des ouvriers, commission promoteur, total et acompte (X du total).
     *
     * @return array{workers: int, commission: int, total: int, deposit: int, balance: int}
     */
    public function breakdown(int $workersAmount, ?float $commissionPercent = null): array
    {
        $commission = $commissionPercent === null ? $this->commission($workersAmount) : (int) round($workersAmount * $commissionPercent / 100);
        $total = $workersAmount + $commission;
        $deposit = $this->deposit($total);

        return ['workers' => $workersAmount, 'commission' => $commission, 'total' => $total, 'deposit' => $deposit, 'balance' => $total - $deposit];
    }

    /**
     * Durée d’une journée normale (minutes) : base du paiement au prorata des heures pointées.
     */
    public function normalDayMinutes(): int
    {
        return max(1, (int) (Setting::query()->whereKey('attendance.normal_day_minutes')->value('value') ?? 480));
    }

    /**
     * Dépassement d’une journée normale à partir duquel les heures supplémentaires sont payées (minutes, Paramètres).
     */
    public function overtimeThresholdMinutes(): int
    {
        return max(0, (int) (Setting::query()->whereKey('attendance.overtime_threshold_minutes')->value('value') ?? 30));
    }

    /**
     * Durée maximale payée pour une journée (minutes, Paramètres) ; jamais moins qu’une journée normale.
     */
    public function maxDayMinutes(): int
    {
        return max($this->normalDayMinutes(), (int) (Setting::query()->whereKey('attendance.max_day_minutes')->value('value') ?? 720));
    }

    /**
     * Minutes payées d’une journée : les minutes manquantes sont déduites ; au-delà d’une journée normale, les heures
     * supplémentaires comptent dès que le dépassement atteint le seuil, dans la limite de la durée maximale.
     */
    public function paidMinutes(?int $workedMinutes): int
    {
        $minutes = max(0, $workedMinutes ?? 0);
        $normal = $this->normalDayMinutes();

        return match (true) {
            $minutes < $normal => $minutes,
            $minutes - $normal < $this->overtimeThresholdMinutes() => $normal,
            default => min($minutes, $this->maxDayMinutes()),
        };
    }

    /**
     * Montant d’une journée au taux horaire du tarif journalier (journée normale = tarif) pour les minutes payées,
     * heures supplémentaires comprises ; arrondi au franc.
     */
    public function dayAmount(int $dailyRate, ?int $workedMinutes): int
    {
        return (int) round($dailyRate * $this->paidMinutes($workedMinutes) / $this->normalDayMinutes());
    }

    /**
     * Même calcul que dayAmount() en SQL, sur des colonnes ou expressions de tarif et de minutes.
     */
    public function dayAmountSql(string $rateColumn, string $minutesColumn): string
    {
        $normal = $this->normalDayMinutes();
        $threshold = $this->overtimeThresholdMinutes();
        $max = $this->maxDayMinutes();
        $minutes = "greatest(coalesce({$minutesColumn}, 0), 0)";
        $paid = "case when {$minutes} < {$normal} then {$minutes} when {$minutes} - {$normal} < {$threshold} then {$normal} else least({$minutes}, {$max}) end";

        return "round(({$rateColumn}) * ({$paid})::numeric / {$normal})";
    }

    /**
     * Frais d’encaissement de l’opérateur Mobile Money sur un montant, arrondis au franc.
     */
    public function operatorFee(int $amount, float $percent): int
    {
        return (int) round($amount * $percent / 100);
    }

    /**
     * Acompte (X) d’un montant, arrondi au millier.
     */
    public function deposit(int $amount): int
    {
        return (int) (round($amount * $this->value(PricingVariable::X) / 100 / 1000) * 1000);
    }

    /**
     * Tarif moyen constaté par métier (tarif promoteur des ouvriers validés dont c’est le métier principal), ou
     * tarif de référence du Back office tant qu’il y a moins de MIN_WORKERS_FOR_AVERAGE ouvriers.
     *
     * @return Collection<string, array{rate: int|null, source: string}> par identifiant de métier
     */
    public function referenceRates(): Collection
    {
        return RequestMemo::remember('pricing.reference_rates', function (): Collection {
            $references = (array) (Setting::query()->whereKey('pricing.reference_daily_rates')->value('value') ?? []);
            $averages = DB::table('worker_trades')
                ->join('workers', 'workers.id', '=', 'worker_trades.worker_id')
                ->where('worker_trades.is_primary', true)
                ->where('workers.verification_status', WorkerVerificationStatus::Valide->value)
                ->whereNull('workers.deleted_at')
                ->whereNotNull('workers.estimated_daily_rate')
                ->groupBy('worker_trades.trade_id')
                ->selectRaw('worker_trades.trade_id, count(*) as workers, avg(workers.estimated_daily_rate) as average')
                ->get()
                ->keyBy('trade_id');

            return Trade::query()->get(['id', 'code'])->mapWithKeys(function (Trade $trade) use ($averages, $references): array {
                $average = $averages->get($trade->id);

                return [$trade->id => $average && $average->workers >= self::MIN_WORKERS_FOR_AVERAGE
                    ? ['rate' => $this->promoterDailyRate((int) round($average->average)), 'source' => 'moyenne']
                    : ['rate' => isset($references[$trade->code]) ? (int) $references[$trade->code] : null, 'source' => 'reference']];
            });
        });
    }
}
