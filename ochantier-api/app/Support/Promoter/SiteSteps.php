<?php

namespace App\Support\Promoter;

use App\Enums\SiteStatus;
use App\Enums\SiteStepStatus;
use App\Models\Site;
use App\Models\SiteStep;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * « Chronologie » du chantier : le promoteur ajoute les étapes de ses travaux, les démarre puis les valide une à une.
 * Disponible après le paiement de l’acompte, close à la fin du chantier.
 */
class SiteSteps
{
    /**
     * Chantiers dont la chronologie est modifiable.
     */
    public const EDITABLE = [SiteStatus::Confirme, SiteStatus::EnCours, SiteStatus::Suspendu];

    /**
     * Délai pendant lequel la dernière transition d’une étape peut être annulée.
     */
    public const UNDO_HOURS = 24;

    /**
     * Corps de « Annuler » : statut de l’étape affiché par l’application (Promoteur et Pro).
     *
     * @var array<string, list<string>>
     */
    public const REVERT_RULES = ['from_status' => ['required', 'string', 'in:validee,en_cours']];

    /**
     * @var array<string, string>
     */
    public const REVERT_MESSAGES = [
        'from_status.required' => 'Indiquez l’état affiché de l’étape.',
        'from_status.in' => 'Indiquez l’état affiché de l’étape.',
    ];

    /**
     * @return array<string, mixed>
     */
    public function summary(Site $site): array
    {
        $steps = $site->steps()->orderBy('sequence')->get();
        $editable = in_array($site->status, self::EDITABLE, true);
        $done = $steps->where('status', SiteStepStatus::Validee)->count();
        $running = $steps->contains('status', SiteStepStatus::EnCours);

        return [
            'editable' => $editable,
            'lock_message' => match (true) {
                $editable => null,
                in_array($site->status, [SiteStatus::Termine, SiteStatus::Annule], true) => 'Chantier terminé · chronologie clôturée',
                default => 'Disponible après validation de la réservation (paiement de l’acompte)',
            },
            'done' => $done,
            'total' => $steps->count(),
            'progress_percent' => $this->percent($done, $steps->count()),
            'count_label' => $steps->isEmpty() ? 'Aucune étape' : $done.'/'.$steps->count().' étapes validées',
            'steps' => $steps->map(fn (SiteStep $step) => $this->step($step, $editable, $running))->values()->all(),
        ];
    }

    /**
     * Avancement de la chronologie (étapes validées sur le total), tel qu’affiché sur la carte du chantier dans
     * « Mes chantiers » et sur l’accueil. Lit les étapes déjà chargées (liste de chantiers) sans relire la base.
     */
    public function progressPercent(Site $site): int
    {
        $steps = $site->relationLoaded('steps') ? $site->steps : $site->steps()->get(['id', 'site_id', 'status']);

        return $this->percent($steps->where('status', SiteStepStatus::Validee)->count(), $steps->count());
    }

    private function percent(int $done, int $total): int
    {
        return $total === 0 ? 0 : (int) round($done / $total * 100);
    }

    /**
     * @param  array{description?: string|null, planned_start_date?: string|null, planned_end_date?: string|null, labor_budget?: int|null}  $details
     */
    public function add(Site $site, User $author, string $title, array $details = []): SiteStep
    {
        $this->ensureEditable($site);

        return DB::transaction(fn () => $site->steps()->create([
            'sequence' => ((int) Site::query()->whereKey($site->getKey())->lockForUpdate()->first()->steps()->max('sequence')) + 1,
            'title' => $title,
            ...$details,
            'status' => SiteStepStatus::AFaire,
            'created_by_user_id' => $author->getKey(),
        ]));
    }

    /**
     * « Démarrer » : une seule étape en cours à la fois.
     */
    public function start(SiteStep $step): SiteStep
    {
        $this->ensureEditable($step->site);

        if ($step->status !== SiteStepStatus::AFaire) {
            throw ValidationException::withMessages(['step' => 'Cette étape est déjà démarrée.']);
        }

        if ($running = $step->site->steps()->where('status', SiteStepStatus::EnCours)->first()) {
            throw ValidationException::withMessages(['step' => 'Validez d’abord « '.$running->title.' ».']);
        }

        return tap($step)->update(['status' => SiteStepStatus::EnCours, 'started_at' => now()]);
    }

    /**
     * « Valider l’étape ».
     */
    public function complete(SiteStep $step, User $author): SiteStep
    {
        $this->ensureEditable($step->site);

        if ($step->status !== SiteStepStatus::EnCours) {
            throw ValidationException::withMessages(['step' => $step->status === SiteStepStatus::Validee ? 'Cette étape est déjà validée.' : 'Démarrez d’abord cette étape.']);
        }

        return tap($step)->update(['status' => SiteStepStatus::Validee, 'completed_at' => now(), 'completed_by_user_id' => $author->getKey()]);
    }

