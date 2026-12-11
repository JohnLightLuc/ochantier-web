<?php

namespace App\Http\Controllers\Api\V1\Promoter;

use App\Enums\DocumentVerificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\Promoter\SiteDocumentResource;
use App\Models\Document;
use App\Models\Site;
use App\Support\Promoter\PromoterAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * « Documents de mes chantiers » : pièces en vigueur de tous les chantiers visibles (le technicien, ceux dont il est
 * responsable), les plus récentes d’abord.
 */
class SiteDocumentController extends Controller
{
    /**
     * Filtres : site_id, type (code du type de document), q (nom du fichier, libellé de la pièce ou du chantier).
     * Taille de page : per_page (ou son alias limit, pour le mobile), 20 par défaut.
     */
    public function index(Request $request, PromoterAccess $access): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'type' => ['nullable', 'string', 'max:60'],
            'q' => ['nullable', 'string', 'max:80'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], [
            'site_id.uuid' => 'Chantier invalide.',
        ]);

        $sites = $access->scopeSites(Site::query(), $request->user());
        $like = isset($filters['q']) ? '%'.addcslashes($filters['q'], '%_\\').'%' : null;

        $documents = Document::query()
            ->where('owner_type', (new Site)->getMorphClass())
            ->whereIn('owner_id', $sites->clone()->select('id'))
            ->where('verification_status', '!=', DocumentVerificationStatus::Remplace->value)
            ->when($filters['site_id'] ?? null, fn (Builder $query, string $siteId) => $query->where('owner_id', $siteId))
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->whereHas('documentType', fn (Builder $query) => $query->where('code', $type)))
            ->when($like, fn (Builder $query, string $like) => $query->where(fn (Builder $query) => $query
                ->where('label', 'ilike', $like)
                ->orWhereHas('files', fn (Builder $query) => $query->where('original_name', 'ilike', $like))
                ->orWhereIn('owner_id', $sites->clone()->where('label', 'ilike', $like)->select('id'))))
            ->with(['documentType', 'files', 'owner'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? $filters['limit'] ?? 20))
            ->withQueryString();

        return SiteDocumentResource::collection($documents);
    }
}
