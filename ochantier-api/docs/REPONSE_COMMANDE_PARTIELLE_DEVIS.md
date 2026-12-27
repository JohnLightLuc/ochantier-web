# Commande de devis : réponse du backend

> **Dépassé en partie depuis le 26 décembre 2026.** La commande partielle est possible en refusant explicitement les
> autres métiers avec `refused_trade_ids`. `ready_to_order` veut maintenant dire « au moins un métier a une offre » et
> `order_blocked_reason` n’est renseigné que si aucun n’en a. Sans `refused_trade_ids`, les règles et erreurs de
> paiement ci-dessous restent valables. Voir « Commander une partie des devis » dans la collection Postman Promoteur.

Date : 1er décembre 2026 · Apps concernées : **Promoteur** (et **Pro** pour le point 5)

Réponse à la question « Commande de devis : commande partielle ». Les routes sont relatives à
`base_url` = `https://<hôte>/api/v1`.

**En bref :**

- La commande partielle est **refusée** : il faut **exactement une offre par corps de métier** de la demande.
- La règle n’a plus à être devinée : `GET /promoter/sites/{id}/quote-request` expose `ready_to_order`,
  **`order_blocked_reason`** (nouveau) et **`trades[].orderable`** (nouveau).
- Côté mobile : **garder la règle actuelle**, piloter le bouton avec `ready_to_order` et afficher
  `order_blocked_reason`.

---

## 1. Une commande partielle est-elle acceptée ? **Non.**

Le serveur vérifie que `quote_bid_ids` contient **exactement une offre pour chaque corps de métier** de la demande. Si
un métier manque (9 sur 10) :

```http
HTTP/1.1 422 Unprocessable Entity
```

```json
{
  "message": "Choisissez une offre pour « Soudeur ».",
  "errors": {
    "quote_bid_ids": ["Choisissez une offre pour « Soudeur »."]
  }
}
```

- Format d’erreur : celui de toute l’API, `message` + `errors.<champ>` (tableau de messages déjà en français,
  affichables tels quels). **Il n’y a pas de `code` ni de `field_issues`.**
- Le message nomme le **premier** métier sans offre choisie.
- Le contrôle a lieu **avant tout débit** : aucun paiement n’est lancé. Il est aussi fait par
  `POST /promoter/payments/quote` (aperçu du montant), avec la même erreur.
- Un second `POST /promoter/payments` pour « compléter » plus tard n’est pas possible : la commande passe **toute** la
  demande au statut `commande` d’un coup, et plus aucun métier n’accepte d’offre.

### Et si un métier ne reçoit jamais d’offre ?

Après la date limite (`response_deadline`), les professionnels ne voient plus la demande. Le promoteur peut alors :

- **annuler la demande** (`DELETE /promoter/sites/{id}/quote-request`, quand `can_cancel` vaut `true`) : le chantier
  revient au brouillon ;
- ou attendre une **prolongation** ou une **relance** du Back Office O’CHANTIER.

---

## 2. Plusieurs offres pour un même métier : **refusé**

Même contrôle (« exactement une ») et même erreur :

```json
{
  "message": "Choisissez une offre pour « Électricien ».",
  "errors": { "quote_bid_ids": ["Choisissez une offre pour « Électricien »."] }
}
```

Le même `id` envoyé deux fois est refusé plus tôt, sur l’élément du tableau :

```json
{
  "message": "Cette valeur est en double.",
  "errors": { "quote_bid_ids.1": ["Cette valeur est en double."] }
}
```

---

## 3. Offre non commandable

Tous les cas renvoient `422` sur `errors.quote_bid_ids` :

| Cas | Message |
|---|---|
| Offre **retirée** par le professionnel (notification `quote.offer_withdrawn`), ou qui n’est plus parmi les meilleures offres affichées | « Cette offre n’est plus proposée pour « &lt;métier&gt; ». » |
| `id` inconnu, offres de plusieurs demandes, chantier auquel l’utilisateur n’a pas accès | « Offres de devis introuvables. » |
| Demande déjà commandée ou annulée | « Ces devis sont déjà commandés. » |
| Un paiement est déjà en cours sur cette demande | **409** `{ message, code: "payment_in_progress", data?: { transaction_id } }` : « Un paiement est déjà en cours pour cet élément. Patientez quelques instants avant de réessayer. » (`transaction_id` : paiement ouvert de ce compte, absent s’il n’est pas encore enregistré) |

