# Offres journalières · paiement à la semaine, d’avance

Date : 2 décembre 2026 · Mise à jour : 3 décembre 2026 (heures supplémentaires) · Concernés : app **Promoteur**,
**Back Office**, ouvriers (SMS)

Pour une offre journalière (réservation d’ouvriers), le promoteur ne paie plus un acompte fixe (X = 30 %) puis des
échéances après coup. Il paie **chaque semaine d’avance** le budget de la semaine : les tarifs journaliers des
ouvriers × les jours de la semaine, plus la commission O’CHANTIER (Y = 8 %). Les ouvriers sont rémunérés **à l’heure
pointée** (une journée compte 8 h, l’heure vaut le tarif journalier ÷ 8) : les heures manquantes (retard, départ
anticipé) sont déduites, les **heures supplémentaires** sont payées. Ce qui n’a pas été consommé est **déduit de la
semaine suivante** ; un dépassement (heures supplémentaires) y est **ajouté**.

| Qui | Changement | À faire |
|---|---|---|
| App Promoteur | « Semaine 1 » remplace l’acompte ; échéances « Semaine k » dues la veille du lundi, avec reste déduit ou heures supplémentaires ajoutées ; montant de la journée à l’heure au pointage, avec heures supplémentaires et minutes manquantes ; nouvelles notifications | Afficher les nouveaux libellés, le bloc `week` et les champs `overtime_minutes` / `missing_minutes` (voir § 2) ; gérer les notifications `payment.week` et `payment.paused` |
| Back Office | Fiche d’échéance : consommé et reste reporté ou heures supplémentaires ajoutées ; deux réglages dans Paramètres → Paiements, trois dans Paramètres → Pointage ; anomalie au-delà de 12 h | Déjà en place |
| Ouvriers | SMS à la pause, à la reprise et à l’arrêt du chantier | Rien : envoi automatique |

**Périmètre.** Offres journalières dont la proposition est publiée après la mise en production. Les offres
d’entrepreneur (contractuelles) gardent l’acompte de 30 % et leurs étapes. Une proposition publiée avant garde
l’ancienne règle jusqu’au bout, même payée après. Le champ `weekly_prepaid` de la mission (et de la proposition) dit
quelle règle s’applique.

Les routes ne changent pas ; les réponses gagnent des champs (rétrocompatible). Les routes sont relatives à
`base_url` = `https://<hôte>/api/v1`.

---

## 1. La règle

### 1.1 Les semaines

Semaines calendaires, **du lundi au dimanche**. La première et la dernière peuvent être partielles.

Exemple : chantier du mercredi 9 au vendredi 18 décembre, 3 ouvriers (maçons 25 000 + 26 000, peintre 18 000 par
jour, soit 69 000 par jour).

| Semaine | Période | Jours | Ouvriers | Commission 8 % | Budget | Due le |
|---|---|---|---|---|---|---|
| Semaine 1 | 9 → 13 déc. | 5 | 345 000 | 27 600 | **372 600** | à la confirmation |
| Semaine 2 | 14 → 18 déc. | 5 | 345 000 | 27 600 | **372 600** − reste de la semaine 1 | dimanche 13 déc. |

- **Semaine 1** : payée pour valider l’offre, à la place de l’acompte. Elle confirme les ouvriers, comme avant.
- **Semaines suivantes** : dues **la veille de leur lundi** (le dimanche).
- Une semaine se règle **en une fois** : le paiement en plusieurs fois est refusé (« Une semaine payée d’avance se
  règle en une fois. »).

### 1.2 Le consommé : journée de 8 h, heures supplémentaires comprises

Le temps compté est le **temps net** pointé : départ − arrivée, moins 1 h de pause au-delà de 4 h, arrondi à 5 min.
Horaires types **8 h → 17 h** = 9 h de présence − 1 h de pause = **8 h**, soit une journée pleine.

À chaque journée validée (et à chaque correction de pointage approuvée par le Back Office), la semaine est recalculée :

```
minutes payées = minutes pointées                si moins de 480 (heures manquantes déduites)
               = 480                             si le dépassement est inférieur à 30 min
               = min(minutes pointées, 720)      sinon (heures supplémentaires, plafond 12 h)
journée d’un ouvrier = tarif × minutes payées ÷ 480     (absent = 0)
consommé de la semaine = Σ journées + commission Y (taux figé à la confirmation)
```

