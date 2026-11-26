<x-layouts.app title="PU canvass">
    <x-page-header title="PU canvass" eyebrow="Field"
        description="People from the campaign’s polling unit lists, filed by LGA, ward and polling unit. Open a polling unit to see its people on Registrations.">
        <x-slot:actions>
            @if (auth()->user()->isAdmin())
                <x-button type="button" variant="secondary" icon="upload" x-data x-on:click="$dispatch('open-modal', 'import-pu-canvass')">Import a list</x-button>
            @endif
            <x-button :href="route('voters', ['filter' => 'pu-canvass'])" icon="user-round-check">All on Registrations</x-button>
        </x-slot:actions>
    </x-page-header>

    @if ($imported = session('imported'))
        <section class="card mb-6 overflow-hidden">
            <div class="flex items-start gap-4 p-5">
                <span class="grid size-11 flex-none place-items-center rounded-2xl bg-good-soft text-good"><x-icon name="clipboard-list" /></span>
                <div class="min-w-0">
                    <h2 class="text-base font-semibold">{{ number_format($imported['voters']) }} {{ \Illuminate\Support\Str::plural('voter', $imported['voters']) }} added from the list</h2>
                    <p class="mt-1 text-sm text-muted">
                        @if ($imported['already'] > 0){{ number_format($imported['already']) }} were already on the app or repeated in the list. @endif
                        Wards: {{ number_format($imported['wards_named']) }} named, {{ number_format($imported['wards_added']) }} added.
                        Polling units: {{ number_format($imported['units_named']) }} named, {{ number_format($imported['units_added']) }} added.
                        @if ($imported['no_phone'] + $imported['bad_phone'] > 0)
                            {{ number_format($imported['no_phone']) }} have no phone and {{ number_format($imported['bad_phone']) }} a number that isn’t a Nigerian mobile (kept in their notes).
                        @endif
                    </p>
                </div>
            </div>
            @if (($imported['skipped_total'] ?? 0) > 0)
                <details class="border-t border-line">
                    <summary class="cursor-pointer p-4 text-sm font-semibold text-warn">{{ number_format($imported['skipped_total']) }} {{ \Illuminate\Support\Str::plural('row', $imported['skipped_total']) }} not added: show why</summary>
                    <ul class="space-y-1 px-5 pb-4 text-sm text-muted">
                        @foreach ($imported['skipped'] as $problem)<li>{{ $problem }}</li>@endforeach
                        @if ($imported['skipped_total'] > count($imported['skipped']))<li>…and {{ number_format($imported['skipped_total'] - count($imported['skipped'])) }} more.</li>@endif
                    </ul>
                </details>
            @endif
        </section>
    @endif

    <div class="card mb-6 grid grid-cols-3 gap-3 p-4 sm:p-5">
        <x-stat label="People" :value="number_format($total)" />
        <x-stat label="Polling units" :value="number_format($units)" />
        <x-stat label="Without a phone" :value="number_format($noPhone)" />
    </div>

    <div class="space-y-4">
        @forelse ($tree as $lga)
            <section class="card overflow-hidden">
                <header class="flex items-center justify-between gap-3 border-b border-line p-4 sm:px-5">
                    <h2 class="text-base font-semibold">{{ $lga['lga']->name }}</h2>
                    <span class="num text-sm text-muted">{{ number_format($lga['people']) }} {{ \Illuminate\Support\Str::plural('person', $lga['people']) }}</span>
                </header>
                <div class="divide-y divide-line">
                    @foreach ($lga['wards'] as $ward)
                        <details class="group">
                            <summary class="flex cursor-pointer items-center gap-3 p-4 sm:px-5">
                                <x-icon name="chevron-right" size="16" class="flex-none text-subtle transition-transform group-open:rotate-90" />
                                <span class="min-w-0 flex-1 truncate font-medium">{{ $ward['ward']->name }}@if ($ward['ward']->inec_code) <span class="num text-sm font-normal text-subtle">· {{ $ward['ward']->inec_code }}</span>@endif</span>
                                <span class="num text-sm text-muted">{{ number_format($ward['people']) }}</span>
                            </summary>
                            <ul class="divide-y divide-line border-t border-line bg-surface-2/40">
                                @foreach ($ward['units'] as $row)
                                    <li>
                                        <a href="{{ route('voters', array_filter(['filter' => 'pu-canvass', 'pu' => $row['unit']?->id, 'ward' => $row['unit'] ? null : $ward['ward']->id])) }}" class="flex items-center gap-3 py-3 pr-4 pl-11 hover:bg-surface-2 sm:pr-5">
                                            <span class="num w-24 flex-none text-sm text-subtle">{{ $row['unit']?->inec_code ?? $row['unit']?->code ?? '—' }}</span>
                                            <span class="min-w-0 flex-1 truncate text-sm">{{ $row['unit']?->name ?? 'No polling unit' }}</span>
                                            @if ($row['no_phone'] > 0)<span class="hidden text-xs text-subtle sm:inline">{{ number_format($row['no_phone']) }} no phone</span>@endif
                                            <span class="num text-sm font-semibold">{{ number_format($row['people']) }}</span>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endforeach
                </div>
            </section>
        @empty
            <div class="card">
                <x-empty icon="clipboard-list" title="No PU canvass lists here yet" description="When an admin imports the polling unit lists, their people appear here by LGA, ward and polling unit." />
            </div>
        @endforelse
    </div>

    @if (auth()->user()->isAdmin())
        <x-modal name="import-pu-canvass" title="Import a PU canvass list">
            <form method="post" action="{{ route('voters.pu-canvass.import') }}" enctype="multipart/form-data" class="space-y-5">
                @csrf
                <p class="text-sm text-muted">A CSV with the columns <strong class="text-ink">lga, lga_code, ward, ward_code, pu, pu_code, name, phone</strong>. The codes are INEC’s numbers (LGA 09, ward 01, PU 001).</p>
                <input type="file" name="file" accept=".csv,text/csv" class="input" aria-label="PU canvass CSV" required>
                <p class="hint">Each ward and polling unit takes the list’s name. Ones the app doesn’t have yet are added. People without a phone are kept, and importing the same list twice adds no one twice.</p>
                <div class="flex justify-end gap-2">
                    <x-button type="button" variant="secondary" x-on:click="$dispatch('close-modal')">Cancel</x-button>
                    <x-button icon="upload">Import</x-button>
                </div>
            </form>
        </x-modal>
    @endif
    @if ($errors->any())
        <div x-data x-init="$nextTick(() => $dispatch('open-modal', 'import-pu-canvass'))"></div>
    @endif
</x-layouts.app>
