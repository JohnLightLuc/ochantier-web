<?php

namespace App\Http\Controllers\Api\V1\Promoter;

use App\Enums\SiteStepStatus;
use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteStep;
use App\Support\IdempotentRequest;
use App\Support\Promoter\SiteSteps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * « Chronologie » du détail chantier. Chaque action renvoie la chronologie à jour.
 */
class SiteStepController extends Controller
{
    public function __construct(private SiteSteps $steps, private IdempotentRequest $idempotency) {}

    public function index(Site $site): JsonResponse
    {
        return response()->json(['data' => $this->steps->summary($site)]);
    }

    public function store(Request $request, Site $site): JsonResponse
    {
        $data = $request->validate(['title' => ['required', 'string', 'max:160']], [
            'title.required' => 'Donnez un nom à l’étape.',
            'title.max' => 'Le nom de l’étape ne doit pas dépasser 160 caractères.',
        ]);
        $step = $this->steps->add($site, $request->user(), trim($data['title']));

        return response()->json(['data' => $this->steps->summary($site), 'message' => 'Étape ajoutée : '.$step->title], 201);
    }

    public function start(Site $site, SiteStep $step): JsonResponse
    {
        $this->steps->start($step);

        return response()->json(['data' => $this->steps->summary($site), 'message' => 'Étape démarrée : '.$step->title]);
    }

    public function complete(Request $request, Site $site, SiteStep $step): JsonResponse
    {
        $this->steps->complete($step, $request->user());

        return response()->json(['data' => $this->steps->summary($site), 'message' => 'Étape validée : '.$step->title]);
    }

    /**
     * « Annuler » la dernière transition (24 h) : from_status = statut affiché par l’application ; en-tête
     * Idempotency-Key conseillé.
     */
    public function revert(Request $request, Site $site, SiteStep $step): JsonResponse
    {
        $from = SiteStepStatus::from($request->validate(SiteSteps::REVERT_RULES, SiteSteps::REVERT_MESSAGES)['from_status']);

        return $this->idempotency->handle('steps.revert:'.$step->id, $request->header('Idempotency-Key'), $request->user(), ['from_status' => $from->value], function () use ($site, $step, $from): JsonResponse {
            $this->steps->revert($step, $from);

            return response()->json([
                'data' => $this->steps->summary($site),
                'message' => ($from === SiteStepStatus::Validee ? 'Validation annulée : ' : 'Démarrage annulé : ').$step->title,
            ]);
        });
    }

    public function destroy(Site $site, SiteStep $step): JsonResponse
    {
        $this->steps->remove($step);

        return response()->json(['data' => $this->steps->summary($site), 'message' => 'Étape retirée']);
    }
}
