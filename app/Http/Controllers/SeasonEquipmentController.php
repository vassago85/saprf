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
            return view('season.preview', ['page' => $report->empty()]);
        }

        return redirect()->route('season.preview.year', $years[0]);
    }

    public function previewYear(Request $request, SeasonEquipmentReport $report, SettingsService $settings, int $year): View
    {
        abort_unless(app()->environment('local'), 404);
        abort_unless($settings->seasonEquipmentEnabled(), 404);

        if (! in_array($year, $report->years(), true)) {
            abort(404);
        }

        return view('season.preview', [
            'page' => $report->forYear($year, $request->boolean('empty'), true),
        ]);
    }

    public function show(SeasonEquipmentReport $report, SettingsService $settings, int $year): View
    {
        abort_unless($settings->seasonEquipmentEnabled(), 404);

        if (! in_array($year, $report->years(), true)) {
            abort(404);
        }

        return view('season.equipment', [
            'page' => $report->forYear($year),
        ]);
    }
}
