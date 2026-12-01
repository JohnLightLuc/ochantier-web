# Apps mobiles — Retrait d’une proposition de devis

Date : 1er décembre 2026 · Apps concernées : **Pro** (entrepreneur) et **Promoteur**

Quand un entrepreneur retire sa proposition sur une demande de devis :

1. **App Pro** : il est averti **avant** que le retrait est définitif, puis un message clair lui explique ensuite qu’il ne
   peut plus répondre à cette demande.
2. **App Promoteur** : le promoteur reçoit une nouvelle notification `quote.offer_withdrawn`.

Aucune route n’est ajoutée ni supprimée. Les changements sont **rétrocompatibles** : un nouveau champ côté Pro, de
nouveaux textes, un nouvel événement de notification côté Promoteur.

Les routes sont relatives à `base_url` = `https://<hôte>/api/v1`.

---

## 1. Règle métier

- Un entrepreneur peut retirer sa proposition **tant qu’elle est en attente** (statut `proposee`) et que la demande de
  devis est encore en recherche. Une fois choisie par le promoteur, elle ne peut plus être retirée.
- **Le retrait est définitif** : l’entrepreneur ne peut plus répondre à cette demande de devis (ce corps de métier),
  même si elle est encore ouverte et le délai non expiré.
- La proposition retirée reste consultable dans « Mes offres », onglet **Retirées**.
- Le promoteur ne voit plus cette offre dans sa liste et il est prévenu par notification.

---

## 2. App Pro (entrepreneur)

### 2.1 Fiche de la proposition — nouveau champ `withdraw_warning`

`GET /contractor/quote-proposals/{id}` (et la réponse de toutes les actions sur la proposition)

