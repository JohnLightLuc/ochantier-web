# Apps mobiles — Notifications push

Catalogue des notifications push envoyées par l’API O’CHANTIER à chaque app (**Promoteur**, **Pro**, **Commercial**), et
format exact du message FCM reçu.

Chaque push correspond à une notification du centre de notifications (même `id`, même titre, même texte). Le badge et le
centre de notifications sont décrits dans [README_MOBILE_NOTIFICATIONS.md](README_MOBILE_NOTIFICATIONS.md).

---
 
## 1. Format du message FCM

Un seul format pour toutes les apps : un bloc `notification` affiché par le système et un bloc `data` lu par l’app, envoyés
en priorité haute.

```json
{
  "notification": {
    "title": "Votre profil est vérifié",
    "body": "Vous pouvez désormais répondre aux demandes de devis et aux offres contractuelles."
  },
  "data": {
    "notification_id": "9d8f2c1e-4b7a-4e21-a0c3-5f6e7d8a9b10",
    "event": "account.approved",
    "target": "{\"type\":\"profile\",\"id\":\"3c1b6a2e-…\"}",
    "unread_count": "3"
  },
  "android": {
    "priority": "high",
    "notification": { "channel_id": "ochantier_default_v2", "sound": "default" }
  },
  "apns": {
    "payload": { "aps": { "sound": "default", "badge": 3 } }
  }
}
```

### Bloc `data`

FCM ne transporte que des chaînes : tout arrive en `string`.

| Clé | Contenu | À faire côté app |
|---|---|---|
| `notification_id` | UUID de la notification dans le centre | `POST /{app}/notifications/{id}/read` à l’ouverture |
| `event` | Code d’événement (sections 3 à 5) | Choisir le traitement, ou l’ignorer s’il est inconnu |
| `target` | Écran à ouvrir, **objet JSON encodé en chaîne** : `{"type": "...", "id": "..." \| null, ...}` | `JSON.parse`, puis naviguer (section 2) |
| `unread_count` | Non lues après cet envoi, entier en chaîne | Mettre à jour le badge de la cloche |

Une clé dont la valeur est nulle n’est pas envoyée : `target` peut manquer.

### Plateformes

| | Android | iOS |
|---|---|---|
| Canal / catégorie | `channel_id` = `ochantier_default_v2` (variable `PUSH_ANDROID_CHANNEL`), à créer par l’app. Le nom change (`_v3`…) quand un son change. | — |
| Son Promoteur | `ochantier_promoteur` (ressource `res/raw`) | `ochantier_promoteur.wav` |
| Son Commercial | `ochantier_commercial` | `ochantier_commercial.wav` |
| Son Pro | `default` (son système) | `default` |
| Badge icône | — | `aps.badge` = `unread_count` |

### Quand un push part

Un push part si l’utilisateur a activé le canal push et l’alerte de l’événement dans ses préférences, et s’il a au moins un
token actif (`POST /devices`). Colonne **Alerte** des tableaux ci-dessous : préférence qui coupe l’événement (`—` = seul le
canal push compte). Un token déclaré invalide par FCM est révoqué par l’API : l’app réenregistre son token à chaque démarrage.

Colonne **SMS** : l’événement part aussi par SMS (`O’CHANTIER : <titre>. <texte>`), sans rien à gérer côté app.

---

## 2. Navigation : `target`

