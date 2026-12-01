<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AdminPermission;
use App\Models\LegalDocument;
use App\Models\Trade;
use App\Models\User;
use App\Models\Worker;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Auth\AuthTestCase;

class PurgeActivityDataTest extends AuthTestCase
{
    public function test_without_apply_nothing_is_deleted(): void
    {
        $this->seed(DatabaseSeeder::class);
        $users = User::query()->count();

        $this->artisan('ochantier:purge-data')->assertSuccessful();

        $this->assertGreaterThan(0, $users);
        $this->assertSame($users, User::query()->count());
    }

    public function test_apply_empties_activity_data_and_keeps_admins_and_reference_data(): void
    {
        $this->seed(DatabaseSeeder::class);
        $kept = [Admin::query()->count(), AdminPermission::query()->count(), Trade::query()->count(), LegalDocument::query()->count()];
        $legalMedia = LegalDocument::query()->whereNotNull('media_file_id')->pluck('media_file_id');
        DB::table('media_files')->insert(['path' => 'x/photo.jpg', 'mime_type' => 'image/jpeg', 'size_bytes' => 1, 'sha256' => str_repeat('a', 64)]);

        $this->artisan('ochantier:purge-data', ['--apply' => true])
            ->expectsConfirmation('Supprimer définitivement ces données ?', 'yes')
            ->assertSuccessful();

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, Worker::query()->count());
        $this->assertSame($kept, [Admin::query()->count(), AdminPermission::query()->count(), Trade::query()->count(), LegalDocument::query()->count()]);
        $this->assertEqualsCanonicalizing($legalMedia->all(), DB::table('media_files')->pluck('id')->all());
    }

    public function test_demo_accounts_can_be_seeded_again_after_a_purge(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->artisan('ochantier:purge-data', ['--apply' => true])
            ->expectsConfirmation('Supprimer définitivement ces données ?', 'yes')
            ->assertSuccessful();
        $this->seed(DatabaseSeeder::class);

        $this->assertGreaterThan(0, User::query()->count());
    }
}
