<?php

namespace App\Http\Controllers\AssessmentDetail;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\Assessment;
use App\Models\Economy_indicator;

class EconomyConditionController extends Controller
{
    public function edit(Assessment $assessment)
    {
        $assessment->load('assessee.gov');
        $gov = $assessment->assessee->gov;
        if (!$gov)
            return redirect()->back()->with('error', 'Gov not found');

        $govName = $gov->name;
        $govLevel = $gov->level;
        $assessmentYear = date('Y', strtotime($assessment->date));

        $latestEconomy = $gov->economy_indicator()->max('year');
        $latestSectoral = $gov->sectoral_gdp()->max('year');
        $year = (int) (max($latestEconomy, $latestSectoral) ?? ($assessmentYear - 1));

        $economyIndicator = $gov->economy_indicator()->firstOrCreate(
            ['year' => $year],
            [
                'poverty' => 0,
                'unemployment' => 0,
                'hdci' => 0,
                'gdp_perkapita' => 0,
                'gdp_growth' => 0,
                'gdp' => 0,
            ]
        );

        $sectoralGdp = $gov->sectoral_gdp()->firstOrCreate(
            ['year' => $year],
            [
                'agriculture_forestry_fishery' => 0,
                'mining_quarrying' => 0,
                'processing_industry' => 0,
                'electricity_gas' => 0,
                'water_waste' => 0,
                'contruction' => 0,
                'trade_vehicle_repair' => 0,
                'transportation_warehousing' => 0,
                'acomodation_food_beverage' => 0,
                'information_communication' => 0,
                'finance_insurance' => 0,
                'real_estate' => 0,
                'company_service' => 0,
                'gov_adm_defense_sosial_security' => 0,
                'education_service' => 0,
                'health_social_service' => 0,
                'other_service' => 0,
            ]
        );

        $agg = Economy_indicator::query()
            ->join('govs', 'govs.code', '=', 'economy_indicators.gov_code')
            ->where('economy_indicators.year', $year)
            ->where('govs.level', $govLevel)
            ->selectRaw('
                MIN(economy_indicators.poverty) as min_poverty,
                AVG(economy_indicators.poverty) as avg_poverty,
                MAX(economy_indicators.poverty) as max_poverty,
                MIN(economy_indicators.unemployment) as min_unemployment,
                AVG(economy_indicators.unemployment) as avg_unemployment,
                MAX(economy_indicators.unemployment) as max_unemployment,
                MIN(economy_indicators.hdci) as min_hdci,
                AVG(economy_indicators.hdci) as avg_hdci,
                MAX(economy_indicators.hdci) as max_hdci,
                MIN(economy_indicators.gdp_perkapita) as min_gdp_perkapita,
                AVG(economy_indicators.gdp_perkapita) as avg_gdp_perkapita,
                MAX(economy_indicators.gdp_perkapita) as max_gdp_perkapita,
                MIN(economy_indicators.gdp_growth) as min_gdp_growth,
                AVG(economy_indicators.gdp_growth) as avg_gdp_growth,
                MAX(economy_indicators.gdp_growth) as max_gdp_growth
            ')
            ->first();

        $comparison = [
            'poverty' => [
                'min' => $agg?->min_poverty ?? 0,
                'avg' => $agg?->avg_poverty ?? 0,
                'max' => $agg?->max_poverty ?? 0,
            ],
            'unemployment' => [
                'min' => $agg?->min_unemployment ?? 0,
                'avg' => $agg?->avg_unemployment ?? 0,
                'max' => $agg?->max_unemployment ?? 0,
            ],
            'hdci' => [
                'min' => $agg?->min_hdci ?? 0,
                'avg' => $agg?->avg_hdci ?? 0,
                'max' => $agg?->max_hdci ?? 0,
            ],
            'gdp_perkapita' => [
                'min' => $agg?->min_gdp_perkapita ?? 0,
                'avg' => $agg?->avg_gdp_perkapita ?? 0,
                'max' => $agg?->max_gdp_perkapita ?? 0,
            ],
            'gdp_growth' => [
                'min' => $agg?->min_gdp_growth ?? 0,
                'avg' => $agg?->avg_gdp_growth ?? 0,
                'max' => $agg?->max_gdp_growth ?? 0,
            ],
        ];

        return Inertia::render('assessmentDetail/EditEconomyCondition', [
            'assessment' => $assessment,
            'govName' => $govName,
            'govLevel' => $govLevel,
            'year' => $year,
            'economyIndicator' => $economyIndicator,
            'sectoralGdp' => $sectoralGdp,
            'comparison' => $comparison,
        ]);
    }

    public function update(Request $request, Assessment $assessment)
    {
        $assessment->load('assessee.gov');
        $gov = $assessment->assessee->gov;

        $request->validate([
            'year' => 'nullable|integer',
            'economyIndicator' => 'required|array',
            'sectoralGdp' => 'required|array',
        ]);

        $year = (int) ($request->input('year') ?? (date('Y', strtotime($assessment->date)) - 1));

        $sectoralGdpData = $request->input('sectoralGdp');
        $sectors = [
            'agriculture_forestry_fishery',
            'mining_quarrying',
            'processing_industry',
            'electricity_gas',
            'water_waste',
            'contruction',
            'trade_vehicle_repair',
            'transportation_warehousing',
            'acomodation_food_beverage',
            'information_communication',
            'finance_insurance',
            'real_estate',
            'company_service',
            'gov_adm_defense_sosial_security',
            'education_service',
            'health_social_service',
            'other_service'
        ];

        $totalGdp = 0;
        foreach ($sectors as $sector) {
            $totalGdp += (float) ($sectoralGdpData[$sector] ?? 0);
        }

        $economyIndicatorData = $request->input('economyIndicator');
        $economyIndicatorData['gdp'] = $totalGdp;

        unset($economyIndicatorData['id'], $economyIndicatorData['gov_code'], $economyIndicatorData['created_at'], $economyIndicatorData['updated_at']);
        unset($sectoralGdpData['id'], $sectoralGdpData['gov_code'], $sectoralGdpData['created_at'], $sectoralGdpData['updated_at']);

        $gov->economy_indicator()->updateOrCreate(['year' => $year], $economyIndicatorData);
        $gov->sectoral_gdp()->updateOrCreate(['year' => $year], $sectoralGdpData);

        return redirect()->route("assessment-details.indicative-rating.edit", $assessment->id)->with("message", "Ekonomi berhasil diisi!");
    }

    public function destroy(Request $request, Assessment $assessment)
    {
        $request->validate([
            'year' => 'required|integer',
        ]);

        $assessment->load('assessee.gov');
        $gov = $assessment->assessee->gov;

        if (!$gov) {
            return redirect()->back()->with('error', 'Gov not found');
        }

        $year = $request->year;

        $gov->economy_indicator()->where('year', $year)->delete();
        $gov->sectoral_gdp()->where('year', $year)->delete();

        return redirect()->back()->with('message', "Data ekonomi tahun {$year} berhasil dihapus.");
    }
}
