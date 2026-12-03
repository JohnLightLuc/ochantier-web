<?php

namespace Tests\Feature\Promoter;

use App\Enums\PaymentTransactionStatus;
use App\Models\PaymentTransaction;

/**
 * Page de retour du navigateur après la page de l’opérateur (JEKO_RETURN_URL) : elle affiche l’état enregistré.
 */
class PaymentReturnPageTest extends PromoterTestCase
{
    use ConfirmedSite;

    private function paidReference(): string
    {
        $proposal = $this->acceptProposal();

        return $this->postJson('/api/v1/promoter/payments', ['proposal_id' => $proposal->id, 'operator_code' => 'orange_money', 'dial_code' => '225', 'phone_number' => '0712345634'])
            ->assertCreated()
            ->json('data.reference');
    }

    public function test_a_confirmed_payment_shows_that_it_was_received(): void
    {
        $reference = $this->paidReference();

        $this->get('/paiement/retour?reference='.$reference.'&status=success')
            ->assertOk()
            ->assertSee('Paiement reçu')
            ->assertSee('Référence : '.$reference);
    }

    public function test_the_recorded_state_wins_over_the_browser_status(): void
    {
        $reference = $this->paidReference();
        PaymentTransaction::query()->where('reference', $reference)->update(['status' => PaymentTransactionStatus::EnAttente]);

        $this->get('/paiement/retour?reference='.$reference.'&status=success')->assertOk()->assertSee('Paiement en cours de confirmation');
        $this->get('/paiement/retour?reference='.$reference.'&status=error')->assertOk()->assertSee('Paiement non abouti');

        PaymentTransaction::query()->where('reference', $reference)->update(['status' => PaymentTransactionStatus::Echouee]);
        $this->get('/paiement/retour?reference='.$reference.'&status=success')->assertOk()->assertSee('Paiement non abouti');
    }

    public function test_an_unknown_reference_is_not_echoed(): void
    {
        $this->get('/paiement/retour?reference=<script>&status=success')
            ->assertOk()
            ->assertSee('Paiement en cours de confirmation')
            ->assertDontSee('Référence :')
            ->assertDontSee('<script>', false);

        $this->get('/paiement/retour')->assertOk()->assertSee('Paiement en cours de confirmation');
    }
}
