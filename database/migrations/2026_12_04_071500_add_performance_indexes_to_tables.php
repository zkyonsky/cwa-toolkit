<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Deduplicate existing rows before applying UNIQUE constraints
        // (keeps the most recently updated / highest ID row per key).
        $this->deduplicateTable('budget_reals', ['gov_code', 'year']);
        $this->deduplicateTable('budget_plans', ['gov_code', 'year']);
        $this->deduplicateTable('economy_indicators', ['gov_code', 'year']);
        $this->deduplicateTable('sectoral_gdps', ['gov_code', 'year']);
        $this->deduplicateTable('financings', ['gov_code', 'lender']);

        $this->deduplicateTable('debt_services', ['assessment_id']);
        $this->deduplicateTable('financial_indicators', ['assessment_id']);
        $this->deduplicateTable('infras_services', ['assessment_id']);
        $this->deduplicateTable('infras_conclusions', ['assessment_id']);
        $this->deduplicateTable('self_assessments', ['assessment_id']);

        Schema::table('budget_reals', function (Blueprint $table) {
            $table->unique(['gov_code', 'year'], 'budget_reals_gov_code_year_unique');
            $table->index('year', 'budget_reals_year_index');
        });

        Schema::table('budget_plans', function (Blueprint $table) {
            $table->unique(['gov_code', 'year'], 'budget_plans_gov_code_year_unique');
            $table->index('year', 'budget_plans_year_index');
        });

        Schema::table('economy_indicators', function (Blueprint $table) {
            $table->unique(['gov_code', 'year'], 'economy_indicators_gov_code_year_unique');
            $table->index(['year', 'gov_code'], 'economy_indicators_year_gov_code_index');
        });

        Schema::table('sectoral_gdps', function (Blueprint $table) {
            $table->unique(['gov_code', 'year'], 'sectoral_gdps_gov_code_year_unique');
            $table->index('year', 'sectoral_gdps_year_index');
        });

        Schema::table('financings', function (Blueprint $table) {
            $table->unique(['gov_code', 'lender'], 'financings_gov_code_lender_unique');
        });

        Schema::table('assessments', function (Blueprint $table) {
            $table->index(['assessee_id', 'date'], 'assessments_assessee_id_date_index');
            $table->index(['final_rating', 'assessee_id'], 'assessments_final_rating_assessee_id_index');
        });

        Schema::table('govs', function (Blueprint $table) {
            $table->index('level', 'govs_level_index');
            $table->index('name', 'govs_name_index');
        });

        Schema::table('debt_services', function (Blueprint $table) {
            $table->unique('assessment_id', 'debt_services_assessment_id_unique');
        });

        Schema::table('financial_indicators', function (Blueprint $table) {
            $table->unique('assessment_id', 'financial_indicators_assessment_id_unique');
        });

        Schema::table('infras_services', function (Blueprint $table) {
            $table->unique('assessment_id', 'infras_services_assessment_id_unique');
        });

        Schema::table('infras_conclusions', function (Blueprint $table) {
            $table->unique('assessment_id', 'infras_conclusions_assessment_id_unique');
        });

        Schema::table('self_assessments', function (Blueprint $table) {
            $table->unique('assessment_id', 'self_assessments_assessment_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('self_assessments', function (Blueprint $table) {
            $table->dropUnique('self_assessments_assessment_id_unique');
        });

        Schema::table('infras_conclusions', function (Blueprint $table) {
            $table->dropUnique('infras_conclusions_assessment_id_unique');
        });

        Schema::table('infras_services', function (Blueprint $table) {
            $table->dropUnique('infras_services_assessment_id_unique');
        });

        Schema::table('financial_indicators', function (Blueprint $table) {
            $table->dropUnique('financial_indicators_assessment_id_unique');
        });

        Schema::table('debt_services', function (Blueprint $table) {
            $table->dropUnique('debt_services_assessment_id_unique');
        });

        Schema::table('govs', function (Blueprint $table) {
            $table->dropIndex('govs_level_index');
            $table->dropIndex('govs_name_index');
        });

        Schema::table('assessments', function (Blueprint $table) {
            $table->dropIndex('assessments_assessee_id_date_index');
            $table->dropIndex('assessments_final_rating_assessee_id_index');
        });

        Schema::table('financings', function (Blueprint $table) {
            $table->dropUnique('financings_gov_code_lender_unique');
        });

        Schema::table('sectoral_gdps', function (Blueprint $table) {
            $table->dropUnique('sectoral_gdps_gov_code_year_unique');
            $table->dropIndex('sectoral_gdps_year_index');
        });

        Schema::table('economy_indicators', function (Blueprint $table) {
            $table->dropUnique('economy_indicators_gov_code_year_unique');
            $table->dropIndex('economy_indicators_year_gov_code_index');
        });

        Schema::table('budget_plans', function (Blueprint $table) {
            $table->dropUnique('budget_plans_gov_code_year_unique');
            $table->dropIndex('budget_plans_year_index');
        });

        Schema::table('budget_reals', function (Blueprint $table) {
            $table->dropUnique('budget_reals_gov_code_year_unique');
            $table->dropIndex('budget_reals_year_index');
        });
    }

    /**
     * Remove duplicate rows for the given key columns, keeping the latest record (updated_at DESC, id DESC).
     *
     * @param  array<int, string>  $keyColumns
     */
    private function deduplicateTable(string $table, array $keyColumns): void
    {
        $query = DB::table($table)->select($keyColumns);

        foreach ($keyColumns as $column) {
            $query->whereNotNull($column);
        }

        $duplicateGroups = $query
            ->groupBy($keyColumns)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicateGroups as $group) {
            $rowQuery = DB::table($table)->select('id');
            foreach ($keyColumns as $column) {
                $rowQuery->where($column, $group->{$column});
            }

            $ids = $rowQuery
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->pluck('id');

            $idsToDelete = $ids->slice(1)->values()->all();
            if (!empty($idsToDelete)) {
                DB::table($table)->whereIn('id', $idsToDelete)->delete();
            }
        }
    }
};
