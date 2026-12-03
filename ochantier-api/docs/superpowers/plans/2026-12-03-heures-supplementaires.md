# Heures supplémentaires et heures manquantes (offres journalières payées d'avance) — plan de mise en œuvre

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** payer une journée pointée au temps net réellement travaillé, heures supplémentaires comprises : heure = tarif journalier ÷ 8, minutes manquantes déduites, minutes au-delà de 8 h payées à partir d'un seuil, dans la limite d'une durée maximale.

**Architecture :** tout le calcul passe déjà par `PricingRules::dayAmount()` / `dayAmountSql()` (pointage, consommé de la semaine, versements aux ouvriers, régularisation). On y remplace le plafond à 8 h par une fonction `paidMinutes()` (seuil des heures sup. + plafond). `WeeklyBudget::refresh()` reporte désormais aussi un dépassement (reste négatif) sur la semaine suivante ; la régularisation existante en fait un complément à payer en fin de mission. Affichages et documentation suivent.

**Tech Stack :** PHP 8.2, Laravel 12, PostgreSQL, PHPUnit, Pint ; Back Office `ochantier-admin` (Inertia + React).

**Spec (design validé le 2026-12-03, dans la conversation) :**
- Périmètre : missions `weekly_prepaid = true` uniquement. Les missions à l'acompte gardent le tarif plein par journée validée.
- Temps compté = temps net déjà calculé par `SiteAttendance::workedMinutes()` (départ − arrivée − pause de 60 min au-delà de 4 h, arrondi 5 min), approche A. Horaires types 8 h–17 h = 8 h nettes = 100 %.
- Heure = tarif ÷ `attendance.normal_day_minutes` (480) × 60, sans majoration ; même proportion pour le net ouvrier ; la commission Y suit le consommé.
- Minutes manquantes (< 480) : toujours déduites, sans tolérance.
- Heures supplémentaires : comptées seulement si le dépassement atteint `attendance.overtime_threshold_minutes` (30) ; alors toutes les minutes au-delà de 480 sont payées. 8 h 29 → 480 payées ; 8 h 30 → 510.
- Plafond : `attendance.max_day_minutes` (720). Au-delà, l'excédent n'est pas payé et une anomalie `incoherence_horaire` est ouverte (bloque le versement jusqu'au traitement par le Back Office).
- Dépassement du budget d'une semaine close : ajouté (commission comprise) à la semaine suivante non payée (`adjustment_amount` positif) ; ligne « Heures supplémentaires de la semaine précédente ». En fin de mission : complément à payer via la régularisation existante.
- Les trois réglages (`normal_day_minutes`, `overtime_threshold_minutes`, `max_day_minutes`) deviennent modifiables dans le Back Office.
- Feuille de pointage et historique : `overtime_minutes` et `missing_minutes` par journée (null pour une mission à l'acompte).
- Risque accepté : les ouvriers sont payés de leurs heures sup. dès que leur semaine est réglée, avant que le promoteur ait payé le dépassement.

## Global Constraints

- Ne jamais lancer `php artisan migrate` contre le `.env` (base Neon distante) ; les tests utilisent `ochantier_test`.
- Ne jamais `git commit` : en fin d'étape, proposer le message (Conventional Commits, français) et attendre la validation de l'utilisateur. Une étape = une validation.
- Textes visibles en français, apostrophe typographique `’`.
- Les missions `weekly_prepaid = false` se comportent exactement comme aujourd'hui.
- Par étape : lancer les fichiers de test concernés + `vendor/bin/pint --dirty --format agent`. Suite complète à la dernière étape : `php -d memory_limit=1G vendor/bin/phpunit` (3 échecs + 1 instable préexistants).
- Aucune migration de schéma : les réglages existent déjà (seeder `PlatformRulesSeeder`), les colonnes aussi.

## Review Focus

1. **Seuil exactement atteint** (dépassement = 30 min) et juste en dessous (25 min, avec l'arrondi à 5 min) : 510 payées contre 480. Test dans l'étape 1.
2. **PHP et SQL divergent** (`dayAmount` vs `dayAmountSql`) : mêmes résultats sur les mêmes cas, sinon le pointage et le versement affichent des montants différents. Test dans l'étape 1.
3. **Dépassement sur la dernière semaine** (aucune semaine suivante à payer) : il ne doit pas disparaître, la régularisation le réclame. Test dans l'étape 2.
4. **Semaine suivante déjà payée** quand le dépassement est connu (journée validée en retard) : le dépassement glisse à la semaine d'après, jamais compté deux fois. Test dans l'étape 2.
5. **Reste positif et dépassement sur deux semaines successives** : ils se compensent (crédit de S1, dépassement de S2) au lieu de s'additionner. Test dans l'étape 2.

---

### Task 1: Étape 1 — calcul d'une journée avec heures supplémentaires

**Files:**
- Modify: `app/Support/Pricing/PricingRules.php` (`dayAmount`, `dayAmountSql`, nouveaux `paidMinutes`, `overtimeThresholdMinutes`, `maxDayMinutes`)
- Modify: `app/Support/Admin/PlatformSettings.php` (`FIELDS`, groupe « Pointage »)
- Test: `tests/Feature/WeeklyPrepaidPricingTest.php`, `tests/Feature/Admin/WeeklyPrepaidPayoutTest.php`

**Interfaces:**
- Produces: `PricingRules::paidMinutes(?int $workedMinutes): int` ; `dayAmount(int $dailyRate, ?int $workedMinutes): int` = `round(rate × paidMinutes / normal)` ; `dayAmountSql(string $rateColumn, string $minutesColumn): string` même résultat en SQL ; `overtimeThresholdMinutes(): int` (défaut 30, min 0) ; `maxDayMinutes(): int` (défaut 720, jamais sous `normalDayMinutes()`).

- [ ] **Step 1 : tests qui échouent** — dans `WeeklyPrepaidPricingTest`, remplacer l'assertion de plafond (600 → 16 000) et ajouter :

```php
public function test_overtime_is_paid_from_the_threshold_up_to_the_maximum(): void
{
    $pricing = app(PricingRules::class);

    $this->assertSame(420, $pricing->paidMinutes(420));
    $this->assertSame(480, $pricing->paidMinutes(505));   // 25 min de plus : sous le seuil
    $this->assertSame(510, $pricing->paidMinutes(510));   // 30 min : seuil atteint
    $this->assertSame(720, $pricing->paidMinutes(780));   // plafond
    $this->assertSame(0, $pricing->paidMinutes(null));
    $this->assertSame(21875, $pricing->dayAmount(25000, 420));
    $this->assertSame(25000, $pricing->dayAmount(25000, 505));
    $this->assertSame(26563, $pricing->dayAmount(25000, 510));
    $this->assertSame(20000, $pricing->dayAmount(16000, 600));
    $this->assertSame(37500, $pricing->dayAmount(25000, 780));

    foreach ([[25000, 420], [25000, 505], [25000, 510], [16000, 600], [25000, 780], [16000, 'null']] as [$rate, $minutes]) {
        $this->assertSame($pricing->dayAmount($rate, $minutes === 'null' ? null : $minutes), (int) DB::scalar('select '.$pricing->dayAmountSql((string) $rate, (string) $minutes)));
    }
}

public function test_the_overtime_settings_come_from_the_back_office(): void
{
    Setting::query()->updateOrCreate(['key' => 'attendance.overtime_threshold_minutes'], ['value' => 0]);
    Setting::query()->updateOrCreate(['key' => 'attendance.max_day_minutes'], ['value' => 600]);

    $this->assertSame(490, app(PricingRules::class)->paidMinutes(490));
    $this->assertSame(600, app(PricingRules::class)->paidMinutes(700));
}
```

(Adapter l'écriture d'un `Setting` à celle du test existant `normalDayMinutes` = 420, lignes 32-37.)

Dans `WeeklyPrepaidPayoutTest`, ajouter `test_overtime_is_paid_to_the_worker` : une journée Kouamé à 600 min → `gross_amount` 31 250, `net_amount` 28 375 (22 700 × 1,25), `worked_minutes` 600.

- [ ] **Step 2 :** `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/WeeklyPrepaidPricingTest.php tests/Feature/Admin/WeeklyPrepaidPayoutTest.php` — Expected : FAIL (`paidMinutes` inexistant, 16 000 au lieu de 20 000, 25 000 au lieu de 31 250).

- [ ] **Step 3 : implémenter.** `paidMinutes` : `m = max(0, worked ?? 0)` ; `m < normal` → `m` ; `m − normal < seuil` → `normal` ; sinon `min(m, max)`. `dayAmountSql` reproduit la même règle :

```sql
round((rate) * (case when m < N then m when m - N < T then N else least(m, M) end)::numeric / N)
-- avec m = greatest(coalesce(minutes, 0), 0)
```

Ajouter à `PlatformSettings::FIELDS`, groupe « Pointage » : `attendance.normal_day_minutes` (« Durée d’une journée payée », 60–720 min), `attendance.overtime_threshold_minutes` (« Dépassement à partir duquel les heures supplémentaires sont payées », 0–240 min), `attendance.max_day_minutes` (« Durée maximale payée pour une journée », 480–1 440 min). Mettre à jour le PHPDoc de `dayAmount` / `dayAmountSql` et de `PayoutDirectory::amountSql` (« plafonnées » → règle des heures sup.).

- [ ] **Step 4 :** relancer les deux fichiers + `tests/Feature/Promoter/WeeklyPrepaidPaymentTest.php` et `tests/Feature/Admin/PlatformSettingsTest.php` (ou le test des réglages existant). Expected : PASS.

- [ ] **Step 5 :** Pint ; proposer `feat(api): les heures supplémentaires sont payées au taux horaire du tarif journalier, à partir d’un seuil et dans la limite d’une durée maximale`. **Attendre la validation.**

---

### Task 2: Étape 2 — dépassement du budget reporté sur la semaine suivante

**Files:**
- Modify: `app/Support/Promoter/WeeklyBudget.php` (`refresh`, PHPDoc de la classe et de `consumed`)
- Test: `tests/Feature/Promoter/WeeklyPrepaidOvertimeTest.php` (nouveau, `use ConfirmedSite`, même installation que `WeeklyPrepaidPayoutTest` : vendredi 4 décembre 2026, chantier à partir du mercredi 9, maçons Kouamé 25 000 + Touré 26 000, Y 8 %, semaine 1 = 275 400) ; `tests/Feature/Admin/WeeklyPrepaidPayoutTest.php`

**Interfaces:**
- Consumes: `PricingRules::dayAmountSql()` de l'étape 1.
- Produces: sur une échéance hebdomadaire impayée, `adjustment_amount` > 0 = dépassement ajouté, < 0 = reste déduit ; `amount_due = budget + adjustment_amount` (toujours ≥ 0).

- [ ] **Step 1 : tests qui échouent.**
  - `test_the_overtime_beyond_the_budget_is_added_to_the_next_week` : 5 journées à 600 min pour Kouamé, Touré et Serge → consommé maçons 51 000 × 1,25 × 5 × 1,08 = 344 250 ; semaine 2 : `adjustment_amount` 68 850, `amount_due` 275 400 + 68 850.
  - `test_a_remainder_and_an_overrun_offset_each_other` : semaine 1 à 360 min (reste 68 850, cf. test existant), puis semaine 2 payée, puis ses journées à 600 min → la semaine 3 porte le dépassement de la semaine 2 calculé sur ce que la semaine 2 avait à disposition (payé − ajustement), sans recompter le crédit de la semaine 1. Écrire les montants exacts dans le test à partir des jours ouvrés réels de la semaine 2.
  - `test_an_overrun_known_after_the_next_week_was_paid_moves_to_the_week_after` : semaine 2 payée avant la validation de la dernière journée de la semaine 1 (paramètre `$validatedAt` de `workDay`) → le dépassement va sur la semaine 3, la semaine 2 reste inchangée.
  - Dans `WeeklyPrepaidPayoutTest`, `test_an_overrun_at_the_end_of_the_mission_becomes_a_complement_to_pay` : 5 journées à 600 min puis `SiteClosure::close` → régularisation `total` 344 250, `paid` 275 400, `balance` +68 850 ; après `POST /admin/regularisations/{mission}`, l'échéance `regularisation` a `amount_due` 68 850 et aucun `Refund`.

- [ ] **Step 2 :** `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Promoter/WeeklyPrepaidOvertimeTest.php tests/Feature/Admin/WeeklyPrepaidPayoutTest.php` — Expected : FAIL (`adjustment_amount` 0 au lieu de 68 850 ; la régularisation passe peut-être déjà : si oui, le noter dans le ledger comme couvert par l'existant).

- [ ] **Step 3 : implémenter** dans `refresh()` : un crédit positif s'impute dans la limite du budget comme aujourd'hui ; un crédit négatif s'impute en entier sur la première semaine impayée (`applied = credit`, `adjustment_amount = -applied`, `amount_due = budget - applied`), puis `credit` revient à 0.

- [ ] **Step 4 :** relancer les deux fichiers + `tests/Feature/Promoter/WeeklyPrepaidPaymentTest.php`, `tests/Feature/Promoter/WeeklyPaymentsTest.php`, `tests/Feature/Promoter/WeeklyBudgetTest.php` (s'il existe). Expected : PASS.

- [ ] **Step 5 :** Pint ; proposer `feat(api): le dépassement du budget d’une semaine par les heures supplémentaires est ajouté à la semaine suivante`. **Attendre la validation.**

---

### Task 3: Étape 3 — affichages (pointage, paiements, Back Office) et anomalie au-delà du maximum

**Files:**
- Modify: `app/Support/Promoter/SiteAttendance.php` (ligne de pointage ~l. 526 : `overtime_minutes`, `missing_minutes` ; départ ~l. 280 : anomalie `IncoherenceHoraire` si `worked_minutes > maxDayMinutes()` et mission `weekly_prepaid`)
- Modify: `app/Support/Promoter/PromoterPayments.php` (~l. 981 : libellé selon le signe de `carried_amount`)
- Modify: `app/Http/Resources/V1/Admin/ScheduleDetailResource.php` (PHPDoc : `carried_amount` < 0 = dépassement ajouté)
- Modify: `../ochantier-admin/resources/js/pages/Payments/Schedule.tsx` (~l. 163 : libellé selon le signe) + `npm run build`
- Test: `tests/Feature/Promoter/WeeklyPrepaidOvertimeTest.php`, `../ochantier-admin/tests/Feature/PaymentControllerTest.php` (ou le fichier qui contient `test_a_week_paid_in_advance_shows_what_was_consumed_and_carried`)

**Interfaces:**
- Consumes: `PricingRules::paidMinutes()`, `normalDayMinutes()`, `maxDayMinutes()`.
- Produces: par journée de la feuille de pointage et de l'historique, `overtime_minutes` = `max(0, paidMinutes − normal)` et `missing_minutes` = `max(0, normal − worked)` (0 tant que le départ n'est pas pointé ; `null` pour une mission à l'acompte). `week.carried_amount` garde son sens : > 0 reste déduit, < 0 dépassement ajouté.

- [ ] **Step 1 : tests qui échouent.**
  - Feuille de pointage du premier jour avec Kouamé 600 et Touré 420 : Kouamé `day_amount` 31 250, `overtime_minutes` 120, `missing_minutes` 0 ; Touré `day_amount` 22 750 (26 000 × 420 / 480), `overtime_minutes` 0, `missing_minutes` 60. Même contrôle sur `/attendance/history`.
  - Journée Kouamé à 780 min : une anomalie `incoherence_horaire` ouverte, commentaire « 13 h pointées : au-delà de 12 h, l’excédent n’est pas payé », `day_amount` 37 500.
  - « Paiements » / « Détail du montant » de la semaine 2 après le dépassement de l'étape 2 : ligne `{label: "Heures supplémentaires de la semaine précédente", amount: 68850}`, `week.carried_amount` −68 850, « Montant à régler » 344 250.
  - Back Office : la page Échéance affiche « Heures supplémentaires de la semaine précédente » quand `carriedAmount` < 0, « Reste reporté de la semaine précédente » sinon.

- [ ] **Step 2 :** lancer les tests — Expected : FAIL (champs absents, pas d'anomalie, libellé « Reste de la semaine précédente » avec −(−68 850)).

- [ ] **Step 3 : implémenter.** Formater le commentaire de l'anomalie avec des heures entières ou `H h MM` (ex. « 12 h 35 »).

- [ ] **Step 4 :** relancer les tests de l'étape + `tests/Feature/Promoter/WeeklyPrepaidPaymentTest.php` et les tests de pointage (`tests/Feature/Promoter/SiteAttendanceTest.php` ou équivalent) ; côté admin, `php artisan test --compact` sur le fichier concerné. Expected : PASS.

- [ ] **Step 5 :** Pint ; proposer `feat(api,admin): heures supplémentaires et heures manquantes sur le pointage, dépassement affiché sur la semaine suivante`. **Attendre la validation.**

---

### Task 4: Étape 4 — documentation et suite complète

**Files:**
- Modify: `docs/CHANGEMENTS_PAIEMENT_HEBDOMADAIRE.md` (règle, exemples 8 h–17 h, seuil, plafond, report d'un dépassement, `overtime_minutes` / `missing_minutes`, signe de `carried_amount`, anomalie, trois réglages)
- Modify: `docs/postman/promoteur/ochantier-promoteur.postman_collection.json` (exemple « Semaine 2, heures supplémentaires de la semaine 1 ajoutées » sur Détail du montant ; champs ajoutés aux descriptions de Feuille de pointage et Historique ; JSON valide)
- Mémoire `weekly-prepaid-payments.md` : ajouter la règle des heures sup. et les réglages du Back Office pour le futur module Paiements du guide des opérations.

- [ ] **Step 1 :** rédiger ; vérifier les montants des exemples avec `PricingRules` (tinker interdit sur `.env` : calculer à la main ou via un test) ; `python3 -m json.tool` sur la collection.
- [ ] **Step 2 :** suite complète `php -d memory_limit=1G vendor/bin/phpunit` (sortie dans le dossier de travail, lire la fin). Expected : seuls les 3 échecs + 1 instable préexistants.
- [ ] **Step 3 :** proposer `docs(api): heures supplémentaires et heures manquantes dans le guide du paiement hebdomadaire et la collection Postman Promoteur`. **Attendre la validation.**
