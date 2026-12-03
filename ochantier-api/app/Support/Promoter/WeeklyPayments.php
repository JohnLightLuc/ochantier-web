<?php

namespace App\Support\Promoter;

use App\Enums\MissionStatus;
use App\Enums\PaymentScheduleStatus;
use App\Enums\PaymentScheduleType;
use App\Enums\SiteStatus;
use App\Models\Mission;
use App\Models\PaymentSchedule;
use App\Models\Setting;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Échéances des missions payées à la semaine d’avance : rappels à partir du jeudi, pause du chantier le lundi si la
 * semaine n’est pas réglée, reprise au paiement pendant le délai de grâce, arrêt ensuite.
 */
class WeeklyPayments
{
    /**
     * Motif inscrit dans l’historique quand le chantier est mis en pause faute de paiement : la reprise ne rouvre que
     * ces pauses, jamais une suspension décidée par le Back Office.
     */
    private const PAUSE_REASON = 'Semaine non payée';

    public function __construct(private WeeklyBudget $budget, private WorkerMissionBriefing $briefing) {}

    /**
     * Un rappel par chantier et par jour, du jour réglé (jeudi) au dimanche, pour la semaine qui commence lundi.
     *
     * @return int Nombre de chantiers rappelés.
     */
    public function remind(CarbonImmutable $today): int
    {
        if ($today->dayOfWeekIso < $this->setting('payments.weekly_reminder_weekday', 4)) {
            return 0;
        }

        $monday = $today->startOfWeek()->addWeek();
        $count = 0;
        $groups = $this->unpaid()
            ->whereDate('due_date', '>=', $today)
            ->whereDate('due_date', '<', $monday)
            ->get()
            ->groupBy(fn (PaymentSchedule $schedule) => $schedule->mission->site_id);

        foreach ($groups as $schedules) {
            /** @var Collection<int, PaymentSchedule> $schedules */
            $site = $schedules->first()->mission->site;
            $amount = (int) $schedules->sum(fn (PaymentSchedule $schedule) => $schedule->amount_due - $schedule->amount_paid);
            PaymentSchedule::query()->whereKey($schedules->modelKeys())->where('status', PaymentScheduleStatus::Prevue)->update(['status' => PaymentScheduleStatus::Exigible]);

            $estimated = $schedules->contains(fn (PaymentSchedule $schedule) => ! $this->currentWeekIsFinal($schedule->mission, $today));
            $notifier = app(PromoterNotifier::class);
            $body = app(PromoterPayments::class)->money($amount).' à régler avant le '.$this->day($monday).' pour que l’équipe continue.'
                .($estimated ? ' (montant estimé, ajusté selon les heures pointées de la semaine)' : '');

            $count += $notifier->notify($site->promoterProfile, 'payment.week', 'Semaine à régler avant lundi · '.$site->label, $body, $site,
                ['type' => 'payments', 'id' => null], $site, 'payment.week:'.$site->id.':'.$today->toDateString()) > 0 ? 1 : 0;
        }

        return $count;
    }

