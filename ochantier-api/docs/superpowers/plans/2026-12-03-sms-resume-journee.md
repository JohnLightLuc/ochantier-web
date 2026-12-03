# SMS de résumé de la journée à l’ouvrier — plan d’implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** quand le promoteur pointe le départ d’un ouvrier (ou le marque absent), l’ouvrier reçoit un SMS qui résume sa journée — horaires, heures sup., heures manquantes, montant prévu, statut — pour savoir ce qu’il touchera et contester vite auprès du support.

**Architecture:** une classe `App\Support\Promoter\WorkerDaySummary` compose et envoie le SMS par `BestEffortSms` ; le contrôleur promoteur du pointage l’appelle après un départ nouvellement créé ou une absence nouvellement créée. Aucune migration, aucun réglage nouveau.

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit, PostgreSQL (`ochantier_test` local).

**Spec (validée le 2026-12-03, option B) :**
- But : l’ouvrier sait ce qu’il touchera et peut contester rapidement (support O’CHANTIER, qui corrige le pointage dans le Back Office).
- Un seul SMS, au pointage du départ ; pas de SMS à la validation ni à une correction du Back Office.
- Mission payée à la semaine : horaires, durée nette, heures sup. payées (au-delà du seuil) ou minutes manquantes, montant prévu, « en attente de validation », support.
- Mission à l’acompte : horaires, durée, montant de la journée pleine ; pas de ligne heures sup./manquantes.
- Montant = part de l’ouvrier : `worker_net_daily_rate` avec la même règle que le reversement (`PricingRules::dayAmount`) ; ligne omise si le tarif net est inconnu.
- Absence marquée par le promoteur : SMS court « marqué absent… journée non payée… support ».
- Ouvriers indépendants seulement : mission avec `contractor_id` exclue.
- Un départ rejoué (même `client_uuid`) ne renvoie pas de SMS ; une absence déjà marquée non plus.
- Envoi au mieux : un échec du fournisseur est journalisé et ne bloque jamais le pointage.

## Global Constraints

- Ne jamais lancer `artisan migrate` sur `.env` (base Neon distante) ; les tests utilisent `ochantier_test`.
- Ne jamais committer : proposer le message, l’utilisateur committe. Valider étape par étape.
- Textes en français, apostrophe typographique `’`, préfixe `O’CHANTIER · `.
- Montants formatés par `PromoterPayments::money()` (espace insécable, « FCFA »).
- Date : `translatedFormat('j M')` en `fr` (« 9 déc. »).
- `vendor/bin/pint --dirty --format agent` sur les fichiers PHP modifiés.

## Review Focus

1. Départ rejoué hors ligne (même `client_uuid`) : aucun second SMS.
2. Ouvrier sans numéro (`PhoneNumber::of` nul) : aucun envoi, aucune erreur.
3. Fournisseur SMS en panne : le pointage répond 201 quand même.
4. `support.phone` absent : la phrase « Une erreur ? Support : … » est omise, le reste part.
5. Absence déjà marquée puis renvoyée : aucun second SMS (`markAbsent` renvoie la journée existante).

---

### Task 1: Étape 1 — SMS au pointage du départ

**Files:**
- Create: `app/Support/Promoter/WorkerDaySummary.php`
- Modify: `app/Http/Controllers/Api/V1/Promoter/AttendanceController.php` (action d’enregistrement, ~l. 48)
- Test: `tests/Feature/Promoter/WorkerDaySummaryTest.php`

**Interfaces:**
- Consumes: `SiteAttendance::hours(Assignment, ?WorkDay)`, `SiteAttendance::time(?AttendanceEvent)`, `SiteAttendance::duration(int)`, `PricingRules::dayAmount(int, ?int)`, `PromoterPayments::money(int)`, `BestEffortSms::send(string, string)`, `PhoneNumber::of(Worker)`.
- Produces: `WorkerDaySummary::departure(WorkDay $day): void`, `WorkerDaySummary::absence(WorkDay $day): void` (Task 2), `WorkerDaySummary::workerAmount(Assignment, WorkDay): ?int`.

Format du SMS de départ (une seule chaîne, segments séparés par une espace) :

