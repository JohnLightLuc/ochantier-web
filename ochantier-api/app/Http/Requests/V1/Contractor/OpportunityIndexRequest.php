<?php

namespace App\Http\Requests\V1\Contractor;

use App\Support\Contractor\ContractorOpportunities;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Onglet et recherche de l’écran « Opportunités » : demandes de devis (par défaut) ou offres contractuelles. Pagination
 * facultative : page, per_page (ou son alias limit, pour le mobile), 20 par défaut dès que l’un des trois est envoyé.
 */
class OpportunityIndexRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 20;

    public const MAX_PER_PAGE = 100;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['nullable', Rule::in([ContractorOpportunities::QUOTES, ContractorOpportunities::OFFERS])],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * Taille de page demandée, ou null sans aucun paramètre de pagination (toute la liste, comme avant).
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

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['kind.in' => 'Onglet inconnu : quotes ou offers.'];
    }
}
