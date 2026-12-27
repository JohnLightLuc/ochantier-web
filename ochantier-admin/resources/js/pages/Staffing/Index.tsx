import { SearchInput } from '@/components/list/ListToolbar';
import Pagination from '@/components/list/Pagination';
import { StackCell, TextCell } from '@/components/list/Table';
import { Bar, Pills, RelationTable, stack } from '@/components/promoters/RelationTabs';
import StatusBadge from '@/components/ui/StatusBadge';
import { fcfa, formatDate } from '@/lib/format';
import type { Paginated } from '@/types/attendances';
import type { StaffingRow } from '@/types/staffing';
import { Head, router } from '@inertiajs/react';

type Props = {
    requests: Paginated<StaffingRow>;
    status: string;
    search: string;
    tabs: { key: string; label: string; icon: string; count: number }[];
};

const EMPTY: Record<string, string> = {
    recherche: 'Aucun professionnel n’attend d’ouvriers pour l’instant.',
    offre: 'Aucune offre n’attend la réponse d’un professionnel.',
};

/** Recherches d’effectifs des professionnels O’CHANTIER PRO : une liste par statut, la file à traiter d’abord. */
export default function StaffingIndex({ requests, status, search, tabs }: Props) {
    const go = ({ statut, q, page }: { statut: string; q?: string; page?: number }) => router.get('/recherches-effectifs', { statut, ...(q ? { q } : {}), ...(page && page > 1 ? { page } : {}) }, { preserveState: true, preserveScroll: true, replace: true });

    return (
        <>
            <Head title="Recherches d’effectifs" />
            <section data-component="ListPanel" style={{ ...stack, background: 'var(--c-surface)', border: '1px solid var(--c-line)', borderRadius: 'var(--radius-2xl)', padding: 'var(--space-5)', minWidth: 0 }}>
                <Bar count={`${requests.total} recherche${requests.total > 1 ? 's' : ''}`}>
                    <Pills items={tabs.map((t) => ({ label: t.label, count: t.count, on: t.key === status, onClick: () => go({ statut: t.key }) }))} />
                </Bar>
                <div style={{ display: 'flex' }}>
                    <SearchInput value={search} placeholder="Rechercher une référence, un professionnel, un chantier, un métier…" onChange={(q) => go({ statut: status, q })} />
                </div>
                <RelationTable
                    columns={['Recherche', 'Chantier', 'Besoins', 'Période', 'Trouvés', 'Coût des ouvriers', 'Statut']}
                    empty={search ? { icon: 'search_off', title: 'Aucun résultat', text: 'Aucune recherche ne correspond dans cet onglet.' } : { icon: 'person_search', title: 'Aucune recherche', text: EMPTY[status] ?? 'Aucune recherche dans cet onglet.' }}
                    rows={requests.data.map((r) => ({
                        key: r.id,
                        cells: [
                            <StackCell main={r.contractor} sub={`${r.reference} · publiée le ${formatDate(r.createdAt)}`} strong />,
                            <StackCell main={r.site} sub={r.siteRef} />,
                            <TextCell>{r.summary}</TextCell>,
                            <StackCell main={formatDate(r.startsOn)} sub={`${r.days} jour${r.days > 1 ? 's' : ''}`} />,
                            <TextCell strong>
                                {r.found} / {r.wanted}
                            </TextCell>,
                            <StackCell main={fcfa(r.total)} sub={r.estimate ? 'Estimation' : ''} />,
                            <StatusBadge label={r.status.label} tone={r.status.tone} />,
                        ],
                        actions: [{ icon: 'visibility', label: 'Voir la recherche', onClick: () => router.visit(`/recherches-effectifs/${r.id}`) }],
                    }))}
                />
                {requests.lastPage > 1 && <Pagination page={requests.page} lastPage={requests.lastPage} from={requests.from} to={requests.to} total={requests.total} onPage={(page) => go({ statut: status, q: search, page })} />}
            </section>
        </>
    );
}
