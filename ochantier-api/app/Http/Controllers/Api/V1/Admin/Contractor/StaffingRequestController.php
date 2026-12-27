<?php

namespace App\Http\Controllers\Api\V1\Admin\Contractor;

use App\Enums\StaffingRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\StaffingRequest;
use App\Support\Admin\AdminAudit;
use App\Support\ApiResponse;
use App\Support\Contractor\ContractorStaffing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Recherches d’effectifs des entrepreneurs dans le Back Office : file des recherches et constitution de l’offre
 * (recherche automatique, ou ouvriers choisis après les avoir contactés).
 */
class StaffingRequestController extends Controller
{
    private const WITH = ['site', 'contractor', 'lines.trade', 'lines.workers.worker.photoMedia', 'installments', 'depositTransaction.operator'];

    public function __construct(private ContractorStaffing $staffing) {}

    /**
     * Page des recherches d’un statut (recherche par défaut) : celles à traiter ou en attente de réponse par date de
     * début, les autres de la plus récente à la plus ancienne. search : référence, professionnel, chantier ou métier.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(StaffingRequestStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $status = StaffingRequestStatus::from($filters['status'] ?? StaffingRequestStatus::Recherche->value);
        $search = trim((string) ($filters['search'] ?? ''));
        $like = '%'.addcslashes($search, '%_\\').'%';
        $requests = StaffingRequest::query()->with(self::WITH)
            ->where('status', $status->value)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('reference', 'ilike', $like)
                ->orWhereHas('contractor', fn (Builder $query) => $query->where('name', 'ilike', $like)->orWhere('reference', 'ilike', $like))
                ->orWhereHas('site', fn (Builder $query) => $query->where('label', 'ilike', $like)->orWhere('reference', 'ilike', $like))
                ->orWhereHas('lines.trade', fn (Builder $query) => $query->where('label', 'ilike', $like))))
            ->orderBy('start_date', in_array($status, [StaffingRequestStatus::Recherche, StaffingRequestStatus::Offre], true) ? 'asc' : 'desc')
            ->orderBy('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
        $counts = StaffingRequest::query()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return ApiResponse::success(array_map($this->detail(...), $requests->items()), meta: [
            'status' => $status->value,
            'count' => count($requests->items()),
            'current_page' => $requests->currentPage(),
            'last_page' => $requests->lastPage(),
            'per_page' => $requests->perPage(),
            'total' => $requests->total(),
            'counts' => collect(StaffingRequestStatus::cases())->mapWithKeys(fn (StaffingRequestStatus $case) => [$case->value => (int) $counts->get($case->value, 0)])->all(),
        ]);
    }

    public function show(string $staffingRequest): JsonResponse
    {
        return ApiResponse::success($this->detail(StaffingRequest::query()->with(self::WITH)->findOrFail($staffingRequest)));
    }

    /**
     * Ouvriers validés, disponibles et libres sur la période, pour chaque besoin d’une recherche ouverte.
     */
    public function candidates(string $staffingRequest): JsonResponse
    {
        return ApiResponse::success($this->staffing->candidateLists(StaffingRequest::query()->findOrFail($staffingRequest)));
    }

    /**
     * Constitue l’offre : workers ([{line_id, worker_id}]) après contact des ouvriers, sinon recherche automatique.
     */
    public function offer(Request $request, string $staffingRequest): JsonResponse
    {
        $data = $request->validate([
            'workers' => ['nullable', 'array', 'max:200'],
            'workers.*.line_id' => ['required', 'uuid'],
            'workers.*.worker_id' => ['required', 'uuid'],
        ]);
        $model = StaffingRequest::query()->findOrFail($staffingRequest);
        $chosen = isset($data['workers']) ? collect($data['workers'])->groupBy('line_id')->map(fn ($rows) => $rows->pluck('worker_id')->all())->all() : null;
        $result = $this->staffing->search($model, $chosen);

        AdminAudit::record($request->user(), 'missions', 'staffing.offer_built', $request, $result, ['status' => 'recherche'], ['status' => $result->status->value]);

        return ApiResponse::success($this->staffing->detail($result), $result->status === StaffingRequestStatus::Offre ? 'Offre envoyée à l’entrepreneur.' : 'Aucun ouvrier disponible pour le moment : la recherche reste ouverte.');
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(StaffingRequest $model): array
    {
        return [
            ...$this->staffing->detail($model),
            'contractor' => $model->contractor->only(['id', 'reference', 'name']),
            'site' => ['id' => $model->site_id, 'reference' => $model->site->reference, 'title' => $model->site->label],
        ];
    }
}
