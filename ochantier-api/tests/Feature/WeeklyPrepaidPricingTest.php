<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Support\Pricing\PricingRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Paiement hebdomadaire d’avance : une journée est payée au prorata des minutes pointées, plafonnée à une journée
 * normale (8 h par défaut).
 */
class WeeklyPrepaidPricingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_day_is_paid_in_proportion_of_the_worked_minutes(): void
    {
        $pricing = app(PricingRules::class);

        $this->assertSame(480, $pricing->normalDayMinutes());
        $this->assertSame(8000, $pricing->dayAmount(16000, 240));
        $this->assertSame(16000, $pricing->dayAmount(16000, 480));
        $this->assertSame(16000, $pricing->dayAmount(16000, 600));
        $this->assertSame(0, $pricing->dayAmount(16000, null));
        $this->assertSame(14688, $pricing->dayAmount(15000, 470));
    }

    public function test_the_normal_day_follows_the_attendance_setting(): void
    {
        Setting::query()->create(['key' => 'attendance.normal_day_minutes', 'value' => 420]);

        $this->assertSame(420, app(PricingRules::class)->normalDayMinutes());
        $this->assertSame(10000, app(PricingRules::class)->dayAmount(10000, 450));
    }

    public function test_the_sql_day_amount_matches_the_php_one(): void
    {
        $pricing = app(PricingRules::class);

        $this->assertSame(14688, (int) DB::scalar('select '.$pricing->dayAmountSql('15000', '470')));
        $this->assertSame(16000, (int) DB::scalar('select '.$pricing->dayAmountSql('16000', '600')));
        $this->assertSame(0, (int) DB::scalar('select '.$pricing->dayAmountSql('16000', 'null')));
    }

    public function test_the_schema_carries_the_weekly_prepaid_columns_and_settings(): void
    {
        $this->assertTrue(Schema::hasColumn('proposals', 'weekly_prepaid'));
        $this->assertTrue(Schema::hasColumns('missions', ['weekly_prepaid', 'payment_paused_at']));
        $this->assertTrue(Schema::hasColumn('payment_schedules', 'consumed_amount'));
        $this->assertSame(2, Setting::query()->whereKey('payments.weekly_grace_days')->value('value'));
        $this->assertSame(4, Setting::query()->whereKey('payments.weekly_reminder_weekday')->value('value'));
    }
}