```
O’CHANTIER · Journée du {j M} : {arrivée} → {départ} ({durée}){heures}. Montant prévu : {montant}, en attente de validation. Une erreur ? Support : {support.phone}
```

- `{durée}` = `SiteAttendance::duration(worked_minutes)` (« 8 h 35 »).
- `{heures}` (mission payée à la semaine seulement) : `, dont {x} d’heures sup.` si `overtime_minutes > 0` ; `, {x} manquante(s) (retard ou départ anticipé)` si `missing_minutes > 0` ; rien sinon. `{x}` : « 35 min » sous 1 h, sinon « 1 h » / « 1 h 05 ». Accord : « manquante » au singulier seulement pour « 1 h », « manquantes » sinon.
- `Montant prévu : …, ` omis si `worker_net_daily_rate` est nul (la phrase devient « En attente de validation. »).
- `Une erreur ? Support : …` omis si `support.phone` est vide.

- [ ] **Step 1: Write the failing tests** (`WorkerDaySummaryTest extends PromoterTestCase`, `use ConfirmedSite`; `setUp` : `confirmSite()`, `support.phone` = `+225 27 22 00 00 00`, `$this->sms->sent = []` après la confirmation ; helper `smsTo(string $name): list<string>` filtré sur `+225`.phone de l’ouvrier)

```php
public function test_the_worker_receives_a_summary_with_the_overtime_when_his_departure_is_pointed(): void
{
    $this->onWorkDay();
    $this->point($this->assignmentOf('Kouamé Koffi'))->assertCreated();
    $this->assertSame([], $this->smsTo('Kouamé Koffi'));

    $this->travelTo(now()->setTimeFromTimeString('17:34'));
    $this->point($this->assignmentOf('Kouamé Koffi'), 'depart')->assertCreated();

    // 8 h 35 nettes : 22 700 × 515 / 480.
    $this->assertSame(['O’CHANTIER · Journée du '.$this->day().' : 08:00 → 17:34 (8 h 35), dont 35 min d’heures sup. Montant prévu : '.$this->money(24355).', en attente de validation. Une erreur ? Support : +225 27 22 00 00 00'], $this->smsTo('Kouamé Koffi'));
}

public function test_the_missing_hours_are_announced(): void
{
    // Touré : 08:00 → 16:00, 7 h nettes : 23 600 × 420 / 480.
    ... 'O’CHANTIER · Journée du … : 08:00 → 16:00 (7 h 00), 1 h manquante (retard ou départ anticipé). Montant prévu : '.$this->money(20650).', en attente de validation. Une erreur ? Support : …'
}

public function test_a_normal_day_has_no_hours_line(): void            // 8 h 00 → « (8 h 00). Montant prévu : 22 700 FCFA, … »
public function test_a_mission_with_a_deposit_announces_the_full_day(): void   // weekly_prepaid=false, 10 h → « (10 h 00). Montant prévu : 22 700 FCFA, … », pas de « heures sup. »
public function test_a_replayed_departure_sends_no_second_sms(): void  // même payload (client_uuid) reposté → assertOk, toujours 1 SMS
public function test_without_support_phone_the_contact_sentence_is_left_out(): void // Setting supprimé → se termine par « en attente de validation. »
public function test_a_failing_sms_provider_does_not_block_the_departure(): void   // SmsGateway qui lève → départ 201, journée « a_valider »
public function test_the_team_of_a_contractor_receives_nothing(): void // dans ContractorAttendanceTest : après le départ pointé, aucun SMS à l’ouvrier de l’équipe
```

Les montants des tests sont ceux ci-dessus ; `day()` = `today()->locale('fr')->translatedFormat('j M')`, `money()` = `app(PromoterPayments::class)->money(...)`.

- [ ] **Step 2: Run to verify they fail**

Run: `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Promoter/WorkerDaySummaryTest.php`
Expected: FAIL — aucun SMS envoyé (`[]`).

