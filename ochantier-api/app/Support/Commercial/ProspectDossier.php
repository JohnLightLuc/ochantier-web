<?php

namespace App\Support\Commercial;

use App\Enums\ConsentType;
use App\Enums\DocumentAudience;
use App\Enums\ProspectStatus;
use App\Enums\SkillLevel;
use App\Enums\VerificationReviewStatus;
use App\Enums\WorkerVerificationStatus;
use App\Models\CommercialProfile;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Prospect;
use App\Models\ReasonCode;
use App\Models\User;
use App\Models\VerificationCorrection;
use App\Models\Worker;
use App\Support\Documents\DocumentStore;
use App\Support\PhoneNumber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Prospect d’un commercial et son dossier ouvrier.
 *
 * Le prospect porte le contact (nom, téléphone, commune, métier pressenti) et le suivi. Dès qu’une information du
 * dossier (naissance, coût, contact d’urgence…) ou une pièce est saisie, un ouvrier « brouillon » lié au prospect est
 * créé : il porte le dossier complet. La soumission passe l’ouvrier en « soumis » pour le contrôle du Back office et
 * le prospect en « converti » ; la commission du commercial est alors estimée. Si le Back office demande une
 * correction, le dossier redevient modifiable jusqu’à son renvoi (nouvelle soumission).
 */
class ProspectDossier
{
    /**
     * Champs propres au dossier : leur saisie crée l’ouvrier brouillon.
     */
    public const DOSSIER_FIELDS = [
        'gender', 'birth_date', 'birth_place', 'daily_rate', 'specialty_ids', 'skill_ids', 'secondary_trade_id',
        'secondary_experience_years', 'experiences', 'emergency_contact_name', 'emergency_contact_phone_number', 'email',
    ];

    /**
     * Pièces facultatives comptées dans l’avancement du dossier (en plus de la pièce d’identité et de la photo).
     */
    public const OPTIONAL_DOCUMENTS = ['worker_diploma', 'worker_work_certificate', 'worker_proof_of_address'];

    public const PHOTO_DOCUMENT = 'worker_photo';

    /**
     * Pièces affichées dans la fiche du prospect, après la pièce d’identité.
     */
    public const DOCUMENT_SLOTS = [self::PHOTO_DOCUMENT, ...self::OPTIONAL_DOCUMENTS, 'worker_cv'];

    /**
     * @var array<string, string>|null
     */
    private ?array $documentLabels = null;

