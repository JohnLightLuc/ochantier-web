<?php

namespace Tests\Feature\Promoter;

use App\Models\SiteStep;
use App\Models\User;

class SiteStepTest extends PromoterTestCase
{
    use ConfirmedSite;

    public function test_the_chronology_is_locked_until_the_deposit_is_paid(): void
    {
        $site = $this->postJson('/api/v1/promoter/sites', ['title' => 'Villa Riviera'])->assertCreated()->json('data');

        $this->getJson("/api/v1/promoter/sites/{$site['id']}/steps")
            ->assertOk()
            ->assertJsonPath('data.editable', false)
            ->assertJsonPath('data.lock_message', 'Disponible après validation de la réservation (paiement de l’acompte)')
            ->assertJsonPath('data.count_label', 'Aucune étape');

        $this->postJson("/api/v1/promoter/sites/{$site['id']}/steps", ['title' => 'Fondations'])
            ->assertJsonValidationErrors(['step' => 'La chronologie sera disponible après le paiement de l’acompte.']);
    }

    public function test_steps_are_started_then_validated_one_at_a_time(): void
    {
        $this->confirmSite();
        $url = "/api/v1/promoter/sites/{$this->site->id}/steps";

        $this->postJson($url, ['title' => ''])->assertJsonValidationErrors(['title' => 'Donnez un nom à l’étape.']);
        $this->postJson($url, ['title' => 'Fondations'])->assertCreated()->assertJsonPath('message', 'Étape ajoutée : Fondations');
        $this->postJson($url, ['title' => 'Gros œuvre'])->assertCreated();
        $this->postJson($url, ['title' => 'Toiture'])
            ->assertJsonPath('data.count_label', '0/3 étapes validées')
            ->assertJsonPath('data.steps.*.sequence', [1, 2, 3])
            ->assertJsonPath('data.steps.0.actions', ['demarrer', 'retirer']);

        [$foundations, $structure, $roof] = SiteStep::query()->orderBy('sequence')->get()->all();

        $this->postJson("{$url}/{$foundations->id}/start")
            ->assertOk()
            ->assertJsonPath('data.steps.0.status.value', 'en_cours')
            ->assertJsonPath('data.steps.0.subtitle', 'En cours depuis le '.today()->locale('fr')->translatedFormat('j M Y'))
            ->assertJsonPath('data.steps.0.actions', ['valider', 'annuler']);

        $this->postJson("{$url}/{$structure->id}/start")->assertJsonValidationErrors(['step' => 'Validez d’abord « Fondations ».']);
        $this->deleteJson("{$url}/{$foundations->id}")->assertJsonValidationErrors(['step' => 'Une étape démarrée ne peut plus être retirée.']);
        $this->postJson("{$url}/{$structure->id}/complete")->assertJsonValidationErrors(['step' => 'Démarrez d’abord cette étape.']);

        $this->postJson("{$url}/{$foundations->id}/complete")
            ->assertOk()
            ->assertJsonPath('message', 'Étape validée : Fondations')
            ->assertJsonPath('data.done', 1)
            ->assertJsonPath('data.progress_percent', 33)
            ->assertJsonPath('data.steps.0.actions', ['annuler']);

        $this->deleteJson("{$url}/{$roof->id}")->assertOk()->assertJsonPath('data.count_label', '1/2 étapes validées');

        $this->getJson("/api/v1/promoter/sites/{$this->site->id}/tracking")
            ->assertJsonPath('data.kpis.steps_done', 1)
            ->assertJsonPath('data.kpis.steps_total', 2)
            ->assertJsonPath('data.chronology.count_label', '1/2 étapes validées');
    }

    public function test_the_site_card_shows_the_chronology_progress(): void
    {
        $this->confirmSite();
        $url = "/api/v1/promoter/sites/{$this->site->id}/steps";
        $this->getJson('/api/v1/promoter/sites')->assertOk()->assertJsonPath('data.0.progress_percent', 0);

        $first = $this->postJson($url, ['title' => 'Fondations'])->json('data.steps.0.id');
        $second = $this->postJson($url, ['title' => 'Gros œuvre'])->json('data.steps.1.id');
        $this->postJson("{$url}/{$first}/start")->assertOk();
        $this->postJson("{$url}/{$first}/complete")->assertOk()->assertJsonPath('data.progress_percent', 50);

        $this->getJson('/api/v1/promoter/sites')->assertOk()->assertJsonPath('data.0.progress_percent', 50);
        $this->getJson('/api/v1/promoter/home')->assertOk()->assertJsonPath('data.sites.0.progress_percent', 50);

        $this->postJson("{$url}/{$second}/start")->assertOk();
        $this->postJson("{$url}/{$second}/complete")->assertOk();

        $this->getJson('/api/v1/promoter/sites')->assertJsonPath('data.0.progress_percent', 100);
        $this->getJson('/api/v1/promoter/home')->assertJsonPath('data.sites.0.progress_percent', 100);
    }

