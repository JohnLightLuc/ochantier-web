# App Pro — Pagination des opportunités

Date : 1er décembre 2026 · App concernée : **Pro** (entrepreneur)

La liste des opportunités `GET /contractor/opportunities` peut maintenant se paginer, pour les **demandes de devis**
(`kind=quotes`) comme pour les **offres contractuelles** (`kind=offers`).

La pagination est **facultative** et **rétrocompatible** : sans paramètre de pagination, l’API renvoie toute la liste
comme avant. Les versions actuelles de l’app continuent de fonctionner sans changement.

Les routes sont relatives à `base_url` = `https://<hôte>/api/v1`. Collection Postman :
`docs/postman/entrepreneur/ochantier-entrepreneur.postman_collection.json`, dossier « Opportunités », requête
« Demandes de devis ».

---

## 1. Paramètres

```http
GET /api/v1/contractor/opportunities?kind=quotes&page=1&per_page=20 HTTP/1.1
Accept: application/json
Authorization: Bearer {access_token}
```

| Paramètre | Type | Description |
|---|---|---|
| `kind` | `quotes` \| `offers` | Onglet. `quotes` par défaut. (inchangé) |
| `search` | texte, 100 car. max | Titre ou référence du chantier, commune ou quartier. (inchangé) |
| `page` | entier ≥ 1 | **Nouveau.** Page demandée. `1` par défaut. |
| `per_page` | entier de 1 à 100 | **Nouveau.** Nombre d’opportunités par page. `20` par défaut. |
| `limit` | entier de 1 à 100 | **Nouveau.** Alias de `per_page` (même convention que les autres listes mobiles). `per_page` l’emporte si les deux sont envoyés. |

**Règle :**

- Si **au moins un** des paramètres `page`, `per_page` ou `limit` est envoyé, la liste est paginée (20 par page par
  défaut).
- Si **aucun** n’est envoyé, toute la liste est renvoyée sur une seule page (comportement d’avant).

---

## 2. Réponse

### `200 OK`

```json
{
  "message": null,
  "data": [
    {
      "id": "9d1c…",
      "kind": { "value": "quote_request", "label": "Demande de devis" },
      "reference": "DV-2026-00042",
      "trade": { "id": "…", "code": "electricien", "label": "Électricien" },
      "site": { "title": "Villa Riviera", "place": "Cocody, Abidjan", "…": "…" },
      "deadline": { "at": "2026-12-03T10:00:00+00:00", "expired": false, "soon": false, "remaining_seconds": 158400 },
      "my_response": null,
      "…": "…"
    }
  ],
  "meta": {
    "kind": "quotes",
    "current_page": 1,
    "last_page": 3,
    "per_page": 20,
    "total": 47,
    "counts": { "quotes": 47, "offers": 5 },
    "excluded": { "quotes": 12, "offers": 2 },
    "profile": { "trades": ["…"], "cities": ["…"] },
    "can_respond": true,
    "notice": null
  }
}
```

Le contenu de chaque élément de `data` ne change pas.

### Nouveaux champs de `meta`

| Champ | Type | Description |
|---|---|---|
| `current_page` | entier | Page renvoyée. |
| `last_page` | entier | Dernière page (au moins `1`, même si la liste est vide). |
| `per_page` | entier | Taille de page appliquée. Sans pagination : égale au nombre d’éléments (au moins `1`). |
| `total` | entier | Nombre total d’opportunités de l’onglet demandé, toutes pages confondues. Égal à `meta.counts[kind]`. |

Ces quatre champs sont **toujours présents**, même sans pagination (`current_page = 1`, `last_page = 1`).

Les autres champs de `meta` (`counts`, `excluded`, `profile`, `can_respond`, `notice`) sont inchangés et portent
toujours sur **toute** la liste, pas seulement sur la page.

### Tri

Date limite de réponse **la plus proche d’abord**. L’ordre est **stable** d’une page à l’autre : à données égales,
une opportunité n’apparaît pas sur deux pages.

> Les opportunités évoluent en temps réel (une demande peut être commandée, annulée ou expirer entre deux appels).
> Une opportunité peut donc exceptionnellement « glisser » d’une page à l’autre pendant le défilement : dédoublonner
> sur `id` côté app.

### Cas particuliers

| Cas | Réponse |
|---|---|
| Page au-delà de la dernière (`page=5` pour 3 pages) | `200`, `data: []`, `meta.total` inchangé |
| Aucune opportunité | `200`, `data: []`, `current_page = 1`, `last_page = 1`, `total = 0` |
| `per_page` ou `limit` > 100, ou < 1 | `422`, `errors.per_page` / `errors.limit` |
| `page` < 1 ou non entier | `422`, `errors.page` |

Exemple d’erreur `422` :

```json
{
  "message": "La valeur ne doit pas dépasser 100.",
  "errors": {
    "per_page": ["La valeur ne doit pas dépasser 100."]
  }
}
```

---

## 3. Intégration recommandée (défilement infini)

1. Premier chargement de l’onglet : `GET …/opportunities?kind=quotes&page=1&per_page=20`.
2. Afficher `data` et garder `meta.current_page` et `meta.last_page`.
3. En arrivant en bas de la liste, si `current_page < last_page`, charger `page = current_page + 1` et **ajouter**
   les éléments à la liste (en ignorant les `id` déjà affichés).
4. Arrêter quand `current_page >= last_page`.
5. Au **pull-to-refresh**, au **changement d’onglet** (`kind`) ou à une **nouvelle recherche** (`search`) : repartir
   de `page=1` et vider la liste.
6. Les badges des onglets utilisent `meta.counts` (totaux complets), pas la longueur de `data`.

Pseudo-code :

```kotlin
suspend fun loadNext() {
    if (loading || (lastPage != null && currentPage >= lastPage)) return
    loading = true
    val res = api.opportunities(kind = kind, search = search, page = currentPage + 1, perPage = 20)
    val known = items.map { it.id }.toSet()
    items += res.data.filter { it.id !in known }
    currentPage = res.meta.currentPage
    lastPage = res.meta.lastPage
    loading = false
}
```

---

## 4. Récapitulatif

| Élément | Avant | Maintenant |
|---|---|---|
| Paramètres | `kind`, `search` | `+ page`, `per_page`, `limit` (facultatifs) |
| Sans paramètre de pagination | Toute la liste | Toute la liste (inchangé) |
| `meta` | `kind`, `counts`, `excluded`, `profile`, `can_respond`, `notice` | `+ current_page`, `last_page`, `per_page`, `total` |
| Tri | Date limite la plus proche | Identique, stable entre les pages |
| Taille max d’une page | — | 100 |
