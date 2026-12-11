<?php

namespace App\Http\Resources\V1\Promoter;

use App\Http\Resources\V1\DocumentResource;
use App\Models\Document;
use App\Models\Site;
use App\Support\Media\MediaStore;
use Illuminate\Http\Request;

/**
 * « Documents de mes chantiers » : la pièce telle que dans le détail du chantier, plus son chantier et l’expiration
 * de ses liens signés.
 *
 * @mixin Document
 */
class SiteDocumentResource extends DocumentResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Calculée avant la signature des liens : jamais plus tard que leur expiration réelle.
        $expiresAt = now()->addMinutes(MediaStore::LINK_MINUTES);
        /** @var Site $site */
        $site = $this->owner;

        return [
            ...parent::toArray($request),
            'url_expires_at' => $expiresAt->toIso8601String(),
            'site' => ['id' => $site->id, 'name' => $site->label],
        ];
    }
}
