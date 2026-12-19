<?php

namespace App\Http\Requests\V1\Contractor;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Filtres du catalogue « Choisir des ouvriers » : trade_id, city_id, search, max_rate. Le catalogue ne propose que des
 * ouvriers disponibles (available n’est plus qu’accepté) : site_id écarte ceux déjà dans l’équipe de ce chantier, et
 * la période (start_date et end_date, sinon les dates du chantier) ceux déjà affectés ailleurs. Pagination facultative : page, per_page (ou son alias limit), 20 par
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
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'start_date.required_with' => 'Renseignez la période.',
            'end_date.required_with' => 'Renseignez la période.',
            'end_date.after_or_equal' => 'La date de fin doit suivre la date de début.',
        ];
    }

    /**
     * Filtres du catalogue (sans available : seuls les ouvriers disponibles sont proposés).
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return collect($this->validated())->except(['page', 'per_page', 'limit', 'available'])->all();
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
