<?php

namespace App\Http\Requests\V1\Contractor;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Filtres du catalogue « Choisir des ouvriers » : trade_id, city_id, search, max_rate, available ; site_id signale
 * les ouvriers déjà dans l’équipe de ce chantier. Pagination facultative : page, per_page (ou son alias limit), 20 par
 * défaut dès que l’un des trois est envoyé ; sans eux, la liste reste celle d’avant (100 ouvriers au plus).
 */
class WorkerCatalogRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 20;

    public const MAX_PER_PAGE = 100;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'site_id' => ['nullable', 'uuid'],
            'trade_id' => ['nullable', 'uuid'],
            'city_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:100'],
            'max_rate' => ['nullable', 'integer', 'min:1'],
            'available' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * Filtres du catalogue, available ramené à un booléen.
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        $filters = collect($this->validated())->except(['page', 'per_page', 'limit'])->all();

        return [...$filters, 'available' => (bool) ($filters['available'] ?? false)];
    }

    /**
     * Taille de page demandée, ou null sans aucun paramètre de pagination (liste d’avant).
     */
    public function perPage(): ?int
    {
        if (! $this->filled('page') && ! $this->filled('per_page') && ! $this->filled('limit')) {
            return null;
        }

        return (int) ($this->validated('per_page') ?? $this->validated('limit') ?? self::DEFAULT_PER_PAGE);
    }

    public function page(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }
}
