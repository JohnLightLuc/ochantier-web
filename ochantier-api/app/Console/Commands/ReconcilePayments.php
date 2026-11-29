<?php

namespace App\Console\Commands;

use App\Support\Contractor\ContractorPayments;
use App\Support\Promoter\PromoterPayments;
use Illuminate\Console\Command;

/**
 * Paiements des promoteurs et des entrepreneurs dont l’issue n’est pas connue (planifiée chaque minute) : demande
 * leur état au prestataire, applique ceux qu’il a encaissés, clôt ceux qu’il a refusés et expire ceux restés sans
 * réponse.
 */
class ReconcilePayments extends Command
{
    protected $signature = 'ochantier:reconcile-payments {--limit=50 : nombre maximal de paiements vérifiés par espace}';

    protected $description = 'Vérifie auprès du prestataire les paiements restés ouverts et les clôt';

    public function handle(PromoterPayments $promoterPayments, ContractorPayments $contractorPayments): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $promoter = $promoterPayments->reconcile($limit);
        $contractor = $contractorPayments->reconcile($limit);
        $counts = collect($promoter)->map(fn (int $count, string $key) => $count + $contractor[$key])->all();

        $this->info("{$counts['checked']} paiement(s) vérifié(s) : {$counts['succeeded']} réussi(s), {$counts['failed']} échoué(s), {$counts['expired']} expiré(s), {$counts['pending']} toujours en attente.");

        return self::SUCCESS;
    }
}
