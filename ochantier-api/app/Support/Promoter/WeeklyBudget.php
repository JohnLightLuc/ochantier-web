<?php

namespace App\Support\Promoter;

use App\Enums\PaymentScheduleStatus;
use App\Enums\PaymentScheduleType;
use App\Enums\WorkDayStatus;
use App\Models\Mission;
use App\Models\PaymentSchedule;
use App\Models\WorkDay;
use App\Support\Pricing\PricingRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Budget hebdomadaire d’une mission payée d’avance : chaque semaine payée consomme, au taux horaire des heures pointées,
 * le coût des ouvriers et la commission. Le reste d’une semaine close est déduit de la semaine suivante non payée ; son
 * dépassement (heures supplémentaires) y est ajouté. En fin de mission, la régularisation solde l’écart.
 */
class WeeklyBudget
{
    public function __construct(private PricingRules $pricing, private SiteAttendance $attendance) {}

    /**
     * Recalcule le consommé des semaines payées et reporte l’écart des semaines closes (reste ou dépassement) sur les
     * semaines à payer. Sans effet sur une mission à l’acompte.
     *
     * `adjustment_amount` d’une semaine : négatif = reste déduit, positif = dépassement ajouté. Une semaine payée a déjà
     * reçu le sien : il est retiré de l’écart à reporter, pour qu’il ne serve pas deux fois.
     */
    public function refresh(Mission $mission): void
    {
        if (! $mission->weekly_prepaid) {
            return;
        }

        DB::transaction(function () use ($mission): void {
            $schedules = PaymentSchedule::query()
                ->where('mission_id', $mission->getKey())
                ->where('schedule_type', PaymentScheduleType::Hebdomadaire)
                ->orderBy('sequence')
                ->lockForUpdate()
                ->get();
            $credit = 0;

            foreach ($schedules as $schedule) {
                if ($schedule->status === PaymentScheduleStatus::Annulee) {
                    continue;
                }

                if ($schedule->status === PaymentScheduleStatus::Payee) {
                    $schedule->forceFill(['consumed_amount' => $this->consumed($schedule)])->save();
                    $credit += $schedule->adjustment_amount;

                    // Ce que la semaine avait à disposition : le payé et le reste qui lui a été imputé.
                    if ($this->isClosed($schedule)) {
                        $credit += $schedule->amount_paid - $schedule->adjustment_amount - $schedule->consumed_amount;
                    }

                    continue;
                }

                $budget = $schedule->workers_amount + $schedule->promoter_commission_amount;
                // Un reste ne peut pas dépasser le budget de la semaine ; un dépassement s’ajoute en entier.
                $applied = $credit >= 0 ? min($credit, $budget) : $credit;
                $credit -= $applied;
                $schedule->forceFill(['adjustment_amount' => -$applied, 'amount_due' => $budget - $applied])->save();
            }
        });
    }

    /**
     * Consommé d’une semaine : journées validées au taux horaire des minutes payées (heures supplémentaires comprises),
     * plus la commission figée de la mission.
     */
    public function consumed(PaymentSchedule $schedule): int
    {
        $workers = (int) DB::table('work_days as d')
            ->join('assignments as a', 'a.id', '=', 'd.assignment_id')
            ->where('d.mission_id', $schedule->mission_id)
            ->where('d.status', WorkDayStatus::Valide->value)
            ->whereBetween('d.work_date', [$schedule->period_start->toDateString(), $schedule->period_end->toDateString()])
            ->sum(DB::raw($this->pricing->dayAmountSql('coalesce(a.promoter_daily_rate, a.worker_net_daily_rate, 0)', 'd.worked_minutes')));
        $rate = (float) $schedule->mission->pricingSnapshot->y_rate;

        return $workers + (int) round($workers * $rate / 100);
    }

    /**
     * Toutes les journées attendues de la semaine sont validées (présence ou absence).
     */
    public function isFinal(PaymentSchedule $schedule): bool
    {
        $site = $schedule->mission->site;

        for ($date = CarbonImmutable::parse($schedule->period_start); $date->lessThanOrEqualTo($schedule->period_end); $date = $date->addDay()) {
            $expected = $this->attendance->assignmentsOn($site, $date)->where('mission_id', $schedule->mission_id)->pluck('id');

            if ($expected->isEmpty()) {
                continue;
            }

            $validated = WorkDay::query()
                ->whereIn('assignment_id', $expected)
                ->whereDate('work_date', $date)
                ->whereIn('status', [WorkDayStatus::Valide, WorkDayStatus::Absent])
                ->whereNotNull('validated_at')
                ->count();

            if ($validated < $expected->count()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Une semaine est close quand elle est passée ou que toutes ses journées sont validées : son reste est acquis.
     */
    public function isClosed(PaymentSchedule $schedule): bool
    {
        return $schedule->period_end->lessThan(CarbonImmutable::today()) || $this->isFinal($schedule);
    }
}
