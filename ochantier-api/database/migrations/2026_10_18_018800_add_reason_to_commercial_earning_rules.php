<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Motif d’une nouvelle commission des commerciaux, proposée dans les Paramètres du Back Office et validée par une
     * autre personne.
     */
    public function up(): void
    {
        Schema::table('commercial_earning_rules', function (Blueprint $table) {
            $table->text('reason')->nullable()->after('effective_to')->comment('motif de la proposition');
        });
    }

    public function down(): void
    {
        Schema::table('commercial_earning_rules', function (Blueprint $table) {
            $table->dropColumn('reason');
        });
    }
};
