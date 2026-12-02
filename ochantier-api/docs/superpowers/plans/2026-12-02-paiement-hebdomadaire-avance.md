# Paiement hebdomadaire d'avance (offres journalières) — plan de mise en œuvre

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** remplacer, pour les offres journalières, l'acompte X % + échéances payées après coup par un budget hebdomadaire payé d'avance (la veille du lundi), consommé au prorata des heures pointées (journée = 8 h), le reste de la semaine étant déduit de la semaine suivante ; chantier mis en pause si la semaine n'est pas payée.

**Architecture :** on garde `payment_schedules` (approche 1 validée). Un drapeau `weekly_prepaid` sur la proposition puis la mission choisit le nouveau mode ; les missions existantes gardent l'ancien. Une classe `WeeklyBudget` recalcule le consommé et reporte le reste sur les échéances impayées à chaque validation de journée ; une commande quotidienne envoie les rappels (jeudi → dimanche), met en pause le lundi et arrête après le délai de grâce.

**Tech Stack :** PHP 8.2, Laravel 12, PostgreSQL, PHPUnit (`php artisan test --compact`), Pint.

**Spec (design validé le 2026-12-02, dans la conversation) :**
- Périmètre : offres journalières confirmées après la mise en production. Offres entrepreneur inchangées (acompte 30 %, jalons). Paiement flexible refusé pour ces missions. Missions existantes : ancienne règle.
- Semaines calendaires lundi → dimanche ; la première et la dernière peuvent être partielles.
- Semaine 1 = Σ tarifs promoteur × jours de la semaine 1 + commission Y ; payée à la confirmation, remplace l'acompte.
- Semaines suivantes : `due_date` = dimanche précédant leur lundi ; pas de déduction d'acompte.
- Journée payée = tarif × min(minutes travaillées, `attendance.normal_day_minutes` = 480) ÷ 480, pour le coût promoteur comme pour le net ouvrier ; la commission suit le consommé.
- Reste = payé − consommé, reporté sur l'échéance suivante non payée (`adjustment_amount` négatif) ; `amount_due` = budget − reste ; si la suivante est déjà payée, sur celle d'après.
- Rappels : du jeudi au dimanche, un par jour, avec le montant (estimé tant que la semaine n'est pas entièrement validée).
- Lundi 00 h non payé → mission `suspendue`, chantier `suspendu`, pointage bloqué, ouvriers et promoteur notifiés. Paiement pendant le délai de grâce → reprise, ouvriers notifiés. Délai dépassé → chantier clôturé (missions terminées, affectations libérées).
- Fin de mission : le dernier reste devient un remboursement à valider (régularisation existante).
- Nouveaux réglages : délai de grâce (2 jours), jour de début des rappels (jeudi = 4).

## Global Constraints

- Ne jamais lancer `php artisan migrate` contre le `.env` (base Neon distante) : les tests utilisent leur propre base.
- Ne jamais `git commit` : à chaque fin d'étape, proposer le message (Conventional Commits, en français, `type(scope): description`) et attendre l'utilisateur. Une étape = une validation.
- Textes visibles en français, apostrophe typographique `’`, montants via `PromoterPayments::money()`.
- Suite complète : `php -d memory_limit=1G artisan test --compact` (~50 min, 3 échecs + 1 instable préexistants) ; par étape, lancer seulement les fichiers concernés.
- `vendor/bin/pint --dirty --format agent` après chaque étape.
- Les missions `weekly_prepaid = false` doivent se comporter exactement comme aujourd'hui : les tests existants restent verts sans modification, sauf ceux qui vérifient l'acompte d'une nouvelle proposition (à adapter dans l'étape 2).

## Review Focus

1. **Journée validée en retard** (semaine N validée après le paiement de N+1) : le reste doit glisser vers N+2 et ne jamais être perdu ni compté deux fois. Test dans l'étape 3.
2. **Plus de 8 h pointées** ou journée sans `worked_minutes` (absent) : plafonné à une journée, absent = 0. Test dans l'étape 1.
3. **Chantier démarrant un mercredi et finissant un mardi** : semaine 1 de 5 jours, dernière de 2 jours, échéance de la semaine 2 due le dimanche avant. Test dans l'étape 2.
4. **Paiement reçu le lundi à 00 h 03, pendant que la commande tourne** : pas de pause si l'échéance est payée ; une mission déjà en pause reprend au paiement. Test dans l'étape 5.
5. **Proposition publiée avant la mise en production, payée après** : elle garde l'acompte X % et l'ancien échéancier (`weekly_prepaid = false`). Test dans l'étape 2.

