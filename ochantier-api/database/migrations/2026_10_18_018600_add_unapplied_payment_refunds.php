<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Un paiement encaissé mais non appliqué (promoteur ou entrepreneur) se rembourse sans mission : il est rattaché au
     * paiement d’origine, qui ne peut avoir qu’un remboursement en cours ou réglé.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE refunds ALTER COLUMN mission_id DROP NOT NULL');
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_origin_check');
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_origin_check CHECK (origin IN ('regularisation','manuel','litige','non_applique'))");
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_mission_check CHECK (mission_id IS NOT NULL OR origin = 'non_applique')");
        DB::statement("CREATE UNIQUE INDEX uq_refunds_unapplied ON refunds (original_transaction_id) WHERE origin = 'non_applique' AND status <> 'refuse'");
        DB::statement("COMMENT ON COLUMN refunds.beneficiary_type IS 'promoter_profile, organization, contractor'");
    }

    /**
     * Échoue tant qu’un remboursement de paiement non appliqué existe : il n’a pas de mission.
     */
    public function down(): void
    {
        DB::statement("COMMENT ON COLUMN refunds.beneficiary_type IS 'promoter_profile, organization'");
        DB::statement('DROP INDEX IF EXISTS uq_refunds_unapplied');
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT IF EXISTS refunds_mission_check');
        DB::statement('ALTER TABLE refunds DROP CONSTRAINT refunds_origin_check');
        DB::statement("ALTER TABLE refunds ADD CONSTRAINT refunds_origin_check CHECK (origin IN ('regularisation','manuel','litige'))");
        DB::statement('ALTER TABLE refunds ALTER COLUMN mission_id SET NOT NULL');
    }
};
