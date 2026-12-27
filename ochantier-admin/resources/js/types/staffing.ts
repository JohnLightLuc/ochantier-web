import type { Badge } from '@/types';
import type { ValueBadge } from '@/types/workers';

/** Recherche d’effectifs d’un professionnel (ligne de la liste). */
export type StaffingRow = {
    id: string;
    reference: string;
    status: ValueBadge;
    contractor: string;
    contractorRef: string | null;
    contractorId: string | null;
    site: string;
    siteRef: string;
    siteId: string;
    summary: string;
    wanted: number;
    found: number;
    startsOn: string;
    endsOn: string;
    days: number;
    total: number;
    /** Montant estimé tant qu’aucune offre n’est envoyée. */
    estimate: boolean;
    createdAt: string | null;
};

export type StaffingLine = {
    id: string;
    tradeId: string;
    trade: string;
    headcount: number;
    rate: number;
    found: number;
    workers: { id: string; name: string; rating: number | null; status: Badge; assignmentId: string | null }[];
};

export type Staffing = StaffingRow & {
    /** Recherche ouverte pour les ouvriers manquants d’une réservation précédente. */
    followsAnother: boolean;
    lines: StaffingLine[];
    conditions: { dailyCost: number; depositPercent: number; deposit: number; balance: number; serviceFeePercent: number; serviceFee: number };
    payment: { reference: string; amount: number; operator: string | null; paidAt: string | null } | null;
    installments: { id: string; label: string; dueOn: string; amount: number; status: Badge; paidAt: string | null }[];
};

export type StaffingCandidate = { id: string; name: string; reference: string; phone: string | null; commune: string | null; rating: number | null; rate: number | null };

/** Ouvriers proposables par métier. */
export type StaffingCandidates = Record<string, { workers: StaffingCandidate[]; total: number }>;