- [ ] **Step 3: Implement `WorkerDaySummary::departure(WorkDay $day): void`** dans `app/Support/Promoter/WorkerDaySummary.php` (constructeur : `BestEffortSms`, `SiteAttendance`, `PricingRules`, `PromoterPayments`). Sort sans rien faire si `mission->contractor_id` est renseigné ou si l’ouvrier n’a pas de numéro ; tout l’envoi dans un `try/catch (Throwable)` journalisé, comme `WorkerMissionBriefing::notice`. `workerAmount` : `null` si `worker_net_daily_rate` nul ; `PricingRules::dayAmount(net, worked_minutes)` si `weekly_prepaid`, sinon `net`.
  Dans `AttendanceController` (promoteur), après `record()` : si `$created` et `$event->event_type === AttendanceEventType::Depart`, appeler `departure()` sur la journée du départ (`WorkDay` où `departure_event_id = $event->id`).

- [ ] **Step 4: Run to verify they pass**

Run: `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Promoter/WorkerDaySummaryTest.php tests/Feature/Contractor/ContractorAttendanceTest.php tests/Feature/Promoter/AttendanceTest.php`
Expected: PASS.

- [ ] **Step 5: Régressions** — `php -d memory_limit=1G vendor/bin/phpunit tests/Feature/Promoter tests/Feature/Admin` ; seuls les échecs déjà connus (SiteReportTest, TeamTest, PaymentOperator). Puis `vendor/bin/pint --dirty --format agent`.

- [ ] **Step 6: Commit (par l’utilisateur)**

```
feat(api): l’ouvrier reçoit par SMS le résumé de sa journée au pointage du départ (horaires, heures sup. ou manquantes, montant prévu)
```

### Task 2: Étape 2 — SMS d’absence et documentation

**Files:**
- Modify: `app/Support/Promoter/WorkerDaySummary.php`, `app/Http/Controllers/Api/V1/Promoter/AttendanceController.php` (action absences, ~l. 64)
- Modify: `docs/CHANGEMENTS_PAIEMENT_HEBDOMADAIRE.md` (tableau des notifications : deux lignes SMS ouvrier)
- Test: `tests/Feature/Promoter/WorkerDaySummaryTest.php`

**Interfaces:**
- Consumes: `WorkerDaySummary` de la Task 1.
- Produces: `WorkerDaySummary::absence(WorkDay $day): void`.

Format :

```
O’CHANTIER · Marqué absent le {j M} sur {site.label} : journée non payée. Une erreur ? Support : {support.phone}
```

- [ ] **Step 1: Write the failing tests**

```php
public function test_a_worker_marked_absent_is_told_by_sms(): void
{
    $this->onWorkDay();
    $this->postJson("/api/v1/promoter/sites/{$this->site->id}/attendance/absences", ['assignment_id' => $this->assignmentOf('Touré Ali')->id])->assertOk();

    $this->assertSame(['O’CHANTIER · Marqué absent le '.$this->day().' sur Résidence Les Palmiers : journée non payée. Une erreur ? Support : +225 27 22 00 00 00'], $this->smsTo('Touré Ali'));
}

public function test_an_absence_marked_twice_sends_one_sms(): void // deuxième POST identique → toujours 1 SMS
```

- [ ] **Step 2: Run to verify they fail** — `php -d memory_limit=1G vendor/bin/phpunit --filter absen tests/Feature/Promoter/WorkerDaySummaryTest.php` → FAIL (`[]`).

- [ ] **Step 3: Implement `absence()`** ; dans le contrôleur, l’appeler si `$day->wasRecentlyCreated`. Mêmes exclusions (entrepreneur, pas de numéro) et même envoi au mieux.

- [ ] **Step 4: Run to verify they pass** — même commande → PASS ; puis `tests/Feature/Promoter tests/Feature/Admin` (échecs connus seulement) et pint.

- [ ] **Step 5: Documentation** — dans `docs/CHANGEMENTS_PAIEMENT_HEBDOMADAIRE.md`, ajouter au tableau des notifications les deux SMS ouvrier (départ, absence) avec leur texte exemple, et préciser qu’ils ne demandent rien à l’app promoteur.

- [ ] **Step 6: Commit (par l’utilisateur)**

```
feat(api): l’ouvrier marqué absent est prévenu par SMS ; guide du paiement hebdomadaire complété
```