    public function __construct(private DocumentStore $documents, private CommercialEarnings $earnings) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(CommercialProfile $commercial, User $author, array $data, ?string $ipAddress = null, ?string $deviceId = null): Prospect
    {
        $this->ensurePhoneAvailable($commercial, $this->phone($data));

        return DB::transaction(function () use ($commercial, $author, $data, $ipAddress, $deviceId): Prospect {
            $prospect = $commercial->prospects()->create([
                ...$this->contactAttributes($data),
                'client_uuid' => $data['client_uuid'] ?? null,
                'status' => $data['status'] ?? ProspectStatus::Nouveau,
                'contact_consent_at' => now(),
                'lock_version' => 1,
            ]);

            $prospect->consents()->create([
                'consent_type' => ConsentType::Contact,
                'granted' => true,
                'granted_at' => now(),
                'recorded_by_type' => $author->getMorphClass(),
                'recorded_by_id' => $author->getKey(),
                'channel' => 'terrain',
                'ip_address' => $ipAddress,
                'device_id' => $deviceId,
            ]);

            $this->fillDossier($prospect, $data);

            return $prospect->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Prospect $prospect, array $data): Prospect
    {
        $this->ensureEditable($prospect);

        if (isset($data['lock_version']) && (int) $data['lock_version'] !== $prospect->lock_version) {
            throw new ConflictHttpException('Ce prospect a été modifié sur un autre appareil. Rechargez-le avant de continuer.');
        }

        if ($phone = $this->phone($data)) {
            $this->ensurePhoneAvailable($prospect->commercial, $phone, $prospect);
        }

        return DB::transaction(function () use ($prospect, $data): Prospect {
            $prospect->forceFill([...$this->contactAttributes($data), 'lock_version' => $prospect->lock_version + 1])->save();
            $this->fillDossier($prospect, $data);

            return $prospect->refresh();
        });
    }

    /**
     * Abandon du prospect (« Archiver ») ; son dossier brouillon est retiré.
     */
    public function abandon(Prospect $prospect, ReasonCode $reason, ?string $comment): Prospect
    {
        $this->ensureEditable($prospect);

        if ($prospect->status === ProspectStatus::Converti) {
            throw ValidationException::withMessages(['prospect' => 'Dossier transmis : il ne peut plus être archivé.']);
        }

        DB::transaction(function () use ($prospect, $reason, $comment): void {
            $prospect->forceFill([
                'status' => ProspectStatus::Abandonne,
                'abandon_reason_id' => $reason->getKey(),
                'abandon_comment' => $comment,
                'lock_version' => $prospect->lock_version + 1,
            ])->save();

            $this->draft($prospect)?->delete();
        });

        return $prospect->refresh();
    }

    /**
     * Ajoute une pièce au dossier. Une pièce du même type (ou une autre pièce d’identité) est remplacée.
     *
     * @param  array<string, UploadedFile>  $files  côté (recto, verso, page) => fichier
     */
    public function attachDocument(Prospect $prospect, User $author, DocumentType $type, array $files, ?string $number = null, ?string $expiresAt = null): Document
    {
        $this->ensureEditable($prospect);

        return DB::transaction(function () use ($prospect, $author, $type, $files, $number, $expiresAt): Document {
            $worker = $this->ensureDraft($prospect);
            $previous = $this->activeDocuments($worker)
                ->filter(fn (Document $document) => $document->document_type_id === $type->getKey() || ($type->is_identity && $document->documentType->is_identity));

            $purpose = match (true) {
                $type->is_identity => 'piece_identite',
                $type->code === self::PHOTO_DOCUMENT => 'photo_profil',
                default => 'document',
            };

            $document = $this->documents->attach($worker, $author, $type, $files, $previous, $number, $expiresAt, $purpose);

            if ($type->code === self::PHOTO_DOCUMENT) {
                $worker->forceFill(['photo_media_id' => $document->files->first()->getKey()])->save();
            }

            $this->touch($prospect);

            return $document;
        });
    }

    public function removeDocument(Prospect $prospect, Document $document): void
    {
        $this->ensureEditable($prospect);

        DB::transaction(function () use ($prospect, $document): void {
            if ($document->documentType->code === self::PHOTO_DOCUMENT) {
                $document->owner->forceFill(['photo_media_id' => null])->save();
            }

            $document->delete();
            $this->draft($prospect)?->unsetRelation('documents');
            $this->touch($prospect);
        });
    }

    /**
     * Transmet le dossier complet au Back office, ou le renvoie après une correction demandée. Idempotent : un dossier
     * déjà transmis (et non renvoyé « à corriger ») n’est jamais transmis une seconde fois ; le rejeu renvoie le
     * dossier transmis, même s’il arrive sans la clé de la première demande ou en même temps qu’elle.
     */
    public function submit(Prospect $prospect, User $author): Worker
    {
        if ($worker = $this->transmitted($prospect)) {
            return $worker;
        }

        $this->ensureEditable($prospect);
        $completion = $this->completion($prospect);

        if (! $completion['ready']) {
            throw ValidationException::withMessages([
                'dossier' => 'Dossier incomplet : '.implode(', ', array_map(fn (array $item) => mb_strtolower(mb_substr($item['label'], 0, 1)).mb_substr($item['label'], 1), $completion['blocking'])).'.',
            ]);
        }

        return DB::transaction(function () use ($prospect, $author): Worker {
            // Deux soumissions simultanées : la seconde attend la première, puis renvoie le dossier qu’elle a transmis.
            $current = Prospect::query()->whereKey($prospect->getKey())->lockForUpdate()->firstOrFail();

            if ($transmitted = $this->transmitted($current)) {
                return $transmitted;
            }

            $worker = $this->draft($prospect);
            $from = $worker->verification_status;
            $worker->forceFill([
                'verification_status' => WorkerVerificationStatus::Soumis,
                'submitted_at' => now(),
                'lock_version' => $worker->lock_version + 1,
            ])->save();

            $worker->statusHistories()->create([
                'from_status' => $from->value,
                'to_status' => WorkerVerificationStatus::Soumis->value,
                'reason' => $from === WorkerVerificationStatus::ACorriger ? 'Dossier corrigé et renvoyé' : null,
                'actor_type' => $author->getMorphClass(),
                'actor_id' => $author->getKey(),
            ]);

            if ($from === WorkerVerificationStatus::ACorriger) {
                VerificationCorrection::query()
                    ->whereIn('review_id', $worker->verificationReviews()->select('id'))
                    ->whereNull('resolved_at')
                    ->update(['resolved_at' => now(), 'resolution_comment' => 'Corrigé par le commercial']);
            }

            $worker->verificationReviews()->create([
                'submission_number' => $worker->verificationReviews()->count() + 1,
                'submitted_by_type' => $author->getMorphClass(),
                'submitted_by_id' => $author->getKey(),
                'submitted_at' => now(),
                'status' => VerificationReviewStatus::Soumis,
                'snapshot' => $this->snapshot($prospect, $worker),
            ]);

            $prospect->forceFill([
                'status' => ProspectStatus::Converti,
                'converted_worker_id' => $worker->getKey(),
                'converted_at' => $prospect->converted_at ?? now(),
                'lock_version' => $prospect->lock_version + 1,
            ])->save();

            $this->earnings->estimate($worker);

            return $worker;
        });
    }

    /**
     * Dossier modifiable du prospect : l’ouvrier brouillon s’il a été créé, ou l’ouvrier transmis dont le Back office
     * demande la correction.
     */
    public function draft(Prospect $prospect): ?Worker
    {
        return $prospect->draftWorker ?? ($this->isCorrectable($prospect) ? $prospect->convertedWorker : null);
    }

    /**
     * Ouvrier issu d’un dossier déjà transmis au Back office et qui n’attend pas de correction, sinon null.
     */
    public function transmitted(Prospect $prospect): ?Worker
    {
        return $prospect->status === ProspectStatus::Converti && ! $this->isCorrectable($prospect) ? $prospect->convertedWorker : null;
    }

    /**
     * Dossier transmis que le Back office a renvoyé « à corriger ».
     */
    public function isCorrectable(Prospect $prospect): bool
    {
        return $prospect->status === ProspectStatus::Converti && $prospect->convertedWorker?->verification_status === WorkerVerificationStatus::ACorriger;
    }

    /**
     * Avancement du dossier (12 éléments, comme la maquette) et éléments bloquant la soumission.
     *
     * @return array{percent: int, filled: int, total: int, ready: bool, items: list<array{key: string, label: string, done: bool, required: bool}>, blocking: list<array{key: string, label: string, done: bool, required: bool}>}
     */
    public function completion(Prospect $prospect): array
    {
        $worker = $this->draft($prospect);
        $documents = $worker ? $this->activeDocuments($worker) : collect();
        $has = fn (string $code) => $documents->contains(fn (Document $document) => $document->documentType->code === $code && $document->files->isNotEmpty());

        $item = fn (string $key, string $label, bool $done, bool $required = true, bool $counted = true) => compact('key', 'label', 'done', 'required', 'counted');
        $items = [
            $item('name', 'Nom et prénom', filled($prospect->first_name) && filled($prospect->last_name)),
            $item('phone', 'Téléphone', filled($prospect->phone_number)),
            $item('commune', 'Commune', filled($prospect->commune_id)),
            $item('trade', 'Métier principal', filled($prospect->presumed_trade_id)),
            $item('experience', 'Années d’expérience', $prospect->estimated_experience_years !== null),
            $item('daily_rate', 'Coût journalier', filled($worker?->estimated_daily_rate)),
            $item('emergency_contact', 'Contact d’urgence', filled($worker?->emergency_contact_phone_number)),
            $item('identity', 'Pièce d’identité', $documents->contains(fn (Document $document) => $this->isCompleteIdentity($document))),
            $item('photo', 'Photo d’identité', $has(self::PHOTO_DOCUMENT)),
            ...array_map(fn (string $code) => $item($code, $this->documentLabel($code), $has($code), false), self::OPTIONAL_DOCUMENTS),
            $item('gender', 'Sexe', filled($worker?->gender), counted: false),
            $item('birth', 'Date et lieu de naissance', filled($worker?->birth_date) && filled($worker?->birth_place), counted: false),
        ];

        $counted = array_values(array_filter($items, fn (array $i) => $i['counted']));
        $filled = count(array_filter($counted, fn (array $i) => $i['done']));
        $blocking = array_values(array_filter($items, fn (array $i) => $i['required'] && ! $i['done']));
        $strip = fn (array $i) => array_diff_key($i, ['counted' => true]);

        return [
            'percent' => (int) (round($filled / count($counted) * 20) * 5),
            'filled' => $filled,
            'total' => count($counted),
            'ready' => $blocking === [] && $worker !== null,
            'items' => array_map($strip, $counted),
            'blocking' => array_map($strip, $blocking),
        ];
    }

    /**
     * Pièces actives du dossier (hors pièces remplacées), avec leur type et leurs fichiers.
     *
     * @return Collection<int, Document>
     */
    public function activeDocuments(Worker $worker): Collection
    {
        return $this->documents->active($worker);
    }

    public function isCompleteIdentity(Document $document): bool
    {
        return $this->documents->isCompleteIdentity($document);
    }

    /**
     * Refuse un numéro déjà suivi par ce commercial ou déjà inscrit comme ouvrier.
     */
    public function ensurePhoneAvailable(CommercialProfile $commercial, PhoneNumber $phone, ?Prospect $ignore = null): void
    {
        if ($message = $this->phoneConflict($commercial, $phone, $ignore)) {
            throw ValidationException::withMessages(['phone_number' => $message]);
        }
    }

    public function phoneConflict(CommercialProfile $commercial, PhoneNumber $phone, ?Prospect $ignore = null): ?string
    {
        $phone = $phone->e164();

        $inProspects = $commercial->prospects()
            ->where('phone', $phone)
            ->whereNotIn('status', [ProspectStatus::Abandonne, ProspectStatus::Converti])
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()))
            ->exists();

        if ($inProspects) {
            return 'Ce numéro existe déjà dans vos prospects.';
        }

        $draft = $ignore ? $this->draft($ignore) : null;
        $isWorker = Worker::query()
            ->where('phone', $phone)
            ->whereNull('merged_into_worker_id')
            ->when($draft, fn ($query) => $query->whereKeyNot($draft->getKey()))
            ->exists();

        return $isWorker ? 'Ce numéro est déjà inscrit sur O’CHANTIER.' : null;
    }

