<x-layouts.public
    :title="'Survey closed — SAPRF'"
    description="The SAPRF Match Director Cost Survey is no longer accepting responses."
    robots="noindex,nofollow"
>
    <div class="bg-stone-50 min-h-screen">
        <div class="mx-auto max-w-2xl px-4 sm:px-6 py-12 sm:py-16">
            <div class="rounded-xl border border-stone-200 bg-white shadow-sm p-6 sm:p-8">
                <p class="text-xs font-semibold text-emerald-700 uppercase tracking-wider">SAPRF</p>
                <h1 class="font-heading text-2xl font-bold text-stone-900 mt-1">Survey closed</h1>
                <p class="mt-3 text-sm text-stone-600">
                    The Match Director Cost Survey has closed{{ $closedAt ? ' as of '.$closedAt->format('D j M Y, H:i').'.' : '.' }}
                    Thanks to everyone who submitted a response.
                </p>
                <p class="mt-3 text-sm text-stone-600">
                    If you still have figures to share, please reach out via the
                    <a href="{{ route('contact.create') }}" class="text-emerald-700 hover:text-emerald-800 font-semibold">contact form</a>.
                </p>
                <div class="mt-6">
                    <a href="/"
                       class="inline-flex items-center justify-center rounded-md bg-emerald-700 text-white px-4 py-2 text-sm font-semibold hover:bg-emerald-800 transition">
                        Back to SAPRF
                    </a>
                </div>
            </div>
        </div>
    </div>
</x-layouts.public>
