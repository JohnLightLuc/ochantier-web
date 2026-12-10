<?php

namespace App\Http\Controllers\Api\V1\Promoter;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteStep;
use App\Support\IdempotentRequest;
use App\Support\Promoter\LaborExpenses;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * « Dépenses par étape » : étapes enrichies (dates prévues, budget), liste type, dépenses de main-d’œuvre d’une
 * étape à une date de situation et leur export PDF.
 */
class LaborExpenseController extends Controller
{
    public function __construct(private LaborExpenses $expenses, private IdempotentRequest $idempotency) {}

    public function steps(Site $site): JsonResponse
    {
        return response()->json(['data' => $this->expenses->catalog($site)]);
    }

    /**
     * « Créer l’étape » : en-tête Idempotency-Key conseillé.
     */
    public function storeStep(Request $request, Site $site): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'planned_start_date' => ['nullable', 'date_format:Y-m-d'],
            'planned_end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:planned_start_date'],
            'labor_budget' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
        ], [
            'title.required' => 'Donnez un nom à l’étape.',
            'title.max' => 'Le nom de l’étape ne doit pas dépasser 160 caractères.',
            'planned_end_date.after_or_equal' => 'La date de fin ne peut pas précéder la date de début.',
            'labor_budget.integer' => 'Le budget doit être un montant entier en FCFA.',
        ]);

        return $this->idempotency->handle('labor_steps.store:'.$site->id, $request->header('Idempotency-Key'), $request->user(), $data,
            fn () => response()->json(['data' => $this->expenses->addStep($site, $request->user(), $data)], 201));
    }

    /**
     * « Utiliser la liste type » : en-tête Idempotency-Key conseillé.
     */
    public function applyTemplate(Request $request, Site $site): JsonResponse
    {
        return $this->idempotency->handle('labor_steps.template:'.$site->id, $request->header('Idempotency-Key'), $request->user(), [],
            fn () => response()->json(['data' => $this->expenses->applyTemplate($site, $request->user())]));
    }

    public function index(Request $request, Site $site): JsonResponse
    {
        [$step, $asOf] = $this->filters($request, $site);

        return response()->json(['data' => $this->expenses->report($site, $step, $asOf)]);
    }

    public function pdf(Request $request, Site $site): Response
    {
        [$step, $asOf, $trades] = $this->filters($request, $site);

        return response($this->expenses->pdf($site, $step, $asOf, $trades), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->expenses->filename($site, $step, $asOf).'"',
        ]);
    }

    /**
     * Étape du chantier (404 sinon), date de situation (aujourd’hui par défaut, jamais future) et métiers retenus.
     *
     * @return array{0: SiteStep, 1: CarbonImmutable, 2: list<string>}
     */
    private function filters(Request $request, Site $site): array
    {
        $data = $request->validate([
            'step_id' => ['required', 'uuid'],
            'as_of' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$this->expenses->today()->toDateString()],
            'trades' => ['nullable', 'string', 'max:500'],
        ], [
            'step_id.required' => 'Choisissez une étape.',
            'as_of.date_format' => 'La date de situation doit être au format AAAA-MM-JJ.',
            'as_of.before_or_equal' => 'La date de situation ne peut pas être dans le futur.',
        ]);

        $step = $site->steps()->whereKey($data['step_id'])->firstOrFail();
        $asOf = isset($data['as_of']) ? CarbonImmutable::createFromFormat('!Y-m-d', $data['as_of'], LaborExpenses::TIMEZONE) : $this->expenses->today();
        $trades = array_values(array_filter(array_map('trim', explode(',', (string) ($data['trades'] ?? '')))));

        return [$step, $asOf, $trades];
    }
}