| `type` | Clés en plus | `id` désigne |
|---|---|---|
| `profile` | — | `null`, ou l’id de l’entrepreneur (Pro) |
| `home` | — | `null` |
| `site` | — | Chantier |
| `attendance` / `site_attendance` | `date` (AAAA-MM-JJ) | Chantier (pointage du jour `date`) |
| `site_payments` | — | Chantier |
| `report` | — | Chantier |
| `quote_request` | — | Chantier de la demande de devis |
| `quote_proposal` | — | Proposition de devis de l’entrepreneur |
| `quote_opportunity` | — | Ligne (corps de métier) de la demande de devis |
| `offer_opportunity` | — | Offre contractuelle |
| `offer_response` | — | Réponse de l’entrepreneur à l’offre |
| `reservation` | `proposal_id` | Offre (réservation d’ouvriers) |
| `replacement` | — | Remplacement |
| `staffing_request` | `site_id` | Recherche d’effectifs |
| `team` | — | Membre de l’équipe du compte |
| `team_member` | `site_id` | Affectation d’un ouvrier |
| `account_team` | — | Collaborateur du compte Pro |
| `payments` | `filter` (ex. `en_retard`), facultatif | `null` |
| `transaction` | — | Transaction de paiement |
| `subscription` / `subscription_invoice` | — | Abonnement / facture d’abonnement |
| `payouts` | — | Versement |
| `claim` / `dispute` / `rating` | — | Réclamation / litige / avis |
| `referrals` | — | `null` |
| `worker` | `prospect_id` | Dossier ouvrier |
| `prospect` | — | Prospect |
| `earnings` | `month` (AAAA-MM), facultatif | `null` |
| `ranking` | — | `null` |

Type inconnu ou `target` absent : ouvrir le centre de notifications.

---

## 3. App Promoteur

Destinataires : le propriétaire du compte ; avec un abonnement en cours, aussi les collaborateurs qui ont le droit concerné
(le responsable de chantier seulement pour ses chantiers). `<chantier>` = nom du chantier.

| `event` | Titre | `target.type` | Alerte | SMS |
|---|---|---|---|---|
| `proposal.received` | Ouvriers trouvés · `<chantier>` | `reservation` | offres | oui |
| `replacement.proposed` | Remplaçants proposés · `<chantier>` | `replacement` | offres | — |
| `offer.reminder` | Rappel · `<chantier>` | `site` | offres | — |
| `offer.response_received` | Nouvelle offre d’entrepreneur · `<chantier>` | `site` | offres | — |
| `quote.offers_received` | Offres de devis reçues | `quote_request` | offres | — |
| `quote.offer_withdrawn` | Offre de devis retirée · `<chantier>` | `quote_request` | offres | — |
| `quote.reschedule_requested` | Report de visite proposé | `quote_request` | offres | oui |
| `quote.visit_done` | Visite réalisée à confirmer | `quote_request` | offres | — |
| `quote.visit_decided` | Visite confirmée par O’CHANTIER · Visite à refaire | `quote_request` | offres | — |
| `quote.sent` | Devis reçu | `quote_request` | offres | — |
| `quote.all_received` | Tous vos devis sont arrivés · `<chantier>` | `site` | offres | — |
| `quote.reminder` | Rappel · `<chantier>` | `quote_request` | offres | — |
| `quote.cancelled` | Demande de devis annulée · `<chantier>` | `quote_request` | offres | — |
| `payment.succeeded` | Paiement confirmé · `<montant>` | `transaction` | paiements | — |
| `payment.due` | Paiement à régler demain · `<chantier>` | `payments` | paiements | — |
| `payment.late` | Paiement en retard · `<chantier>` | `payments` (`filter: en_retard`) | paiements | oui |
| `payment.regularisation` | Régularisation de fin de mission · `<montant>` | `payments` | paiements | — |
| `payment.refunded` | Remboursement envoyé · `<montant>` | `site` | — | — |
| `subscription.invoice` | Renouvellement de votre abonnement | `subscription_invoice` | paiements | — |
| `subscription.reminder` | Abonnement à régler | `subscription_invoice` | paiements | — |
| `subscription.updated` | Variable (décision du Back Office) | `subscription` | — | — |
| `site.confirmed` | Équipe confirmée · `<chantier>` | `site` | — | — |
| `site.started` | Chantier démarré · `<chantier>` | `site` | pointages | — |
| `site.ended` | Chantier terminé · `<chantier>` | `site` | — | — |
| `site.suspended` | Chantier suspendu · `<chantier>` | `site` | — | — |
| `site.resumed` | Chantier repris · `<chantier>` | `site` | — | — |
| `site.cancelled` | Chantier annulé · `<chantier>` | `site` | — | — |
| `site.incident` | Incident sur `<chantier>` | `site` | — | — |
| `site.incident_resolved` | Incident résolu · `<chantier>` | `site` | — | — |
| `offer.suspended` | Réservation suspendue · `<offre>` | `site` | — | — |
| `offer.resumed` | Réservation reprise · `<offre>` | `site` | — | — |
| `offer.cancelled` | Réservation annulée · `<offre>` · Offre contractuelle annulée · `<chantier>` | `site` | — | — |
| `report.available` | Rapport de fin de chantier disponible | `report` | — | — |
| `attendance.pending` | Journée à valider · `<chantier>` | `attendance` | pointages | — |
| `attendance.validated` | Pointage du `<JJ/MM/AAAA>` validé | `site_attendance` | pointages | — |
| `dispute.updated` | Variable (avancement du litige) | `dispute` | — | — |
| `claim.updated` | Variable (avancement de la réclamation) | `claim` | — | — |
| `rating.moderated` | Variable (décision de modération) | `rating` | — | — |
| `referral.registered` | Votre invitation a porté ses fruits | `referrals` | — | — |
| `team.joined` | `<Prénom Nom>` a rejoint votre équipe | `team` | — | — |
| `account.approved` | Votre compte est vérifié | `profile` | — | — |
| `account.corrections` | Des corrections sont demandées | `profile` | — | oui |
| `account.rejected` | Vérification refusée | `profile` | — | oui |
| `account.suspended` | Votre compte est suspendu | `profile` | — | oui |
| `account.reactivated` | Votre compte est réactivé | `profile` | — | oui |
| `admin.message` | Variable (message de l’équipe O’CHANTIER) | `profile` | — | — |