| Temps net pointé | Tarif 25 000 | Remarque |
|---|---|---|
| 6 h | 18 750 | 2 h manquantes |
| 8 h | 25 000 | journée pleine |
| 8 h 25 | 25 000 | dépassement sous le seuil de 30 min |
| 8 h 30 | 26 563 | 30 min supplémentaires |
| 10 h | 31 250 | 2 h supplémentaires |
| 13 h | 37 500 | plafonné à 12 h ; anomalie « Incohérence horaire » ouverte |

- Pas de majoration : l’heure supplémentaire vaut l’heure normale (tarif ÷ 8).
- La même règle s’applique au **net versé à l’ouvrier** (22 700 net → 11 350 pour 4 h, 28 375 pour 10 h).
- Seuil, plafond et durée d’une journée sont des réglages du Back Office (§ 3).

### 1.3 Le reste déduit de la semaine suivante

Quand une semaine payée est **close** (sa date de fin est passée, ou toutes ses journées sont validées), son écart
(payé − consommé) est reporté sur la **prochaine semaine non payée** :

```
montant à régler = budget de la semaine − reste reporté        (reste positif)
                 = budget de la semaine + dépassement          (heures supplémentaires au-delà du budget)
```

Exemple : la semaine 1 a consommé 298 080 sur 372 600 (retards) → reste 74 520 → la semaine 2 est à
372 600 − 74 520 = **298 080**.

- Tant que la semaine en cours n’est pas entièrement validée, le montant de la semaine suivante est **estimé** : il
  peut encore baisser (reste déduit) ou augmenter (heures supplémentaires ajoutées).
- Si une journée est validée **après** le paiement de la semaine suivante, son reste glisse sur la semaine d’après :
  rien n’est perdu ni compté deux fois.
- **Dépassement** : 5 jours à 10 h pour les 3 ouvriers consomment 431 250 + 8 % = 465 750 sur 372 600 payés → la
  semaine 2 est à 372 600 + 93 150 = **465 750**. Un reste et un dépassement de semaines successives se compensent.
- **Fin de mission** : le dernier reste devient un **remboursement** à valider par le Back Office ; un dernier
  dépassement devient un **complément à payer** (régularisation existante).

### 1.4 Rappels, pause, reprise, arrêt

| Quand | Ce qui se passe |
|---|---|
| Du **jeudi au dimanche**, chaque matin à 8 h | Notification `payment.week` au promoteur, une par chantier et par jour, tant que la semaine suivante n’est pas payée |
| **Lundi 00:05**, semaine commencée non payée | Échéance « en retard », mission « suspendue », chantier « suspendu », **pointage bloqué** ; notification `payment.paused` (avec SMS) au promoteur ; SMS à chaque ouvrier : ne pas se présenter |
| Paiement pendant le **délai de grâce** (2 jours) | Mission et chantier reprennent leur statut ; notification `site.resumed` ; SMS aux ouvriers : reprise le lendemain |
| Délai écoulé (**mercredi 00:05**) | Semaines non payées annulées, chantier **clôturé** (missions terminées) ; SMS de fin aux ouvriers ; la régularisation rembourse le reste |

Un chantier **suspendu par le Back Office** n’est jamais rouvert par un paiement : seule la pause automatique l’est.

Réglages (Back Office → Paramètres → Paiements) : **Jour du premier rappel** (`payments.weekly_reminder_weekday`, 4 =
jeudi) et **Délai de grâce** (`payments.weekly_grace_days`, 2 jours).

---

## 2. App Promoteur

### 2.1 Acompte → Semaine 1

`GET /promoter/payments` (ligne de la proposition acceptée) : `short` = « Semaine 1 », `title` = « Semaine 1 ·
<chantier> », `amount` = budget de la semaine 1.

`POST /promoter/payments/quote` avec `proposal_id` :

```json
{
  "data": {
    "label": "Semaine 1 · Résidence Les Palmiers",
    "kind": "acompte",
    "lines": [
      { "label": "Coût journalier des ouvriers · 3 ouvriers", "amount": 69000 },
      { "label": "Coût des ouvriers · semaine 1 (5 jours, du 9 déc. au 13 déc.)", "amount": 345000 },
      { "label": "Commission O’CHANTIER 8 %", "amount": 27600 },
      { "label": "Semaine 1 à régler", "amount": 372600 },
      { "label": "Frais opérateur Orange Money 1,5 %", "amount": 5589 }
    ],
    "amount": 372600, "fees": 5589, "total": 378189, "fee_percent": 1.5
  }
}
```

### 2.2 Les semaines suivantes dans « Paiements »

Chaque ligne d’échéance a un nouveau champ **`week`** : `null` pour les autres paiements, et pour une semaine payée
d’avance :