---

### Étape 1 : schéma, réglages et calcul au prorata

**Files :**
- Create : `database/migrations/2026_12_02_000100_add_weekly_prepaid_payments.php`
- Modify : `app/Models/Proposal.php`, `app/Models/Mission.php`, `app/Models/PaymentSchedule.php` (fillable/casts)
- Modify : `app/Support/Pricing/PricingRules.php`
- Modify : `app/Support/Admin/PlatformSettings.php` (FIELDS), `database/seeders/PlatformRulesSeeder.php`
- Test : `tests/Unit/` ou `tests/Feature/SupportTest.php` (suivre l'existant), `tests/Feature/Admin/SettingsAdminTest.php`

**Interfaces :**
- Produces :
  - colonnes `proposals.weekly_prepaid bool default false`, `missions.weekly_prepaid bool default false`, `missions.payment_paused_at timestamptz null`, `payment_schedules.consumed_amount bigint default 0`
  - réglages `payments.weekly_grace_days` (int, 2, bornes 0–14, « jours ») et `payments.weekly_reminder_weekday` (int, 4, bornes 1–7, ISO, 4 = jeudi), insérés par la migration (`insertOrIgnore`, comme `2026_10_18_018100`) et le seeder
  - `PricingRules::normalDayMinutes(): int` (réglage `attendance.normal_day_minutes`, défaut 480)
  - `PricingRules::dayAmount(int $dailyRate, ?int $workedMinutes): int` = `round($dailyRate * min(max(0, $workedMinutes ?? 0), normal) / normal)`
  - `PricingRules::dayAmountSql(string $rateColumn, string $minutesColumn): string` : la même expression en SQL (`round(rate * least(greatest(coalesce(minutes,0),0), N)::numeric / N)`), N injecté comme entier

- [ ] **Step 1 : tests en échec**
  - `test_a_day_is_paid_in_proportion_of_the_worked_minutes` : `dayAmount(16000, 240) === 8000`, `dayAmount(16000, 480) === 16000`, `dayAmount(16000, 600) === 16000`, `dayAmount(16000, null) === 0`, `dayAmount(15000, 470) === 14688`
  - `test_the_sql_day_amount_matches_the_php_one` : `DB::scalar('select '.dayAmountSql('15000', '470'))` vaut 14688
  - dans `SettingsAdminTest`, les deux nouveaux réglages apparaissent dans le groupe « Paiements » avec leurs valeurs par défaut
- [ ] **Step 2 :** `php artisan test --compact --filter='day_amount|SettingsAdminTest'` → FAIL
- [ ] **Step 3 :** migration, modèles, méthodes `PricingRules`, réglages
- [ ] **Step 4 :** mêmes tests → PASS ; `tests/Feature/ModelSchemaTest.php` → PASS
- [ ] **Step 5 :** Pint ; proposer `feat(api): colonnes et réglages du paiement hebdomadaire d’avance, montant d’une journée au prorata des heures pointées` ; **attendre la validation**

### Étape 2 : prix de la semaine 1 et échéancier d'avance

**Files :**
- Modify : `app/Support/Matching/ProposalPublisher.php:42-60`
- Modify : `app/Support/Promoter/MissionPlanner.php` (`mission()`, `schedule()`)
- Modify : `app/Support/Promoter/PromoterPayments.php` (`deposit()`, `depositRow()`, `split()`)
- Test : `tests/Feature/Promoter/PaymentTest.php`, `tests/Feature/Promoter/FlexiblePaymentTest.php`, `tests/Feature/Admin/OfferAdminTest.php` si l'acompte y est vérifié

**Interfaces :**
- Consumes : colonnes de l'étape 1
- Produces :
  - `App\Support\Pricing\WeeklyPeriods::split(CarbonImmutable $start, CarbonImmutable $end): list<array{start: CarbonImmutable, end: CarbonImmutable, days: int}>` (lundi → dimanche, bornée par start/end)
  - proposition publiée : `weekly_prepaid = true`, `deposit_amount` = Σ par besoin de `breakdown(rates × days_semaine_1)['total']` (pas de X), `total_amount` inchangé (toute la durée)
  - mission `weekly_prepaid` copié de la proposition
  - échéancier d'avance : séquence 1 `Hebdomadaire` (et non `Acompte`), `amount_due` = budget semaine 1, `due_date` = aujourd'hui, `status` = `Exigible`, payée par la transaction de confirmation ; séquences k ≥ 2 : `due_date` = `period_start − 1 jour`, `deposit_deduction_amount` = 0, `amount_due` = `workers_amount + promoter_commission_amount`, `calculation_details.mode = 'avance'`
  - `MissionPlanner::confirm()` renvoie toujours les échéances à régler par le paiement en cours (la séquence 1 en mode avance)

- [ ] **Step 1 : tests en échec** (dans `PaymentTest`, avec le trait `ConfirmedSite`, `Carbon::setTestNow` sur un mercredi)
  - `test_the_first_week_is_paid_in_advance_instead_of_a_deposit` : la proposition d'un chantier démarrant un mercredi pour 10 jours (2 maçons 22 700 + 23 600 → tarifs promoteur, 1 peintre) affiche `deposit_amount` = (Σ tarifs × 5) + Y ; la ligne « Semaine 1 · du … au … » remplace « Acompte X % » dans le devis du paiement
  - `test_paying_the_first_week_plans_the_following_weeks_due_the_sunday_before` : après paiement, échéances séquences 1–3 de 5, 3… jours (lundi → dimanche, dernière partielle), séquence 1 `payee`, séquence 2 `due_date` = dimanche avant son lundi, aucun `deposit_deduction_amount`
  - `test_a_proposal_published_before_the_switch_keeps_the_deposit` : proposition forcée `weekly_prepaid = false` → acompte X % et ancien échéancier (copie de l'assertion actuelle de `test_paying_the_deposit_confirms_the_team_and_plans_the_installments`)
  - dans `FlexiblePaymentTest` : `test_a_week_paid_in_advance_cannot_be_split` → 422 sur `installments` avec « Une semaine payée d’avance se règle en une fois. »
- [ ] **Step 2 :** lancer `PaymentTest` et `FlexiblePaymentTest` → les nouveaux échouent
- [ ] **Step 3 :** implémenter ; adapter les assertions des tests existants qui vérifient l'acompte d'une **nouvelle** proposition (et uniquement celles-là)
- [ ] **Step 4 :** `php artisan test --compact tests/Feature/Promoter tests/Feature/Admin/OfferAdminTest.php` → PASS
- [ ] **Step 5 :** Pint ; proposer `feat(api): la semaine 1 payée d’avance remplace l’acompte des offres journalières, échéances hebdomadaires dues la veille du lundi` ; **attendre la validation**

### Étape 3 : consommé et report du reste

**Files :**
- Create : `app/Support/Promoter/WeeklyBudget.php`
- Modify : `app/Support/Promoter/SiteAttendance.php` (`validateDay()`), le service qui applique une correction de pointage validée par le Back Office (chercher `AttendanceCorrectionStatus::Approuvee`)
- Modify : `app/Support/Promoter/PromoterPayments.php` (`settle()` : après paiement d'une échéance avance, appeler `refresh`)
- Test : `tests/Feature/Promoter/WeeklyBudgetTest.php`

**Interfaces :**
- Consumes : `PricingRules::dayAmount`, `dayAmountSql`, `commission`
- Produces :
  - `WeeklyBudget::refresh(Mission $mission): void` — sans effet si `! $mission->weekly_prepaid`
  - `WeeklyBudget::consumed(PaymentSchedule $schedule): int` — Σ `dayAmount(promoter_daily_rate, worked_minutes)` des journées `Valide` de la période + `commission(...)` de cette somme
  - `WeeklyBudget::isFinal(PaymentSchedule $schedule): bool` — toutes les journées attendues de la période sont validées ou absentes

Algorithme de `refresh` (en transaction, `lockForUpdate` sur les échéances de la mission) :

```
crédit = 0
pour chaque échéance Hebdomadaire par séquence :
    si payée :
        consumed_amount = consumed(échéance)
        si period_end < aujourd'hui ou isFinal(échéance) :      // semaine close : son reste est acquis
            crédit += (amount_paid − adjustment_amount) − consumed_amount
        // semaine en cours ou à venir : rien n'est reporté tant qu'elle n'est pas close
    sinon :
        budget = workers_amount + promoter_commission_amount
        imputé = min(max(crédit, 0), budget)
        adjustment_amount = −imputé ; amount_due = budget − imputé ; crédit −= imputé
```

`amount_paid − adjustment_amount` = ce que la semaine avait réellement à disposition (payé + reste imputé). Tant que la semaine en cours n'est pas close, le montant de la suivante reste « estimé » : l'étape 5 l'affiche ainsi, en partant des jours déjà validés.

- [ ] **Step 1 : tests en échec** (`WeeklyBudgetTest`, trait `ConfirmedSite`, pointages via l'API comme `AttendanceTest`)
  - `test_late_arrivals_leave_a_remainder_deducted_from_next_week` : semaine 1, un maçon pointé 6 h chaque jour → après validation du dernier jour, la séquence 2 a `adjustment_amount = −(2 h × jours × tarif ÷ 8 + commission)` et `amount_due` = budget − reste
  - `test_an_absent_day_is_not_consumed`
  - `test_more_than_eight_hours_is_capped_at_one_day` : consommé = budget, aucun reste
  - `test_a_day_validated_after_next_week_is_paid_moves_the_remainder_to_the_week_after` : séquence 2 payée, puis validation tardive d'un jour de la semaine 1 → c'est la séquence 3 qui porte le reste
  - `test_missions_with_a_deposit_are_left_untouched` : mission `weekly_prepaid = false` → `consumed_amount` et `adjustment_amount` restent à 0
- [ ] **Step 2 :** `php artisan test --compact tests/Feature/Promoter/WeeklyBudgetTest.php` → FAIL
- [ ] **Step 3 :** implémenter `WeeklyBudget` et les appels
- [ ] **Step 4 :** `WeeklyBudgetTest` + `AttendanceTest` + `PaymentTest` → PASS
- [ ] **Step 5 :** Pint ; proposer `feat(api): le reste non consommé d’une semaine payée d’avance est déduit de la semaine suivante` ; **attendre la validation**

### Étape 4 : versements aux ouvriers et régularisation au prorata

**Files :**
- Modify : `app/Support/Admin/PayoutDirectory.php` (`payable()`, `payableRow()`)
- Modify : `app/Support/Admin/MissionRegularisations.php` (`figures()`)
- Test : `tests/Feature/Admin/PayoutAdminTest.php`, `tests/Feature/Admin/RegularisationAdminTest.php`

**Interfaces :**
- Consumes : `PricingRules::dayAmountSql`
- Produces : pour `missions.weekly_prepaid = true`, la ligne payable expose `gross_amount` = Σ `dayAmount(promoter_daily_rate)`, `net_amount` = Σ `dayAmount(worker_net_daily_rate)`, plus `worked_minutes` (somme) ; `days` reste le nombre de journées. `figures()` calcule `workers_amount` de la même façon. Missions `false` : calcul inchangé (jours × tarif).

- [ ] **Step 1 : tests en échec**
  - `test_a_worker_of_a_prepaid_mission_is_paid_for_the_hours_worked` : 2 journées de 4 h et 8 h, net 22 700 → `net_amount` = 11 350 + 22 700
  - `test_the_final_remainder_of_a_prepaid_mission_becomes_a_refund` : dernière semaine payée et sous-consommée → `figures()['balance']` négatif = reste, `run()` crée la régularisation à 0 et un remboursement à valider
- [ ] **Step 2 :** lancer les deux fichiers → FAIL
- [ ] **Step 3 :** implémenter (sélection conditionnelle `case when m.weekly_prepaid then … else … end`)
- [ ] **Step 4 :** `PayoutAdminTest`, `RegularisationAdminTest`, `FinanceAdminTest` → PASS
- [ ] **Step 5 :** Pint ; proposer `feat(api): les ouvriers d’une mission payée à la semaine sont versés au prorata des heures pointées` ; **attendre la validation**

### Étape 5 : rappels, pause, reprise et arrêt

**Files :**
- Create : `app/Support/Promoter/WeeklyPayments.php`, `app/Console/Commands/RunWeeklyPayments.php` (`ochantier:weekly-payments`)
- Modify : `routes/console.php` (`dailyAt('00:05')` pour pause/arrêt ; les rappels passent par `ochantier:promoter-reminders` à 08:00)
- Modify : `app/Support/Promoter/PromoterNotifier.php` (`reminders()` : exclure les échéances `weekly_prepaid` des rappels génériques `payment.due`/`payment.late` ; nouvelles méthodes ci-dessous ; `EVENTS`)
- Modify : `app/Support/Promoter/PromoterPayments.php` (`settle()` : reprise)
- Modify : `app/Support/Promoter/WorkerMissionBriefing.php` (SMS pause/reprise)
- Test : `tests/Feature/Promoter/WeeklyPaymentsTest.php`, `tests/Feature/Promoter/NotificationTest.php`

**Interfaces :**
- Consumes : `WeeklyBudget::refresh`, `isFinal` ; `SiteClosure::close(Site, string $reason)`
- Produces :
  - `WeeklyPayments::remind(CarbonImmutable $today): int` — si `$today->dayOfWeekIso >= payments.weekly_reminder_weekday`, pour chaque échéance avance non payée dont `due_date` est entre aujourd'hui et le dimanche de la semaine : la passer `Exigible`, notifier (dédup `payment.week:{schedule}:{date}`), titre « Semaine à régler avant lundi · {chantier} », corps « {montant} à régler avant le {lundi} pour que l’équipe continue. » + « (montant estimé, le reste de la semaine sera déduit) » si `! isFinal(semaine en cours)`
  - `WeeklyPayments::pause(CarbonImmutable $today): int` — échéances avance non payées avec `period_start <= today`, mission `Confirmee`/`EnCours`, `payment_paused_at` null → échéance `EnRetard`, mission `Suspendue` + `payment_paused_at = now()`, chantier `Suspendu` (historique, motif « Semaine du {lundi} non payée »), notification promoteur `payment.paused`, SMS aux ouvriers affectés : « Chantier {libellé} en pause : ne vous présentez pas à partir du {date}. Nous vous prévenons dès la reprise. »
  - `WeeklyPayments::resume(Mission $mission): void` — appelée par `settle()` quand l'échéance réglée lève le dernier impayé d'une mission avec `payment_paused_at` : statuts précédents restaurés depuis l'historique, `payment_paused_at = null`, notification promoteur, SMS ouvriers « Le chantier {libellé} reprend le {date de demain}. »
  - `WeeklyPayments::stop(CarbonImmutable $today): int` — missions en pause depuis plus de `payments.weekly_grace_days` jours → échéances futures impayées `Annulee`, `SiteClosure::close($site, 'Arrêt : semaine non payée')`
  - la commande appelle `pause()` puis `stop()` et affiche les compteurs ; `PromoterNotifier::reminders()` appelle `remind()`

- [ ] **Step 1 : tests en échec** (`Carbon::setTestNow`)
  - `test_reminders_start_on_thursday_once_a_day_until_paid` : mercredi → 0 ; jeudi → 1 ; jeudi relancé → 0 ; vendredi → 1 ; après paiement, samedi → 0
  - `test_the_reminder_says_the_amount_is_estimated_until_the_week_is_validated`
  - `test_an_unpaid_week_pauses_the_site_on_monday_and_tells_the_workers` : mission `suspendue`, chantier `suspendu`, pointage refusé (« Ce chantier est suspendu… »), SMS envoyé à chaque ouvrier (fausse passerelle SMS existante)
  - `test_a_week_paid_before_monday_never_pauses_the_site`
  - `test_paying_during_the_grace_period_resumes_the_site` : statuts restaurés, SMS de reprise
  - `test_the_site_is_stopped_after_the_grace_period` : lundi + 3 jours → missions `terminee`, échéances futures `annulee`
  - `test_a_site_suspended_by_the_back_office_is_not_resumed_by_a_payment` (pas de `payment_paused_at`)
  - dans `NotificationTest` : les échéances avance ne reçoivent plus le rappel générique « Paiement à régler demain »
- [ ] **Step 2 :** lancer `WeeklyPaymentsTest` et `NotificationTest` → FAIL
- [ ] **Step 3 :** implémenter
- [ ] **Step 4 :** `WeeklyPaymentsTest`, `NotificationTest`, `AttendanceTest`, `PaymentTest`, `tests/Feature/Admin/SiteAdminTest.php` → PASS
- [ ] **Step 5 :** Pint ; proposer `feat(api): rappels du jeudi au dimanche, pause du chantier le lundi si la semaine n’est pas payée, reprise au paiement et arrêt après le délai de grâce` ; **attendre la validation**

### Étape 6 : affichage côté promoteur et Back Office

**Files :**
- Modify : `app/Support/Promoter/PromoterPayments.php` (`scheduleRow()`, `installments()` lignes du devis, `depositRow()` libellés)
- Modify : `app/Http/Resources/V1/Admin/ScheduleDetailResource.php`
- Modify : `../ochantier-admin/app/Http/Controllers/PaymentController.php:160-170` et la vue de détail d'échéance qui lit `depositDeduction` / `adjustmentAmount`
- Test : `tests/Feature/Promoter/PaymentTest.php`, `tests/Feature/Admin/PaymentAdminTest.php`, tests du Back Office (`ochantier-admin/tests`) correspondants

**Interfaces :**
- Produces : pour une échéance avance, le promoteur reçoit `kind = hebdomadaire`, `short` « Semaine k », `when` « À régler avant le lundi {date} », et dans le devis les lignes « Budget de la semaine », « Reste de la semaine précédente » (négatif), « Montant à régler », plus `is_estimated: bool` ; l'admin reçoit `consumed_amount`, `carried_amount` (= −`adjustment_amount`), `mode` (`avance`|`acompte`). Le Back Office affiche « Consommé » et « Reste reporté » à la place de « Part de l’acompte déduite » pour le mode avance.

- [ ] **Step 1 : tests en échec** : `test_a_prepaid_week_shows_its_budget_the_carried_remainder_and_the_amount_to_pay` (API promoteur), `test_the_schedule_detail_shows_what_was_consumed_and_carried` (API admin), et le test BFF correspondant
- [ ] **Step 2 :** lancer → FAIL
- [ ] **Step 3 :** implémenter ; `npm run build` dans `ochantier-admin` si une vue change
- [ ] **Step 4 :** tests ciblés → PASS
- [ ] **Step 5 :** Pint (les deux projets) ; proposer `feat(api,admin): budget, reste reporté et montant à régler des semaines payées d’avance` ; **attendre la validation**

### Étape 7 : documentation, Postman et suite complète

**Files :**
- Create : `docs/CHANGEMENTS_PAIEMENT_HEBDOMADAIRE.md` (sur le modèle de `docs/CHANGEMENTS_EMAIL_OUVRIER_ET_DETAILS_MISSION.md`, pour l'équipe mobile)
- Modify : `docs/MISES_A_JOUR.md`, collection Postman Promoteur dans `docs/postman` (exemples de réponses du devis et des échéances), `docs/enums.md` si besoin
- Modify : guide des opérations du Back Office (Claude Doc partagé), section Paiements : nouveaux réglages et lecture du consommé et du reste

- [ ] **Step 1 :** rédiger la doc et mettre à jour Postman
- [ ] **Step 2 :** `php -d memory_limit=1G artisan test --compact` → seuls les 3 échecs et le test instable déjà connus
- [ ] **Step 3 :** proposer `docs(api): guide du paiement hebdomadaire d’avance des offres journalières ; collection Postman Promoteur mise à jour` ; **attendre la validation**
