<?php

namespace App\Support\Promoter;

use App\Enums\PaymentScheduleType;
use App\Enums\PaymentTransactionStatus;
use App\Enums\RefundStatus;
use App\Enums\WorkDayStatus;
use App\Models\Assignment;
use App\Models\Mission;
use App\Models\PaymentAllocation;
use App\Models\PaymentSchedule;
use App\Models\PaymentTransaction;
use App\Models\Refund;
use App\Models\Site;
use App\Models\SiteStep;
use App\Models\User;
use App\Models\WorkDay;
use App\Support\Documents\SimplePdf;
use App\Support\Media\MediaStore;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * « Dépenses par étape » : main-d’œuvre due et payée sur une étape du chantier, à une date de situation.
 *
 * Aucune saisie dédiée : une journée appartient à l’étape en cours ce jour-là (une seule étape en cours à la fois ;
 * le jour où l’une est validée et la suivante démarrée, la journée va à la seconde). Un paiement d’échéance est
 * ventilé sur les ouvriers et les étapes au prorata du coût des journées validées de la période qu’il règle
 * (journées prévues à défaut) ; la commission O’Chantier en est exclue. L’acompte est une avance, imputée sur chaque
 * échéance à hauteur de sa part déduite. Montants entiers en FCFA.
 */
class LaborExpenses
{
    public const TIMEZONE = 'Africa/Abidjan';

    public const TIMEZONE_LABEL = 'GMT, Abidjan';

    /**
     * « Liste type » proposée au promoteur.
     */
    public const TEMPLATE = [
        'Installation de chantier',
        'Terrassement',
        'Fondations',
        'Soubassement',
        'Élévation des murs',
        'Dalle / plancher',
        'Charpente et toiture',
        'Plomberie',
        'Électricité',
        'Enduits et crépissage',
        'Carrelage et revêtements',
        'Menuiseries',
        'Peinture et finitions',
    ];

    /**
     * Journées prises en compte : validées (dues) ou en attente de validation.
     */
    private const COUNTED_DAYS = [WorkDayStatus::Valide, WorkDayStatus::EnCours, WorkDayStatus::AValider];