```json
{
  "data": {
    "id": "9d1c…",
    "status": { "value": "proposee", "label": "Proposée" },
    "notice": "Le promoteur compare les meilleures propositions de chaque métier. La mission démarre après le paiement de sa commande.",
    "withdraw_warning": "Retirer cette proposition est définitif : vous ne pourrez plus répondre à cette demande de devis.",
    "actions": {
      "withdraw": true,
      "…": "…"
    }
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `withdraw_warning` | `string \| null` | **Nouveau.** Texte à afficher dans la **confirmation du retrait** (bottom sheet / dialogue). Rempli seulement quand `actions.withdraw` vaut `true`, sinon `null`. |

**À faire côté app :**

- Bouton « Retirer ma proposition » visible seulement si `actions.withdraw === true` (inchangé).
- Au clic, ouvrir une **confirmation** qui affiche `withdraw_warning` (ne pas recopier le texte en dur : l’afficher tel
  que reçu), avec « Annuler » et « Retirer ».
- À la confirmation : `POST /contractor/quote-proposals/{id}/withdraw` (inchangé).

### 2.2 Après le retrait — nouveau texte de `notice`

Réponse de `POST /contractor/quote-proposals/{id}/withdraw` (`200`, message « Proposition retirée. ») et de la fiche :

```json
{
  "data": {
    "status": { "value": "retiree", "label": "Retirée" },
    "notice": "Vous avez retiré cette proposition : vous ne pouvez plus répondre à cette demande. Elle reste consultable.",
    "withdraw_warning": null,
    "actions": { "withdraw": false, "…": "…" }
  }
}
```

Afficher `notice` en bandeau d’information, comme pour les autres statuts.

### 2.3 Écran de l’opportunité — nouvelle raison dans `response`

`GET /contractor/opportunities/quotes/{id}` pour une demande où l’entrepreneur a retiré sa proposition :

```json
{
  "data": {
    "my_response": {
      "id": "9d1c…",
      "amount": 27500,
      "status": { "value": "retiree", "label": "Retirée" }
    },
    "response": {
      "can_respond": false,
      "action": "Voir ma proposition",
      "reason": "Vous avez retiré votre proposition : vous ne pouvez plus répondre à cette demande.",
      "eligible": true,
      "answered": true
    }
  }
}
```

| Cas | `response.reason` |
|---|---|
| Proposition retirée | « Vous avez retiré votre proposition : vous ne pouvez plus répondre à cette demande. » **(nouveau)** |
| Proposition en attente, choisie ou non retenue | « Vous avez déjà répondu : consultez votre proposition. » (inchangé) |

**À faire côté app :** afficher `response.reason` sous le bouton quand `can_respond === false`. Le bouton
`response.action` (« Voir ma proposition ») ouvre la fiche `my_response.id`.

### 2.4 Nouvelle tentative de proposition — erreur `422`

`POST /contractor/opportunities/quotes/{id}/proposal` après un retrait :

```json
{
  "message": "Vous avez retiré votre proposition : vous ne pouvez plus répondre à cette demande.",
  "errors": {
    "proposal": ["Vous avez retiré votre proposition : vous ne pouvez plus répondre à cette demande."]
  }
}
```

Normalement inatteignable si l’app respecte `response.can_respond`. Afficher `errors.proposal[0]` sinon.

---

## 3. App Promoteur — notification `quote.offer_withdrawn`

Envoyée quand un entrepreneur retire son offre sur une demande de devis du promoteur, dans le centre de notifications
et en push.

| Propriété | Valeur |
|---|---|
| `event` | `quote.offer_withdrawn` |
| Titre | `Offre de devis retirée · <chantier>` |
| Onglet du centre | **Offres** (`offres`) |
| Préférence d’alerte | `offres` |
| Destinataires | propriétaire du compte et collaborateurs qui gèrent les chantiers (droit `sites.manage`) ; le responsable de chantier seulement pour ses chantiers |
| Priorité | normale |
| SMS | non |
| `target` | `{ "type": "quote_request", "id": "<id du chantier>" }` |

Texte (`body`), selon les offres restantes pour ce corps de métier :

- `<entreprise> a retiré son offre « <métier> ». 2 offres restent à choisir pour ce métier.`
- `<entreprise> a retiré son offre « <métier> ». 1 offre reste à choisir pour ce métier.`
- `<entreprise> a retiré son offre « <métier> ». Pour l’instant, ce corps de métier n’a plus d’offre.`

Exemple d’élément dans `GET /promoter/notifications` :

```json
{
  "id": "9e2a…",
  "event": "quote.offer_withdrawn",
  "tab": "offres",
  "title": "Offre de devis retirée · Villa Riviera",
  "body": "BTP Koffi a retiré son offre « Électricien ». Pour l’instant, ce corps de métier n’a plus d’offre.",
  "time": "Il y a 5 min",
  "created_at": "2026-12-01T14:32:10+00:00",
  "unread": true,
  "target": { "type": "quote_request", "id": "9c8e…" }
}
```

Push : `data.event = "quote.offer_withdrawn"`, `data.target` est une **chaîne JSON** à décoder (comme les autres
notifications).

**À faire côté app :**

- Router `target.type = "quote_request"` vers la **demande de devis du chantier** (`GET /promoter/sites/{id}/quote-request`),
  comme pour `quote.offers_received` et `quote.sent`. Si ce routage existe déjà, rien à ajouter.
- Recharger la demande de devis à l’ouverture : l’offre retirée n’apparaît plus dans `trades[].offers`.

---

## 4. Récapitulatif pour les équipes mobiles

| App | Changement | Action |
|---|---|---|
| Pro | Nouveau champ `withdraw_warning` sur la fiche de proposition | L’afficher dans la confirmation du retrait |
| Pro | Nouveau texte de `notice` pour une proposition retirée | Aucune (affiché tel que reçu) |
| Pro | Nouvelle raison `response.reason` sur l’opportunité après retrait | Aucune si `reason` est déjà affichée |
| Promoteur | Nouvel événement `quote.offer_withdrawn` | Vérifier le routage `quote_request` ; libellé d’événement éventuel |

Références : `docs/MOBILE_PUSH_NOTIFICATIONS.md` (liste des événements) et `docs/README_MOBILE_NOTIFICATIONS.md`
(routage des `target`).
