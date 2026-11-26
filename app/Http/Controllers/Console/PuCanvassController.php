<?php

namespace App\Http\Controllers\Console;

use App\Http\Controllers\Controller;
use App\Models\Lga;
use App\Models\PollingUnit;
use App\Models\Voter;
use App\Models\Ward;
use App\Services\PuCanvassImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * PU canvass lists: browse the onboarded voters by LGA, ward and polling
 * unit (each PU links to its people on Registrations), and import a list.
 */
class PuCanvassController extends Controller
{
    public function index(Request $request): View
    {
        $rows = Voter::query()->inAreaOf($request->user())->whereNull('erased_at')->where('voters.source', PuCanvassImporter::SOURCE)
            ->selectRaw('voters.lga_id, voters.ward_id, voters.polling_unit_id, count(*) as people, sum(case when phone_hash is null then 1 else 0 end) as no_phone')
            ->groupBy('voters.lga_id', 'voters.ward_id', 'voters.polling_unit_id')->get();

        $lgas = Lga::query()->whereIn('id', $rows->pluck('lga_id'))->get()->keyBy('id');
        $wards = Ward::query()->whereIn('id', $rows->pluck('ward_id'))->get()->keyBy('id');
        $units = PollingUnit::query()->whereIn('id', $rows->pluck('polling_unit_id')->filter())->get()->keyBy('id');

        $tree = $rows->groupBy('lga_id')->map(fn ($lgaRows, $lgaId) => [
            'lga' => $lgas[$lgaId],
            'people' => $lgaRows->sum('people'),
            'wards' => $lgaRows->groupBy('ward_id')->map(fn ($wardRows, $wardId) => [
                'ward' => $wards[$wardId],
                'people' => $wardRows->sum('people'),
                'units' => $wardRows->map(fn ($row) => ['unit' => $units[$row->polling_unit_id] ?? null, 'people' => (int) $row->people, 'no_phone' => (int) $row->no_phone])
                    ->sortBy(fn ($row) => $row['unit']?->inec_code ?? $row['unit']?->code)->values(),
            ])->sortBy(fn ($row) => $row['ward']->inec_code ?? $row['ward']->name)->values(),
        ])->sortBy(fn ($row) => $row['lga']->name)->values();

        return view('voters.pu-canvass', [
            'tree' => $tree,
            'total' => $rows->sum('people'),
            'noPhone' => $rows->sum('no_phone'),
            'units' => $rows->count(),
        ]);
    }

    public function import(Request $request, PuCanvassImporter $importer): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:20480', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel']]);
        $result = $importer->import($request->file('file')->getRealPath(), $request->user());

        return redirect()->route('voters.pu-canvass')->with('imported', $result);
    }
}