---

## 4. App Pro (entrepreneur, technicien)

Destinataires : le titulaire du compte, et selon la catégorie ses collaborateurs actifs (chef de chantier pour les chantiers et
l’équipe, comptable pour les paiements et l’abonnement). La colonne **Bouton** est le `cta` renvoyé aussi dans le centre de
notifications.

| `event` | Titre | `target.type` | Bouton | Alerte | SMS |
|---|---|---|---|---|---|
| `profile.submitted` | Dossier soumis · Modification soumise | `profile` | Voir mon profil | — | — |
| `account.approved` | Votre profil est vérifié | `profile` | Voir les opportunités | — | oui |
| `account.corrections` | Des corrections sont demandées | `profile` | Corriger mon dossier | — | oui |
| `account.rejected` | Dossier rejeté | `profile` | Corriger mon dossier | — | oui |
| `account.suspended` | Compte suspendu | `profile` | Contacter l’assistance | — | oui |
| `account.reactivated` | Compte réactivé | `profile` | — | — | oui |
| `opportunity.quote` | Nouvelle demande de devis · `<métier>` | `quote_opportunity` | Voir la demande | opportunites | — |
| `opportunity.offer` | Nouvelle offre contractuelle · Rappel · offre contractuelle | `offer_opportunity` | Voir l’offre | opportunites | — |
| `proposal.ordered` | Proposition acceptée · mission confirmée | `quote_proposal` | Voir la mission | — | oui |
| `proposal.not_retained` | Proposition non retenue · Demande de devis annulée | `quote_proposal` | Voir la proposition | — | — |
| `visit.reschedule_accepted` | Report validé | `quote_proposal` | Voir la mission | — | oui |
| `visit.reschedule_refused` | Report refusé | `quote_proposal` | Voir la mission | — | oui |
| `visit.confirmed` | Visite confirmée | `quote_proposal` | Voir la mission | — | — |
| `visit.contested` | Visite contestée par le promoteur | `quote_proposal` | Voir la mission | — | oui |
| `visit.contest_decided` | Visite confirmée par O’CHANTIER · Visite à refaire | `quote_proposal` | Voir la mission | — | oui |
| `quote.received` | Accusé de réception | `quote_proposal` | Voir le devis | — | — |
| `quote.reminder` | Rappel · `<chantier>` | `quote_proposal` | Voir la mission | — | — |
| `offer.chosen` | Votre offre a été retenue | `offer_response` | Voir mon offre | — | oui |
| `offer.attributed` | Chantier attribué | `site` | Ouvrir le chantier | — | oui |
| `offer.not_retained` | Offre non retenue · Offre contractuelle annulée | `offer_response` | Voir mon offre | — | — |
| `staffing.offer` | Offre d’ouvriers reçue | `staffing_request` | Voir l’offre | — | oui |
| `staffing.paid` | Paiement confirmé | `staffing_request` | Voir l’équipe | paiements | — |
| `team.accepted` | Affectation acceptée | `team_member` | Voir l’équipe | — | — |
| `team.refused` | Affectation refusée | `team_member` | Voir l’équipe | — | oui |
| `attendance.pending` | Journée à valider · `<chantier>` | `site_attendance` | Pointer l’équipe | pointages | — |
| `site.ended` | Chantier terminé · `<chantier>` | `site` | Noter l’équipe | — | — |
| `payment.received` | Paiement reçu | `site_payments` | Voir les paiements | paiements | oui |
| `payout.paid` | Versement envoyé | `payouts` | Voir les paiements | paiements | oui |
| `subscription.paid` | Abonnement `<formule>` activé | `subscription` | Voir l’abonnement | abonnement | — |
| `subscription.renewal` | Renouvelez votre abonnement | `subscription` | Renouveler | abonnement | oui |
| `subscription.expired` | Abonnement expiré | `subscription` | Renouveler | abonnement | oui |
| `team.joined` | Nouveau collaborateur | `account_team` | Voir mon équipe | — | — |

