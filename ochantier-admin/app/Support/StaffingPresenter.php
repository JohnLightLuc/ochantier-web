<?php

namespace App\Support;

/**
 * Données de l’API (api/v1/admin/staffing-requests) mises en forme pour les pages Recherches d’effectifs.
 */
class StaffingPresenter
{
    public const TONES = ['recherche' => 'a', 'offre' => 'b', 'payee' => 'g', 'refusee' => 'r', 'annulee' => 'n'];

    /**
     * Libellés vus par l’équipe : ceux de l’API s’adressent au professionnel (« Offre reçue »).
     */
    private const LABELS = ['recherche' => 'À traiter', 'offre' => 'Offre envoyée'];

    private const INSTALLMENT_TONES = ['paye' => 'g', 'en_retard' => 'r', 'a_payer' => 'a'];

    private const WORKER_STATUSES = ['propose' => ['Proposé', 'b'], 'retenu' => ['Réservé', 'g'], 'libere' => ['Libéré', 'n']];

    /**
     * Ligne de la liste.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    public static function row(array $r): array
    {
        $status = $r['status']['value'];

        return [
            'id' => $r['id'],
            'reference' => $r['reference'],
            'status' => ['value' => $status, 'label' => self::LABELS[$status] ?? $r['status']['label'], 'tone' => self::TONES[$status] ?? 'n'],
            'contractor' => $r['contractor']['name'] ?? '—',
            'contractorRef' => $r['contractor']['reference'] ?? null,
            'contractorId' => $r['contractor']['id'] ?? null,
            'site' => $r['site']['title'],
            'siteRef' => $r['site']['reference'],
            'siteId' => $r['site']['id'],
            'summary' => $r['summary'],
            'wanted' => (int) $r['wanted'],
            'found' => (int) $r['found'],
            'startsOn' => $r['start_date'],
            'endsOn' => $r['end_date'],
            'days' => (int) $r['days'],
            'total' => (int) $r['conditions']['total'],
            'estimate' => (bool) $r['conditions']['estimate'],
            'createdAt' => $r['created_at'],
        ];
    }

    /**
     * Fiche : besoins et ouvriers proposés, conditions, acompte et échéances du solde.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    public static function request(array $r): array
    {
        $c = $r['conditions'];

        return [
            ...self::row($r),
            'followsAnother' => $r['parent_request_id'] !== null,
            'lines' => array_map(fn (array $l): array => [
                'id' => $l['id'],
                'tradeId' => $l['trade']['id'],
                'trade' => $l['trade']['label'],
                'headcount' => (int) $l['headcount'],
                'rate' => (int) $l['daily_rate'],
                'found' => (int) $l['found'],
                'workers' => array_map(fn (array $w): array => [
                    'id' => $w['id'],
                    'name' => $w['name'],
                    'rating' => $w['rating'],
                    'status' => ['label' => self::WORKER_STATUSES[$w['status']][0] ?? $w['status'], 'tone' => self::WORKER_STATUSES[$w['status']][1] ?? 'n'],
                    'assignmentId' => $w['assignment_id'],
                ], $l['workers']),
            ], $r['lines']),
            'conditions' => [
                'dailyCost' => (int) $c['daily_cost'],
                'depositPercent' => (float) $c['deposit_percent'],
                'deposit' => (int) $c['deposit_amount'],
                'balance' => (int) $c['balance_amount'],
                'serviceFeePercent' => (float) $c['service_fee_percent'],
                'serviceFee' => (int) $c['service_fee_amount'],
            ],
            'payment' => $r['payment'] ? [
                'reference' => $r['payment']['reference'],
                'amount' => (int) $r['payment']['amount'],
                'operator' => $r['payment']['operator'],
                'paidAt' => $r['payment']['paid_at'],
            ] : null,
            'installments' => array_map(fn (array $i): array => [
                'id' => $i['id'],
                'label' => $i['label'],
                'dueOn' => $i['due_date'],
                'amount' => (int) $i['amount'],
                'status' => ['label' => $i['state']['label'], 'tone' => self::INSTALLMENT_TONES[$i['state']['value']] ?? 'n'],
                'paidAt' => $i['paid_at'],
            ], $r['installments']),
        ];
    }

    /**
     * Ouvrier proposable.
     *
     * @param  array<string, mixed>  $w
     * @return array<string, mixed>
     */
    public static function candidate(array $w): array
    {
        return [
            'id' => $w['id'],
            'name' => $w['full_name'],
            'reference' => $w['reference'],
            'phone' => $w['phone'],
            'commune' => $w['commune']['name'] ?? null,
            'rating' => $w['rating']['average'],
            'rate' => $w['daily_rate'],
        ];
    }
}