    /**
     * État du dossier enregistré avec la demande de contrôle.
     *
     * @return array<string, mixed>
     */
    public function snapshot(Prospect $prospect, ?Worker $worker = null): array
    {
        $worker = ($worker ?? $this->draft($prospect))->load(['workerTrades', 'specialties', 'skills', 'references']);

        return [
            'prospect_id' => $prospect->getKey(),
            'worker' => $worker->only([
                'reference', 'first_name', 'last_name', 'gender', 'birth_place', 'dial_code', 'phone_number', 'email',
                'emergency_contact_name', 'emergency_contact_dial_code', 'emergency_contact_phone_number', 'residence_commune_id', 'residence_neighborhood_id', 'estimated_daily_rate',
            ]) + ['birth_date' => $worker->birth_date?->toDateString()],
            'trades' => $worker->workerTrades->map->only(['trade_id', 'is_primary', 'years_experience', 'level'])->all(),
            'specialty_ids' => $worker->specialties->modelKeys(),
            'skill_ids' => $worker->skills->modelKeys(),
            'experiences' => $worker->references->pluck('project_name')->all(),
            'documents' => $this->activeDocuments($worker)->map(fn (Document $document) => [
                'id' => $document->getKey(),
                'type' => $document->documentType->code,
                'number_last4' => $document->number_last4,
                'files' => $document->files->map(fn ($file) => ['media_file_id' => $file->getKey(), 'side' => $file->pivot->side])->all(),
            ])->all(),
        ];
    }

