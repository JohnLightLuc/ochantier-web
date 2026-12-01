# Apps mobiles — Tous les devis reçus · versions figées après publication

Date : 1er décembre 2026 · Apps concernées : **Promoteur** et **Pro** (entrepreneur)

Parcours concerné : chantier créé **sans devis** (demande de devis → visite → devis de l’entrepreneur → offre
financière du promoteur).

| App | Changement | À faire côté mobile |
|---|---|---|
| Promoteur | Nouvelle notification `quote.all_received` quand **tous** les devis sont arrivés | Router `target.type = "site"` vers le chantier (déjà géré pour les autres notifications `site`) |
| Pro | Plus de version corrigée du devis une fois l’offre du promoteur publiée | Rien si l’app suit déjà `actions` et `notice` ; afficher l’erreur `422` sinon |

Les changements sont **rétrocompatibles** : aucune route ni aucun champ ne change. Les routes sont relatives à
`base_url` = `https://<hôte>/api/v1`.

---

## 1. App Promoteur — notification `quote.all_received`

Envoyée **une seule fois par demande de devis**, quand le **dernier** corps de métier reçoit son devis. Le chantier
repasse alors au brouillon et l’action « Définir l’offre financière » apparaît.

| Propriété | Valeur |
|---|---|
| `event` | `quote.all_received` |
| Titre | `Tous vos devis sont arrivés · <chantier>` |
| `target` | `{ "type": "site", "id": "<id du chantier>" }` |
| Onglet du centre | **Offres** (`offres`) |
| Préférence d’alerte | `offres` |
| Priorité | haute |
| SMS | non |
| Destinataires | propriétaire et collaborateurs qui gèrent les chantiers (droit `sites.manage`) ; le responsable de chantier seulement pour ses chantiers |

Texte (`body`) :

- plusieurs métiers : `Les 2 devis sont disponibles dans les documents du chantier (total : 1 250 000 FCFA). Définissez votre offre financière pour publier le chantier.`
- un seul métier : `Le devis est disponible dans les documents du chantier (626 285 FCFA). Définissez votre offre financière pour publier le chantier.`

Exemple dans `GET /promoter/notifications` :

```json
{
  "id": "9e2a…",
  "event": "quote.all_received",
  "tab": "offres",
  "title": "Tous vos devis sont arrivés · Villa Riviera",
  "body": "Les 2 devis sont disponibles dans les documents du chantier (total : 1 250 000 FCFA). Définissez votre offre financière pour publier le chantier.",
  "time": "À l’instant",
  "created_at": "2026-12-01T14:32:10+00:00",
  "unread": true,
  "target": { "type": "site", "id": "9c8e…" }
}
```

Push : `data.event = "quote.all_received"`, `data.target` est une **chaîne JSON** à décoder (comme les autres
notifications).

**À noter :**

- La notification `quote.sent` (« Devis reçu ») est **toujours envoyée pour chaque devis**, y compris le dernier.
  Pour le dernier devis, le promoteur reçoit donc deux notifications au même moment : `quote.sent` puis
  `quote.all_received`.
- `quote.all_received` mène au **chantier** (`target.type = "site"`), pas à la demande de devis : la prochaine étape
  est l’offre financière (`GET /promoter/sites/{id}`, action `quote_request.action = definir_offre`).

**À faire côté app :** vérifier que `target.type = "site"` ouvre le détail du chantier. C’est déjà le cas pour
`site.confirmed`, `site.started`, etc. : rien à ajouter si ce routage existe.

---

## 2. App Pro — devis figé une fois l’offre publiée

L’entrepreneur peut créer et envoyer des **versions corrigées** de son devis tant que :

- la demande de devis est en cours (chantier au statut `devis`) ;
- ou les devis sont reçus et le promoteur prépare son offre (chantier revenu au `brouillon`).

**Dès que le promoteur publie son offre**, les devis sont figés : l’offre repose sur eux.

### 2.1 Fiche de la proposition

`GET /contractor/quote-proposals/{id}` (et la réponse de toutes les actions sur la proposition) :

```json
{
  "data": {
    "notice": "Le promoteur a publié son offre à partir de vos devis : vous ne pouvez plus envoyer de version corrigée.",
    "actions": {
      "create_quote": false,
      "edit_draft_id": null,
      "…": "…"
    }
  }
}
```

| Champ | Avant publication | Après publication |
|---|---|---|
| `actions.create_quote` | `true` si la visite est réalisée et qu’aucun brouillon n’est en cours | `false` |
| `actions.edit_draft_id` | id du brouillon en cours, ou `null` | `null` (même si un brouillon existait) |
| `notice` | message habituel | « Le promoteur a publié son offre à partir de vos devis : vous ne pouvez plus envoyer de version corrigée. » |

Les versions déjà envoyées restent consultables dans `versions[]`.

### 2.2 Erreur `422`

`POST /contractor/quote-proposals/{id}/quotes` (créer une version) et
`POST /contractor/quote-proposals/{id}/quotes/{version}/send` (envoyer) après publication :

```json
{
  "message": "Le promoteur a publié son offre à partir de vos devis : vous ne pouvez plus envoyer de version corrigée.",
  "errors": {
    "quote": ["Le promoteur a publié son offre à partir de vos devis : vous ne pouvez plus envoyer de version corrigée."]
  }
}
```

**À faire côté app :**

- Masquer « Nouvelle version » quand `actions.create_quote` vaut `false`, et « Reprendre le brouillon » quand
  `actions.edit_draft_id` vaut `null`.
- Afficher `notice` en bandeau, comme pour les autres statuts.
- En cas de `422` (fiche ouverte avant la publication), afficher `errors.quote[0]` et recharger la fiche.

---

## Références

- `docs/MOBILE_PUSH_NOTIFICATIONS.md` : liste des événements (ligne `quote.all_received`).
- `docs/README_MOBILE_NOTIFICATIONS.md` : routage des `target` (ligne `site`).
- Collection Postman entrepreneur : requêtes « Créer le devis » et « Envoyer le devis ».
