<x-layouts.public
    :title="'Thank you — Match Director Cost Survey — SAPRF'"
    description="Your SAPRF Match Director Cost Survey response has been received."
    robots="noindex,nofollow"
>
    <div class="bg-stone-50 min-h-screen">
        <div class="mx-auto max-w-3xl px-4 sm:px-6 py-10 sm:py-14">
            <div class="rounded-xl border border-emerald-200 bg-white shadow-sm p-6 sm:p-8">
                <div class="flex items-start gap-3">
                    <div class="shrink-0 size-10 rounded-full bg-emerald-100 flex items-center justify-center">
                        <svg class="size-6 text-emerald-700" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                        </svg>
                    </div>
                    <div>
                        <h1 class="font-heading text-2xl font-bold text-stone-900">Thanks, {{ $response->respondent_name }}.</h1>
                        <p class="mt-1 text-sm text-stone-600">
                            Your Match Director Cost Survey response for <strong>{{ $response->organisation }}</strong> was received on
                            <strong>{{ $response->submitted_at->format('D j M Y, H:i') }}</strong>.
                        </p>
                    </div>
                </div>

                <hr class="my-6 border-stone-200">

                <h2 class="text-sm font-semibold uppercase tracking-wider text-stone-500">What you submitted</h2>
                <div class="mt-3 space-y-4">
                    @forelse($summary as $section)
                        <div>
                            <p class="text-sm font-semibold text-stone-900">{{ $section['title'] }}</p>
                            @if(count($section['lines']) > 0)
                                <ul class="mt-1 text-sm text-stone-600 space-y-0.5">
                                    @foreach($section['lines'] as $line)
                                        <li>{{ $line }}</li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    @empty
                        <p class="text-sm text-stone-500">No match types answered.</p>
                    @endforelse
                </div>

                <hr class="my-6 border-stone-200">

                <h2 class="text-sm font-semibold uppercase tracking-wider text-stone-500">Send me a copy</h2>
                <p class="mt-1 text-sm text-stone-600">Optional — we'll email a short summary to this address.</p>
                <form id="receipt-form" class="mt-3 flex flex-col sm:flex-row gap-2">
                    <input type="email" name="email" id="receipt-email" required placeholder="you@example.com"
                           autocomplete="email"
                           class="flex-1 rounded-md border border-stone-300 bg-white text-sm py-2 px-3 focus:ring-emerald-500 focus:border-emerald-500 placeholder-stone-400">
                    <button type="submit" id="receipt-submit"
                            class="inline-flex items-center justify-center rounded-md bg-emerald-700 text-white px-4 py-2 text-sm font-semibold hover:bg-emerald-800 transition">
                        Send receipt
                    </button>
                </form>
                <p id="receipt-status" class="mt-2 text-sm" role="status"></p>

                <hr class="my-6 border-stone-200">

                <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
                    @if($editUrl)
                        <a href="{{ $editUrl }}"
                           class="inline-flex items-center justify-center rounded-md border border-stone-300 bg-white text-stone-700 px-4 py-2 text-sm font-semibold hover:bg-stone-50 transition">
                            Edit and resubmit
                        </a>
                    @endif
                    <a href="/events"
                       class="inline-flex items-center justify-center rounded-md border border-emerald-700 bg-emerald-700 text-white px-4 py-2 text-sm font-semibold hover:bg-emerald-800 transition">
                        Done
                    </a>
                </div>

                @if($closesAt && $editUrl)
                    <p class="mt-4 text-xs text-stone-500">
                        You can edit and resubmit until the survey closes on {{ $closesAt->format('D j M Y, H:i') }}.
                    </p>
                @endif
            </div>
        </div>
    </div>

    <script>
    (() => {
        const form = document.getElementById('receipt-form');
        const status = document.getElementById('receipt-status');
        const button = document.getElementById('receipt-submit');
        if (!form) return;
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            status.textContent = 'Sending…';
            status.className = 'mt-2 text-sm text-stone-500';
            button.disabled = true;
            try {
                const email = document.getElementById('receipt-email').value;
                const response = await fetch(@json($receiptEndpoint), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ email }),
                });
                const data = await response.json().catch(() => ({}));
                if (response.ok && data.ok) {
                    status.textContent = data.message || 'Receipt sent.';
                    status.className = 'mt-2 text-sm text-emerald-700';
                    form.reset();
                } else {
                    status.textContent = data.message || 'Could not send the receipt. Try again shortly.';
                    status.className = 'mt-2 text-sm text-rose-700';
                }
            } catch (err) {
                status.textContent = 'Network error — please try again.';
                status.className = 'mt-2 text-sm text-rose-700';
            } finally {
                button.disabled = false;
            }
        });
    })();
    </script>
</x-layouts.public>
