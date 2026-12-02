# E-mail de l’ouvrier · détails du chantier envoyés à l’ouvrier

Date : 2 décembre 2026 · Concernés : app **Commercial** et **Back Office**

Les ouvriers n’ont pas d’application. Quand leur mission est confirmée, ils reçoivent désormais les détails du
chantier **par SMS**, et **par e-mail** si leur dossier en contient un. Pour cela, le dossier de l’ouvrier accepte un
nouveau champ facultatif : `email`.

| Qui | Changement | À faire |
|---|---|---|
| App Commercial | Nouveau champ `email` (facultatif) sur le dossier du prospect et la fiche de l’ouvrier | Ajouter le champ « E-mail » au formulaire du dossier ; l’afficher sur les fiches |
| Back Office | Champ « E-mail » sur le formulaire et la fiche de l’ouvrier | Déjà en place (rien à développer) |
| Ouvriers | SMS (+ e-mail) à l’acompte payé et quand ils sont choisis comme remplaçants | Rien : envoi automatique |

Les changements sont **rétrocompatibles** : le champ est facultatif, aucune route ne change. Les routes sont relatives
à `base_url` = `https://<hôte>/api/v1`.

---

## 1. App Commercial — champ `email`

### 1.1 Saisie : `PATCH /commercial/prospects/{id}` (« Compléter le dossier »)

```json
{
  "birth_place": "Bouaké",
  "email": "jean.kouassi@example.com",
  "lock_version": 3
}
```

| Champ | Règle |
|---|---|
| `email` | Facultatif. Adresse e-mail valide, 190 caractères max. Espaces retirés et **enregistrée en minuscules** (`Jean.Kouassi@Example.com` → `jean.kouassi@example.com`). `null` ou `""` pour la retirer. |

- Comme les autres champs : mise à jour partielle, refusée (`422`) une fois le dossier transmis ou le prospect
  archivé. Après transmission, l’e-mail se modifie depuis le Back Office.
- L’e-mail **ne compte pas** dans l’avancement du dossier (`completion`) ni dans la liste des éléments manquants :
  un dossier sans e-mail peut être soumis.

Erreur de format :

```json
{
  "message": "Saisissez une adresse e-mail valide.",
  "errors": {
    "email": ["Saisissez une adresse e-mail valide."]
  }
}
```

Afficher `errors.email[0]` sous le champ.

### 1.2 Lecture

| Route | Champ |
|---|---|
| `GET /commercial/prospects/{id}` (et réponses des actions sur le prospect) | `data.identity.email` : `string \| null` |
| `GET /commercial/workers/{id}` (« Détail d’un ouvrier ») | `data.email` : `string \| null`, après `phone` |

```json
{
  "data": {
    "identity": {
      "gender": { "value": "M", "label": "Homme" },
      "birth_date": "1991-04-12",
      "birth_place": "Bouaké",
      "email": "jean.kouassi@example.com"
    }
  }
}
```

### 1.3 Recommandation UI

- Section « Identité et contact » du dossier : champ **« E-mail (facultatif) »**, clavier e-mail, sans majuscule
  automatique.
- Texte d’aide : « Facultatif · l’ouvrier y reçoit les détails de ses missions, en plus du SMS. »
- Fiche de l’ouvrier : afficher l’e-mail s’il existe, sinon rien (pas de « — » obligatoire).

---

## 2. Back Office

- **Ouvriers → Créer / Modifier** : champ **« E-mail »** sous le téléphone secondaire (« Facultatif · reçoit les
  détails de ses missions »). Même règle que l’app : format vérifié, enregistré en minuscules, vide pour le retirer.
- **Fiche de l’ouvrier** : ligne « E-mail » dans le contact.
- Une modification de l’e-mail est inscrite au **journal d’audit** et le commercial référent est prévenu (« e-mail »
  dans la liste des champs modifiés), comme pour les autres champs du dossier.

---

## 3. Ce que reçoit l’ouvrier

### 3.1 Quand

| Événement | Destinataires | Titre |
|---|---|---|
| Le promoteur **paie l’acompte** d’une proposition d’ouvriers | Chaque ouvrier confirmé sur le chantier | « mission confirmée » |
| Le promoteur **choisit un remplaçant** | Le remplaçant seulement (l’ouvrier remplacé ne reçoit rien) | « remplacement confirmé » |

Pas d’envoi pour l’équipe d’un **entrepreneur** (offre contractuelle, recherche d’effectifs, remplacement dans sa
propre équipe) : l’entrepreneur prévient lui-même ses ouvriers.

### 3.2 Contenu

SMS (exemple réel) :

```
O’CHANTIER : mission confirmée. Chantier : Résidence Les Palmiers (Maçon). Dates : du 07/12/2026 au 16/12/2026. Horaires : 07:30 - 17:00. Lieu : Angré, Abidjan, Cocody. Itinéraire : https://www.google.com/maps/search/?api=1&query=5.37214,-3.95823. Accès : Portail bleu, demander le gardien. Contact chantier : Awa Diallo +2250102030405. Support O’CHANTIER : +225 27 22 00 00 00.
```

| Ligne | Source | Absente si |
|---|---|---|
| Chantier | Nom du chantier et métier de l’ouvrier | — |
| Dates | Période de l’ouvrier (pour un remplaçant : à partir de sa date de relève) | — |
| Horaires | Heures de début et de fin du chantier | non renseignées |
| Lieu | Adresse, quartier, commune | non renseignés |
| Itinéraire | Lien Google Maps vers la position GPS du chantier | pas de position GPS |
| Accès | Consignes d’accès du chantier | non renseignées |
| Contact chantier | **Responsable de chantier** s’il y en a un, sinon le **propriétaire du compte promoteur** (nom et numéro) | — |
| Support O’CHANTIER | Réglage **Paramètres → Support → Téléphone** | non renseigné |

E-mail (si le dossier en a un) :

- Objet : `Mission confirmée · <chantier>` ou `Remplacement confirmé · <chantier>`.
- Corps : « Bonjour <prénom>, », une phrase d’introduction (acompte payé, ou « Le promoteur vous a choisi pour
  remplacer un ouvrier sur son chantier. Vous le rejoignez à partir du JJ/MM/AAAA. »), les mêmes lignes que le SMS,
  puis une consigne (« Présentez-vous à l’heure le premier jour… »).

### 3.3 Fiabilité

- Envoi automatique, **après** l’enregistrement du paiement ou du remplacement.
- Un échec du SMS ou de l’e-mail est journalisé côté serveur et **ne bloque jamais** le paiement ni le remplacement.
  Il n’y a pas de renvoi automatique : en cas de doute, l’équipe O’CHANTIER appelle l’ouvrier.
- Pensez à renseigner **Paramètres → Support → Téléphone** pour que la ligne « Support O’CHANTIER » apparaisse.

---

## Références

- Collection Postman Commercial : `docs/postman/commercial/ochantier-commercial.postman_collection.json`
  (« Compléter le dossier », « Détails du prospect », « Détail d’un ouvrier »).
- Migration à appliquer : `2026_10_18_018700_add_email_to_workers`.
