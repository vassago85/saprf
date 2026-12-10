@php
    use Illuminate\Support\Js;
    $alreadySubmitted = $existing && $existing->isSubmitted();
@endphp
<x-layouts.public
    :title="'Match Director Cost Survey — SAPRF'"
    description="Match directors: tell SAPRF what shooters paid and what it cost to run your match."
    robots="noindex,nofollow"
>
    <div class="bg-stone-50 min-h-screen">
        <div class="mx-auto max-w-5xl px-4 sm:px-6 py-8 sm:py-12">
            <div class="mb-6">
                <p class="text-xs font-semibold text-emerald-700 uppercase tracking-wider">SAPRF</p>
                <h1 class="font-heading text-2xl sm:text-3xl font-bold text-stone-900 mt-1">Match Director Cost Survey</h1>
                <p class="mt-2 text-sm text-stone-600">Tell us what shooters paid and what it cost to run the match.</p>
            </div>

            @if($closesAt)
                <div class="mb-5 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    The survey closes on <strong>{{ $closesAt->format('D j M Y, H:i') }}</strong>.
                </div>
            @endif

            @if($alreadySubmitted)
                <div class="mb-5 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
                    You submitted this survey on <strong>{{ $existing->submitted_at->format('D j M Y, H:i') }}</strong>.
                    You can edit your answers below and submit again — the latest submission is the live one.
                </div>
            @endif

            <div class="mb-5 rounded-lg border border-stone-200 bg-stone-100 px-4 py-3 text-sm text-stone-700">
                {{ $noticeMessage }}
            </div>

            <noscript>
                <div class="mb-5 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900">
                    This survey needs JavaScript enabled to work.
                </div>
            </noscript>

            {{-- Mount point for the calculator module. The JS reads the config script below. --}}
            <div id="md-cost-survey" class="rounded-xl border border-stone-200 bg-white shadow-sm"></div>

            @php
                $configJson = [
                    'csrf' => csrf_token(),
                    'endpoints' => $endpoints,
                    'constants' => $constants,
                    'draft' => $draftPayload,
                    'alreadySubmitted' => $alreadySubmitted,
                    'submittedAt' => $existing?->submitted_at?->toIso8601String(),
                    'closesAt' => $closesAt?->toIso8601String(),
                    'noticeMessage' => $noticeMessage,
                ];
            @endphp
            <script type="application/json" id="md-cost-survey-config">{!! json_encode($configJson, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>

            @vite('resources/js/md-cost-survey.js')
            @vite('resources/css/md-cost-survey.css')

            <p class="mt-6 text-xs text-stone-500">
                All amounts are in South African rand (ZAR). Drafts are saved to SAPRF against a token stored in this browser only.
                Once submitted, SAPRF admins can read your answers.
            </p>
        </div>
    </div>
</x-layouts.public>
