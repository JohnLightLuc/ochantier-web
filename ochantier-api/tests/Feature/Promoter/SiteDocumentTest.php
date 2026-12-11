<?php

namespace Tests\Feature\Promoter;

use App\Models\User;
use App\Support\Media\MediaStore;
use Illuminate\Http\UploadedFile;

class SiteDocumentTest extends PromoterTestCase
{
    public function test_documents_of_all_sites_are_listed_newest_first(): void
    {
        $this->freezeTime();
        $duplex = $this->createSite('Duplex Bingerville');
        $villa = $this->createSite('Villa Riviera');

        $plan = $this->attach($duplex, 'site_plan', $this->pdf('Plan RDC.pdf'));
        $this->travel(1)->minutes();
        $photos = $this->attach($villa, 'site_other', UploadedFile::fake()->create('Photos du terrain.zip', 2048, 'application/zip'));

        $this->getJson('/api/v1/promoter/documents')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 20)
            ->assertJsonPath('data.*.id', [$photos, $plan])
            ->assertJsonPath('data.0.site', ['id' => $villa, 'name' => 'Villa Riviera'])
            ->assertJsonPath('data.0.url_expires_at', now()->addMinutes(MediaStore::LINK_MINUTES)->toIso8601String())
            ->assertJsonPath('data.1.type.code', 'site_plan')
            ->assertJsonPath('data.1.files.0.name', 'Plan RDC.pdf')
            ->assertJsonPath('data.1.site.name', 'Duplex Bingerville');

        $this->getJson('/api/v1/promoter/documents?per_page=1')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.*.id', [$photos]);

        $this->deleteJson("/api/v1/promoter/sites/{$duplex}/documents/{$plan}")->assertOk();
        $this->getJson('/api/v1/promoter/documents')->assertJsonPath('data.*.id', [$photos]);
    }

    public function test_documents_are_filtered_by_site_type_and_text(): void
    {
        $duplex = $this->createSite('Duplex Bingerville');
        $villa = $this->createSite('Villa Riviera');
        $plan = $this->attach($duplex, 'site_plan', $this->pdf('Plan RDC.pdf'));
        $other = $this->attach($villa, 'site_plan', $this->pdf('Plan étage.pdf'));

        $this->getJson("/api/v1/promoter/documents?site_id={$duplex}")->assertJsonPath('data.*.id', [$plan]);
        $this->getJson('/api/v1/promoter/documents?type=site_other')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/promoter/documents?type=site_plan')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/promoter/documents?q=rdc')->assertJsonPath('data.*.id', [$plan]);
        $this->getJson('/api/v1/promoter/documents?q=riviera')->assertJsonPath('data.*.id', [$other]);
        $this->getJson('/api/v1/promoter/documents?site_id=abc')->assertJsonValidationErrors(['site_id' => 'Chantier invalide.']);
    }

    public function test_documents_of_another_account_are_out_of_reach(): void
    {
        $duplex = $this->createSite('Duplex Bingerville');
        $this->attach($duplex, 'site_plan', $this->pdf('Plan RDC.pdf'));

        $this->actingAsPromoter(User::factory()->promoter()->create());

        $this->getJson('/api/v1/promoter/documents')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->getJson("/api/v1/promoter/documents?site_id={$duplex}")->assertOk()->assertJsonCount(0, 'data');
    }

    private function createSite(string $title): string
    {
        return $this->postJson('/api/v1/promoter/sites', ['title' => $title])->assertCreated()->json('data.id');
    }

    private function attach(string $site, string $type, UploadedFile $file): string
    {
        return $this->post("/api/v1/promoter/sites/{$site}/documents", ['document_type' => $type, 'file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');
    }
}
