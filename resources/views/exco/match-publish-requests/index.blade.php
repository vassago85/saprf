<x-layouts.app :title="'Match publish requests'">
    <div class="space-y-6">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h1 class="font-heading text-2xl font-bold tracking-tight text-stone-900 sm:text-3xl">Match publish requests</h1>
                <p class="mt-1 text-sm text-stone-600">
                    Match Directors raise a request here when they want ExCo to make a draft match live on the public calendar.
                    Approving opens entries immediately. Rejecting sends the match back to draft with your reason attached and emails the MD.
                </p>
            </div>
            <span class="inline-flex items-center rounded-full bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                ExCo only
            </span>
        </div>

        @if (session('success'))
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">
                {{ session('success') }}
            </div>
        @endif
        @if (session('error'))
            <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                {{ session('error') }}
            </div>
        @endif
        @if ($errors->any())
            <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                <ul class="list-inside list-disc space-y-1">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($requests->isEmpty())
            <div class="rounded-xl border border-stone-200 bg-white p-8 text-center shadow-sm">
                <flux:icon.check-circle class="mx-auto size-10 text-emerald-500" />
                <h2 class="mt-3 font-heading text-lg font-semibold text-stone-900">All clear</h2>
                <p class="mt-1 text-sm text-stone-500">There are no publish requests waiting for a decision.</p>
            </div>
        @else
            <div class="space-y-4">
                @foreach ($requests as $match)
                    @php
                        $date = optional($match->match_date)->format('D, j M Y') ?? 'date TBC';
                        $venue = trim(implode(', ', array_filter([$match->venue_name, $match->venue_location ?: $match->city, $match->province?->name])), ', ') ?: '—';
                        $submitter = $match->publishRequester?->name ?? $match->creator?->name ?? '—';
                        $submittedAt = optional($match->publish_requested_at)->diffForHumans() ?? '—';
                        $fee = $match->active_member_fee !== null
                            ? 'R'.number_format((float) $match->active_member_fee, 2)
                            : '—';
                    @endphp
                    <div class="rounded-xl border border-stone-200 bg-white p-5 shadow-sm">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div class="min-w-0 flex-1">
                                <a href="{{ route('matches.overview', $match) }}" class="font-heading text-lg font-semibold text-stone-900 hover:text-emerald-700">
                                    {{ $match->name }}
                                </a>
                                <div class="mt-2 grid grid-cols-1 gap-x-6 gap-y-1 text-sm text-stone-600 sm:grid-cols-2">
                                    <div><span class="text-stone-500">Submitter:</span> <span class="font-medium text-stone-800">{{ $submitter }}</span></div>
                                    <div><span class="text-stone-500">Submitted:</span> {{ $submittedAt }}</div>
                                    <div><span class="text-stone-500">Date:</span> {{ $date }}</div>
                                    <div><span class="text-stone-500">Venue:</span> {{ $venue }}</div>
                                    <div><span class="text-stone-500">Discipline:</span> {{ $match->match_type ?: '—' }}</div>
                                    <div><span class="text-stone-500">Active-member fee:</span> {{ $fee }}</div>
                                </div>
                            </div>
                            <div class="flex shrink-0 flex-col items-stretch gap-2 sm:flex-row sm:items-center">
                                <form method="POST" action="{{ route('exco.match-publish-requests.approve', $match) }}"
                                      onsubmit="return confirm('Approve this match? It will go live on the public calendar.');">
                                    @csrf
                                    <button type="submit"
                                            class="inline-flex w-full items-center justify-center gap-1.5 rounded-md bg-emerald-700 px-3 py-1.5 text-sm font-semibold text-white shadow-sm hover:bg-emerald-800 sm:w-auto">
                                        <flux:icon.check class="size-4" />
                                        Approve
                                    </button>
                                </form>
                                <details class="relative">
                                    <summary class="inline-flex w-full cursor-pointer list-none items-center justify-center gap-1.5 rounded-md border border-red-300 bg-white px-3 py-1.5 text-sm font-semibold text-red-700 shadow-sm hover:bg-red-50 sm:w-auto">
                                        <flux:icon.x-mark class="size-4" />
                                        Reject…
                                    </summary>
                                    <form method="POST"
                                          action="{{ route('exco.match-publish-requests.reject', $match) }}"
                                          class="absolute right-0 top-full z-20 mt-2 w-80 rounded-lg border border-stone-200 bg-white p-3 shadow-xl">
                                        @csrf
                                        <label for="reason-{{ $match->id }}" class="block text-xs font-medium text-stone-700">
                                            Reason (MD will see this)
                                        </label>
                                        <textarea name="reason" id="reason-{{ $match->id }}" rows="3" required minlength="4" maxlength="500"
                                                  class="mt-1 block w-full rounded-md border border-stone-300 px-2 py-1.5 text-sm text-stone-900 shadow-sm focus:border-red-500 focus:outline-none focus:ring-1 focus:ring-red-500"
                                                  placeholder="e.g. Date clashes with the SA Championships. Please move to the following weekend."></textarea>
                                        <button type="submit"
                                                class="mt-2 inline-flex w-full items-center justify-center gap-1.5 rounded-md bg-red-700 px-3 py-1.5 text-sm font-semibold text-white shadow-sm hover:bg-red-800">
                                            Send rejection to MD
                                        </button>
                                    </form>
                                </details>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-layouts.app>
