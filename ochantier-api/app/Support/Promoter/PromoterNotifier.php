<?php

namespace App\Support\Promoter;

use App\Enums\ContractorResponseMode;
use App\Enums\OrganizationMemberStatus;
use App\Enums\PaymentInstallmentStatus;
use App\Enums\PaymentScheduleStatus;
use App\Enums\Priority;
use App\Enums\ProposalStatus;
use App\Models\Claim;
use App\Models\Contractor;
use App\Models\ContractorBid;
use App\Models\Dispute;
use App\Models\Notification;
use App\Models\OrganizationMember;
use App\Models\PaymentInstallment;
use App\Models\PaymentSchedule;
use App\Models\PaymentTransaction;
use App\Models\PromoterProfile;
use App\Models\Proposal;
use App\Models\Rating;
use App\Models\Referral;
use App\Models\Refund;
use App\Models\Replacement;
use App\Models\Site;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\User;
use App\Models\WorkDay;
use App\Support\Contractor\ContractorNotifier;
use App\Support\Notifications\NotificationInbox;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Notifications de l’application Promoteur : chaque événement est inscrit dans le centre de notifications (in_app)
 * des utilisateurs du compte qui ont le droit lié (le propriétaire reçoit tout ; le technicien seulement pour ses
 * chantiers), puis envoyé en push et, pour les alertes importantes, par SMS, selon les préférences de chacun.
 */
