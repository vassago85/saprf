<?php

namespace App\Http\Controllers;

use App\Services\SeasonEquipmentReport;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SeasonEquipmentController extends Controller
{
    public function index(SeasonEquipmentReport $report, SettingsService $settings): View|RedirectResponse
    {
        abort_unless($settings->seasonEquipmentEnabled(), 404);

        $years = $report->years();
        if ($years === []) {
            return view('season.equipment', ['page' => $report->empty()]);
        }

        return redirect()->route('season.equipment.year', $years[0]);
    }

    public function preview(SeasonEquipmentReport $report, SettingsService $settings): View|RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($settings->seasonEquipmentEnabled(), 404);

        $years = $report->years();
        if ($years === []) {
            return view('season.equipment', ['page' => $report->empty()]);
        }

        return redirect()->route('season.preview.year', $years[0]);
    }

    public function previewYear(Request $request, SeasonEquipmentReport $report, SettingsService $settings, int $year): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($settings->seasonEquipmentEnabled(), 404);

        if (! in_array($year, $report->years(), true)) {
            abort(404);
        }

        return redirect()->route('season.equipment.year', ['year' => $year] + $request->query());
    }

    public function show(Request $request, SeasonEquipmentReport $report, SettingsService $settings, int $year): View
    {
        abort_unless($settings->seasonEquipmentEnabled(), 404);

        if (! in_array($year, $report->years(), true)) {
            abort(404);
        }

        return view('season.equipment', [
            'page' => $this->seasonPage($request, $report, $year),
        ]);
    }

    public function gear(Request $request, SeasonEquipmentReport $report, SettingsService $settings, int $year, string $category, string $brand): View
    {
        abort_unless($settings->seasonEquipmentEnabled(), 404);

        if (! in_array($year, $report->years(), true)) {
            abort(404);
        }

        $detail = $report->drilldown(
            $year,
            (string) $request->query('series', 'centrefire'),
            (string) $request->query('scope', 'all'),
            $request->integer('division') ?: null,
            $category,
            $brand,
        );
        abort_if($detail === null, 404);

        return view('season.gear', ['detail' => $detail]);
    }

    /**
     * @return array<string, mixed>
     */
    private function seasonPage(Request $request, SeasonEquipmentReport $report, int $year): array
    {
        $series = $request->query('series');
        $scope = $request->query('scope');
        $chart = $request->query('chart');

        return $report->page(
            $year,
            is_string($series) ? $series : 'centrefire',
            is_string($scope) ? $scope : 'all',
            $request->integer('division') ?: null,
            is_string($chart) ? $chart : null,
        );
    }
}
