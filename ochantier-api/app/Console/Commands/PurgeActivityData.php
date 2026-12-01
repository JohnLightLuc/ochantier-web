<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Vide la base de ses données d'activité (utilisateurs, ouvriers, chantiers, paiements, notifications…) en gardant
 * ce qui fait tourner la plateforme : comptes et droits du Back Office, géographie, métiers, types de documents,
 * offres commerciales, règles et paramètres, contenus (FAQ, CGU, landing), modèles de notification, intégrations.
 * Toute table absente de la liste à garder est vidée. Les fichiers déjà envoyés sur le stockage ne sont pas supprimés.
 * Sans --apply, la commande affiche seulement ce qu'elle ferait.
 */
class PurgeActivityData extends Command
{
    protected $signature = 'ochantier:purge-data
        {--apply : Vide réellement les tables (sinon simple simulation)}
        {--force : Autorise l\'exécution en production}';

    protected $description = 'Vide les données d\'activité en gardant les admins et les données de référence';

    /**
     * Tables conservées telles quelles.
     */
    public const KEEP = [
        'migrations',
        // Back Office
        'admins', 'admin_roles', 'admin_permissions', 'admin_role_permissions', 'admin_role_assignments',
        'admin_ip_allowlist', 'saved_views', 'report_schedules',
        // Géographie
        'countries', 'cities', 'communes', 'neighborhoods',
        // Métiers et référentiels
        'trades', 'specialties', 'skills', 'construction_types', 'document_types', 'reason_codes',
        // Offre commerciale
        'payment_operators', 'subscription_plans', 'commercial_earning_rules', 'pricing_parameters',
        // Règles et paramètres de la plateforme
        'settings', 'setting_histories', 'matching_weight_sets', 'data_retention_policies', 'app_versions',
        'notification_templates', 'notification_rules', 'integrations',
        // Contenus
        'legal_documents', 'faq_articles', 'landing_content_versions', 'landing_content_drafts',
        // PostGIS
        'spatial_ref_sys',
    ];

    /**
     * Tables vidées sauf les lignes encore utilisées par une table conservée (ex. le PDF d'un document légal).
     */
    public const KEEP_REFERENCED = ['media_files'];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        if ($apply && app()->isProduction() && ! $this->option('force')) {
            $this->error('Environnement de production : ajoutez --force pour confirmer.');

            return self::FAILURE;
        }

        $tables = $this->tables();
        $purged = array_values(array_diff($tables, self::KEEP, self::KEEP_REFERENCED));
        $partial = array_values(array_intersect(self::KEEP_REFERENCED, $tables));
        $inbound = $this->foreignKeys();

        try {
            $this->guardKeptTables($inbound, $purged);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $connection = DB::connection();
        $this->line('Base : <info>'.$connection->getDatabaseName().'</info> sur <info>'.$connection->getConfig('host').'</info>');

        $rows = [];
        foreach ($purged as $table) {
            $rows[] = [$table, $this->count($table), 'Vidée'];
        }
        foreach ($partial as $table) {
            $rows[] = [$table, $this->count($table), 'Vidée sauf lignes utilisées par une table gardée'];
        }
        $this->table(['Table', 'Lignes', 'Action'], $rows);
        $this->line(count($purged) + count($partial).' table(s) touchée(s), '.count(array_intersect(self::KEEP, $tables)).' conservée(s).');

        if (! $apply) {
            $this->warn('Simulation : rien n\'a été supprimé. Relancez avec --apply pour vider la base.');

            return self::SUCCESS;
        }

        if (! $this->confirm('Supprimer définitivement ces données ?')) {
            $this->info('Annulé.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($purged, $partial, $inbound) {
            if ($purged !== []) {
                DB::statement('TRUNCATE TABLE '.implode(', ', array_map(fn ($t) => '"'.$t.'"', $purged)).' RESTART IDENTITY');
            }

            foreach ($partial as $table) {
                $query = DB::table($table);
                foreach ($inbound[$table] ?? [] as [$from, $column, $to]) {
                    if (in_array($from, self::KEEP, true)) {
                        $query->whereNotIn($to, DB::table($from)->whereNotNull($column)->select($column));
                    }
                }
                $query->delete();
            }
        });

        $this->info('Base vidée. Les comptes de démonstration se recréent avec : php artisan db:seed --class=DemoAccountsSeeder');

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        return array_map(
            fn ($row) => $row->tablename,
            DB::select('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename'),
        );
    }

    /**
     * Clés étrangères, groupées par table référencée : [table qui référence, colonne, colonne référencée].
     *
     * @return array<string, list<array{0: string, 1: string, 2: string}>>
     */
    private function foreignKeys(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT src.relname AS from_table, a.attname AS from_column, dst.relname AS to_table, b.attname AS to_column
            FROM pg_constraint c
            JOIN pg_class src ON src.oid = c.conrelid
            JOIN pg_class dst ON dst.oid = c.confrelid
            JOIN pg_namespace n ON n.oid = src.relnamespace AND n.nspname = current_schema()
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
            JOIN pg_attribute b ON b.attrelid = c.confrelid AND b.attnum = c.confkey[1]
            WHERE c.contype = 'f'
        SQL);

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->to_table][] = [$row->from_table, $row->from_column, $row->to_column];
        }

        return $grouped;
    }

    /**
     * Une table gardée qui pointe vers une table vidée empêcherait le TRUNCATE (ou laisserait une référence cassée) :
     * on s'arrête avant de toucher à quoi que ce soit.
     *
     * @param  array<string, list<array{0: string, 1: string, 2: string}>>  $inbound
     * @param  list<string>  $purged
     */
    private function guardKeptTables(array $inbound, array $purged): void
    {
        $conflicts = [];
        foreach ($purged as $table) {
            foreach ($inbound[$table] ?? [] as [$from, $column]) {
                if (in_array($from, self::KEEP, true) && DB::table($from)->whereNotNull($column)->exists()) {
                    $conflicts[] = "$from.$column → $table";
                }
            }
        }

        if ($conflicts !== []) {
            throw new RuntimeException("Des tables gardées pointent vers des données à vider :\n  ".implode("\n  ", $conflicts)
                ."\nAjoutez la table cible à KEEP ou KEEP_REFERENCED dans ".self::class.'.');
        }
    }

    private function count(string $table): int
    {
        return DB::table($table)->count();
    }
}
