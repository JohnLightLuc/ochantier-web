<?php

namespace App\Support\Promoter;

use App\Enums\AssignmentStatus;
use App\Models\Assignment;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\Sms\BestEffortSms;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Détails du chantier envoyés à l’ouvrier quand sa mission est confirmée (acompte payé, ou remplaçant choisi par
 * le promoteur) : lieu, lien Google Maps,
 * dates, horaires, accès, contact sur place et support O’CHANTIER. Les ouvriers n’ont pas d’application : SMS
 * toujours, e-mail en plus si le dossier en a un.
 *
 * Envoi au mieux, après l’enregistrement du paiement ou du remplacement : un échec est journalisé et ne remet rien
 * en cause. L’équipe d’un entrepreneur n’est pas concernée : il la prévient lui-même.
 */
class WorkerMissionBriefing
{
    public function __construct(private BestEffortSms $sms) {}

    /**
     * Ouvriers confirmés sur ces missions.
     *
     * @param  iterable<string>  $missionIds
     */
    public function missions(iterable $missionIds): void
    {
        Assignment::query()
            ->whereIn('mission_id', collect($missionIds)->filter()->unique()->values())
            ->where('status', AssignmentStatus::Confirmee)
            ->with(['worker', 'mission.site.commune', 'mission.site.neighborhood', 'mission.site.responsibleUser', 'mission.site.promoterProfile.user'])
            ->get()
            ->each(fn (Assignment $assignment) => $this->send($assignment));
    }

    /**
     * Message court par SMS aux ouvriers encore affectés à ces missions (pause, reprise ou arrêt du chantier).
     *
     * @param  iterable<string>  $missionIds
     */
    public function notice(iterable $missionIds, string $message): void
    {
        Assignment::query()
            ->whereIn('mission_id', collect($missionIds)->filter()->unique()->values())
            ->whereIn('status', [AssignmentStatus::Confirmee, AssignmentStatus::Active])
            ->whereHas('mission', fn ($query) => $query->whereNull('contractor_id'))
            ->with('worker')
            ->get()
            ->each(function (Assignment $assignment) use ($message): void {
                try {
                    if ($phone = PhoneNumber::of($assignment->worker)) {
                        $this->sms->send($phone->e164(), 'O’CHANTIER : '.$message);
                    }
                } catch (Throwable $exception) {
                    Log::warning('Message de chantier non envoyé à l’ouvrier', ['assignment_id' => $assignment->getKey(), 'erreur' => $exception->getMessage()]);
                }
            });
    }

    /**
     * Remplaçant confirmé : il rejoint le chantier à la date de relève.
     */
    public function replacement(Assignment $assignment): void
    {
        $this->send($assignment, true);
    }

    public function send(Assignment $assignment, bool $replacement = false): void
    {
        try {
            $worker = $assignment->worker;
            $site = $assignment->mission->site;

            if ($assignment->mission->contractor_id) {
                return;
            }

            $lines = $this->lines($assignment, $site);
            $title = $replacement ? 'remplacement confirmé' : 'mission confirmée';
            $intro = $replacement
                ? 'Le promoteur vous a choisi pour remplacer un ouvrier sur son chantier. Vous le rejoignez à partir du '.$assignment->planned_start_date?->format('d/m/Y').'.'
                : 'Votre mission est confirmée : le promoteur a payé l’acompte.';

            if ($phone = PhoneNumber::of($worker)) {
                $this->sms->send($phone->e164(), 'O’CHANTIER : '.$title.'. '.implode(' ', array_map(fn (string $line) => rtrim($line, '.').'.', $lines)));
            }

            if ($worker->email) {
                $body = "Bonjour {$worker->first_name},\n\n{$intro}\n\n"
                    .implode("\n", $lines)
                    ."\n\nPrésentez-vous à l’heure le premier jour. En cas d’empêchement, prévenez le contact du chantier et O’CHANTIER au plus tôt.\n\nL’équipe O’CHANTIER";
                Mail::raw($body, fn ($mail) => $mail->to($worker->email)->subject(ucfirst($title).' · '.$site->label));
            }
        } catch (Throwable $exception) {
            Log::warning('Détails de mission non envoyés à l’ouvrier', ['assignment_id' => $assignment->getKey(), 'erreur' => $exception->getMessage()]);
        }
    }

    /**
     * @return list<string>
     */
    private function lines(Assignment $assignment, Site $site): array
    {
        $place = collect([$site->address, $site->neighborhood?->name, $site->commune?->name])->filter()->unique()->implode(', ');
        $location = $site->location;
        $contact = $site->responsibleUser ?? $site->promoterProfile?->user;
        $support = Setting::query()->where('key', 'support.phone')->value('value');

        return array_values(array_filter([
            'Chantier : '.$site->label.($assignment->role_label ? " ({$assignment->role_label})" : ''),
            'Dates : '.$this->period($assignment->planned_start_date, $assignment->planned_end_date),
            $site->work_start_time && $site->work_end_time ? 'Horaires : '.substr((string) $site->work_start_time, 0, 5).' - '.substr((string) $site->work_end_time, 0, 5) : null,
            $place !== '' ? 'Lieu : '.$place : null,
            $location ? 'Itinéraire : https://www.google.com/maps/search/?api=1&query='.$location['latitude'].','.$location['longitude'] : null,
            $site->access_instructions ? 'Accès : '.$site->access_instructions : null,
            $contact ? 'Contact chantier : '.$this->contact($contact) : null,
            is_string($support) && $support !== '' ? 'Support O’CHANTIER : '.$support : null,
        ]));
    }

    private function period(?CarbonInterface $start, ?CarbonInterface $end): string
    {
        if (! $start) {
            return 'à confirmer';
        }

        return $end && ! $end->isSameDay($start) ? 'du '.$start->format('d/m/Y').' au '.$end->format('d/m/Y') : 'le '.$start->format('d/m/Y');
    }

    private function contact(User $user): string
    {
        $phone = PhoneNumber::of($user);

        return trim(trim("{$user->first_name} {$user->last_name}").($phone ? ' '.$phone->e164() : ''));
    }
}