class PromoterNotifier
{
    /**
     * Événement => onglet du centre (offres, paiements, chantiers), alerte des préférences, droit requis, priorité et
     * envoi par SMS.
     *
     * @var array<string, array{tab: string, alert: string|null, ability: string, priority: Priority, sms: bool}>
     */
    public const EVENTS = [
        'proposal.received' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'proposals.decide', 'priority' => Priority::Haute, 'sms' => true],
        'quote.reschedule_requested' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.manage', 'priority' => Priority::Haute, 'sms' => true],
        'quote.offers_received' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.manage', 'priority' => Priority::Haute, 'sms' => false],
        'quote.offer_withdrawn' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.manage', 'priority' => Priority::Normale, 'sms' => false],
        'quote.visit_done' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.manage', 'priority' => Priority::Haute, 'sms' => false],
        'quote.visit_decided' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.view', 'priority' => Priority::Normale, 'sms' => false],
        'quote.all_received' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.manage', 'priority' => Priority::Haute, 'sms' => false],
        'quote.sent' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.view', 'priority' => Priority::Normale, 'sms' => false],
        'quote.reminder' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.manage', 'priority' => Priority::Normale, 'sms' => false],
        'quote.cancelled' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.view', 'priority' => Priority::Haute, 'sms' => false],
        'replacement.proposed' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'replacements.manage', 'priority' => Priority::Haute, 'sms' => false],
        'payment.succeeded' => ['tab' => 'paiements', 'alert' => 'paiements', 'ability' => 'payments.manage', 'priority' => Priority::Normale, 'sms' => false],
        'payment.due' => ['tab' => 'paiements', 'alert' => 'paiements', 'ability' => 'payments.manage', 'priority' => Priority::Normale, 'sms' => false],
        'payment.late' => ['tab' => 'paiements', 'alert' => 'paiements', 'ability' => 'payments.manage', 'priority' => Priority::Haute, 'sms' => true],
        'payment.week' => ['tab' => 'paiements', 'alert' => 'paiements', 'ability' => 'payments.manage', 'priority' => Priority::Haute, 'sms' => false],
        'payment.paused' => ['tab' => 'paiements', 'alert' => 'paiements', 'ability' => 'payments.manage', 'priority' => Priority::Haute, 'sms' => true],
        'payment.regularisation' => ['tab' => 'paiements', 'alert' => 'paiements', 'ability' => 'payments.manage', 'priority' => Priority::Haute, 'sms' => false],
        'payment.refunded' => ['tab' => 'paiements', 'alert' => null, 'ability' => 'payments.manage', 'priority' => Priority::Normale, 'sms' => false],
        'dispute.updated' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'claims.manage', 'priority' => Priority::Haute, 'sms' => false],
        'claim.updated' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'claims.manage', 'priority' => Priority::Normale, 'sms' => false],
        'rating.moderated' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'ratings.manage', 'priority' => Priority::Normale, 'sms' => false],
        'subscription.invoice' => ['tab' => 'paiements', 'alert' => 'paiements', 'ability' => 'account.manage', 'priority' => Priority::Haute, 'sms' => false],
        'subscription.reminder' => ['tab' => 'paiements', 'alert' => 'paiements', 'ability' => 'account.manage', 'priority' => Priority::Haute, 'sms' => false],
        'subscription.updated' => ['tab' => 'paiements', 'alert' => null, 'ability' => 'account.manage', 'priority' => Priority::Haute, 'sms' => false],
        'site.confirmed' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Normale, 'sms' => false],
        'site.started' => ['tab' => 'chantiers', 'alert' => 'pointages', 'ability' => 'sites.view', 'priority' => Priority::Normale, 'sms' => false],
        'site.ended' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Normale, 'sms' => false],
        'site.suspended' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Haute, 'sms' => false],
        'site.resumed' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Normale, 'sms' => false],
        'site.cancelled' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Haute, 'sms' => false],
        'offer.suspended' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Haute, 'sms' => false],
        'offer.resumed' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Normale, 'sms' => false],
        'offer.cancelled' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Haute, 'sms' => false],
        'offer.reminder' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'proposals.decide', 'priority' => Priority::Normale, 'sms' => false],
        'offer.response_received' => ['tab' => 'offres', 'alert' => 'offres', 'ability' => 'sites.view', 'priority' => Priority::Haute, 'sms' => false],
        'site.incident' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Haute, 'sms' => false],
        'site.incident_resolved' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'sites.view', 'priority' => Priority::Normale, 'sms' => false],
        'report.available' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'reports.view', 'priority' => Priority::Normale, 'sms' => false],
        'attendance.pending' => ['tab' => 'chantiers', 'alert' => 'pointages', 'ability' => 'attendance.manage', 'priority' => Priority::Haute, 'sms' => false],
        'attendance.validated' => ['tab' => 'chantiers', 'alert' => 'pointages', 'ability' => 'sites.view', 'priority' => Priority::Basse, 'sms' => false],
        'referral.registered' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'account.manage', 'priority' => Priority::Basse, 'sms' => false],
        'team.joined' => ['tab' => 'chantiers', 'alert' => null, 'ability' => 'team.manage', 'priority' => Priority::Basse, 'sms' => false],
        'account.approved' => ['tab' => 'compte', 'alert' => null, 'ability' => 'account.manage', 'priority' => Priority::Normale, 'sms' => false],
        'account.corrections' => ['tab' => 'compte', 'alert' => null, 'ability' => 'account.manage', 'priority' => Priority::Haute, 'sms' => true],
        'account.rejected' => ['tab' => 'compte', 'alert' => null, 'ability' => 'account.manage', 'priority' => Priority::Haute, 'sms' => true],
        'account.suspended' => ['tab' => 'compte', 'alert' => null, 'ability' => 'account.manage', 'priority' => Priority::Haute, 'sms' => true],
        'account.reactivated' => ['tab' => 'compte', 'alert' => null, 'ability' => 'account.manage', 'priority' => Priority::Normale, 'sms' => true],
        'admin.message' => ['tab' => 'compte', 'alert' => null, 'ability' => 'account.manage', 'priority' => Priority::Normale, 'sms' => false],
    ];

    /**
     * Onglets du centre de notifications.
     *
     * @var array<string, string>
     */
    public const TABS = ['all' => 'Toutes', 'unread' => 'Non lues', 'offres' => 'Offres', 'paiements' => 'Paiements', 'chantiers' => 'Chantiers'];

    public function __construct(private NotificationInbox $inbox, private PromoterPayments $payments) {}

    public function proposalReceived(Proposal $proposal): void
    {
        $site = $proposal->site;
        $count = $proposal->proposed_count;

        $this->notify($site->promoterProfile, 'proposal.received', 'Ouvriers trouvés · '.$site->label,
            ($proposal->is_partial ? $count.' ouvrier'.($count > 1 ? 's' : '').' sur '.$proposal->requested_count.' demandés' : $count.' ouvrier'.($count > 1 ? 's' : '').' proposé'.($count > 1 ? 's' : ''))
            .'. Acompte à régler : '.$this->payments->money($proposal->deposit_amount).'.',
            $site, ['type' => 'reservation', 'id' => $proposal->offer_id, 'proposal_id' => $proposal->id], $proposal, 'proposal.received:'.$proposal->id);
    }

    public function replacementsProposed(Replacement $replacement, int $count): void
    {
        $site = $replacement->mission->site;
        $worker = $replacement->originalAssignment->worker;

        $this->notify($site->promoterProfile, 'replacement.proposed', 'Remplaçants proposés · '.$site->label,
            $count.' remplaçant'.($count > 1 ? 's' : '').' pour '.trim($worker->first_name.' '.$worker->last_name).'. Choisissez votre remplaçant.',
            $site, ['type' => 'replacement', 'id' => $replacement->id], $replacement, 'replacement.proposed:'.$replacement->id.':'.$replacement->updated_at?->timestamp);
    }

    /**
     * Réponse d’un entrepreneur envoyée sur l’offre contractuelle du chantier : une notification par réponse. Le
     * montant est celui que le promoteur paierait (commission incluse), comme dans « Offres d’entrepreneurs ».
     */
    public function contractorOfferReceived(ContractorBid $bid): void
    {
        $site = $bid->offer->site;
        $name = $bid->contractor->name;
        $amount = $this->payments->money(app(ContractorOffers::class)->prices($bid)['total']);

        $this->notify($site->promoterProfile, 'offer.response_received', 'Nouvelle offre d’entrepreneur · '.$site->label,
            match (true) {
                $bid->response_mode === ContractorResponseMode::Conforme => $name.' accepte vos conditions : '.$amount.'.',
                $bid->start_date && $bid->end_date => $name.' propose '.$amount.', du '.$this->date($bid->start_date).' au '.$this->date($bid->end_date).'.',
                default => $name.' propose '.$amount.'.',
            }
            .' Comparez les offres et choisissez la vôtre.',
            $site, ['type' => 'site', 'id' => $site->id], $bid, 'offer.response_received:'.$bid->id);
    }

    public function paymentSucceeded(PaymentTransaction $transaction, PromoterProfile $profile, ?Site $site): void
    {
        $this->notify($profile, 'payment.succeeded', 'Paiement confirmé · '.$this->payments->money($transaction->amount + $transaction->fees_amount),
            (string) ($transaction->metadata['done_text'] ?? $transaction->metadata['label'] ?? 'Paiement reçu.'),
            $site, ['type' => 'transaction', 'id' => $transaction->id], $transaction, 'payment.succeeded:'.$transaction->id);
    }

    public function regularisationDue(PaymentSchedule $schedule, Site $site): void
    {
        $this->notify($site->promoterProfile, 'payment.regularisation', 'Régularisation de fin de mission · '.$this->payments->money($schedule->amount_due),
            'Les journées validées dépassent ce qui a été réglé. À régler avant le '.$this->date($schedule->due_date).'.',
            $site, ['type' => 'payments', 'id' => null], $schedule, 'payment.regularisation:'.$schedule->id);
    }

    /**
     * Sans chantier (paiement encaissé mais non appliqué), la notification mène aux paiements.
     */
    public function refundExecuted(Refund $refund, PromoterProfile $profile, ?Site $site): void
    {
        $this->notify($profile, 'payment.refunded', 'Remboursement envoyé · '.$this->payments->money($refund->amount),
            'Le remboursement '.$refund->reference.' a été envoyé sur votre numéro.',
            $site, $site ? ['type' => 'site', 'id' => $site->id] : ['type' => 'payments', 'id' => null], $refund, 'payment.refunded:'.$refund->id);
    }

    public function siteConfirmed(Site $site): void
    {
        $this->notify($site->promoterProfile, 'site.confirmed', 'Équipe confirmée · '.$site->label, 'Acompte réglé : l’équipe est réservée pour votre chantier.',
            $site, ['type' => 'site', 'id' => $site->id], $site, 'site.confirmed:'.$site->id);
    }

    public function siteStarted(Site $site): void
    {
        $this->notify($site->promoterProfile, 'site.started', 'Chantier démarré · '.$site->label, 'Première arrivée pointée : le chantier est en cours.',
            $site, ['type' => 'site', 'id' => $site->id], $site, 'site.started:'.$site->id);
    }

    /**
     * Fin du chantier, et rapport de fin de chantier pour un compte abonné.
     */
    public function siteEnded(Site $site, bool $reportAvailable): void
    {
        $this->notify($site->promoterProfile, 'site.ended', 'Chantier terminé · '.$site->label, 'Notez votre équipe et chaque ouvrier.',
            $site, ['type' => 'site', 'id' => $site->id], $site, 'site.ended:'.$site->id);

        if ($reportAvailable) {
            $this->notify($site->promoterProfile, 'report.available', 'Rapport de fin de chantier disponible', 'Le bilan complet de '.$site->label.' est prêt à télécharger.',
                $site, ['type' => 'report', 'id' => $site->id], $site, 'report.available:'.$site->id);
        }
    }

    public function invoiceIssued(SubscriptionInvoice $invoice): void
    {
        $this->notify($invoice->subscription->promoterProfile, 'subscription.invoice', 'Renouvellement de votre abonnement',
            $invoice->label.' : '.$this->payments->money($invoice->amount).' à régler.',
            null, ['type' => 'subscription_invoice', 'id' => $invoice->id], $invoice, 'subscription.invoice:'.$invoice->id);
    }

    /**
     * Relance d’une facture d’abonnement, une fois par jour : 0 si elle est déjà partie aujourd’hui.
     */
    public function invoiceReminder(SubscriptionInvoice $invoice): int
    {
        return $this->notify($invoice->subscription->promoterProfile, 'subscription.reminder', 'Abonnement à régler',
            $invoice->label.' : '.$this->payments->money($invoice->amount).' à régler.',
            null, ['type' => 'subscription_invoice', 'id' => $invoice->id], $invoice, 'subscription.reminder:'.$invoice->id.':'.today()->toDateString());
    }

    /**
     * Avancement d’une réclamation du compte.
     */
    public function claimUpdated(PromoterProfile $profile, Claim $claim, string $title, string $body): void
    {
        $this->notify($profile, 'claim.updated', $title, $body, null, ['type' => 'claim', 'id' => $claim->id], $claim);
    }

    /**
     * Avancement d’un litige dont le compte est partie.
     */
    public function disputeUpdated(PromoterProfile $profile, Dispute $dispute, string $title, string $body): void
    {
        $this->notify($profile, 'dispute.updated', $title, $body, null, ['type' => 'dispute', 'id' => $dispute->id], $dispute);
    }

    /**
     * Décision de modération sur un avis du promoteur.
     */
    public function ratingModerated(Rating $rating, string $title, string $body): void
    {
        if ($rating->site) {
            $this->notify($rating->site->promoterProfile, 'rating.moderated', $title, $body, $rating->site, ['type' => 'rating', 'id' => $rating->id], $rating);
        }
    }

    /**
     * Décision du Back Office sur l’abonnement : formule, prix, suspension, résiliation.
     */
    public function subscriptionUpdated(Subscription $subscription, string $title, string $body): void
    {
        $this->notify($subscription->promoterProfile, 'subscription.updated', $title, $body, null, ['type' => 'subscription', 'id' => $subscription->id], $subscription);
    }

    public function referralRegistered(Referral $referral): void
    {
        $user = $referral->referredUser;

        $this->notify($referral->referrerProfile, 'referral.registered', 'Votre invitation a porté ses fruits',
            (trim(($user?->first_name ?? '').' '.($user?->last_name ?? '')) ?: 'Un proche').' s’est inscrit sur O’CHANTIER grâce à votre invitation.',
            null, ['type' => 'referrals', 'id' => null], $referral, 'referral.registered:'.$referral->id);
    }

    public function teamJoined(OrganizationMember $member): void
    {
        $profile = $member->organization->ownerUser->promoterProfile;
        $user = $member->user;

        if ($profile) {
            $this->notify($profile, 'team.joined', trim($user->first_name.' '.$user->last_name).' a rejoint votre équipe',
                'Rôle : '.PromoterAccess::ROLE_LABELS[$member->role->value].'.', null, ['type' => 'team', 'id' => $member->id], $member, 'team.joined:'.$member->id.':'.$member->joined_at?->timestamp);
        }
    }

    /**
     * Décision du Back Office sur le compte (vérification, suspension) ou message de l’équipe O’CHANTIER : envoyé au
     * propriétaire et aux administrateurs du compte, avec un lien vers le profil.
     */
    public function accountEvent(PromoterProfile $profile, string $event, string $title, string $body): void
    {
        $this->notify($profile, $event, $title, $body, null, ['type' => 'profile', 'id' => null], $profile);
    }

    /**
     * Rappels quotidiens : paiements à régler demain, paiements en retard, journées de pointage à valider.
     *
     * @return array{due: int, late: int, attendance: int}
     */
    public function reminders(?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $counts = ['due' => 0, 'late' => 0, 'attendance' => 0];

        foreach ($this->unpaid($today->addDay(), '=') as $row) {
            $counts['due'] += $this->notify($row['site']->promoterProfile, 'payment.due', 'Paiement à régler demain · '.$row['site']->label,
                $this->payments->money($row['amount']).' à régler le '.$this->date($row['due']).'.', $row['site'], ['type' => 'payments', 'id' => null], $row['site'],
                'payment.due:'.$row['site']->id.':'.$row['due']->toDateString()) > 0 ? 1 : 0;
        }

        foreach ($this->unpaid($today, '<') as $row) {
            $counts['late'] += $this->notify($row['site']->promoterProfile, 'payment.late', 'Paiement en retard · '.$row['site']->label,
                $this->payments->money($row['amount']).' en retard depuis le '.$this->date($row['due']).'. Réglez-le pour éviter la suspension du chantier.', $row['site'], ['type' => 'payments', 'id' => null, 'filter' => 'en_retard'], $row['site'],
                'payment.late:'.$row['site']->id.':'.$row['due']->toDateString()) > 0 ? 1 : 0;
        }

        // Semaines payées d’avance : un rappel par jour à partir du jeudi, compté avec les échéances.
        $counts['due'] += app(WeeklyPayments::class)->remind($today);

        $pending = WorkDay::query()
            ->whereDate('work_date', $today->subDay())
            ->whereNull('validated_at')
            ->with('mission.site.promoterProfile')
            ->get()
            ->groupBy('mission.site_id');

        foreach ($pending as $days) {
            $site = $days->first()->mission->site;

            // Équipe d’un entrepreneur : c’est lui qui valide le pointage.
            if ($contractorId = $days->first()->mission->contractor_id) {
                app(ContractorNotifier::class)->notify(Contractor::query()->findOrFail($contractorId), 'attendance.pending', 'Journée à valider · '.$site->label,
                    'Validez le pointage du '.$this->date($today->subDay()).' ('.$days->count().' ouvrier'.($days->count() > 1 ? 's' : '').').',
                    ['type' => 'site_attendance', 'id' => $site->id, 'date' => $today->subDay()->toDateString()], $site, 'attendance.pending:'.$site->id.':'.$today->subDay()->toDateString());
                $counts['attendance']++;

                continue;
            }

            $counts['attendance'] += $this->notify($site->promoterProfile, 'attendance.pending', 'Journée à valider · '.$site->label,
                'Validez le pointage du '.$this->date($today->subDay()).' ('.$days->count().' ouvrier'.($days->count() > 1 ? 's' : '').').', $site,
                ['type' => 'attendance', 'id' => $site->id, 'date' => $today->subDay()->toDateString()], $site, 'attendance.pending:'.$site->id.':'.$today->subDay()->toDateString()) > 0 ? 1 : 0;
        }

        return $counts;
    }

    /**
     * Relance du Back Office pour une journée non validée : une par jour, chantier et date. Renvoie le nombre de
     * destinataires notifiés.
     */
    public function attendanceReminder(Site $site, CarbonImmutable $date): int
    {
        $count = WorkDay::query()->whereDate('work_date', $date)->whereNull('validated_at')->whereHas('mission', fn ($query) => $query->where('site_id', $site->getKey()))->count();

        return $this->notify($site->promoterProfile, 'attendance.pending', 'Journée à valider · '.$site->label,
            'Validez le pointage du '.$this->date($date).' ('.$count.' ouvrier'.($count > 1 ? 's' : '').').', $site,
            ['type' => 'attendance', 'id' => $site->id, 'date' => $date->toDateString()], $site, 'attendance.reminder:'.$site->id.':'.$date->toDateString().':'.today()->toDateString());
    }

    /**
     * Relance du Back Office pour une échéance à régler. Renvoie le nombre de destinataires notifiés.
     */
    public function scheduleReminder(PaymentSchedule $schedule, int $amount): int
    {
        $site = $schedule->mission->site;
        $due = CarbonImmutable::parse($schedule->effective_due ?? $schedule->due_date);
        $late = $due->lessThan(CarbonImmutable::today());

        return $this->notify($site->promoterProfile, $late ? 'payment.late' : 'payment.due', ($late ? 'Paiement en retard · ' : 'Paiement à régler · ').$site->label,
            $this->payments->money($amount).($late ? ' en retard depuis le ' : ' à régler pour le ').$this->date($due).'.', $site, ['type' => 'payments', 'id' => null], $site,
            'payment.reminder:'.$schedule->id.':'.today()->toDateString());
    }

    /**
     * Centre de notifications de l’utilisateur : groupes Aujourd’hui / Cette semaine / Plus anciennes.
     *
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function center(User $user, string $filter = 'all'): array
    {
        $proposals = Proposal::query()
            ->whereIn('id', Notification::query()->where('recipient_id', $user->getKey())->where('event_code', 'proposal.received')->select('related_id'))
            ->get()
            ->keyBy('id');

        return $this->inbox->center($user, $filter, self::TABS,
            fn (Notification $notification, string $tab) => match ($tab) {
                'all' => true,
                'unread' => $notification->read_at === null,
                default => ($notification->data['tab'] ?? null) === $tab,
            },
            fn (Notification $notification) => $this->extra($notification, $proposals),
            ['all', 'unread'],
        );
    }

    public function unreadCount(User $user): int
    {
        return $this->inbox->unreadCount($user);
    }

    public function markRead(User $user, ?string $id = null): int
    {
        return $this->inbox->markRead($user, $id);
    }

    /**
     * Inscrit l’événement pour chaque destinataire du compte, puis l’envoie selon ses préférences. $dedup évite les
     * doublons (un même rappel, un même événement). Renvoie le nombre de destinataires notifiés.
     *
     * @param  array<string, mixed>  $target  Écran à ouvrir dans l’application.
     */
    public function notify(PromoterProfile $profile, string $event, string $title, string $body, ?Site $site, array $target, ?Model $related = null, ?string $dedup = null): int
    {
        $definition = self::EVENTS[$event];
        $data = ['target' => $target, 'site' => $site ? ['id' => $site->id, 'title' => $site->label] : null];

        return $this->recipients($profile, $definition['ability'], $site)
            ->filter(fn (User $user) => $this->inbox->send($user, $event, $definition, $title, $body, $data, $related, $dedup))
            ->count();
    }

    /**
     * Propriétaire et collaborateurs actifs qui ont le droit ; le technicien seulement pour ses chantiers. Sans
     * abonnement en vigueur, les collaborateurs n’ont plus accès au compte.
     *
     * @return Collection<int, User>
     */
    private function recipients(PromoterProfile $profile, string $ability, ?Site $site): Collection
    {
        if (! $profile->subscriptions()->whereIn('status', PromoterSubscriptions::CURRENT)->exists()) {
            return collect([$profile->user]);
        }

        $roles = PromoterAccess::ABILITIES[$ability];
        $members = OrganizationMember::query()
            ->whereHas('organization', fn ($query) => $query->where('owner_user_id', $profile->user_id))
            ->where('status', OrganizationMemberStatus::Actif)
            ->whereIn('role', array_diff($roles, [PromoterAccess::OWNER]))
            ->with('user')
            ->get()
            ->reject(fn (OrganizationMember $member) => $member->role->value === 'responsable_chantier' && (! $site || $site->responsible_user_id !== $member->user_id));

        return collect([$profile->user])->concat($members->pluck('user'))->unique('id')->values();
    }

    /**
     * Montants impayés par chantier et par date d’échéance (= demain, ou < aujourd’hui pour les retards), échéances
     * et versements de paiement flexible confondus ; une échéance couverte par un paiement flexible en cours compte
     * par ses versements.
     *
     * @return list<array{site: Site, due: CarbonImmutable, amount: int}>
     */
    private function unpaid(CarbonImmutable $date, string $operator): array
    {
        $open = PaymentInstallment::query()->where('status', PaymentInstallmentStatus::APayer)->whereDate('due_date', $operator, $date)->with('site.promoterProfile')->get();
        $covered = PaymentInstallment::query()->where('status', PaymentInstallmentStatus::APayer)->pluck('schedule_ids')->flatten()->unique()->values()->all();
        $schedules = PaymentSchedule::query()
            ->whereNotIn('status', [PaymentScheduleStatus::Payee, PaymentScheduleStatus::Annulee, PaymentScheduleStatus::Remboursee])
            ->whereColumn('amount_paid', '<', 'amount_due')
            ->whereNotNull('due_date')
            ->whereDate('due_date', $operator, $date)
            ->whereKeyNot($covered)
            ->whereDoesntHave('mission', fn ($query) => $query->where('weekly_prepaid', true))
            ->with('mission.site.promoterProfile')
            ->get();

        $rows = $schedules->map(fn (PaymentSchedule $schedule) => ['site' => $schedule->mission->site, 'due' => CarbonImmutable::parse($schedule->due_date), 'amount' => $schedule->amount_due - $schedule->amount_paid])
            ->concat($open->map(fn (PaymentInstallment $installment) => ['site' => $installment->site, 'due' => CarbonImmutable::parse($installment->due_date), 'amount' => $installment->amount]));

        return $rows->groupBy(fn (array $row) => $row['site']->id.'|'.$row['due']->toDateString())
            ->map(fn (Collection $group) => ['site' => $group->first()['site'], 'due' => $group->first()['due'], 'amount' => (int) $group->sum('amount')])
            ->values()
            ->all();
    }

    /**
     * Chantier, tag (« Acompte réglé », « Action requise ») et actions d’une notification.
     *
     * @param  Collection<string, Proposal>  $proposals
     * @return array<string, mixed>
     */
    private function extra(Notification $notification, Collection $proposals): array
    {
        $proposal = $notification->event_code === 'proposal.received' ? $proposals->get($notification->related_id) : null;
        $awaiting = $proposal && in_array($proposal->status, [ProposalStatus::AValider, ProposalStatus::Acceptee], true) && ! $proposal->suggestions()->whereHas('need.missions')->exists();
        $paid = $proposal && $proposal->status === ProposalStatus::Acceptee && ! $awaiting;

        return [
            'site' => $notification->data['site'] ?? null,
            'tag' => match (true) {
                $paid => ['label' => 'Acompte réglé', 'tone' => 'positive'],
                in_array($notification->event_code, ['payment.late', 'payment.paused'], true) => ['label' => 'Action requise', 'tone' => 'negative'],
                default => null,
            },
            'actions' => $awaiting ? ['voir_offre', 'payer_acompte'] : [],
        ];
    }

    private function date(CarbonInterface $date): string
    {
        return $date->locale('fr')->translatedFormat('j M Y');
    }
}