    /**
     * Champs du contact (prospect) présents dans la requête : mise à jour partielle.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function contactAttributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(['first_name', 'last_name', 'commune_id', 'neighborhood_id', 'status']));

        if ($phone = $this->phone($data)) {
            $attributes = [...$attributes, ...PhoneNumber::attributes($phone)];
        }

        if (array_key_exists('trade_id', $data)) {
            $attributes['presumed_trade_id'] = $data['trade_id'];
        }

        if (array_key_exists('experience_years', $data)) {
            $attributes['estimated_experience_years'] = $data['experience_years'];
        }

        return $attributes;
    }

    /**
     * Crée l’ouvrier brouillon si un champ du dossier est saisi, puis le tient à jour avec le prospect.
     *
     * @param  array<string, mixed>  $data
     */
    private function fillDossier(Prospect $prospect, array $data): void
    {
        $startsDossier = array_intersect_key($data, array_flip(self::DOSSIER_FIELDS)) !== [];

        if ($worker = $startsDossier ? $this->ensureDraft($prospect) : $this->draft($prospect)) {
            $this->fillDraft($prospect, $worker, $data);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fillDraft(Prospect $prospect, Worker $worker, array $data): void
    {
        $attributes = [
            'first_name' => $prospect->first_name,
            'last_name' => $prospect->last_name,
            ...PhoneNumber::attributes(PhoneNumber::of($prospect)),
            'residence_commune_id' => $prospect->commune_id,
            'residence_neighborhood_id' => $prospect->neighborhood_id,
            ...array_intersect_key($data, array_flip(['gender', 'birth_date', 'birth_place', 'emergency_contact_name'])),
            'lock_version' => $worker->lock_version + 1,
        ];

        if (array_key_exists('emergency_contact_phone_number', $data)) {
            $attributes = [...$attributes, ...PhoneNumber::attributes($this->phone($data, 'emergency_contact_'), 'emergency_contact_')];
        }

        if (array_key_exists('email', $data)) {
            $attributes['email'] = blank($data['email']) ? null : mb_strtolower(trim($data['email']));
        }

        if (array_key_exists('daily_rate', $data)) {
            $attributes['estimated_daily_rate'] = $data['daily_rate'];
            $attributes['estimated_daily_rate_at'] = $data['daily_rate'] ? now()->toDateString() : null;
        }

        $worker->forceFill($attributes)->save();
        $this->syncTrades($prospect, $worker, $data);

        if (array_key_exists('experiences', $data)) {
            $worker->references()->delete();

            foreach ($data['experiences'] ?? [] as $experience) {
                $worker->references()->create(['project_name' => $experience]);
            }
        }
    }

    /**
     * Métier principal (repris du prospect), métier secondaire, spécialités et compétences des métiers retenus.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncTrades(Prospect $prospect, Worker $worker, array $data): void
    {
        $trades = $worker->workerTrades()->get();
        $secondary = $trades->firstWhere('is_primary', false);

        if (array_key_exists('secondary_trade_id', $data) && ! $data['secondary_trade_id']) {
            $secondary?->delete();
            $secondary = null;
        } elseif (! empty($data['secondary_trade_id'])) {
            $years = $data['secondary_experience_years'] ?? $secondary?->years_experience ?? 0;

            if ($secondary && $secondary->trade_id !== $data['secondary_trade_id']) {
                $secondary->delete();
            }

            $secondary = $worker->workerTrades()->updateOrCreate(
                ['trade_id' => $data['secondary_trade_id']],
                ['is_primary' => false, 'years_experience' => $years, 'level' => $this->level($years)],
            );
        } elseif ($secondary && array_key_exists('secondary_experience_years', $data)) {
            $years = $data['secondary_experience_years'] ?? 0;
            $secondary->update(['years_experience' => $years, 'level' => $this->level($years)]);
        }

        $primary = $trades->firstWhere('is_primary', true);

        if ($prospect->presumed_trade_id && $prospect->estimated_experience_years !== null) {
            if ($primary && $primary->trade_id !== $prospect->presumed_trade_id) {
                $primary->delete();
            }

            $worker->workerTrades()->where('trade_id', $prospect->presumed_trade_id)->where('is_primary', false)->delete();
            $worker->workerTrades()->updateOrCreate(['trade_id' => $prospect->presumed_trade_id], [
                'is_primary' => true,
                'years_experience' => $prospect->estimated_experience_years,
                'level' => $this->level($prospect->estimated_experience_years),
            ]);
        } else {
            $primary?->delete();
        }

        $tradeIds = $worker->workerTrades()->pluck('trade_id');

        if (array_key_exists('specialty_ids', $data)) {
            $worker->specialties()->sync($data['specialty_ids'] ?? []);
        }

        if (array_key_exists('skill_ids', $data)) {
            $worker->skills()->sync($data['skill_ids'] ?? []);
        }

        // Les spécialités et compétences d’un métier retiré ne s’appliquent plus.
        $worker->specialties()->detach($worker->specialties()->whereNotIn('specialties.trade_id', $tradeIds)->pluck('specialties.id'));
        $worker->skills()->detach($worker->skills()->whereNotIn('skills.trade_id', $tradeIds)->pluck('skills.id'));
    }

    private function ensureDraft(Prospect $prospect): Worker
    {
        if ($worker = $this->draft($prospect)) {
            return $worker;
        }

        if ($this->phoneConflict($prospect->commercial, PhoneNumber::of($prospect), $prospect)) {
            throw ValidationException::withMessages(['phone_number' => 'Ce numéro est déjà inscrit sur O’CHANTIER.']);
        }

        $worker = $prospect->workers()->create([
            'reference' => sprintf('OUV-%06d', DB::scalar("SELECT nextval('worker_reference_seq')")),
            'origin_commercial_id' => $prospect->commercial_id,
            'current_commercial_id' => $prospect->commercial_id,
            'first_name' => $prospect->first_name,
            'last_name' => $prospect->last_name,
            ...PhoneNumber::attributes(PhoneNumber::of($prospect)),
            'residence_commune_id' => $prospect->commune_id,
            'residence_neighborhood_id' => $prospect->neighborhood_id,
            'acquisition_channel' => 'terrain',
            'verification_status' => WorkerVerificationStatus::Brouillon,
        ]);

        if ($prospect->status === ProspectStatus::Nouveau) {
            $prospect->forceFill(['status' => ProspectStatus::ACompleter])->save();
        }

        $prospect->setRelation('draftWorker', $worker);

        return $worker;
    }

    private function ensureEditable(Prospect $prospect): void
    {
        if (in_array($prospect->status, [ProspectStatus::Converti, ProspectStatus::Abandonne], true) && ! $this->isCorrectable($prospect)) {
            throw ValidationException::withMessages([
                'prospect' => $prospect->status === ProspectStatus::Converti
                    ? 'Dossier transmis : la modification se fait via le Back office.'
                    : 'Ce prospect est archivé.',
            ]);
        }
    }

    /**
     * Numéro envoyé dans la requête (<prefix>dial_code et <prefix>phone_number), ou null s’il est absent ou vidé.
     *
     * @param  array<string, mixed>  $data
     */
    private function phone(array $data, string $prefix = ''): ?PhoneNumber
    {
        return PhoneNumber::from($data["{$prefix}dial_code"] ?? null, $data["{$prefix}phone_number"] ?? null);
    }

    private function touch(Prospect $prospect): void
    {
        $prospect->forceFill(['lock_version' => $prospect->lock_version + 1])->save();
    }

    private function level(int $years): SkillLevel
    {
        return match (true) {
            $years >= 10 => SkillLevel::Expert,
            $years >= 5 => SkillLevel::Confirme,
            $years >= 2 => SkillLevel::Intermediaire,
            default => SkillLevel::Debutant,
        };
    }

    private function documentLabel(string $code): string
    {
        $this->documentLabels ??= DocumentType::query()->where('audience', DocumentAudience::Worker)->pluck('label', 'code')->all();

        return $this->documentLabels[$code] ?? $code;
    }
}
