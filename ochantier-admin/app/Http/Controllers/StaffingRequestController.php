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

    /**
     * Nombre maximum de recherches renvoyées par l’API pour un statut.
     */
    private const API_LIMIT = 200;

    private const CANDIDATES = 100;

    public function __construct(private AdminApi $api) {}

    public function index(Request $request): Response
    {
        $status = $this->status($request) ?? 'recherche';
        $search = trim((string) $request->query('q'));
        $all = $this->requests($status);
        $rows = array_map(StaffingPresenter::row(...), $all);

        // L’API ne filtre que par statut : la recherche porte sur les lignes reçues.
        if ($search !== '') {
            $rows = array_values(array_filter($rows, fn (array $r): bool => mb_stripos(implode(' ', [$r['reference'], $r['contractor'], $r['site'], $r['siteRef'], $r['summary']]), $search) !== false));
        }

        return Inertia::render('Staffing/Index', [
            'requests' => $rows,
            'status' => $status,
            'search' => $search,
            'truncated' => count($all) >= self::API_LIMIT,
            'tabs' => array_map(fn (string $key, array $tab): array => ['key' => $key, 'label' => $tab[0], 'icon' => $tab[1], 'count' => $key === $status ? count($all) : null], array_keys(self::TABS), self::TABS),
        ]);
    }

    public function show(Request $request, string $staffing): Response
    {
        $data = $this->find($staffing, $this->status($request));
        $view = StaffingPresenter::request($data);
        $canUpdate = $this->allowed($request, 'missions.update');
        $choosing = $canUpdate && $view['status']['value'] === 'recherche' && $this->allowed($request, 'workers.read');

        return Inertia::render('Staffing/Show', [
            'staffing' => $view,
            'candidates' => $choosing ? $this->candidates($data['lines']) : null,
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
     * L’API n’a pas de fiche : la recherche est retrouvée dans les listes, en commençant par le statut indiqué.
     *
     * @return array<string, mixed>
     */
    private function find(string $id, ?string $hint): array
    {
        foreach (array_unique(array_filter([$hint, ...array_keys(self::TABS)])) as $status) {
            if ($found = collect($this->requests($status))->firstWhere('id', $id)) {
                return $found;
            }
        }

        abort(404);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function requests(string $status): array
    {
        return $this->api->get('staffing-requests', ['status' => $status])->json('data');
    }

    /**
     * Ouvriers validés et disponibles de chaque métier demandé, les mieux notés d’abord. Une affectation déjà prévue
     * sur la période est refusée par l’API à l’envoi.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, array{workers: list<array<string, mixed>>, total: int}> Métier => ouvriers.
     */
    private function candidates(array $lines): array
    {
        $candidates = [];

        foreach (array_unique(array_column(array_column($lines, 'trade'), 'id')) as $trade) {
            $response = $this->api->get('workers', ['trade_id' => $trade, 'status' => 'valide', 'availability' => 'disponible', 'sort' => 'rating', 'direction' => 'desc', 'per_page' => self::CANDIDATES]);
            $candidates[$trade] = ['workers' => array_map(StaffingPresenter::candidate(...), $response->json('data')), 'total' => (int) $response->json('meta.total')];
        }

        return $candidates;
    }

    private function status(Request $request): ?string
    {
        $status = $request->query('statut');

        return is_string($status) && isset(self::TABS[$status]) ? $status : null;
    }

    private function allowed(Request $request, string $permission): bool
    {
        $user = $request->user();

        return $user instanceof AdminUser && $user->hasPermission($permission);
    }
}