    public function test_a_validation_then_a_start_are_undone_within_24_hours(): void
    {
        $this->confirmSite();
        $this->freezeTime();
        $url = "/api/v1/promoter/sites/{$this->site->id}/steps";
        $step = $this->postJson($url, ['title' => 'Fondations'])->json('data.steps.0.id');
        $this->postJson($url, ['title' => 'Gros œuvre'])->assertCreated();

        $this->postJson("{$url}/{$step}/start")->assertOk();
        $this->postJson("{$url}/{$step}/complete")
            ->assertOk()
            ->assertJsonPath('data.steps.0.undoable_until', now()->addHours(24)->toIso8601String())
            ->assertJsonPath('data.steps.1.undoable_until', null);

        $this->postJson("{$url}/{$step}/revert")->assertJsonValidationErrors(['from_status' => 'Indiquez l’état affiché de l’étape.']);
        $this->postJson("{$url}/{$step}/revert", ['from_status' => 'a_faire'])->assertJsonValidationErrors(['from_status']);

        $this->postJson("{$url}/{$step}/revert", ['from_status' => 'validee'])
            ->assertOk()
            ->assertJsonPath('message', 'Validation annulée : Fondations')
            ->assertJsonPath('data.done', 0)
            ->assertJsonPath('data.count_label', '0/2 étapes validées')
            ->assertJsonPath('data.steps.0.status.value', 'en_cours')
            ->assertJsonPath('data.steps.0.completed_at', null)
            ->assertJsonPath('data.steps.0.actions', ['valider', 'annuler']);

        $this->assertDatabaseHas('site_steps', ['id' => $step, 'status' => 'en_cours', 'completed_at' => null, 'completed_by_user_id' => null]);

        $this->postJson("{$url}/{$step}/revert", ['from_status' => 'en_cours'])
            ->assertOk()
            ->assertJsonPath('message', 'Démarrage annulé : Fondations')
            ->assertJsonPath('data.steps.0.status.value', 'a_faire')
            ->assertJsonPath('data.steps.0.started_at', null)
            ->assertJsonPath('data.steps.0.undoable_until', null)
            ->assertJsonPath('data.steps.0.actions', ['demarrer', 'retirer']);
    }

    public function test_a_revert_is_refused_after_24_hours_or_when_the_step_changed(): void
    {
        $this->confirmSite();
        $url = "/api/v1/promoter/sites/{$this->site->id}/steps";
        $first = $this->postJson($url, ['title' => 'Fondations'])->json('data.steps.0.id');
        $second = $this->postJson($url, ['title' => 'Gros œuvre'])->json('data.steps.1.id');

        $this->postJson("{$url}/{$first}/start")->assertOk();

        $this->postJson("{$url}/{$first}/revert", ['from_status' => 'validee'])
            ->assertConflict()
            ->assertExactJson(['message' => 'Cette étape a changé entre-temps. Rechargez la chronologie.', 'code' => 'step_state_changed']);

        $this->postJson("{$url}/{$first}/complete")->assertOk();
        $this->postJson("{$url}/{$second}/start")
            ->assertOk()
            ->assertJsonPath('data.steps.0.actions', [])
            ->assertJsonPath('data.steps.1.actions', ['valider', 'annuler']);

        $this->postJson("{$url}/{$first}/revert", ['from_status' => 'validee'])
            ->assertConflict()
            ->assertJsonPath('code', 'another_step_running')
            ->assertJsonPath('message', 'Validez d’abord « Gros œuvre » ou annulez son démarrage.');

        $this->travel(25)->hours();

        $this->getJson($url)
            ->assertJsonPath('data.steps.0.undoable_until', null)
            ->assertJsonPath('data.steps.1.undoable_until', null)
            ->assertJsonPath('data.steps.1.actions', ['valider']);

        $this->postJson("{$url}/{$second}/revert", ['from_status' => 'en_cours'])
            ->assertConflict()
            ->assertExactJson(['message' => 'Le délai d’annulation de 24 h est dépassé.', 'code' => 'undo_window_elapsed']);

        $this->assertDatabaseHas('site_steps', ['id' => $second, 'status' => 'en_cours']);
    }

    public function test_a_replayed_revert_returns_the_first_answer(): void
    {
        $this->confirmSite();
        $url = "/api/v1/promoter/sites/{$this->site->id}/steps";
        $step = $this->postJson($url, ['title' => 'Fondations'])->json('data.steps.0.id');
        $this->postJson("{$url}/{$step}/start")->assertOk();
        $this->postJson("{$url}/{$step}/complete")->assertOk();

        $headers = ['Idempotency-Key' => 'annuler-fondations'];
        $this->postJson("{$url}/{$step}/revert", ['from_status' => 'validee'], $headers)->assertOk()->assertJsonPath('data.steps.0.status.value', 'en_cours');
        $this->postJson("{$url}/{$step}/revert", ['from_status' => 'validee'], $headers)->assertOk()->assertJsonPath('data.steps.0.status.value', 'en_cours');

        $this->assertDatabaseHas('site_steps', ['id' => $step, 'status' => 'en_cours']);
    }

    public function test_steps_of_other_sites_are_out_of_reach(): void
    {
        $this->confirmSite();
        $step = $this->postJson("/api/v1/promoter/sites/{$this->site->id}/steps", ['title' => 'Fondations'])->json('data.steps.0.id');
        $other = $this->postJson('/api/v1/promoter/sites', ['title' => 'Villa Riviera'])->json('data.id');

        $this->postJson("/api/v1/promoter/sites/{$other}/steps/{$step}/start")->assertNotFound();
        $this->postJson("/api/v1/promoter/sites/{$other}/steps/{$step}/revert", ['from_status' => 'en_cours'])->assertNotFound();

        $this->actingAsPromoter(User::factory()->promoter()->create());
        $this->postJson("/api/v1/promoter/sites/{$this->site->id}/steps/{$step}/start")->assertNotFound();
    }
}
