<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Paiement hebdomadaire d’avance des offres journalières : le promoteur règle chaque semaine avant son lundi, le
     * consommé suit les heures pointées et le reste est déduit de la semaine suivante. Les propositions et missions
     * existantes restent à l’acompte (weekly_prepaid = false).
     */
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->boolean('weekly_prepaid')->default(false)->comment('semaine 1 payée d’avance à la place de l’acompte X');
        });

        Schema::table('missions', function (Blueprint $table) {
            $table->boolean('weekly_prepaid')->default(false)->comment('échéancier hebdomadaire payé d’avance');
            $table->timestampTz('payment_paused_at')->nullable()->comment('mise en pause faute de paiement de la semaine');
        });

        Schema::table('payment_schedules', function (Blueprint $table) {
            $table->bigInteger('consumed_amount')->default(0)->comment('consommé de la semaine (heures pointées, commission comprise)');
        });

        DB::table('settings')->insertOrIgnore([
            'key' => 'payments.weekly_grace_days',
            'value' => json_encode(2),
            'description' => 'Jours de pause d’un chantier dont la semaine n’est pas payée avant son arrêt.',
            'updated_at' => now(),
        ]);
        DB::table('settings')->insertOrIgnore([
            'key' => 'payments.weekly_reminder_weekday',
            'value' => json_encode(4),
            'description' => 'Jour (1 = lundi … 7 = dimanche) à partir duquel le promoteur est relancé chaque jour pour la semaine suivante.',
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['payments.weekly_grace_days', 'payments.weekly_reminder_weekday'])->delete();

        Schema::table('payment_schedules', function (Blueprint $table) {
            $table->dropColumn('consumed_amount');
        });

        Schema::table('missions', function (Blueprint $table) {
            $table->dropColumn(['weekly_prepaid', 'payment_paused_at']);
        });

        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('weekly_prepaid');
        });
    }
};
