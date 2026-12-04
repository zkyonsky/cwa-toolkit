<?php

namespace Tests\Feature;

use App\Models\Assessment;
use App\Models\Assessee;
use App\Models\Budget_real;
use App\Models\Gov;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Traits\SetsUpRolesAndPermissions;

class MysqlPerformanceFixesTest extends TestCase
{
    use RefreshDatabase, SetsUpRolesAndPermissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRolesAndPermissions();
    }

    public function test_upload_data_upserts_without_creating_duplicates(): void
    {
        $admin = $this->createAdmin();
        $gov = Gov::factory()->create(['code' => 1101]);

        $csv1 = implode("\n", [
            'gov_code,year,bpk_opinion,input_status,income_after_cleansing',
            '1101,2023,WDP,Draft,1000',
            '1101,2023,WTP,Final,1500', // duplicate in same CSV -> last row wins
            '1101,2024,WTP,Final,2000',
        ]);

        $file1 = UploadedFile::fake()->createWithContent('budget_reals.csv', $csv1);

        $this->actingAs($admin)
            ->post(route('upload-data.upload', ['type' => 'budget_reals']), ['csv_file' => $file1])
            ->assertRedirect()
            ->assertSessionHas('message');

        $this->assertDatabaseCount('budget_reals', 2);
        $this->assertDatabaseHas('budget_reals', [
            'gov_code' => 1101,
            'year' => 2023,
            'bpk_opinion' => 'WTP',
            'income_after_cleansing' => 1500,
        ]);

        // Re-upload updated data for 2023 + new year 2025 -> should upsert, not duplicate
        $csv2 = implode("\n", [
            'gov_code,year,bpk_opinion,input_status,income_after_cleansing',
            '1101,2023,WTP,Final,1750',
            '1101,2025,WTP,Final,2500',
        ]);

        $file2 = UploadedFile::fake()->createWithContent('budget_reals_v2.csv', $csv2);

        $this->actingAs($admin)
            ->post(route('upload-data.upload', ['type' => 'budget_reals']), ['csv_file' => $file2])
            ->assertRedirect()
            ->assertSessionHas('message');

        $this->assertDatabaseCount('budget_reals', 3);
        $this->assertDatabaseHas('budget_reals', [
            'gov_code' => 1101,
            'year' => 2023,
            'income_after_cleansing' => 1750,
        ]);
        $this->assertDatabaseHas('budget_reals', [
            'gov_code' => 1101,
            'year' => 2025,
            'income_after_cleansing' => 2500,
        ]);
    }

    public function test_user_csv_import_bulk_inserts_users_and_roles(): void
    {
        $admin = $this->createAdmin();
        $gov = Gov::factory()->create();

        $csv = implode("\n", [
            'name,email,password,role,assessee,gov_id',
            "Alice,alice@example.com,secret123,User,no,",
            "Bob,bob@example.com,secret123,Admin,no,",
            "Duplicate Alice,alice@example.com,secret123,User,no,",
            "Invalid Role,charlie@example.com,secret123,NoSuchRole,no,",
        ]);

        $file = UploadedFile::fake()->createWithContent('users.csv', $csv);

        $this->actingAs($admin)
            ->post(route('users.import-csv'), ['csv_file' => $file])
            ->assertRedirect(route('users.index'))
            ->assertSessionHas('message');

        $alice = User::where('email', 'alice@example.com')->first();
        $bob = User::where('email', 'bob@example.com')->first();

        $this->assertNotNull($alice);
        $this->assertNotNull($bob);
        $this->assertTrue($alice->hasRole('User'));
        $this->assertTrue($bob->hasRole('Admin'));
        $this->assertDatabaseMissing('users', ['email' => 'charlie@example.com']);
    }

    public function test_financial_condition_edit_has_no_n_plus_one_on_budget_reals(): void
    {
        $admin = $this->createAdmin();
        $gov = Gov::factory()->create();
        $assessee = Assessee::factory()->create(['gov_id' => $gov->id]);
        $assessment = Assessment::factory()->create(['assessee_id' => $assessee->id]);

        for ($year = 2019; $year <= 2024; $year++) {
            Budget_real::create([
                'gov_code' => $gov->code,
                'year' => $year,
                'bpk_opinion' => 'WTP',
                'input_status' => 'Final',
                'income_after_cleansing' => 1_000_000,
                'pad_after_cleansing' => 200_000 + ($year * 1000),
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($admin)
            ->get(route('assessment-details.financial-condition.edit', $assessment) . '?start_year=2020&end_year=2024')
            ->assertOk();

        $budgetRealQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'budget_reals'))
            ->count();

        // Expect only 2 queries on budget_reals: 1x max(year) + 1x whereIn(year) for all 5+1 years (no N+1 loop)
        $this->assertLessThanOrEqual(2, $budgetRealQueries);
    }
}
