<?php

namespace App\Support;

use App\Models\IdempotencyKey;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * En-tête Idempotency-Key d’une écriture : la même clé avec le même corps renvoie la réponse déjà donnée, sans
 * refaire l’écriture. La clé est enregistrée dans la même transaction que l’écriture : une écriture refusée (422)
 * ne la consomme pas, et deux envois simultanés de la même clé n’écrivent qu’une fois (le second attend le premier
 * puis rejoue sa réponse).
 */
class IdempotentRequest
{
    private const TTL_HOURS = 24;

    /**
     * @param  array<string, mixed>  $payload
     * @param  Closure(): JsonResponse  $handler
     */
    public function handle(string $scope, ?string $key, User $user, array $payload, Closure $handler): JsonResponse
    {
        if ($key === null || $key === '') {
            return $handler();
        }

        $key = mb_substr($key, 0, 100);
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        if ($replay = $this->replay($scope, $key, $user, $hash)) {
            return $replay;
        }

        try {
            return DB::transaction(function () use ($scope, $key, $user, $hash, $handler): JsonResponse {
                IdempotencyKey::query()->where('scope', $scope)->where('key', $key)->where('expires_at', '<', now())->delete();
                IdempotencyKey::query()->create([
                    'scope' => $scope,
                    'key' => $key,
                    'actor_type' => 'user',
                    'actor_id' => $user->getKey(),
                    'request_hash' => $hash,
                    'expires_at' => now()->addHours(self::TTL_HOURS),
                ]);

                $response = $handler();

                IdempotencyKey::query()->where('scope', $scope)->where('key', $key)->update([
                    'response_status' => $response->getStatusCode(),
                    'response_body' => $response->getContent(),
                ]);

                return $response;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->replay($scope, $key, $user, $hash) ?? $this->conflict();
        }
    }

    private function replay(string $scope, string $key, User $user, string $hash): ?JsonResponse
    {
        $stored = IdempotencyKey::query()->where('scope', $scope)->where('key', $key)->where('expires_at', '>=', now())->first();

        if ($stored === null) {
            return null;
        }

        if ($stored->actor_id !== $user->getKey() || $stored->getRawOriginal('request_hash') !== $hash || $stored->response_status === null) {
            return $this->conflict();
        }

        return new JsonResponse($stored->response_body, $stored->response_status);
    }

    private function conflict(): JsonResponse
    {
        return response()->json([
            'message' => 'Cette clé d’idempotence a déjà servi pour une autre demande.',
            'code' => 'idempotency_key_reused',
        ], 422);
    }
}