---

## 5. App Commercial

Destinataire : le commercial. Pour un dossier ouvrier, c’est le commercial qui suit l’ouvrier, et non l’ouvrier lui-même.

| `event` | Titre | `target.type` | Bouton | Alerte | SMS |
|---|---|---|---|---|---|
| `worker.validated` | Dossier validé · Commission confirmée (recruteur, si l’ouvrier a été transféré) | `worker` · `earnings` | Voir le dossier · Voir mes gains | dossiers | — |
| `worker.correction` | Correction demandée | `worker` | Corriger le dossier | corrections | oui |
| `worker.document_rejected` | Document rejeté | `worker` | Voir le dossier | corrections | — |
| `worker.refused` | Dossier refusé | `worker` | Voir le dossier | dossiers | — |
| `worker.updated` | Dossier mis à jour | `worker` | Voir le dossier | dossiers | — |
| `prospect.follow_up` | Relance conseillée | `prospect` | Voir le prospect | relances | — |
| `payout.paid` | Paiement reçu | `earnings` (`month`) | Voir mes gains | paiements | oui |
| `adjustment.approved` | Vos gains ont été ajustés | `earnings` (`month`) | Voir mes gains | paiements | — |
| `objective.reminder` | Objectif du mois | `home` | Voir l’accueil | — | — |
| `objective.set` | Objectif mis à jour | `profile` | — | — | — |
| `ranking.updated` | Classement mis à jour | `ranking` | — | — | — |
| `ranking.published` | Classement publié | `ranking` | Voir le classement | — | — |
| `zone.accepted` | Changement de zone accepté | `profile` | — | — | — |
| `zone.refused` | Changement de zone refusé | `profile` | — | — | — |
| `dispute.updated` | Variable (avancement du litige) | `profile` | — | — | — |
| `claim.updated` | Variable (avancement de la réclamation) | `profile` | — | — | — |
| `account.suspended` | Votre compte est suspendu | `profile` | — | — | oui |
| `account.reactivated` | Votre compte est réactivé | `profile` | — | — | oui |
| `account.terminated` | Votre contrat est terminé | `profile` | — | — | oui |

---

Source : `EVENTS` de `app/Support/Promoter/PromoterNotifier.php`, `app/Support/Contractor/ContractorNotifier.php`,
`app/Support/Commercial/CommercialNotifier.php` ; envoi dans `app/Support/Notifications/NotificationInbox.php` et
`app/Support/Push/FcmPushGateway.php`. Un titre « Variable » est rédigé au moment de l’envoi (décision du Back Office).