Une offre **n’expire pas** : la date limite arrête seulement l’arrivée de **nouvelles** offres. Le promoteur peut
commander après la date limite.

**À faire côté mobile :** à la réception de `quote.offer_withdrawn` (ou de l’erreur « n’est plus proposée »), recharger
`GET /promoter/sites/{id}/quote-request` et **retirer l’offre de la sélection locale**.

---

## 4. La règle est exposée par le serveur

`GET /promoter/sites/{id}/quote-request`

```json
{
  "data": {
    "status": { "value": "recherche", "label": "Recherche de technicien" },
    "trades": [
      {
        "id": "…",
        "trade": { "id": "…", "code": "macon", "label": "Maçon" },
        "offers": [ { "id": "…", "amount": 22000, "is_best": true, "…": "…" } ],
        "orderable": true
      },
      {
        "id": "…",
        "trade": { "id": "…", "code": "soudeur", "label": "Soudeur" },
        "offers": [],
        "orderable": false
      }
    ],
    "ready_to_order": false,
    "order_blocked_reason": "En attente d’une offre pour « Soudeur ».",
    "can_cancel": true,
    "response_deadline": "2026-12-03T10:00:00+00:00",
    "…": "…"
  }
}
```

| Champ | Type | Description |
|---|---|---|
| `ready_to_order` | booléen | (existant) La demande est en recherche **et** chaque métier a au moins une offre. **Condition du bouton « Payer · commander ».** |
| `order_blocked_reason` | `string \| null` | **Nouveau.** Pourquoi la commande n’est pas encore possible : liste des métiers sans offre (« En attente d’une offre pour « Soudeur » et « Carreleur ». »). `null` quand `ready_to_order` vaut `true` ou quand la demande n’est plus en recherche. |
| `trades[].orderable` | booléen | **Nouveau.** Ce métier a au moins une offre à choisir. `false` : afficher « En attente d’offres pour ce métier… ». |

> `order_blocked_reason` ne tient pas compte de la **sélection locale** (le serveur ne la connaît pas). Quand chaque
> métier a des offres (`ready_to_order = true`) mais que le promoteur n’a pas encore choisi partout, le libellé
> « Choisissez une offre par métier » reste à gérer côté mobile.

---

## 5. Changement lié côté Pro : pas de retrait pendant le paiement de la commande

Avant ce changement, un professionnel pouvait retirer son offre **pendant** que le promoteur payait la commande par
Mobile Money. Le paiement était alors encaissé mais **non appliqué** (commande non passée), et devait être remboursé.

Désormais, tant qu’un paiement de commande est en cours sur la demande :

- `GET /contractor/quote-proposals/{id}` : `actions.withdraw = false` et `withdraw_warning = null` ;
- `POST /contractor/quote-proposals/{id}/withdraw` renvoie :

```json
{
  "message": "Le promoteur est en train de commander les devis : vous ne pouvez pas retirer votre proposition pour le moment.",
  "errors": {
    "proposal": ["Le promoteur est en train de commander les devis : vous ne pouvez pas retirer votre proposition pour le moment."]
  }
}
```

Si le paiement échoue ou expire, le retrait redevient possible. S’il réussit, la proposition est choisie (ou non
retenue) et ne peut plus être retirée.

---

## 6. Ce que nous recommandons côté mobile (Promoteur)

| Situation | Bouton | Libellé |
|---|---|---|
| `ready_to_order = false` | désactivé | `order_blocked_reason` (ex. « En attente d’une offre pour « Soudeur ». ») |
| `ready_to_order = true`, sélection incomplète | désactivé | « Choisissez une offre par métier » (local) |
| `ready_to_order = true`, une offre choisie par métier | actif | « Payer X FCFA · commander » |
| Erreur `422` au paiement | — | afficher `errors.quote_bid_ids[0]` (ou `errors.payment[0]`), recharger la demande |

Sur chaque métier : `orderable = false` → « En attente d’offres pour ce métier… ».

Si le métier reste sans offre après la date limite, proposer **« Annuler la demande »** (si `can_cancel`) ou contacter
O’CHANTIER.

Collections Postman mises à jour : `docs/postman/promoteur/ochantier-promoteur.postman_collection.json`
(« Offres de devis ») et `docs/postman/entrepreneur/ochantier-entrepreneur.postman_collection.json`
(« Retirer ma proposition »).