    /**
     * « Retirer » : seulement une étape pas encore démarrée.
     */
    public function remove(SiteStep $step): void
    {
        $this->ensureEditable($step->site);

        if ($step->status !== SiteStepStatus::AFaire) {
            throw ValidationException::withMessages(['step' => 'Une étape démarrée ne peut plus être retirée.']);
        }

        $step->delete();
    }

    /**
     * « Annuler » : défait la dernière transition de l’étape dans les 24 h (validée → en cours, en cours → à faire).
     * L’étape et le chantier sont verrouillés le temps de revérifier l’état affiché par l’application ($from), le
     * délai et la règle « une seule étape en cours » : un changement fait entre-temps est refusé (409), rien n’est écrit.
     */
    public function revert(SiteStep $step, SiteStepStatus $from): SiteStep
    {
        return DB::transaction(function () use ($step, $from): SiteStep {
            $this->ensureEditable(Site::query()->whereKey($step->site_id)->lockForUpdate()->firstOrFail());
            $current = SiteStep::query()->whereKey($step->getKey())->lockForUpdate()->firstOrFail();

            if ($current->status !== $from) {
                throw $this->conflict('step_state_changed', 'Cette étape a changé entre-temps. Rechargez la chronologie.');
            }

            $until = $this->undoableUntil($current);

            if ($until === null) {
                throw ValidationException::withMessages(['step' => 'Cette étape n’a rien à annuler.']);
            }

            if (! $until->isFuture()) {
                throw $this->conflict('undo_window_elapsed', 'Le délai d’annulation de '.self::UNDO_HOURS.' h est dépassé.');
            }

            if ($from === SiteStepStatus::Validee && ($running = SiteStep::query()->where('site_id', $current->site_id)->where('status', SiteStepStatus::EnCours)->first())) {
                throw $this->conflict('another_step_running', 'Validez d’abord « '.$running->title.' » ou annulez son démarrage.');
            }

            $current->update($from === SiteStepStatus::Validee
                ? ['status' => SiteStepStatus::EnCours, 'completed_at' => null, 'completed_by_user_id' => null]
                : ['status' => SiteStepStatus::AFaire, 'started_at' => null]);

            return $current;
        });
    }

    /**
     * Fin du délai d’annulation de la dernière transition (validation ou démarrage), ou null pour une étape à faire.
     */
    public function undoableUntil(SiteStep $step): ?CarbonInterface
    {
        return match ($step->status) {
            SiteStepStatus::Validee => $step->completed_at?->copy()->addHours(self::UNDO_HOURS),
            SiteStepStatus::EnCours => $step->started_at?->copy()->addHours(self::UNDO_HOURS),
            SiteStepStatus::AFaire => null,
        };
    }

    public function ensureEditable(Site $site): void
    {
        if (! in_array($site->status, self::EDITABLE, true)) {
            throw ValidationException::withMessages(['step' => in_array($site->status, [SiteStatus::Termine, SiteStatus::Annule], true)
                ? 'Chantier terminé : la chronologie est clôturée.'
                : 'La chronologie sera disponible après le paiement de l’acompte.']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function step(SiteStep $step, bool $editable, bool $running): array
    {
        $until = $editable ? $this->undoableUntil($step) : null;
        $undoable = $until !== null && $until->isFuture();

        return [
            'id' => $step->id,
            'sequence' => $step->sequence,
            'title' => $step->title,
            'status' => ['value' => $step->status->value, 'label' => $step->status->label()],
            'started_at' => $step->started_at?->toIso8601String(),
            'completed_at' => $step->completed_at?->toIso8601String(),
            'undoable_until' => $undoable ? $until->toIso8601String() : null,
            'subtitle' => match ($step->status) {
                SiteStepStatus::Validee => 'Validée le '.$this->date($step->completed_at).($step->started_at ? ' · démarrée le '.$this->date($step->started_at) : ''),
                SiteStepStatus::EnCours => 'En cours depuis le '.$this->date($step->started_at),
                SiteStepStatus::AFaire => 'À démarrer',
            },
            'actions' => ! $editable ? [] : match ($step->status) {
                SiteStepStatus::AFaire => ['demarrer', 'retirer'],
                SiteStepStatus::EnCours => $undoable ? ['valider', 'annuler'] : ['valider'],
                SiteStepStatus::Validee => $undoable && ! $running ? ['annuler'] : [],
            },
        ];
    }

    private function conflict(string $code, string $message): HttpResponseException
    {
        return new HttpResponseException(response()->json(['message' => $message, 'code' => $code], 409));
    }

    private function date(CarbonInterface $date): string
    {
        return $date->locale('fr')->translatedFormat('j M Y');
    }
}
