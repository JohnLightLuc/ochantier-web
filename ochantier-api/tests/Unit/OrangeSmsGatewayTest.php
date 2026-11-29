<?php

namespace Tests\Unit;

use App\Support\Sms\OrangeSmsGateway;
use App\Support\Sms\SmsGateway;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * Passerelle Orange SMS : jeton OAuth2 en cache, format de l’envoi et erreurs, sans appel réel.
 */
class OrangeSmsGatewayTest extends TestCase
{
    private const TOKEN_URL = 'https://api.orange.test/oauth/v3/token';

    private const SEND_URL = 'https://api.orange.test/smsmessaging/v1/outbound/tel%3A%2B2250700000000/requests';

    private function gateway(?string $senderName = 'OCHANTIER'): OrangeSmsGateway
    {
        return new OrangeSmsGateway('client-id', 'client-secret', '+2250700000000', $senderName, 'https://api.orange.test');
    }

    public function test_it_sends_the_sms_in_the_format_expected_by_orange(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'jeton-1', 'expires_in' => 3600]),
            self::SEND_URL => Http::response(['outboundSMSMessageRequest' => []], 201),
        ]);

        $this->gateway()->send('+2250708091011', 'Votre code est 123456');

        Http::assertSent(fn (Request $request) => $request->url() === self::TOKEN_URL
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-id:client-secret'))
            && str_starts_with($request->header('Content-Type')[0] ?? '', 'application/x-www-form-urlencoded')
            && $request->body() === 'grant_type=client_credentials');

        Http::assertSent(fn (Request $request) => $request->url() === self::SEND_URL
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer jeton-1')
            && $request->isJson()
            && $request->data() === ['outboundSMSMessageRequest' => [
                'address' => 'tel:+2250708091011',
                'senderAddress' => 'tel:+2250700000000',
                'senderName' => 'OCHANTIER',
                'outboundSMSTextMessage' => ['message' => 'Votre code est 123456'],
            ]]);
    }

    public function test_the_sender_name_is_left_out_when_it_is_not_configured(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'jeton-1', 'expires_in' => 3600]),
            self::SEND_URL => Http::response([], 201),
        ]);

        $this->gateway(null)->send('2250708091011', 'Bonjour');

        Http::assertSent(fn (Request $request) => $request->url() === self::SEND_URL
            && ! array_key_exists('senderName', $request->data()['outboundSMSMessageRequest'])
            && $request->data()['outboundSMSMessageRequest']['address'] === 'tel:+2250708091011');
    }

    public function test_the_token_is_cached_and_reused_until_one_minute_before_it_expires(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'jeton-1', 'expires_in' => 3600]),
            self::SEND_URL => Http::response([], 201),
        ]);

        $this->gateway()->send('+2250708091011', 'Premier');
        $this->gateway()->send('+2250708091011', 'Second');

        Http::assertSentCount(3);
        $this->assertSame('jeton-1', Cache::get(OrangeSmsGateway::TOKEN_CACHE_KEY));

        $this->travel(3541)->seconds();
        $this->assertNull(Cache::get(OrangeSmsGateway::TOKEN_CACHE_KEY));
    }

    public function test_a_rejected_token_is_forgotten_and_the_sms_is_retried_once(): void
    {
        Cache::put(OrangeSmsGateway::TOKEN_CACHE_KEY, 'jeton-expire', 3000);

        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'jeton-neuf', 'expires_in' => 3600]),
            self::SEND_URL => Http::sequence()->push(['requestError' => []], 401)->push([], 201),
        ]);

        $this->gateway()->send('+2250708091011', 'Bonjour');

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->url() === self::SEND_URL && $request->hasHeader('Authorization', 'Bearer jeton-neuf'));
        $this->assertSame('jeton-neuf', Cache::get(OrangeSmsGateway::TOKEN_CACHE_KEY));
    }

    public function test_a_second_rejection_fails_without_retrying_again(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'jeton-1', 'expires_in' => 3600]),
            self::SEND_URL => Http::response(['requestError' => []], 401),
        ]);

        try {
            $this->gateway()->send('+2250708091011', 'Bonjour');
            $this->fail('Une exception était attendue.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Orange SMS : réponse 401 à l’envoi d’un SMS.', $exception->getMessage());
        }

        Http::assertSentCount(4);
    }

    public function test_a_failed_send_is_logged_without_the_secret_or_the_token(): void
    {
        Log::spy();
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'jeton-1', 'expires_in' => 3600]),
            self::SEND_URL => Http::response(['requestError' => ['policyException' => ['messageId' => 'POL3003']]], 403),
        ]);

        try {
            $this->gateway()->send('+2250708091011', 'Bonjour');
            $this->fail('Une exception était attendue.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Orange SMS : réponse 403 à l’envoi d’un SMS.', $exception->getMessage());
        }

        Log::shouldHaveReceived('error')->once()->withArgs(function (string $message, array $context) {
            $logged = json_encode($context);

            return $message === 'Orange SMS a refusé un envoi' && $context['statut'] === 403
                && str_contains($logged, 'POL3003') && ! str_contains($logged, 'client-secret') && ! str_contains($logged, 'jeton-1');
        });
    }

    public function test_a_refused_token_request_fails_clearly(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_client'], 401)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Orange SMS : réponse 401 à la demande de jeton.');

        $this->gateway()->send('+2250708091011', 'Bonjour');
    }

    public function test_the_orange_driver_is_bound_from_the_configuration(): void
    {
        config(['services.sms.driver' => 'orange', 'services.sms.orange' => [
            'client_id' => 'client-id', 'secret' => 'client-secret', 'sender_phone_number' => '+2250700000000', 'sender_name' => 'OCHANTIER',
        ]]);

        $this->assertInstanceOf(OrangeSmsGateway::class, app(SmsGateway::class));
    }

    public function test_the_orange_driver_refuses_to_start_without_its_credentials(): void
    {
        config(['services.sms.driver' => 'orange', 'services.sms.orange' => ['client_id' => 'client-id']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Fournisseur SMS Orange incomplet : SMS_SECRET, SENDER_PHONE_NUMBER manquant.');

        app(SmsGateway::class);
    }
}