    /**
     * Lundi : une semaine commencée et non réglée met la mission et le chantier en pause ; les ouvriers sont prévenus.
     *
     * @return int Nombre de chantiers mis en pause.
     */
    public function pause(CarbonImmutable $today): int
    {
        $groups = $this->unpaid()
            ->whereDate('period_start', '<=', $today)
            ->whereHas('mission', fn (Builder $query) => $query->whereIn('status', [MissionStatus::Confirmee, MissionStatus::EnCours])->whereNull('payment_paused_at'))
            ->get()
            ->groupBy(fn (PaymentSchedule $schedule) => $schedule->mission->site_id);

        foreach ($groups as $schedules) {
            /** @var Collection<int, PaymentSchedule> $schedules */
            $site = $schedules->first()->mission->site;
            $missions = $schedules->pluck('mission')->unique('id');
            $week = CarbonImmutable::parse($schedules->min('period_start'))->startOfWeek();
            $reason = self::PAUSE_REASON.' (semaine du '.$week->format('d/m/Y').')';

            DB::transaction(function () use ($schedules, $missions, $site, $reason): void {
                PaymentSchedule::query()->whereKey($schedules->modelKeys())->update(['status' => PaymentScheduleStatus::EnRetard]);

                foreach ($missions as $mission) {
                    /** @var Mission $mission */
                    $mission->statusHistories()->create(['from_status' => $mission->status->value, 'to_status' => MissionStatus::Suspendue->value, 'reason' => $reason, 'actor_type' => 'systeme', 'actor_id' => null]);
                    $mission->forceFill(['status' => MissionStatus::Suspendue, 'payment_paused_at' => now()])->save();
                }

                if (in_array($site->status, [SiteStatus::Confirme, SiteStatus::EnCours], true)) {
                    $this->moveSite($site, SiteStatus::Suspendu, $reason);
                }
            });

            $amount = (int) $schedules->sum(fn (PaymentSchedule $schedule) => $schedule->amount_due - $schedule->amount_paid);
            $deadline = CarbonImmutable::today()->addDays($this->graceDays() - 1);
            $notifier = app(PromoterNotifier::class);
            $notifier->notify($site->promoterProfile, 'payment.paused', 'Chantier en pause · '.$site->label,
                'La semaine du '.$this->day($week).' n’est pas réglée : l’équipe ne travaille plus. Réglez '.app(PromoterPayments::class)->money($amount).' d’ici le '.$this->day($deadline).' pour reprendre, sinon le chantier sera arrêté.',
                $site, ['type' => 'payments', 'id' => null, 'filter' => 'en_retard'], $site, 'payment.paused:'.$site->id.':'.$week->toDateString());
            $this->briefing->notice($missions->pluck('id')->all(), 'chantier '.$site->label.' en pause : ne vous présentez pas à partir du '.CarbonImmutable::today()->format('d/m/Y').'. Nous vous prévenons dès la reprise.');
        }

        return $groups->count();
    }

    /**
     * Paiement d’une mission en pause : sans semaine commencée restant à régler, la mission reprend ; le chantier
     * reprend aussi s’il avait été mis en pause pour ce motif et qu’aucune autre mission n’est en attente.
     */
    public function resume(Mission $mission): void
    {
        $mission->refresh();

        if (! $mission->payment_paused_at || $mission->status !== MissionStatus::Suspendue) {
            return;
        }

        $today = CarbonImmutable::today();

        if ($this->unpaid()->where('mission_id', $mission->getKey())->whereDate('period_start', '<=', $today)->exists()) {
            return;
        }

        $previous = $mission->statusHistories()->where('to_status', MissionStatus::Suspendue->value)->latest()->latest('id')->first()?->from_status ?? MissionStatus::Confirmee;
        $mission->statusHistories()->create(['from_status' => MissionStatus::Suspendue->value, 'to_status' => $previous->value, 'reason' => 'Semaine réglée', 'actor_type' => 'systeme', 'actor_id' => null]);
        $mission->forceFill(['status' => $previous, 'payment_paused_at' => null])->save();

        $site = $mission->site()->firstOrFail();
        $pause = $site->statusHistories()->where('to_status', SiteStatus::Suspendu->value)->latest()->latest('id')->first();
        $stillPaused = $site->missions()->whereNotNull('payment_paused_at')->exists();

        if ($site->status !== SiteStatus::Suspendu || ! $pause || $pause->actor_type !== 'systeme' || ! str_starts_with((string) $pause->reason, self::PAUSE_REASON) || $stillPaused) {
            return;
        }

        $this->moveSite($site, $pause->from_status ?? SiteStatus::Confirme, 'Semaine réglée');
        $tomorrow = $today->addDay();
        app(PromoterNotifier::class)->notify($site->promoterProfile, 'site.resumed', 'Chantier repris · '.$site->label,
            'La semaine est réglée : l’équipe reprend le '.$this->day($tomorrow).'.', $site, ['type' => 'site', 'id' => $site->id], $site, 'site.resumed:'.$site->id.':'.$today->toDateString());
        $missions = $site->missions()->pluck('id')->all();
        DB::afterCommit(fn () => $this->briefing->notice($missions, 'le chantier '.$site->label.' reprend le '.$tomorrow->format('d/m/Y').'. Présentez-vous à l’heure habituelle.'));
    }