    public function __construct(private SiteSteps $steps, private PromoterPayments $payments, private MediaStore $media) {}

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay();
    }

    /**
     * Étapes du chantier et liste type.
     *
     * @return array<string, mixed>
     */
    public function catalog(Site $site): array
    {
        $steps = $site->steps()->orderBy('sequence')->get();
        $workers = $this->workersPerStep($site, $steps);

        return [
            'today' => $this->today()->toDateString(),
            'timezone' => self::TIMEZONE,
            'timezone_label' => self::TIMEZONE_LABEL,
            'template_titles' => self::TEMPLATE,
            'steps' => $steps->map(fn (SiteStep $step) => $this->step($step, $workers[$step->id] ?? 0))->values()->all(),
        ];
    }

    /**
     * @param  array{title: string, description?: string|null, planned_start_date?: string|null, planned_end_date?: string|null, labor_budget?: int|null}  $data
     * @return array<string, mixed>
     */
    public function addStep(Site $site, User $author, array $data): array
    {
        $step = DB::transaction(function () use ($site, $author, $data): SiteStep {
            Site::query()->whereKey($site->getKey())->lockForUpdate()->first();
            $title = trim($data['title']);

            if ($this->titleTaken($site, $title)) {
                $message = 'Une étape porte déjà ce nom sur ce chantier.';

                throw new HttpResponseException(response()->json(['message' => $message, 'code' => 'step_title_taken', 'errors' => ['title' => [$message]]], 422));
            }

            return $this->steps->add($site, $author, $title, [
                'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
                'planned_start_date' => $data['planned_start_date'] ?? null,
                'planned_end_date' => $data['planned_end_date'] ?? null,
                'labor_budget' => $data['labor_budget'] ?? null,
            ]);
        });

        return $this->step($step->refresh(), 0);
    }

    /**
     * Ajoute les titres de la liste type absents du chantier.
     *
     * @return array<string, mixed>
     */
    public function applyTemplate(Site $site, User $author): array
    {
        $added = DB::transaction(function () use ($site, $author): int {
            Site::query()->whereKey($site->getKey())->lockForUpdate()->first();
            $this->steps->ensureEditable($site);
            $added = 0;

            foreach (self::TEMPLATE as $title) {
                if (! $this->titleTaken($site, $title)) {
                    $this->steps->add($site, $author, $title);
                    $added++;
                }
            }

            return $added;
        });

        return ['added_count' => $added, ...$this->catalog($site)];
    }

    /**
     * Dépenses de main-d’œuvre de l’étape à la date de situation, par ouvrier.
     *
     * @param  list<string>  $trades  codes métier retenus ; vide = tous
     * @return array{step_id: string, as_of: string, workers: list<array<string, mixed>>}
     */
    public function report(Site $site, SiteStep $step, CarbonImmutable $asOf, array $trades = []): array
    {
        $end = $asOf->setTimezone(self::TIMEZONE)->endOfDay();
        $missions = Mission::query()->where('site_id', $site->getKey())->with('pricingSnapshot')->get()->keyBy('id');
        $assignments = Assignment::query()->whereIn('mission_id', $missions->keys())->with(['worker.photoMedia', 'need.trade'])->get()->keyBy('id');
        $windows = $this->windows($site->steps()->whereNotNull('started_at')->get());
        $validated = WorkDay::query()->whereIn('mission_id', $missions->keys())->where('status', WorkDayStatus::Valide)->get();

        /** @var array<string, array<string, mixed>> $rows par affectation */
        $rows = [];
        $row = function (string $assignmentId) use (&$rows): array {
            return $rows[$assignmentId] ??= ['days' => [], 'paid' => 0, 'unassigned' => 0, 'advance' => 0, 'imputed' => 0, 'payments' => []];
        };

        $days = WorkDay::query()->whereIn('mission_id', $missions->keys())
            ->whereIn('status', self::COUNTED_DAYS)
            ->whereDate('work_date', '<=', $asOf->toDateString())
            ->orderBy('work_date')
            ->get();

        foreach ($days as $day) {
            if ($this->stepOn($windows, $day->work_date->toDateString()) === $step->id) {
                $row($day->assignment_id);
                $rows[$day->assignment_id]['days'][] = $day;
            }
        }

        foreach ($this->transactions($missions) as $transaction) {
            $status = $this->statusAt($transaction, $end);

            if ($status === null) {
                continue;
            }

            $counted = $status === 'succeeded';

            foreach ($transaction->allocations as $allocation) {
                $schedule = $allocation->paymentSchedule;
                $mission = $missions[$schedule->mission_id];

                if ($schedule->schedule_type === PaymentScheduleType::Acompte) {
                    if ($counted) {
                        $snapshot = $mission->pricingSnapshot;
                        $labor = $this->share($allocation->amount, $snapshot->workers_base_amount, $snapshot->workers_base_amount + $snapshot->promoter_commission_amount);

                        foreach ($this->distribute($labor, $this->plannedWeights($mission, $assignments, null)) as $assignmentId => $part) {
                            $row($assignmentId);
                            $rows[$assignmentId]['advance'] += $part;
                            $rows[$assignmentId]['advance_date'] = $transaction->completed_at;
                        }
                    }

                    continue;
                }

                $weights = $this->weights($schedule, $mission, $assignments, $validated, $windows);
                $cash = $this->share($allocation->amount, $schedule->workers_amount, $schedule->workers_amount + $schedule->promoter_commission_amount);
                $imputation = $schedule->amount_due > 0
                    ? $this->share(intdiv($schedule->deposit_deduction_amount * $allocation->amount, $schedule->amount_due), $schedule->workers_amount, $schedule->workers_amount + $schedule->promoter_commission_amount)
                    : 0;

                foreach (['payment' => $cash, 'advance_imputation' => $imputation] as $kind => $amount) {
                    if ($amount === 0) {
                        continue;
                    }

                    foreach ($this->distribute($amount, $weights) as $key => $part) {
                        [$assignmentId, $stepId] = explode('|', $key);
                        $row($assignmentId);

                        if ($counted && $kind === 'advance_imputation') {
                            $rows[$assignmentId]['imputed'] += $part;
                        }

                        if ($stepId === '') {
                            $rows[$assignmentId]['unassigned'] += $counted ? $part : 0;

                            continue;
                        }

                        if ($stepId !== $step->id) {
                            continue;
                        }

                        $rows[$assignmentId]['paid'] += $counted ? $part : 0;
                        $lineKey = $kind === 'payment' ? $transaction->id : $allocation->id;
                        $line = $rows[$assignmentId]['payments'][$lineKey] ?? $this->paymentLine($transaction, $kind, $status, $kind === 'payment' ? $transaction->id : $allocation->id);
                        $line['amount'] += $part;
                        $rows[$assignmentId]['payments'][$lineKey] = $line;
                    }
                }
            }
        }

        foreach ($this->refunds($missions, $end) as [$refund, $original]) {
            /** @var Refund $refund */
            /** @var PaymentTransaction $original */
            $weights = [];

            foreach ($original->allocations as $allocation) {
                $schedule = $allocation->paymentSchedule;

                if ($schedule->schedule_type === PaymentScheduleType::Acompte) {
                    continue;
                }

                $cash = $this->share($allocation->amount, $schedule->workers_amount, $schedule->workers_amount + $schedule->promoter_commission_amount);

                foreach ($this->distribute($cash, $this->weights($schedule, $missions[$schedule->mission_id], $assignments, $validated, $windows)) as $key => $part) {
                    $weights[$key] = ($weights[$key] ?? 0) + $part;
                }
            }

            $labor = $this->share($refund->amount, array_sum($weights), $original->amount);

            foreach ($this->distribute($labor, $weights) as $key => $part) {
                [$assignmentId, $stepId] = explode('|', $key);
                $row($assignmentId);

                if ($stepId === '') {
                    $rows[$assignmentId]['unassigned'] -= $part;

                    continue;
                }

                if ($stepId === $step->id) {
                    $rows[$assignmentId]['paid'] -= $part;
                    $line = $rows[$assignmentId]['payments'][$refund->id] ?? [
                        'id' => $refund->id,
                        'date' => $this->date($refund->executed_at),
                        'kind' => 'refund',
                        'method' => $original->operator?->code,
                        'status' => 'succeeded',
                        'cancelled_at' => null,
                        'amount' => 0,
                        'total_amount' => -$refund->amount,
                        'advance_date' => null,
                        'advance_amount' => null,
                    ];
                    $line['amount'] -= $part;
                    $rows[$assignmentId]['payments'][$refund->id] = $line;
                }
            }
        }

        return [
            'step_id' => $step->id,
            'as_of' => $asOf->toDateString(),
            'workers' => $this->workers($rows, $assignments, $trades),
        ];
    }

    /**
     * PDF « Dépenses de main-d’œuvre par étape » avec les filtres affichés dans l’app.
     *
     * @param  list<string>  $trades
     */
    public function pdf(Site $site, SiteStep $step, CarbonImmutable $asOf, array $trades): string
    {
        $workers = collect($this->report($site, $step, $asOf, $trades)['workers']);
        $sum = fn (string $field, ?Collection $rows = null) => (int) ($rows ?? $workers)->sum($field);
        $money = fn (int $amount) => $this->payments->money($amount);
        $due = $sum('due_amount');
        $paid = $sum('paid_amount');
        $location = collect([$site->address, $site->commune?->name])->filter()->unique()->implode(', ');
        $tradeLabels = $workers->pluck('trade.label')->unique()->values();

        $pdf = (new SimplePdf)
            ->title('DÉPENSES DE MAIN-D’ŒUVRE PAR ÉTAPE')
            ->text('O’CHANTIER · Généré le '.$this->dateLabel(CarbonImmutable::now(self::TIMEZONE)), 10)
            ->space()
            ->text($site->label, 14, true)
            ->text('Réf. '.$site->reference.($location !== '' ? ' · '.$location : ''))
            ->row('Étape', $step->title)
            ->row('Date de situation', $this->dateLabel($asOf).' (23:59, '.self::TIMEZONE_LABEL.')')
            ->row('Corps de métier', $trades === [] ? 'Tous' : ($tradeLabels->isEmpty() ? implode(', ', $trades) : $tradeLabels->implode(', ')));

        $pdf->heading('Totaux')
            ->row('Main-d’œuvre due', $money($due))
            ->row('Montant payé', $money($paid))
            ->row($due - $paid < 0 ? 'Trop-perçu' : 'Reste à payer', $money(abs($due - $paid)), true)
            ->row('Avances non imputées', $money($sum('unimputed_advance_amount')));

        if ($step->labor_budget) {
            $pdf->row('Budget prévu · restant', $money($step->labor_budget).' · '.$money($step->labor_budget - $due));
        }

        $pdf->row('Dépenses à affecter', $money($sum('unassigned_amount')));

        if ($workers->isEmpty()) {
            $pdf->heading('Détail')->text('Aucune dépense de main-d’œuvre sur cette étape à cette date.');
        }

        foreach ($workers->groupBy('trade.label') as $label => $group) {
            $pdf->heading($label);

            foreach ($group as $worker) {
                $pdf->row($worker['worker']['name'].' · '.$this->rateLabel($worker['rates']), 'Dû '.$money($worker['due_amount']).' · Payé '.$money($worker['paid_amount']));
            }

            $pdf->row('Sous-total '.$label, 'Dû '.$money($sum('due_amount', $group)).' · Payé '.$money($sum('paid_amount', $group)), true);
        }

        $pdf->heading('Total général')
            ->row('Dû · Payé · Reste', $money($due).' · '.$money($paid).' · '.$money($due - $paid), true)
            ->space(20)
            ->text('Dépenses de main-d’œuvre uniquement : matériaux, locations et autres frais exclus. Commission', 9)
            ->text('O’Chantier exclue. Prestations validées et paiements réussis jusqu’à la date de situation incluse.', 9);

        return $pdf->render();
    }

    public function filename(Site $site, SiteStep $step, CarbonImmutable $asOf): string
    {
        return 'Depenses_MO_'.$this->slug($site->label, 'chantier').'_'.$this->slug($step->title, 'etape').'_'.$asOf->toDateString().'.pdf';
    }

    private function titleTaken(Site $site, string $title): bool
    {
        return $site->steps()->whereRaw('lower(title) = ?', [mb_strtolower(trim($title))])->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function step(SiteStep $step, int $workers): array
    {
        return [
            'id' => $step->id,
            'title' => $step->title,
            'status' => $step->status->value,
            'description' => $step->description,
            'planned_start_date' => $step->planned_start_date?->toDateString(),
            'planned_end_date' => $step->planned_end_date?->toDateString(),
            'labor_budget' => $step->labor_budget,
            'workers_count' => $workers,
        ];
    }

    /**
     * Nombre d’ouvriers ayant au moins une journée sur chaque étape.
     *
     * @param  Collection<int, SiteStep>  $steps
     * @return array<string, int>
     */
    private function workersPerStep(Site $site, Collection $steps): array
    {
        $windows = $this->windows($steps->whereNotNull('started_at'));

        if ($windows === []) {
            return [];
        }

        $workers = [];
        $days = WorkDay::query()
            ->whereIn('mission_id', Mission::query()->where('site_id', $site->getKey())->select('id'))
            ->whereIn('status', self::COUNTED_DAYS)
            ->get(['worker_id', 'work_date']);

        foreach ($days as $day) {
            if ($stepId = $this->stepOn($windows, $day->work_date->toDateString())) {
                $workers[$stepId][$day->worker_id] = true;
            }
        }

        return array_map('count', $workers);
    }

    /**
     * Période réelle de chaque étape démarrée, en dates du fuseau du chantier, de la plus récente à la plus ancienne.
     *
     * @param  Collection<int, SiteStep>  $steps
     * @return list<array{id: string, from: string, to: string|null}>
     */
    private function windows(Collection $steps): array
    {
        return $steps->sortByDesc(fn (SiteStep $step) => $step->started_at->getTimestamp())
            ->map(fn (SiteStep $step) => [
                'id' => $step->id,
                'from' => $step->started_at->setTimezone(self::TIMEZONE)->toDateString(),
                'to' => $step->completed_at?->setTimezone(self::TIMEZONE)->toDateString(),
            ])
            ->values()
            ->all();
    }

    /**
     * Étape en cours à cette date (la plus récemment démarrée au jour charnière), ou null.
     *
     * @param  list<array{id: string, from: string, to: string|null}>  $windows
     */
    private function stepOn(array $windows, string $date): ?string
    {
        foreach ($windows as $window) {
            if ($window['from'] <= $date && ($window['to'] === null || $window['to'] >= $date)) {
                return $window['id'];
            }
        }

        return null;
    }

    /**
     * Poids de ventilation d’une échéance : coût des journées validées de sa période par affectation et étape
     * (clé « affectation|étape », étape vide hors de toute étape) ; à défaut, les journées prévues.
     *
     * @param  Collection<string, Assignment>  $assignments
     * @param  Collection<int, WorkDay>  $validated
     * @param  list<array{id: string, from: string, to: string|null}>  $windows
     * @return array<string, int>
     */
    private function weights(PaymentSchedule $schedule, Mission $mission, Collection $assignments, Collection $validated, array $windows): array
    {
        $from = $schedule->period_start?->toDateString();
        $to = $schedule->period_end?->toDateString();
        $weights = [];

        foreach ($validated as $day) {
            $date = $day->work_date->toDateString();

            if ($day->mission_id !== $mission->id || ($from !== null && $date < $from) || ($to !== null && $date > $to)) {
                continue;
            }

            $key = $day->assignment_id.'|'.$this->stepOn($windows, $date);
            $weights[$key] = ($weights[$key] ?? 0) + $this->rate($assignments[$day->assignment_id] ?? null);
        }

        if (array_sum($weights) > 0) {
            return $weights;
        }

        foreach ($this->plannedWeights($mission, $assignments, [$from, $to], $windows) as $key => $weight) {
            $weights[$key] = $weight;
        }

        return $weights;
    }

    /**
     * Journées prévues des affectations de la mission (dans la période donnée), clé « affectation » ou
     * « affectation|étape » quand les étapes sont fournies.
     *
     * @param  Collection<string, Assignment>  $assignments
     * @param  array{0: string|null, 1: string|null}|null  $period
     * @param  list<array{id: string, from: string, to: string|null}>|null  $windows
     * @return array<string, int>
     */
    private function plannedWeights(Mission $mission, Collection $assignments, ?array $period, ?array $windows = null): array
    {
        $weights = [];

        foreach ($assignments->where('mission_id', $mission->id) as $assignment) {
            $start = CarbonImmutable::parse(max($assignment->planned_start_date->toDateString(), $period[0] ?? '0000-01-01'));
            $end = CarbonImmutable::parse(min($assignment->planned_end_date->toDateString(), $period[1] ?? '9999-12-31'));

            for ($date = $start; $date->lte($end); $date = $date->addDay()) {
                $key = $windows === null ? $assignment->id : $assignment->id.'|'.$this->stepOn($windows, $date->toDateString());
                $weights[$key] = ($weights[$key] ?? 0) + max(1, $this->rate($assignment));
            }
        }

        return $weights;
    }

    private function rate(?Assignment $assignment): int
    {
        return (int) ($assignment?->promoter_daily_rate ?? $assignment?->worker_net_daily_rate ?? 0);
    }

    /**
     * $amount × $part / $whole, arrondi à l’unité.
     */
    private function share(int $amount, int $part, int $whole): int
    {
        return $whole > 0 ? (int) round($amount * $part / $whole) : 0;
    }

    /**
     * Répartit $amount au prorata des poids, au franc près (plus forts restes) : la somme des parts vaut $amount.
     *
     * @param  array<string, int>  $weights
     * @return array<string, int>
     */
    private function distribute(int $amount, array $weights): array
    {
        $weights = array_filter($weights, fn (int $weight) => $weight > 0);
        $total = array_sum($weights);

        if ($total === 0 || $amount === 0) {
            return [];
        }

        $sign = $amount < 0 ? -1 : 1;
        $amount = abs($amount);
        $parts = [];
        $remainders = [];

        foreach ($weights as $key => $weight) {
            $parts[$key] = intdiv($amount * $weight, $total);
            $remainders[$key] = ($amount * $weight) % $total;
        }

        arsort($remainders);

        foreach (array_slice(array_keys($remainders), 0, $amount - array_sum($parts)) as $key) {
            $parts[$key]++;
        }

        return array_map(fn (int $part) => $sign * $part, $parts);
    }

    /**
     * Paiements du promoteur qui ont réglé des échéances des missions du chantier.
     *
     * @param  Collection<string, Mission>  $missions
     * @return Collection<int, PaymentTransaction>
     */
    private function transactions(Collection $missions): Collection
    {
        $scheduleIds = PaymentSchedule::query()->whereIn('mission_id', $missions->keys())->select('id');

        return PaymentTransaction::query()
            ->whereIn('id', PaymentAllocation::query()->whereIn('payment_schedule_id', $scheduleIds)->select('transaction_id'))
            ->with(['allocations' => fn ($query) => $query->whereIn('payment_schedule_id', $scheduleIds)->with('paymentSchedule'), 'operator', 'statusHistories'])
            ->orderBy('completed_at')
            ->get();
    }

    /**
     * Remboursements exécutés au plus tard à la date de situation, avec le paiement d’origine.
     *
     * @param  Collection<string, Mission>  $missions
     * @return list<array{0: Refund, 1: PaymentTransaction}>
     */
    private function refunds(Collection $missions, CarbonInterface $end): array
    {
        $refunds = Refund::query()->whereIn('mission_id', $missions->keys())
            ->where('status', RefundStatus::Execute)
            ->where('executed_at', '<=', $end)
            ->get();
        $originals = $this->transactions($missions)->keyBy('id');

        return $refunds->filter(fn (Refund $refund) => $originals->has($refund->original_transaction_id))
            ->map(fn (Refund $refund) => [$refund, $originals[$refund->original_transaction_id]])
            ->values()
            ->all();
    }

    /**
     * État du paiement tel qu’il était à la date de situation : succeeded, cancelled, failed ; null s’il n’était
     * pas encore abouti.
     */
    private function statusAt(PaymentTransaction $transaction, CarbonInterface $end): ?string
    {
        $last = $transaction->statusHistories->filter(fn ($history) => $history->created_at->lte($end))->sortBy('created_at')->last();

        return match ($last === null ? null : PaymentTransactionStatus::from($last->getRawOriginal('to_status'))) {
            PaymentTransactionStatus::Reussie => 'succeeded',
            PaymentTransactionStatus::Annulee => 'cancelled',
            PaymentTransactionStatus::Echouee, PaymentTransactionStatus::Expiree => 'failed',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentLine(PaymentTransaction $transaction, string $kind, string $status, string $id): array
    {
        $cancelled = $status === 'cancelled'
            ? $transaction->statusHistories->first(fn ($history) => $history->getRawOriginal('to_status') === PaymentTransactionStatus::Annulee->value)?->created_at
            : null;

        return [
            'id' => $id,
            'date' => $this->date($transaction->completed_at ?? $transaction->initiated_at),
            'kind' => $kind,
            'method' => $transaction->operator?->code,
            'status' => $status,
            'cancelled_at' => $cancelled ? $this->date($cancelled) : null,
            'amount' => 0,
            'total_amount' => $transaction->amount,
            'advance_date' => null,
            'advance_amount' => null,
        ];
    }

    /**
     * Lignes par ouvrier et métier, triées par métier puis nom ; seuls ceux qui ont une journée sur l’étape.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @param  Collection<string, Assignment>  $assignments
     * @param  list<string>  $trades
     * @return list<array<string, mixed>>
     */
    private function workers(array $rows, Collection $assignments, array $trades): array
    {
        $groups = [];

        foreach ($rows as $assignmentId => $row) {
            $assignment = $assignments[$assignmentId];
            $key = $assignment->worker_id.'|'.$assignment->need->trade->code;
            $group = $groups[$key] ?? ['assignment' => $assignment, 'days' => [], 'paid' => 0, 'unassigned' => 0, 'advance' => 0, 'imputed' => 0, 'advance_date' => null, 'payments' => []];
            $group['days'] = [...$group['days'], ...array_map(fn (WorkDay $day) => [$day, $this->rate($assignment)], $row['days'])];

            foreach (['paid', 'unassigned', 'advance', 'imputed'] as $field) {
                $group[$field] += $row[$field];
            }

            $group['advance_date'] = $row['advance_date'] ?? $group['advance_date'];

            foreach ($row['payments'] as $lineKey => $line) {
                if (isset($group['payments'][$lineKey])) {
                    $group['payments'][$lineKey]['amount'] += $line['amount'];
                } else {
                    $group['payments'][$lineKey] = $line;
                }
            }

            $groups[$key] = $group;
        }

        return collect($groups)
            ->filter(fn (array $group) => $group['days'] !== [])
            ->filter(fn (array $group) => $trades === [] || in_array($group['assignment']->need->trade->code, $trades, true))
            ->map(fn (array $group) => $this->worker($group))
            ->sortBy(fn (array $worker) => $worker['trade']['label'].'|'.$worker['worker']['name'])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function worker(array $group): array
    {
        /** @var Assignment $assignment */
        $assignment = $group['assignment'];
        $worker = $assignment->worker;
        $rates = [];
        $interventions = [];
        $due = 0;
        $pending = 0;

        foreach ($group['days'] as [$day, $rate]) {
            /** @var WorkDay $day */
            $valid = $day->status === WorkDayStatus::Valide;
            $monday = $day->work_date->copy()->startOfWeek(CarbonInterface::MONDAY)->toDateString();
            $week = $monday.'|'.($valid ? 1 : 0);
            $interventions[$week] ??= ['kind' => 'week', 'date' => $monday, 'label' => null, 'quantity' => 0, 'unit' => 'day', 'amount' => 0, 'validated' => $valid];
            $interventions[$week]['quantity']++;
            $interventions[$week]['amount'] += $rate;

            if ($valid) {
                $rates[$rate] ??= ['unit' => 'day', 'quantity' => 0, 'rate' => $rate];
                $rates[$rate]['quantity']++;
                $due += $rate;
            } else {
                $pending++;
            }
        }

        $dates = array_map(fn (array $item) => $item[0]->work_date->toDateString(), $group['days']);
        $payments = collect($group['payments'])->filter(fn (array $line) => $line['amount'] !== 0)->map(function (array $line) use ($group): array {
            if ($line['kind'] === 'advance_imputation') {
                $line['advance_date'] = $group['advance_date'] ? $this->date($group['advance_date']) : null;
                $line['advance_amount'] = $group['advance'];
            }

            return $line;
        })->sortBy('date')->values()->all();

        return [
            'worker' => [
                'id' => $worker->id,
                'name' => trim($worker->first_name.' '.$worker->last_name),
                'avatar_url' => $worker->photoMedia ? $this->media->temporaryUrl($worker->photoMedia) : null,
            ],
            'trade' => ['code' => $assignment->need->trade->code, 'label' => $assignment->need->trade->label],
            'period_start' => min($dates),
            'period_end' => max($dates),
            'rates' => array_values($rates),
            'due_amount' => $due,
            'paid_amount' => $group['paid'],
            'pending_count' => $pending,
            'unimputed_advance_amount' => max(0, $group['advance'] - $group['imputed']),
            'unassigned_amount' => $group['unassigned'],
            'interventions' => collect($interventions)->sortBy('date')->values()->all(),
            'payments' => $payments,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rates
     */
    private function rateLabel(array $rates): string
    {
        return $rates === [] ? 'en attente de validation' : collect($rates)->map(fn (array $rate) => $rate['quantity'].' j × '.$this->payments->money($rate['rate']))->implode(' + ');
    }

    private function date(CarbonInterface $date): string
    {
        return $date->copy()->setTimezone(self::TIMEZONE)->toDateString();
    }

    private function dateLabel(CarbonInterface $date): string
    {
        return $date->locale('fr')->translatedFormat('j M Y');
    }

    /**
     * Accents retirés, suites de caractères non alphanumériques remplacées par « _ » (même règle que l’app).
     */
    private function slug(?string $raw, string $fallback): string
    {
        $slug = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', Str::ascii(str_replace(['œ', 'Œ', 'æ', 'Æ'], ['oe', 'OE', 'ae', 'AE'], (string) $raw))), '_');

        return $slug === '' ? $fallback : $slug;
    }
}
