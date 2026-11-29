<?php

namespace App\Support\Sms;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Envoi de SMS par l’API Orange SMS Côte d’Ivoire (api.orange.com).
 *
 * Le jeton OAuth2 (client_credentials) est gardé en cache jusqu’à une minute avant son expiration ; s’il est refusé
 * (401), il est oublié et l’envoi est retenté une seule fois avec un nouveau jeton. Ni le secret ni le jeton ne sont
 * écrits dans le journal.
 */
class OrangeSmsGateway implements SmsGateway
{
    public const TOKEN_CACHE_KEY = 'sms:orange:token';

    /**
     * Marge retirée à la durée de vie du jeton, en secondes.
     */
    private const TOKEN_MARGIN = 60;

    public function __construct(
        private string $clientId,
        private string $secret,
        private string $senderPhoneNumber,
        private ?string $senderName,
        private string $baseUrl = 'https://api.orange.com',
        private int $timeout = 30,
    ) {}

    /**
     * Passerelle construite depuis services.sms.orange ; refuse de démarrer si un identifiant manque.
     */
    public static function fromConfig(): self
    {
        $config = (array) config('services.sms.orange');
        $missing = collect(['client_id' => 'SMS_CLIENT_ID', 'secret' => 'SMS_SECRET', 'sender_phone_number' => 'SENDER_PHONE_NUMBER'])
            ->filter(fn (string $variable, string $key) => blank($config[$key] ?? null));

        if ($missing->isNotEmpty()) {
            throw new RuntimeException('Fournisseur SMS Orange incomplet : '.$missing->implode(', ').' manquant.');
        }

        return new self(
            (string) $config['client_id'],
            (string) $config['secret'],
            self::international((string) $config['sender_phone_number']),
            filled($config['sender_name'] ?? null) ? (string) $config['sender_name'] : null,
            rtrim((string) ($config['base_url'] ?? 'https://api.orange.com'), '/'),
            (int) ($config['timeout'] ?? 30) ?: 30,
        );
    }

    public function send(string $phone, string $message): void
    {
        $response = $this->deliver($phone, $message, $this->token());

        if ($response->status() === 401) {
            Cache::forget(self::TOKEN_CACHE_KEY);
            $response = $this->deliver($phone, $message, $this->token());
        }

        if ($response->failed()) {
            Log::error('Orange SMS a refusé un envoi', ['statut' => $response->status(), 'reponse' => $response->body()]);

            throw new RuntimeException('Orange SMS : réponse '.$response->status().' à l’envoi d’un SMS.');
        }
    }

    /**
     * Jeton OAuth2 en cache, ou un nouveau demandé à Orange.
     */
    private function token(): string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = $this->http()
            ->withBasicAuth($this->clientId, $this->secret)
            ->asForm()
            ->post('/oauth/v3/token', ['grant_type' => 'client_credentials']);

        $token = $response->json('access_token');

        if ($response->failed() || ! is_string($token) || $token === '') {
            Log::error('Orange SMS a refusé la demande de jeton', ['statut' => $response->status(), 'reponse' => $response->body()]);

            throw new RuntimeException('Orange SMS : réponse '.$response->status().' à la demande de jeton.');
        }

        $ttl = (int) $response->json('expires_in', 3600) - self::TOKEN_MARGIN;

        if ($ttl > 0) {
            Cache::put(self::TOKEN_CACHE_KEY, $token, $ttl);
        }

        return $token;
    }

    private function deliver(string $phone, string $message, string $token): Response
    {
        $sender = 'tel:'.$this->senderPhoneNumber;

        $request = array_filter([
            'address' => 'tel:'.self::international($phone),
            'senderAddress' => $sender,
            'senderName' => $this->senderName,
            'outboundSMSTextMessage' => ['message' => $message],
        ], fn ($value) => $value !== null);

        return $this->http()
            ->withToken($token)
            ->asJson()
            ->post('/smsmessaging/v1/outbound/'.rawurlencode($sender).'/requests', ['outboundSMSMessageRequest' => $request]);
    }

    /**
     * Numéro au format international attendu par Orange : « +225… ».
     */
    private static function international(string $phone): string
    {
        return '+'.ltrim(preg_replace('/[^\d+]/', '', $phone), '+');
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout($this->timeout);
    }
}
