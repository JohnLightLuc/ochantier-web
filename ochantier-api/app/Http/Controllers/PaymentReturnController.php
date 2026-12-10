<?php

namespace App\Http\Controllers;

use App\Enums\PaymentTransactionStatus;
use App\Models\PaymentTransaction;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Page où Jèko renvoie le navigateur du payeur après la page de son opérateur (Orange, Wave) : JEKO_RETURN_URL.
 *
 * Elle informe seulement : le paiement est confirmé par le webhook et la vérification planifiée, jamais par ce
 * retour. L’état affiché est celui enregistré pour la référence ; tant qu’il est en attente, la page le dit et le
 * paramètre `status` de Jèko ne sert qu’à annoncer un échec probable. Aucun montant ni nom n’est affiché.
 */
class PaymentReturnController extends Controller
{
    public function __invoke(Request $request): View
    {
        $reference = $request->string('reference')->limit(80, '')->toString();
        $status = $reference !== ''
            ? PaymentTransaction::query()->where('reference', $reference)->value('status')
            : null;
        $status = $status instanceof PaymentTransactionStatus ? $status : PaymentTransactionStatus::tryFrom((string) $status);

        $state = match (true) {
            $status === PaymentTransactionStatus::Reussie => 'success',
            in_array($status, [PaymentTransactionStatus::Echouee, PaymentTransactionStatus::Expiree, PaymentTransactionStatus::Annulee], true),
            $request->query('status') === 'error' => 'error',
            default => 'pending',
        };

        return view('payments.return', ['state' => $state, 'reference' => $status ? $reference : null]);
    }
}
