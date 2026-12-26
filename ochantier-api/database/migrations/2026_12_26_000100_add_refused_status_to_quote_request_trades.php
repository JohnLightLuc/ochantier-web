<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Le promoteur peut refuser un corps de métier de sa demande de devis au moment de la commande.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE quote_request_trades DROP CONSTRAINT quote_request_trades_status_check');
        DB::statement("ALTER TABLE quote_request_trades ADD CONSTRAINT quote_request_trades_status_check CHECK (status IN ('recherche','commande','realise','refuse'))");
    }

    /**
     * Les métiers refusés reviennent en recherche, seul ancien statut possible sans offre choisie ; leur demande déjà
     * commandée n’accepte plus de proposition.
     */
    public function down(): void
    {
        DB::statement("UPDATE quote_request_trades SET status = 'recherche' WHERE status = 'refuse'");
        DB::statement('ALTER TABLE quote_request_trades DROP CONSTRAINT quote_request_trades_status_check');
        DB::statement("ALTER TABLE quote_request_trades ADD CONSTRAINT quote_request_trades_status_check CHECK (status IN ('recherche','commande','realise'))");
    }
};
