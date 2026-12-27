import { SearchInput } from '@/components/list/ListToolbar';
import { Checkbox, StackCell, TextCell } from '@/components/list/Table';
import Dialog from '@/components/overlays/Dialog';
import { RelationTable, stack } from '@/components/promoters/RelationTabs';
import Button from '@/components/ui/Button';
import StatusBadge from '@/components/ui/StatusBadge';
import { Block, KeyValues } from '@/components/workers/blocks';
import { fcfa, formatDate } from '@/lib/format';
import type { Staffing, StaffingCandidate, StaffingCandidates, StaffingLine } from '@/types/staffing';
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';

type Props = { staffing: Staffing; candidates: StaffingCandidates | null; can: { update: boolean } };

const decimal = (n: number) => String(n).replace('.', ',');
const rating = (n: number | null) => (n !== null ? `★ ${decimal(n)}` : '—');

/** Fiche d’une recherche d’effectifs : besoins, constitution de l’offre, conditions, acompte et échéances. */
export default function StaffingShow({ staffing: s, candidates, can }: Props) {
    /** Ouvriers choisis par besoin. */
    const [chosen, setChosen] = useState<Record<string, string[]>>({});
    const [dialog, setDialog] = useState<'auto' | 'choix' | null>(null);
    const [processing, setProcessing] = useState(false);
    const open = s.status.value === 'recherche';
    /** Ouvriers choisis encore proposables : la liste est relue après chaque envoi refusé, un ouvrier pris entre-temps n’y est plus. */
    const kept = (line: StaffingLine, ids: string[] = []) => ids.filter((id) => candidates?.[line.id]?.workers.some((w) => w.id === id));
    const picked = s.lines.flatMap((l) => kept(l, chosen[l.id]).map((worker) => ({ line_id: l.id, worker_id: worker })));

    const toggle = (line: StaffingLine, worker: string) =>
        setChosen((all) => {
            const current = kept(line, all[line.id]);
            return { ...all, [line.id]: current.includes(worker) ? current.filter((id) => id !== worker) : [...current, worker] };
        });

    const send = (mode: 'auto' | 'choix') =>
        router.post(`/recherches-effectifs/${s.id}/offre`, mode === 'choix' ? { mode, workers: picked } : { mode }, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => {
                setProcessing(false);
                setDialog(null);
            },
        });

    return (
        <>
            <Head title={`Recherche d’effectifs · ${s.reference}`} />
            <div style={{ display: 'flex', flexDirection: 'column', gap: 'var(--space-5)' }}>
                <section style={{ display: 'flex', flexWrap: 'wrap', gap: 'var(--space-3)', alignItems: 'center', background: 'var(--c-surface)', border: '1px solid var(--c-line)', borderRadius: 'var(--radius-2xl)', padding: 'var(--space-5)' }}>
                    <div style={{ flex: '1 1 320px', minWidth: 0 }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: 'var(--space-2_5)', flexWrap: 'wrap' }}>
                            <h2 style={{ margin: 0, fontSize: 'var(--fs-3xl)', fontWeight: 'var(--fw-bold)' }}>{s.contractor}</h2>
                            <StatusBadge label={s.status.label} tone={s.status.tone} />
                        </div>
                        <div style={{ marginTop: 'var(--space-1)', color: 'var(--c-ink-2)' }}>
                            {s.reference} · {s.site} · {s.wanted} ouvrier{s.wanted > 1 ? 's' : ''} du {formatDate(s.startsOn)} au {formatDate(s.endsOn)}
                        </div>
                        {s.followsAnother && <div style={{ marginTop: 'var(--space-1)', fontSize: 'var(--fs-md)', color: 'var(--c-muted)' }}>Suite d’une réservation : ouvriers qui manquaient dans l’offre précédente.</div>}
                    </div>
                    {s.contractorId && <Button label="Professionnel" icon="handyman" onClick={() => router.visit(`/entrepreneurs/${s.contractorId}`)} />}
                    <Button label="Chantier" icon="construction" onClick={() => router.visit(`/chantiers/${s.siteId}`)} />
                    {open && can.update && (
                        <>
                            <Button label="Recherche automatique" icon="join_inner" onClick={() => setDialog('auto')} />
                            {candidates && <Button label={`Envoyer l’offre (${picked.length} / ${s.wanted})`} icon="send" variant="primary" disabled={picked.length === 0} onClick={() => setDialog('choix')} />}
                        </>
                    )}
                </section>

                {open && candidates && (
                    <div role="note" style={{ padding: 'var(--space-3) var(--space-4)', borderRadius: 'var(--radius-lg)', background: 'var(--c-info-bg)', color: 'var(--c-info-fg)', fontSize: 'var(--fs-md)' }}>
                        Appelez les ouvriers, cochez ceux qui sont d’accord, puis envoyez l’offre. Seuls les ouvriers validés, disponibles et libres sur toute la période sont listés.
                    </div>
                )}

                <section style={{ ...stack, background: 'var(--c-surface)', border: '1px solid var(--c-line)', borderRadius: 'var(--radius-2xl)', padding: 'var(--space-5)', minWidth: 0 }}>
                    {s.lines.map((l) =>
                        open && candidates ? (
                            <CandidateBlock
                                key={l.id}
                                line={l}
                                pool={candidates[l.id] ?? { workers: [], total: 0 }}
                                chosen={kept(l, chosen[l.id])}
                                elsewhere={picked.filter((p) => p.line_id !== l.id).map((p) => p.worker_id)}
                                onToggle={(worker) => toggle(l, worker)}
                            />
                        ) : (
                            <Block key={l.id} icon="engineering" title={l.trade} count={`${l.found} / ${l.headcount} · ${fcfa(l.rate)} par jour`}>
                                <RelationTable
                                    columns={['Ouvrier', 'Note', 'Statut']}
                                    empty={{ icon: 'person_search', title: 'Aucun ouvrier proposé', text: open ? 'L’offre n’est pas encore constituée.' : 'Aucun ouvrier n’a été proposé pour ce besoin.' }}
                                    rows={l.workers.map((w) => ({
                                        key: w.id,
                                        cells: [<TextCell strong>{w.name}</TextCell>, <TextCell>{rating(w.rating)}</TextCell>, <StatusBadge label={w.status.label} tone={w.status.tone} />],
                                        actions: [
                                            { icon: 'visibility', label: 'Voir l’ouvrier', onClick: () => router.visit(`/ouvriers/${w.id}`) },
                                            ...(w.assignmentId ? [{ icon: 'assignment_ind', label: 'Voir l’affectation', onClick: () => router.visit(`/affectations/${w.assignmentId}`) }] : []),
                                        ],
                                    }))}
                                />
                            </Block>
                        ),
                    )}

                    <Block icon="payments" title="Conditions" count={s.estimate ? 'Estimation si tous les ouvriers sont trouvés' : undefined}>
                        <KeyValues
                            items={[
                                ['Coût par jour', fcfa(s.conditions.dailyCost)],
                                ['Coût total', `${fcfa(s.total)} pour ${s.days} jour${s.days > 1 ? 's' : ''}`],
                                [`Acompte (${decimal(s.conditions.depositPercent)} %)`, fcfa(s.conditions.deposit)],
                                ['Solde', fcfa(s.conditions.balance)],
                                [`Frais de service (${decimal(s.conditions.serviceFeePercent)} %)`, fcfa(s.conditions.serviceFee)],
                                ...(s.payment ? ([['Paiement de l’acompte', `${fcfa(s.payment.amount)} · ${s.payment.reference}${s.payment.operator ? ` · ${s.payment.operator}` : ''} · ${formatDate(s.payment.paidAt)}`]] as [string, string][]) : []),
                            ]}
                        />
                    </Block>

                    {s.installments.length > 0 && (
                        <Block icon="event_repeat" title="Échéances du solde">
                            <RelationTable
                                columns={['Échéance', 'Date limite', 'Montant', 'Statut', 'Payée le']}
                                empty={{ icon: 'event_repeat', title: '', text: '' }}
                                rows={s.installments.map((i) => ({
                                    key: i.id,
                                    cells: [<TextCell strong>{i.label}</TextCell>, <TextCell>{formatDate(i.dueOn)}</TextCell>, <TextCell>{fcfa(i.amount)}</TextCell>, <StatusBadge label={i.status.label} tone={i.status.tone} />, <TextCell>{formatDate(i.paidAt)}</TextCell>],
                                }))}
                            />
                        </Block>
                    )}
                </section>
            </div>

            {dialog === 'auto' && (
                <Dialog
                    title="Lancer la recherche automatique ?"
                    body="Les ouvriers validés, disponibles et libres sur la période sont proposés sans avoir été contactés : ceux de la ville du chantier d’abord, puis les mieux notés. Si au moins un est trouvé, l’offre part tout de suite au professionnel. Les cases cochées ne sont pas prises en compte."
                    icon="join_inner"
                    tone="warning"
                    okLabel="Lancer et envoyer"
                    processing={processing}
                    onClose={() => setDialog(null)}
                    onSubmit={() => send('auto')}
                />
            )}
            {dialog === 'choix' && (
                <Dialog
                    title="Envoyer l’offre au professionnel ?"
                    body={`${picked.length} ouvrier(s) sur ${s.wanted} demandé(s). ${s.contractor} sera notifié et pourra accepter en payant l’acompte.${picked.length < s.wanted ? ' L’offre sera partielle : les ouvriers manquants feront l’objet d’une nouvelle recherche après le paiement.' : ''}`}
                    icon="send"
                    okLabel="Envoyer l’offre"
                    processing={processing}
                    onClose={() => setDialog(null)}
                    onSubmit={() => send('choix')}
                />
            )}
        </>
    );
}

