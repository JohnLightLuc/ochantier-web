<?php

namespace Tests\Unit;

use App\Support\Sms\BestEffortSms;
use App\Support\Sms\OrangeSmsGateway;
use App\Support\Sms\SmsGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/**
 * SMS d’accompagnement : un échec du fournisseur est journalisé sans interrompre l’action.
 */
class BestEffortSmsTest extends TestCase
{
    private function failingGateway(\Exception $exception): SmsGateway
    {
        return new class($exception) implements SmsGateway
        {
            public function __construct(private \Exception $exception) {}

            public function send(string $phone, string $message): void
            {
                throw $this->exception;
            }
        };
    }

    public function test_it_reports_a_sms_accepted_by_the_provider(): void
    {
        $gateway = new class implements SmsGateway
        {
            /** @var list<array{phone: string, message: string}> */
            public array $sent = [];

            public function send(string $phone, string $message): void
            {
                $this->sent[] = ['phone' => $phone, 'message' => $message];
            }
        };

        $this->assertTrue((new BestEffortSms($gateway))->send('+2250708091011', 'Bonjour'));
        $this->assertSame([['phone' => '+2250708091011', 'message' => 'Bonjour']], $gateway->sent);
    }

    public function test_a_provider_failure_is_logged_without_interrupting_the_action(): void
    {
        Log::spy();

        $sent = (new BestEffortSms($this->failingGateway(new RuntimeException('Orange SMS : réponse 503 à l’envoi d’un SMS.'))))->send('+2250708091011', 'Bonjour');

        $this->assertFalse($sent);
        Log::shouldHaveReceived('warning')->once()->with('SMS non envoyé', ['to' => '+2250708091011', 'erreur' => 'Orange SMS : réponse 503 à l’envoi d’un SMS.']);
    }

    public function test_an_unreachable_orange_api_does_not_interrupt_the_action(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));
        $orange = new OrangeSmsGateway('client-id', 'client-secret', '+2250700000000', null, 'https://api.orange.test');

        $this->assertFalse((new BestEffortSms($orange))->send('+2250708091011', 'Bonjour'));
    }

    public function test_the_container_wraps_the_configured_gateway(): void
    {
        $this->app->instance(SmsGateway::class, $this->failingGateway(new RuntimeException('panne')));

        $this->assertFalse(app(BestEffortSms::class)->send('+2250708091011', 'Bonjour'));
    }
}