```json
{
  "kind": { "value": "echeance", "label": "Échéance hebdomadaire" },
  "short": "Semaine 2",
  "title": "Semaine 2 · Résidence Les Palmiers",
  "amount": 298080,
  "status": { "value": "a_payer", "label": "À payer" },
  "due_date": "2026-12-13",
  "period": { "start": "2026-12-14", "end": "2026-12-18" },
  "when": "À régler avant le lundi 14 déc.",
  "week": { "number": 2, "budget_amount": 372600, "carried_amount": 74520, "is_estimated": false }
}
```

| Champ | Sens |
|---|---|
| `week.number` | Numéro de la semaine (1, 2, …) |
| `week.budget_amount` | Ouvriers + commission de la semaine |
| `week.carried_amount` | Écart de la semaine précédente : **> 0** reste déduit, **< 0** heures supplémentaires ajoutées, 0 si rien |
| `week.is_estimated` | `true` tant que la semaine précédente n’est pas entièrement validée : le montant peut encore baisser ou augmenter |

`kind.value` reste `echeance` : aucun nouveau cas à gérer, seuls les libellés changent.

`POST /promoter/payments/quote` avec `schedule_ids` (le `target.schedule_ids` de la ligne) :

```json
{
  "data": {
    "label": "Semaine 2 · Résidence Les Palmiers",
    "kind": "echeance",
    "lines": [
      { "label": "Coût des ouvriers · semaine 2 (5 jours, du 14 déc. au 18 déc.)", "amount": 345000 },
      { "label": "Commission O’CHANTIER 8 %", "amount": 27600 },
      { "label": "Reste de la semaine précédente", "amount": -74520 },
      { "label": "Montant à régler", "amount": 298080 },
      { "label": "Frais opérateur Orange Money 1,5 %", "amount": 4471 }
    ],
    "amount": 298080, "fees": 4471, "total": 302551, "fee_percent": 1.5
  }
}
```

La ligne « Reste de la semaine précédente » n’apparaît que si le reste n’est pas nul.

Si la semaine précédente a dépassé son budget, la ligne devient **« Heures supplémentaires de la semaine
précédente »**, avec un montant positif (`week.carried_amount` = −93 150) :

```json
"lines": [
  { "label": "Coût des ouvriers · semaine 2 (5 jours, du 14 déc. au 18 déc.)", "amount": 345000 },
  { "label": "Commission O’CHANTIER 8 %", "amount": 27600 },
  { "label": "Heures supplémentaires de la semaine précédente", "amount": 93150 },
  { "label": "Montant à régler", "amount": 465750 },
  { "label": "Frais opérateur Orange Money 1,5 %", "amount": 6986 }
],
"amount": 465750, "fees": 6986, "total": 472736, "fee_percent": 1.5
```

### 2.3 Recommandation UI

- Carte de la semaine : « Semaine 2 · 298 080 FCFA », sous-titre `when`.
- Si `week.carried_amount > 0` : « Budget 372 600 · reste de la semaine 1 déduit −74 520 ».
- Si `week.carried_amount < 0` : « Budget 372 600 · heures supplémentaires de la semaine 1 +93 150 ».
- Si `week.is_estimated` : mention « Montant estimé · ajusté selon les heures pointées de la semaine en cours ».
- Chantier `suspendu` après un `payment.paused` : bouton « Régler la semaine » vers la ligne en retard.

### 2.4 Pointage

`GET /promoter/sites/{site}/attendance` et `GET …/attendance/history` : pour une mission payée à la semaine, `amount`
(« Montant de la journée ») est calculé à l’heure (§ 1.2). Chaque ligne de la feuille et de l’historique a les champs :

| Champ | Sens |
|---|---|
| `day_amount` | Montant de la journée de l’ouvrier (0 s’il n’a pas fini sa journée) |
| `overtime_minutes` | Heures supplémentaires payées, en minutes (0 si aucune) |
| `missing_minutes` | Minutes manquantes par rapport à 8 h, déduites (0 si aucune) |

`overtime_minutes` et `missing_minutes` valent 0 tant que le départ n’est pas pointé, et `null` pour une mission à
l’acompte (payée à la journée). Suggestion d’affichage : « 10 h 00 · +2 h sup. · 31 250 FCFA », « 7 h 00 · −1 h ·
22 750 FCFA ».

Au-delà de 12 h pointées, la ligne porte l’anomalie `incoherence_horaire` (« 13 h pointées : au-delà de 12 h,
l’excédent n’est pas payé ») dans `anomalies`.

