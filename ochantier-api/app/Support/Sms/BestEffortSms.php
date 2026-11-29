<?php

namespace App\Support\Sms;

use Exception;
use Illuminate\Support\Facades\Log;

/**
 * SMS d’accompagnement (notification, invitation, parrainage, lien d’activation) : un échec du fournisseur est
 * journalisé sans interrompre l’action qui l’envoie. Les codes à usage unique passent directement par SmsGateway,
 * pour que l’utilisateur sache que son code n’est pas parti.
 */
class BestEffortSms
{
    public function __construct(private SmsGateway $sms) {}

    /**
     * @param  string  $phone  Numéro au format international (+225…).
     * @return bool Vrai si le fournisseur a accepté le SMS.
     */
    public function send(string $phone, string $message): bool
    {
        try {
            $this->sms->send($phone, $message);

            return true;
        } catch (Exception $exception) {
            Log::warning('SMS non envoyé', ['to' => $phone, 'erreur' => $exception->getMessage()]);

            return false;
        }
    }
}
