<?php

namespace App\Http\Controllers;

use App\Support\Api\AdminApi;
use App\Support\Api\AdminUser;
use App\Support\StaffingPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recherches d’effectifs des professionnels (O’CHANTIER PRO), par l’API (api/v1/admin/staffing-requests) : liste par
 * statut, fiche, et constitution de l’offre (recherche automatique, ou ouvriers choisis après les avoir contactés).
 */
class StaffingRequestController extends Controller
{
    /**
     * Statuts de l’API => libellé et icône de l’onglet. Le premier est la file à traiter.
     */
    public const TABS = [
        'recherche' => ['À traiter', 'person_search'],
        'offre' => ['Offre envoyée', 'send'],
        'payee' => ['Réservées', 'verified'],
        'refusee' => ['Refusées', 'cancel'],
        'annulee' => ['Annulées', 'block'],
    ];

    private const PER_PAGE = 20;

    public function __construct(private AdminApi $api) {}

    public function index(Request $request): Response
    {
        $status = $this->status($request);
        $search = mb_substr(trim((string) $request->string('q')), 0, 100);
        $page = max(1, $request->integer('page', 1));
        $response = $this->api->get('staffing-requests', ['status' => $status, ...($search !== '' ? ['search' => $search] : []), ...($page > 1 ? ['page' => $page] : []), 'per_page' => self::PER_PAGE]);
        $meta = $response->json('meta');
        $rows = array_map(StaffingPresenter::row(...), $response->json('data'));
        $from = $rows ? ($meta['current_page'] - 1) * $meta['per_page'] + 1 : 0;

        return Inertia::render('Staffing/Index', [
            'requests' => [
                'data' => $rows,
                'page' => $meta['current_page'],
                'lastPage' => $meta['last_page'],
                'total' => $meta['total'],
                'from' => $from,
                'to' => $from ? $from + count($rows) - 1 : 0,
            ],
            'status' => $status,
            'search' => $search,
            'tabs' => array_map(fn (string $key, array $tab): array => ['key' => $key, 'label' => $tab[0], 'icon' => $tab[1], 'count' => $meta['counts'][$key] ?? 0], array_keys(self::TABS), self::TABS),
        ]);
    }

    public function show(Request $request, string $staffing): Response
    {
        $data = $this->api->get("staffing-requests/{$staffing}")->json('data');
        $view = StaffingPresenter::request($data);
        $canUpdate = $this->allowed($request, 'missions.update');
        $choosing = $canUpdate && $view['status']['value'] === 'recherche' && $this->allowed($request, 'workers.read');

        return Inertia::render('Staffing/Show', [
            'staffing' => $view,
            'candidates' => $choosing ? $this->candidates($data['id']) : null,
            'can' => ['update' => $canUpdate],
            'header' => $this->header('Recherche d’effectifs', '', [['Recherches d’effectifs', '/recherches-effectifs'], [$view['reference']]]),
        ]);
    }

    /**
     * Envoie l’offre : ouvriers choisis ({line_id, worker_id}), ou recherche automatique si le mode est « auto ».
     */
    public function offer(Request $request, string $staffing): RedirectResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:auto,choix'],
            'workers' => ['required_if:mode,choix', 'array', 'max:200'],
            'workers.*.line_id' => ['required', 'uuid'],
            'workers.*.worker_id' => ['required', 'uuid', 'distinct'],
        ], [
            'workers.required_if' => 'Choisissez au moins un ouvrier.',
            'workers.*.worker_id.distinct' => 'Un même ouvrier ne peut pas être proposé pour deux besoins.',
        ]);

        try {
            $response = $this->api->post("staffing-requests/{$staffing}/offer", $data['mode'] === 'choix' ? ['workers' => $data['workers']] : []);
        } catch (ValidationException $e) {
            Inertia::flash('toastError', collect($e->errors())->flatten()->first());

            return back();
        }

        Inertia::flash('toast', $response->json('message'));

        return back();
    }

    /**
     * Ouvriers validés, disponibles et libres sur la période, pour chaque besoin.
     *
     * @return array<string, array{workers: list<array<string, mixed>>, total: int}> Besoin => ouvriers.
     */
    private function candidates(string $id): array
    {
        return collect($this->api->get("staffing-requests/{$id}/candidates")->json('data'))
            ->mapWithKeys(fn (array $line): array => [$line['line_id'] => ['workers' => array_map(StaffingPresenter::candidate(...), $line['workers']), 'total' => (int) $line['total']]])
            ->all();
    }

    private function status(Request $request): string
    {
        $status = $request->query('statut');

        return is_string($status) && isset(self::TABS[$status]) ? $status : 'recherche';
    }

    private function allowed(Request $request, string $permission): bool
    {
        $user = $request->user();

        return $user instanceof AdminUser && $user->hasPermission($permission);
    }
}