### 2.5 Notifications

| `event` | Onglet | Titre | Corps |
|---|---|---|---|
| `payment.week` | Paiements | « Semaine à régler avant lundi · <chantier> » | « 298 080 FCFA à régler avant le lundi 14 déc. pour que l’équipe continue. » + « (montant estimé, ajusté selon les heures pointées de la semaine) » si estimé |
| `payment.paused` (+ SMS) | Paiements, tag « Action requise » | « Chantier en pause · <chantier> » | « La semaine du lundi 14 déc. n’est pas réglée : l’équipe ne travaille plus. Réglez … d’ici le mardi 15 déc. pour reprendre, sinon le chantier sera arrêté. » |
| `site.resumed` | Chantiers | « Chantier repris · <chantier> » | « La semaine est réglée : l’équipe reprend le … » |

Toutes ouvrent l’écran « Paiements » (`target.type = payments`), sauf `site.resumed` (le chantier). Pour une semaine
payée d’avance, les rappels généraux « Paiement à régler demain » / « Paiement en retard » ne sont plus envoyés.

---

## 3. Back Office

- **Paiements → Échéances → fiche** : pour une semaine payée d’avance, la décomposition affiche main-d’œuvre,
  commission, **Reste reporté de la semaine précédente** (ou **Heures supplémentaires de la semaine précédente**) et
  **Consommé (heures pointées)** à la place de « Acompte déduit ». API : `mode` (`avance` | `acompte`),
  `consumed_amount`, `carried_amount` (< 0 = heures supplémentaires ajoutées ; `null` pour une échéance à l’acompte).
- **Reversements** : la ligne à reverser donne `worked_minutes` ; `gross_amount` et `net_amount` sont calculés à
  l’heure, heures supplémentaires comprises, pour une mission payée à la semaine. Une journée au-delà de 12 h a une
  anomalie ouverte qui bloque le reversement jusqu’à son traitement.
- **Régularisation de fin de mission** : le coût réel est calculé à l’heure ; le reste final devient un remboursement
  à valider, un dépassement final un complément à payer.
- **Paramètres → Paiements** : « Jour du premier rappel » et « Délai de grâce ».
- **Paramètres → Pointage** : « Durée d’une journée payée au tarif journalier » (480 min), « Dépassement à partir
  duquel les heures supplémentaires sont payées » (30 min), « Durée maximale payée pour une journée » (720 min).

---

## 4. Ouvriers (SMS)

| Événement | SMS |
|---|---|
| Pause | « O’CHANTIER : chantier <chantier> en pause : ne vous présentez pas à partir du 14/12/2026. Nous vous prévenons dès la reprise. » |
| Reprise | « O’CHANTIER : le chantier <chantier> reprend le 16/12/2026. Présentez-vous à l’heure habituelle. » |
| Arrêt | « O’CHANTIER : le chantier <chantier> est arrêté : la semaine n’a pas été réglée. Votre mission prend fin. » |

Pas d’envoi pour l’équipe d’un entrepreneur. Un échec d’envoi est journalisé et ne bloque rien.

---

## 5. Exploitation

- Migration à appliquer : `2026_12_02_000100_add_weekly_prepaid_payments`. Les heures supplémentaires n’ajoutent
  aucune migration : leurs réglages (`attendance.normal_day_minutes`, `attendance.overtime_threshold_minutes`,
  `attendance.max_day_minutes`) ont des valeurs par défaut (480, 30, 720) s’ils sont absents de la base.
- Commande planifiée : `ochantier:weekly-payments`, chaque jour à 00:05 (pause puis arrêt). Les rappels passent par
  `ochantier:promoter-reminders` (8 h).
- Interrupteur : `PAYMENT_WEEKLY_PREPAID` (`true` par défaut). À `false`, les nouvelles propositions reviennent à
  l’acompte X ; les missions déjà payées à la semaine gardent leur règle.
- Cas limite connu : si le reste reporté couvre toute une semaine (montant à régler 0), l’échéance reste « prévue » ;
  le chantier n’est pas mis en pause, mais ses journées ne sont reversables qu’une fois l’échéance marquée payée.

## Références

- Collection Postman Promoteur : `docs/postman/promoteur/ochantier-promoteur.postman_collection.json` (« Détail du
  montant » : exemples « Semaine 1 payée d’avance » et « Semaine 2, reste de la semaine 1 déduit » ; « Paiements » :
  exemple « Semaine payée d’avance » ; « Feuille de pointage »).
