<x-layouts.app title="Registrations">
    <x-page-header title="Registrations" eyebrow="Field"
        description="Voters the field has registered in your area. Call a sample to verify them: invalid records lose the agent’s points, and possible duplicates don’t count until someone decides. Records without a passed face check earn points only once verified.">
        <x-slot:actions>
            @if (auth()->user()->isAdmin())
                <x-button :href="route('voters.export')" variant="secondary" icon="download" data-no-progress>Export CSV</x-button>
            @endif
            <x-button :href="route('voters.pu-canvass')" variant="secondary" icon="clipboard-list">PU canvass</x-button>
            @if ($canVerify)
                <x-button :href="route('voters', ['filter' => 'spot-check'])" icon="phone">Spot-check 10</x-button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @php
        $tabs = collect(\App\Http\Controllers\Console\VoterController::FILTERS)->except('spot-check')
            ->map(fn ($label, $key) => [$label, route('voters', array_filter(['filter' => $key === 'all' ? null : $key, 'q' => $q ?: null, 'ward' => $wardId, 'pu' => $unit?->id])), $filter === $key, number_format($counts[$key])])
            ->values()->all();
        if ($filter === 'spot-check') {
            $tabs[] = ['Spot-check', route('voters', ['filter' => 'spot-check']), true];
        }
    @endphp
    <x-tabs :items="$tabs" />

    <form method="get" action="{{ route('voters') }}" class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-[minmax(0,1fr)_240px_auto]">
        @if ($filter !== 'all')<input type="hidden" name="filter" value="{{ $filter }}">@endif
        @if ($unit)<input type="hidden" name="pu" value="{{ $unit->id }}">@endif
        <x-input name="q" :value="$q" icon="search" placeholder="Name, or a full phone number" aria-label="Search registrations" />
        <select name="ward" class="input" aria-label="Ward" onchange="this.form.submit()">
            <option value="">All wards in your area</option>
            @foreach ($wards as $ward)
                <option value="{{ $ward->id }}" @selected($wardId === $ward->id)>{{ $ward->fullName() }}</option>
            @endforeach
        </select>
        <x-button variant="secondary" icon="funnel">Filter</x-button>
    </form>

    @if ($unit)
        <x-alert tone="info" title="{{ $unit->name }}" class="mb-4">
            Polling unit {{ $unit->inec_code ?? $unit->code }} · {{ $unit->ward?->fullName() }}.
            <a href="{{ route('voters', array_filter(['filter' => $filter === 'all' ? null : $filter, 'ward' => $wardId])) }}" class="font-semibold text-brand-fg hover:underline">Show every polling unit</a>
        </x-alert>
    @elseif ($filter === 'pu-canvass')
        <x-alert tone="info" title="Voters from the PU canvass lists" class="mb-4">
            People from the campaign’s polling unit lists, filed under their LGA, ward and polling unit. They earn no agent points and don’t count in support shares (the lists don’t record support).
            <a href="{{ route('voters.pu-canvass') }}" class="font-semibold text-brand-fg hover:underline">Browse by LGA, ward and PU</a>
        </x-alert>
    @endif
    @if ($filter === 'face')
        <x-alert tone="info" title="Registrations without a passed face check" class="mb-4">A plain photo, or none at all. They earn the agent nothing until verified: call the voter, and look at the photo. The same face on several names is a warning sign.</x-alert>
    @endif
    @if ($filter === 'spot-check')
        <x-alert tone="info" title="Today’s spot-check" class="mb-4">A random sample of 10 unverified registrations. Call each voter, confirm their name and that they agreed, then mark them.</x-alert>
    @endif

    <div class="card divide-y divide-line overflow-hidden">
        @forelse ($voters as $voter)
            <article class="grid grid-cols-1 gap-3 p-4 sm:p-5 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_auto] lg:items-center">
                <div class="flex min-w-0 items-start gap-3">
                    @if ($voter->facePhoto)
                        <a href="{{ $voter->facePhoto->url() }}" target="_blank" class="flex-none" data-no-progress>
                            <img src="{{ $voter->facePhoto->url(true) }}" alt="Face photo of {{ $voter->name }}" class="size-14 rounded-xl border border-line object-cover" loading="lazy">
                        </a>
                    @else
                        <x-avatar :name="$voter->name ?? '?'" :size="40" />
                    @endif
                    <div class="min-w-0">
                        <p class="truncate font-semibold">{{ $voter->name }}</p>
                        <p class="text-sm text-muted">
                            @if ($voter->phone)
                                <a href="tel:{{ $voter->phone }}" class="num font-medium text-brand-fg hover:underline">{{ $voter->phoneForStaff() }}</a>
                            @else
                                <span class="text-subtle">No phone</span>
                            @endif
                            @if ($voter->gender)
                                · {{ config('canvass.genders.'.$voter->gender) }}, {{ config('canvass.age_bands.'.$voter->age_band) }} · {{ config('canvass.occupations.'.$voter->occupation) }}
                            @endif
                        </p>
                        <div class="mt-2 flex flex-wrap gap-1.5">
                            @if ($voter->source === 'pu_canvass')<x-badge tone="brand" icon="clipboard-list">PU canvass</x-badge>@endif
                            @if ($voter->support_level)<x-badge :tone="$voter->supportTone()" dot>{{ $voter->supportLabel() }}</x-badge>@endif
                            @if ($voter->top_issue)<x-badge>{{ config('canvass.issues.'.$voter->top_issue) }}</x-badge>@endif
                            @include('field._status', ['voter' => $voter])
                            @include('voters._face', ['voter' => $voter])
                        </div>
                    </div>
                </div>
                <div class="min-w-0 text-sm text-muted lg:text-[13px]">
                    <p class="truncate"><x-icon name="map-pin" size="14" class="mr-1 inline -translate-y-px" />{{ $voter->ward?->fullName() }}{{ $voter->community ? ' · '.$voter->community : '' }}</p>
                    @if ($voter->pollingUnit)
                        <p class="truncate"><x-icon name="landmark" size="14" class="mr-1 inline -translate-y-px" /><a href="{{ route('voters', ['pu' => $voter->polling_unit_id]) }}" class="hover:underline">PU {{ $voter->pollingUnit->inec_code ?? $voter->pollingUnit->code }} · {{ $voter->pollingUnit->name }}</a></p>
                    @endif
                    @if ($voter->source === 'pu_canvass')
                        <p class="truncate"><x-icon name="clipboard-list" size="14" class="mr-1 inline -translate-y-px" />From a PU canvass list · {{ \App\Support\Time::local($voter->captured_at, 'j M Y') }}</p>
                    @else
                        <p class="truncate"><x-icon name="user" size="14" class="mr-1 inline -translate-y-px" />{{ $voter->agent?->name ?? 'Unknown agent' }} · {{ \App\Support\Time::local($voter->captured_at, 'j M, g:i A') }}</p>
                    @endif
                    @if ($voter->notes && $voter->source === 'pu_canvass')<p class="truncate text-subtle">{{ $voter->notes }}</p>@endif
                    @if ($voter->verification_note)<p class="truncate text-subtle">Note: {{ $voter->verification_note }}</p>@endif
                </div>
                @if ($canVerify)
                    <div class="flex flex-wrap gap-2 lg:justify-end">
                        @if ($voter->possible_duplicate)
                            <p class="w-full text-sm lg:text-right">Same phone as <strong>{{ $voter->original?->name ?? 'a deleted record' }}</strong>{{ $voter->original?->agent ? ' ('.$voter->original->agent->name.')' : '' }}</p>
                            <form method="post" action="{{ route('voters.resolve', $voter) }}">@csrf<input type="hidden" name="decision" value="same"><x-button size="sm" variant="secondary" icon="copy">Same person</x-button></form>
                            <form method="post" action="{{ route('voters.resolve', $voter) }}">@csrf<input type="hidden" name="decision" value="different"><x-button size="sm" variant="secondary" icon="users">Different people</x-button></form>
                        @else
                            @if ($voter->status !== 'verified')
                                <form method="post" action="{{ route('voters.verify', $voter) }}">@csrf<x-button size="sm" variant="soft" icon="badge-check">Verify</x-button></form>
                            @endif
                            @if ($voter->status !== 'invalid')
                                <form method="post" action="{{ route('voters.invalidate', $voter) }}" x-data x-on:submit="const note = prompt('Why is it invalid? (optional)'); if (note === null) { $event.preventDefault(); } else { $el.note.value = note; }">
                                    @csrf<input type="hidden" name="note">
                                    <x-button size="sm" variant="ghost" icon="x">Invalid</x-button>
                                </form>
                            @endif
                            @if (auth()->user()->role->value === 'admin')
                                <form method="post" action="{{ route('voters.erase', $voter) }}" onsubmit="return confirm('Erase this person’s name, number and details? Anonymous counts are kept. This can’t be undone.')">
                                    @csrf<x-button size="sm" variant="ghost" icon="trash-2" class="text-bad">Erase</x-button>
                                </form>
                            @endif
                        @endif
                    </div>
                @endif
            </article>
        @empty
            <x-empty icon="user-round-check" title="{{ $q !== '' || $wardId ? 'No registrations match' : 'No registrations here yet' }}"
                description="{{ $q !== '' || $wardId ? 'Try another name or ward.' : 'When agents register voters on their phones, they appear here within seconds of syncing.' }}">
                @if (Route::has('team') && $q === '' && ! $wardId)
                    <x-button :href="route('team')" icon="user-plus" variant="secondary">Invite agents</x-button>
                @endif
            </x-empty>
        @endforelse
    </div>
    @if ($voters instanceof \Illuminate\Contracts\Pagination\Paginator && $voters->hasPages())
        <div class="mt-4">{{ $voters->links() }}</div>
    @endif
</x-layouts.app>
