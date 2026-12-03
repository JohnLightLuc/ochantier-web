<?php

namespace App\Support\Promoter;

use App\Models\Assignment;
use App\Models\Setting;
use App\Models\WorkDay;
use App\Support\PhoneNumber;
use App\Support\Pricing\PricingRules;
use App\Support\Sms\BestEffortSms;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Résumé de la journée envoyé par SMS à l’ouvrier quand le promoteur pointe son départ : horaires, heures
 * supplémentaires ou manquantes (mission payée à la semaine d’avance), montant prévu de sa part et support à appeler
 * pour contester. Les ouvriers n’ont pas d’application : le SMS est leur seul moyen de vérifier leur journée.
 *
 * Envoi au mieux, après l’enregistrement du pointage : un échec est journalisé et ne remet rien en cause. L’équipe
 * d’un entrepreneur n’est pas concernée : il la prévient lui-même.
 */
class WorkerDaySummary
{
    public function __construct(
        private BestEffortSms $sms,
        private SiteAttendance $attendance,
        private PricingRules $pricing,
        private PromoterPayments $payments,
    ) {}

    /**
     * Départ pointé : la journée est « à valider » par le promoteur.
     */
    public function departure(WorkDay $day): void
    {
        $this->deliver($day, function (WorkDay $day): string {
            $assignment = $day->assignment;
            $hours = $this->attendance->hours($assignment, $day);
            $amount = $this->workerAmount($assignment, $day);

            return 'O’CHANTIER · Journée du '.$this->date($day).' : '
                .$this->attendance->time($day->arrivalEvent).' → '.$this->attendance->time($day->departureEvent)
                .' ('.$this->attendance->duration((int) $day->worked_minutes).')'
                .match (true) {
                    ($hours['overtime_minutes'] ?? 0) > 0 => ', dont '.$this->span($hours['overtime_minutes']).' d’heures sup.',
                    ($hours['missing_minutes'] ?? 0) > 0 => ', '.$this->span($hours['missing_minutes']).' '.($hours['missing_minutes'] === 60 ? 'manquante' : 'manquantes').' (retard ou départ anticipé).',
                    default => '.',
                }
            .($amount !== null ? ' Montant prévu : '.$this->payments->money($amount).', en attente de validation.' : ' En attente de validation.')
            .$this->support();
        });
    }

    /**
     * Part de l’ouvrier pour la journée : son tarif net, au prorata des minutes payées pour une mission payée à la
     * semaine d’avance (même règle que le reversement) ; null si le tarif net n’est pas connu.
     */
    public function workerAmount(Assignment $assignment, WorkDay $day): ?int
    {
        if ($assignment->worker_net_daily_rate === null) {
            return null;
        }

        $net = (int) $assignment->worker_net_daily_rate;

        return $assignment->mission->weekly_prepaid ? $this->pricing->dayAmount($net, $day->worked_minutes) : $net;
    }

    /**
     * @param  callable(WorkDay): string  $message
     */
    private function deliver(WorkDay $day, callable $message): void
    {
        try {
            $day->loadMissing(['assignment.worker', 'assignment.mission.site', 'arrivalEvent', 'departureEvent']);

            if ($day->assignment->mission->contractor_id !== null) {
                return;
            }

            if ($phone = PhoneNumber::of($day->assignment->worker)) {
                $this->sms->send($phone->e164(), $message($day));
            }
        } catch (Throwable $exception) {
            Log::warning('Résumé de journée non envoyé à l’ouvrier', ['work_day_id' => $day->getKey(), 'erreur' => $exception->getMessage()]);
        }
    }

    /**
     * « 35 min », « 1 h » ou « 1 h 05 ».
     */
    private function span(int $minutes): string
    {
        return match (true) {
            $minutes < 60 => $minutes.' min',
            $minutes % 60 === 0 => intdiv($minutes, 60).' h',
            default => $this->attendance->duration($minutes),
        };
    }

    private function date(WorkDay $day): string
    {
        return $day->work_date->locale('fr')->translatedFormat('j M');
    }

    private function support(): string
    {
        $support = Setting::query()->where('key', 'support.phone')->value('value');

        return is_string($support) && $support !== '' ? ' Une erreur ? Support : '.$support : '';
    }
}