type CandidateProps = { line: StaffingLine; pool: { workers: StaffingCandidate[]; total: number }; chosen: string[]; elsewhere: string[]; onToggle: (worker: string) => void };

/** Ouvriers proposables pour un besoin : ils se cochent dans la limite de l’effectif demandé. */
function CandidateBlock({ line, pool, chosen, elsewhere, onToggle }: CandidateProps) {
    const [search, setSearch] = useState('');
    const full = chosen.length >= line.headcount;
    const needle = search.trim().toLowerCase();
    const shown = pool.workers.filter((w) => !elsewhere.includes(w.id) && (!needle || [w.name, w.reference, w.phone, w.commune].some((v) => v?.toLowerCase().includes(needle))));

    return (
        <Block icon="engineering" title={line.trade} count={`${chosen.length} / ${line.headcount} choisi${chosen.length > 1 ? 's' : ''} · ${fcfa(line.rate)} par jour`}>
            <div style={stack}>
                {pool.workers.length > 0 && (
                    <div style={{ display: 'flex' }}>
                        <SearchInput value={search} placeholder="Nom, téléphone, commune…" onChange={setSearch} />
                    </div>
                )}
                {pool.total > pool.workers.length && (
                    <div role="note" style={{ fontSize: 'var(--fs-md)', color: 'var(--c-muted)' }}>
                        {pool.workers.length} ouvriers affichés sur {pool.total} libres : ceux de la ville du chantier d’abord, puis les mieux notés.
                    </div>
                )}
                <RelationTable
                    columns={['', 'Ouvrier', 'Commune', 'Note', 'Tarif habituel']}
                    empty={needle ? { icon: 'search_off', title: 'Aucun résultat', text: 'Aucun ouvrier ne correspond.' } : { icon: 'person_off', title: 'Aucun ouvrier disponible', text: 'Aucun ouvrier validé de ce métier n’est libre sur toute la période.' }}
                    rows={shown.map((w) => {
                        const on = chosen.includes(w.id);
                        const above = w.rate !== null && w.rate > line.rate;
                        return {
                            key: w.id,
                            cells: [
                                on || !full ? <Checkbox checked={on} label={`Choisir ${w.name}`} onToggle={() => onToggle(w.id)} /> : null,
                                <StackCell main={w.name} sub={[w.reference, w.phone].filter(Boolean).join(' · ')} strong />,
                                <TextCell>{w.commune ?? '—'}</TextCell>,
                                <TextCell>{rating(w.rating)}</TextCell>,
                                <span style={{ display: 'inline-flex', alignItems: 'center', gap: 'var(--space-2)' }}>
                                    <TextCell>{w.rate !== null ? fcfa(w.rate) : '—'}</TextCell>
                                    {above && <StatusBadge label="Au-dessus du tarif proposé" tone="o" />}
                                </span>,
                            ],
                            actions: [{ icon: 'visibility', label: 'Voir l’ouvrier', onClick: () => window.open(`/ouvriers/${w.id}`, '_blank', 'noopener') }],
                        };
                    })}
                />
            </div>
        </Block>
    );
}