    /**
     * Délai de grâce écoulé : les semaines non réglées sont annulées et le chantier est arrêté.
     *
     * @return int Nombre de chantiers arrêtés.
     */
    public function stop(CarbonImmutable $today): int
    {
        $sites = Site::query()
            ->whereHas('missions', fn (Builder $query) => $query->where('status', MissionStatus::Suspendue)->whereNotNull('payment_paused_at')->whereDate('payment_paused_at', '<=', $today->subDays($this->graceDays())))
            ->get();

        foreach ($sites as $site) {
            /** @var Site $site */
            $missions = $site->missions()->where('weekly_prepaid', true)->pluck('id')->all();
            PaymentSchedule::query()->whereIn('mission_id', $missions)->where('schedule_type', PaymentScheduleType::Hebdomadaire)->where('amount_paid', 0)
                ->whereNotIn('status', [PaymentScheduleStatus::Payee, PaymentScheduleStatus::Annulee, PaymentScheduleStatus::Remboursee])
                ->update(['status' => PaymentScheduleStatus::Annulee]);
            Mission::query()->whereKey($missions)->update(['payment_paused_at' => null]);
            $this->briefing->notice($missions, 'le chantier '.$site->label.' est arrêté : la semaine n’a pas été réglée. Votre mission prend fin.');
            app(SiteClosure::class)->close($site, 'Arrêt : semaine non payée');
        }

        return $sites->count();
    }

    /**
     * Échéances hebdomadaires des missions payées d’avance qui restent à régler.
     *
     * @return Builder<PaymentSchedule>
     */
    private function unpaid(): Builder
    {
        return PaymentSchedule::query()
            ->where('schedule_type', PaymentScheduleType::Hebdomadaire)
            ->whereNotIn('status', [PaymentScheduleStatus::Payee, PaymentScheduleStatus::Annulee, PaymentScheduleStatus::Remboursee])
            ->whereColumn('amount_paid', '<', 'amount_due')
            ->whereHas('mission', fn (Builder $query) => $query->where('weekly_prepaid', true)->whereIn('status', [MissionStatus::Confirmee, MissionStatus::EnCours, MissionStatus::Suspendue]))
            ->with('mission.site.promoterProfile');
    }

    /**
     * La semaine en cours de la mission est entièrement validée : son reste est connu, le montant n’est plus estimé.
     */
    private function currentWeekIsFinal(Mission $mission, CarbonImmutable $today): bool
    {
        $current = $mission->paymentSchedules()
            ->where('schedule_type', PaymentScheduleType::Hebdomadaire)
            ->whereDate('period_start', '<=', $today)
            ->whereDate('period_end', '>=', $today)
            ->first();

        return ! $current || $this->budget->isFinal($current);
    }

    private function moveSite(Site $site, SiteStatus $status, string $reason): void
    {
        $site->statusHistories()->create(['from_status' => $site->status->value, 'to_status' => $status->value, 'reason' => $reason, 'actor_type' => 'systeme', 'actor_id' => null]);
        $site->forceFill(['status' => $status, 'lock_version' => $site->lock_version + 1])->save();
    }

    private function graceDays(): int
    {
        return $this->setting('payments.weekly_grace_days', 2);
    }

    private function setting(string $key, int $default): int
    {
        return (int) (Setting::query()->whereKey($key)->value('value') ?? $default);
    }

    /**
     * « lundi 14 déc. »
     */
    private function day(CarbonImmutable $date): string
    {
        return $date->locale('fr')->translatedFormat('l j M');
    }
}
