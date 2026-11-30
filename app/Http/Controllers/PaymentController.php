<?php

namespace App\Http\Controllers;

use App\Models\FinancialTransaction;
use App\Models\MatchRegistration;
use App\Models\Membership;
use App\Models\MembershipFeeTier;
use App\Models\MembershipPayment;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\MembershipConfirmedNotification;
use App\Notifications\PaymentReceivedNotification;
use App\Notifications\SponsoredEntryPaidNotification;
use App\Services\AccountCreditService;
use App\Services\AuditLogService;
use App\Services\FinancialService;
use App\Services\InvoiceService;
use App\Services\PayFastService;
use App\Services\SettingsService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PayFastService $payFastService,
        private readonly AuditLogService $auditLogService,
        private readonly AccountCreditService $accountCredits,
        private readonly InvoiceService $invoices,
    ) {}

    /**
     * Member-facing invoice archive. Lists every completed payment the
     * signed-in user is on (as payer) or any of their managed-family
     * accounts, with a per-row download link to the PDF. Staff users
     * only see their own personal invoices here — the finance team has
     * a separate transactions screen (financials.transactions) for
     * cross-member reconciliation.
     */
    public function invoicesIndex(Request $request): View
    {
        $user = $request->user();

        // Managed-family account ids plus the user's own id so a parent
        // sees invoices they paid for a junior whose login they manage.
        // Only accounts still flagged as managed are included — once a
        // junior graduates to their own login their invoices move with
        // them to their own listing.
        $accountIds = $user->managedAccounts()
            ->where('is_managed_account', true)
            ->pluck('id')
            ->push($user->id)
            ->unique()
            ->values()
            ->all();

        $payments = Payment::query()
            ->whereIn('user_id', $accountIds)
            ->where('status', 'completed')
            ->where('amount', '>', 0)
            ->with(['payable', 'user'])
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        // Outstanding match entries (registered / shot but never settled on
        // the platform). Shown above the invoice archive so the dashboard
        // "Pay now" CTA lands somewhere the shooter can actually pay.
        $outstandingRegistrations = MatchRegistration::query()
            ->with(['match:id,name,match_date', 'division:id,name'])
            ->whereIn('user_id', $accountIds)
            ->whereIn('registration_status', ['pending', 'confirmed'])
            ->whereNotIn('payment_status', ['paid', 'waived'])
            ->where('fee_amount', '>', 0)
            ->orderByDesc('registered_at')
            ->get();

        return view('invoices.index', compact('payments', 'outstandingRegistrations'));
    }

    /**
     * Streams the invoice PDF for a single completed payment. Reuses the
     * same ownership rules as every other payment-touching action
     * (payer, managed family, finance/support staff) via
     * {@see authorizePayment()}.
     */
    public function downloadInvoice(Request $request, Payment $payment): HttpResponse
    {
        $this->authorizePayment($request, $payment);

        if (! $this->invoices->isInvoiceable($payment)) {
            // Pending/failed/zero-amount: silently 404 rather than
            // leaking "this payment exists but has no invoice" details.
            abort(404);
        }

        $viewModel = $this->invoices->buildViewModel($payment);

        $pdf = Pdf::loadView('payments.pdf.invoice', $viewModel)
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', false)
            ->setOption('isHtml5ParserEnabled', true);

        $filename = 'SAPRF-Invoice-'.$viewModel['invoice_number'].'.pdf';

        return $pdf->download($filename);
    }

    /**
     * Roles allowed to act on a payment that isn't theirs (support / reconciliation).
     */
    private const PAYMENT_STAFF_ROLES = ['developer', 'exco', 'owner', 'admin'];

    public function redirect(Request $request, Payment $payment): View|RedirectResponse
    {
        $this->authorizePayment($request, $payment);

        if (! $payment->isPending()) {
            return redirect()->route('registrations.index')
                ->with('info', 'This payment has already been processed.');
        }

        if (! $this->payFastService->isEnabled()) {
            return redirect()->back()
                ->with('error', 'Online payments are not currently available. Please contact the administrator.');
        }

        $user = $payment->user;
        $formData = $this->payFastService->buildPaymentData($payment, $user);
        $actionUrl = $this->payFastService->getFormActionUrl();

        return view('payments.redirect', compact('payment', 'formData', 'actionUrl'));
    }

    public function returnFromGateway(Request $request): View
    {
        // m_payment_id arrives in the query string, so it is only a hint — resolve
        // it against the signed-in user before putting anything in the view.
        $payment = $this->ownedPaymentFromQuery($request);

        // Return URL is not authoritative (ITN is), but poll the success page so
        // the UI flips to Paid as soon as the webhook lands.
        $whatsappInviteUrl = $this->whatsappInviteUrlForPayment($payment);

        return view('payments.success', compact('payment', 'whatsappInviteUrl'));
    }

    public function status(Request $request, Payment $payment): JsonResponse
    {
        $this->authorizePayment($request, $payment);

        $payment->refresh();

        return response()->json([
            'm_payment_id' => $payment->m_payment_id,
            'status' => $payment->status,
            'completed' => $payment->isCompleted(),
            'paid_at' => $payment->paid_at?->toIso8601String(),
        ]);
    }

    public function cancel(Request $request): View
    {
        $payment = $this->ownedPaymentFromQuery($request);

        if ($payment && $payment->isPending()) {
            $payment->update(['status' => 'cancelled']);
            $this->accountCredits->releaseReservationForPayment($payment);
        }

        return view('payments.cancelled', compact('payment'));
    }

    /**
     * Resolve ?m_payment_id= to a payment the current user is allowed to see.
     * Returns null rather than aborting: these are gateway landing pages, so a
     * stale or foreign reference should render an empty state, not a 403.
     */
    private function whatsappInviteUrlForPayment(?Payment $payment): ?string
    {
        if (! $payment) {
            return null;
        }

        // Load the polymorphic payable first — eager-loading `payable.match`
        // in one shot blows up for membership payments, whose payable
        // (App\Models\Membership) has no `match` relation and produces a
        // RelationNotFoundException on the return-from-gateway page.
        $payment->loadMissing('payable');

        $registration = $payment->payable;

        if (! $registration instanceof MatchRegistration) {
            return null;
        }

        $registration->loadMissing('match');

        return $registration->whatsappInviteUrlAfterPayment();
    }

    private function ownedPaymentFromQuery(Request $request): ?Payment
    {
        $mPaymentId = $request->query('m_payment_id');

        if (! is_string($mPaymentId) || $mPaymentId === '') {
            return null;
        }

        $payment = Payment::where('m_payment_id', $mPaymentId)->first();

        return $payment && $this->userMayActOn($request->user(), $payment) ? $payment : null;
    }

    /**
     * PayFast posts the payer's name, email and signature with every ITN. We
     * still want the audit trail, so keep the reference/amount/status fields
     * and mask the rest rather than dropping the log line entirely.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function redactItn(array $data): array
    {
        $sensitive = ['name_first', 'name_last', 'email_address', 'cell_number', 'signature', 'token'];

        foreach ($sensitive as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                $data[$key] = '[redacted]';
            }
        }

        return $data;
    }

    private function authorizePayment(Request $request, Payment $payment): void
    {
        abort_unless($this->userMayActOn($request->user(), $payment), 403);
    }

    private function userMayActOn(?User $user, Payment $payment): bool
    {
        if (! $user) {
            return false;
        }

        return $payment->user_id === $user->id
            || $user->findManagedAccount($payment->user_id) !== null
            || $user->hasAnyRole(self::PAYMENT_STAFF_ROLES);
    }

    /**
     * The signed-in member, or one of their managed family accounts when
     * `for_user` is present. Foreign accounts are rejected.
     */
    private function resolveManagedSubject(User $actor, mixed $forUserId): User
    {
        if ($forUserId === null || $forUserId === '') {
            return $actor;
        }

        $subject = $actor->findManagedAccount($forUserId);
        abort_unless($subject, 403, 'You can only manage your own family accounts.');

        return $subject;
    }

    /**
     * @return array<string, int>
     */
    private function membershipPageParams(User $subject, User $actor): array
    {
        return $subject->id === $actor->id ? [] : ['for_user' => $subject->id];
    }

    public function notify(Request $request): Response
    {
        // Prefer raw POST body fields only (query string would corrupt the signature).
        $data = $request->post();
        if ($data === []) {
            $data = $request->request->all();
        }

        Log::info('PayFast ITN received', ['data' => $this->redactItn($data), 'ip' => $request->ip()]);

        $errors = $this->payFastService->validateItnRequest($data, $request->ip());
        $sandboxOverride = false;

        if (! empty($errors)) {
            // Sandbox rescue: if signature fails but the ITN clearly matches a
            // pending payment (ref + COMPLETE + amount), accept it so registrations
            // still update. Live mode never uses this path.
            if (app()->environment('local') && $this->payFastService->isSandbox() && $this->sandboxItnMatchesPendingPayment($data)) {
                $sandboxOverride = true;
                Log::warning('PayFast ITN signature failed; accepting via sandbox amount match', [
                    'errors' => $errors,
                    'm_payment_id' => $data['m_payment_id'] ?? null,
                ]);
            } else {
                Log::warning('PayFast ITN validation failed', ['errors' => $errors, 'data' => $this->redactItn($data)]);

                return response('INVALID', 400)
                    ->header('Content-Type', 'text/plain');
            }
        }

        $payment = Payment::where('m_payment_id', $data['m_payment_id'] ?? '')->first();

        if (! $payment) {
            Log::warning('PayFast ITN: payment not found', ['m_payment_id' => $data['m_payment_id'] ?? '']);

            return response('NOT FOUND', 404)->header('Content-Type', 'text/plain');
        }

        if ($payment->isCompleted()) {
            return response('OK', 200)->header('Content-Type', 'text/plain');
        }

        $pfPaymentStatus = $data['payment_status'] ?? '';
        $reopenedFromCancelled = false;

        // A late ITN can arrive on a payment we already cancelled — the member
        // hit the cancel URL mid-checkout, or RegistrationPricingService
        // dropped the pending row to reprice an unpaid entry. If PayFast
        // still collected the money (COMPLETE + matching gross), the ITN is
        // authoritative: PayFast has the funds, so we have to activate the
        // membership / registration. The signature was validated above, so
        // this cannot be forged by a replay.
        if ($payment->status === 'cancelled') {
            $amountMatches = isset($data['amount_gross'])
                && $this->itnAmountMatchesPayment($payment, $data);

            if ($pfPaymentStatus !== 'COMPLETE' || ! $amountMatches) {
                Log::info('PayFast ITN ignored for cancelled payment', [
                    'm_payment_id' => $payment->m_payment_id,
                    'pf_status' => $pfPaymentStatus,
                    'amount_matches' => $amountMatches,
                ]);

                return response('OK', 200)->header('Content-Type', 'text/plain');
            }

            Log::warning('PayFast ITN re-opened a cancelled payment', [
                'm_payment_id' => $payment->m_payment_id,
                'pf_payment_id' => $data['pf_payment_id'] ?? null,
                'amount_gross' => $data['amount_gross'] ?? null,
                'payable_type' => $payment->payable_type,
                'payable_id' => $payment->payable_id,
            ]);
            $reopenedFromCancelled = true;
        }

        if (! $reopenedFromCancelled
            && $pfPaymentStatus === 'COMPLETE'
            && ! $this->itnAmountMatchesPayment($payment, $data)) {
            Log::warning('PayFast ITN amount does not match the pending payment', [
                'm_payment_id' => $payment->m_payment_id,
                'expected' => $payment->amount,
                'amount_gross' => $data['amount_gross'] ?? null,
            ]);

            return response('INVALID', 400)->header('Content-Type', 'text/plain');
        }

        $settlement = Payment::settlementFromItn($data);
        $extraResponse = [];
        if ($sandboxOverride) {
            $extraResponse['sandbox_override'] = true;
        }
        if ($reopenedFromCancelled) {
            $extraResponse['reopened_from_cancelled'] = true;
        }
        $payment->update([
            'gateway_payment_id' => $data['pf_payment_id'] ?? null,
            'gateway_response' => array_merge($data, $extraResponse),
            'status' => $pfPaymentStatus === 'COMPLETE' ? 'completed' : 'failed',
            'paid_at' => $pfPaymentStatus === 'COMPLETE' ? now() : null,
            'amount_gross' => $settlement['gross'],
            'amount_fee' => $settlement['fee'],
            'amount_net' => $settlement['net'],
        ]);

        if ($pfPaymentStatus === 'COMPLETE') {
            $this->handleSuccessfulPayment($payment);
        } else {
            $this->accountCredits->releaseReservationForPayment($payment);
        }

        Log::info('PayFast ITN processed', [
            'm_payment_id' => $payment->m_payment_id,
            'status' => $payment->status,
            'sandbox_override' => $sandboxOverride,
            'reopened_from_cancelled' => $reopenedFromCancelled,
        ]);

        return response('OK', 200)->header('Content-Type', 'text/plain');
    }

    /**
     * Sandbox-only safety net when PayFast's signature string doesn't match ours
     * but the notification is clearly for our pending payment.
     */
    private function sandboxItnMatchesPendingPayment(array $data): bool
    {
        if (($data['payment_status'] ?? '') !== 'COMPLETE') {
            return false;
        }

        $payment = Payment::where('m_payment_id', $data['m_payment_id'] ?? '')->first();
        if (! $payment || ! $payment->isPending()) {
            return false;
        }

        if (! isset($data['amount_gross'])) {
            return false;
        }

        return $this->itnAmountMatchesPayment($payment, $data);
    }

    private function itnAmountMatchesPayment(Payment $payment, array $data): bool
    {
        if (! isset($data['amount_gross']) || $data['amount_gross'] === '') {
            return false;
        }

        return abs((float) $data['amount_gross'] - (float) $payment->amount) < 0.011;
    }

    public function joinMembership(Request $request): RedirectResponse
    {
        $payer = $request->user();
        $user = $this->resolveManagedSubject($payer, $request->input('for_user'));

        $existing = Membership::where('user_id', $user->id)->latest()->first();
        $isEarlyRenewal = $existing && $existing->isWithinRenewalWindow();

        if ($existing && $existing->isActiveMember() && ! $isEarlyRenewal) {
            return redirect()->route('my-membership', $this->membershipPageParams($user, $payer))
                ->with('info', 'You already have an active membership.');
        }

        if (! $this->payFastService->isEnabled()) {
            return redirect()->route('dashboard')
                ->with('error', 'Online payments are not currently available. Please contact the administrator.');
        }

        // Age-gated pricing: without a DOB we can't decide between Adult,
        // Junior, and Senior tiers. Bounce them to set it first rather than
        // silently defaulting to Adult (R850) for a shooter who should pay
        // R150 as a junior.
        if (! $user->date_of_birth) {
            $target = $user->id === $payer->id
                ? route('profile')
                : route('family.edit', $user);
            $message = $user->id === $payer->id
                ? 'Please set your date of birth before applying for membership so we can offer the correct rate.'
                : 'Please set '.$user->name."'s date of birth before applying for membership so we can offer the correct rate.";

            return redirect()->to($target)->with('error', $message);
        }

        $validated = $request->validate([
            'fee_tier_id' => [
                'nullable',
                Rule::exists('membership_fee_tiers', 'id')->where('is_active', true),
                function (string $attribute, mixed $value, \Closure $fail) use ($user) {
                    if ($value !== null && ! MembershipFeeTier::isTierAllowedForUser((int) $value, $user)) {
                        $fail('The selected tier is not available for the applicant\'s age.');
                    }
                },
            ],
        ]);

        $tier = isset($validated['fee_tier_id'])
            ? MembershipFeeTier::find($validated['fee_tier_id'])
            : MembershipFeeTier::preferredForUser($user);

        // Nothing the user qualifies for — every active tier was age-gated
        // out. Kick back to the picker with a clear message rather than
        // charging R0 on the fallback and silently activating them.
        if (! $tier) {
            return redirect()->route('my-membership', $this->membershipPageParams($user, $payer))
                ->with('error', 'No membership tier is currently available for the applicant. Please contact the administrator.');
        }

        $fee = $this->resolveFee($tier);

        if ($isEarlyRenewal) {
            // Keep the membership active on its current dates until PayFast
            // confirms — only remember the chosen tier for the renewal.
            $existing->update([
                'membership_type' => 'paid',
                'fee_tier_id' => $tier->id,
            ]);
            $membership = $existing;
        } elseif ($existing) {
            // Someone paying a fee tier is a paying member by definition — always
            // promote the type, even when the row started life as a `free` stub
            // (guest shooter created by a sponsor) or inherited the old `free`
            // default. Without this the record stays "Type: Free" after payment
            // and gets billed as a non-member on future match entries.
            //
            // DO NOT touch start_date / expiry_date here. Overwriting them to
            // "today → today + 12mo" before PayFast confirms the payment
            // retroactively drops every score the shooter earned under the
            // old paid window, because MembershipObserver treats a forward-
            // shifted start_date as a demotion and re-evaluates every past
            // score. If the shooter opens checkout, closes the tab, and
            // never pays, their historical scores stay intact. The new window
            // is written in handleSuccessfulPayment() once the ITN lands —
            // see the matching comment there.
            $existing->update([
                'membership_type' => 'paid',
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'fee_tier_id' => $tier->id,
            ]);
            $membership = $existing;
        } else {
            // Leave expiry_date null on a fresh pending row. Stamping it on
            // checkout — before PayFast confirms — makes membershipStatus()
            // read the row as Active, which hides the Pay Now button on
            // /my-membership and makes joinMembership bounce the shooter
            // with "You already have an active membership". The ITN handler
            // in handleSuccessfulPayment() writes the correct window once
            // payment lands. (Same reasoning as the existing-row branch
            // above; reproduced by SAPRF 2160, 2026-11-24.)
            $membership = Membership::create([
                'user_id' => $user->id,
                'saprf_number' => Membership::nextSaprfNumber(),
                'membership_type' => 'paid',
                'fee_tier_id' => $tier->id,
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'start_date' => now()->toDateString(),
            ]);
        }

        $payment = Payment::create([
            'payable_type' => Membership::class,
            'payable_id' => $membership->id,
            'user_id' => $payer->id,
            'amount' => $fee,
            'm_payment_id' => Payment::generateReference('MEM'),
        ]);

        $this->auditLogService->log(
            $payer,
            $isEarlyRenewal ? 'membership.self_service_renew' : 'membership.self_service_join',
            'Membership',
            $membership->id,
            null,
            [
                'membership_id' => $membership->id,
                'amount' => $fee,
                'fee_tier_id' => $tier->id,
                'fee_tier' => $tier->name,
                'for_user_id' => $user->id,
                'early_renewal' => $isEarlyRenewal,
            ],
        );

        return redirect()->route('payments.redirect', $payment);
    }

    public function payMembership(Request $request, Membership $membership): RedirectResponse
    {
        $user = $request->user();

        $mayPay = $membership->user_id === $user->id
            || $user->findManagedAccount($membership->user_id) !== null
            || $user->hasRole(['owner', 'admin']);

        if (! $mayPay) {
            abort(403);
        }

        if ($membership->payment_status === 'paid') {
            $subject = $membership->user ?? $user;

            return redirect()->route('my-membership', $this->membershipPageParams($subject, $user))
                ->with('info', 'This membership is already paid.');
        }

        if (! $this->payFastService->isEnabled()) {
            return redirect()->back()
                ->with('error', 'Online payments are not currently available.');
        }

        $fee = $this->resolveFee($membership->feeTier ?? MembershipFeeTier::defaultTier());

        $payment = Payment::create([
            'payable_type' => Membership::class,
            'payable_id' => $membership->id,
            'user_id' => $user->id,
            'amount' => $fee,
            'm_payment_id' => Payment::generateReference('MEM'),
        ]);

        return redirect()->route('payments.redirect', $payment);
    }

    public function payRegistration(Request $request, MatchRegistration $registration): RedirectResponse
    {
        $user = $request->user();

        // Any authenticated member may pay an outstanding registration.
        // Sponsors picked up from the search endpoint land here for
        // someone else's entry — the receipt still ties back to the payer.
        if ($registration->registration_status === 'cancelled') {
            return redirect()->route('registrations.show', $registration)
                ->with('error', 'This registration has been cancelled and can no longer be paid.');
        }

        if ($registration->payment_status === 'paid') {
            return redirect()->route('registrations.show', $registration)
                ->with('info', 'This registration is already paid.');
        }

        if ($registration->mustChooseDivision()) {
            return redirect()->route('registrations.show', $registration)
                ->with('error', 'Choose your division before paying. Payment is still required.');
        }

        $fee = (float) $registration->fee_amount;

        if ($fee <= 0) {
            return redirect()->route('registrations.show', $registration)
                ->with('info', 'This registration has no fee to pay.');
        }

        $preview = $this->accountCredits->preview($user, $registration);

        if ($preview['credit'] > 0) {
            if ($preview['card'] > 0 && ! $this->payFastService->isEnabled()) {
                return redirect()->back()
                    ->with('error', 'Online payments are not currently available. Your entry credit does not cover the full fee.');
            }

            $payment = $this->accountCredits->applyToRegistrationPayment($user, $registration);

            if ($payment->isCompleted()) {
                $this->handleSuccessfulPayment($payment);

                return redirect()->route('registrations.show', $registration)
                    ->with('success', 'Entry paid with your account credit (R '.number_format($preview['credit'], 2).').');
            }

            return redirect()->route('payments.redirect', $payment);
        }

        if (! $this->payFastService->isEnabled()) {
            return redirect()->back()
                ->with('error', 'Online payments are not currently available.');
        }

        // Reuse a pending payment only if it belongs to the same payer —
        // PayFast's m_payment_id is single-use and the receipt is emailed to
        // the account on the payment row, so a sponsor must never inherit
        // another member's pending checkout.
        $payment = Payment::where('payable_type', MatchRegistration::class)
            ->where('payable_id', $registration->id)
            ->where('status', 'pending')
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        if ($payment && (float) $payment->amount !== $fee) {
            $payment->update(['status' => 'cancelled']);
            $payment = null;
        }

        if (! $payment) {
            $payment = Payment::create([
                'payable_type' => MatchRegistration::class,
                'payable_id' => $registration->id,
                'user_id' => $user->id,
                'amount' => $fee,
                'm_payment_id' => Payment::generateReference('REG'),
            ]);
        }

        return redirect()->route('payments.redirect', $payment);
    }

    /**
     * Price for a membership fee tier, falling back to the legacy global
     * annual fee setting when no tier is configured (fresh installs, etc.).
     */
    private function resolveFee(?MembershipFeeTier $tier): float
    {
        if ($tier) {
            return (float) $tier->price;
        }

        return (float) app(SettingsService::class)->get('annual_membership_fee', 500);
    }

    private function handleSuccessfulPayment(Payment $payment): void
    {
        $creditUsed = $this->accountCredits->captureReservationForPayment($payment);
        $payable = $payment->payable;

        if ($payable instanceof MatchRegistration) {
            $payable->update([
                'payment_status' => 'paid',
                'registration_status' => $payable->registration_status === 'pending' ? 'confirmed' : $payable->registration_status,
            ]);

            $carriedGatewayFee = $this->accountCredits->carriedGatewayFeeForPayment($payment);
            if ($payment->amount_fee !== null || $carriedGatewayFee > 0) {
                $payable->applyActualGatewayFee((float) $payment->amount_fee + $carriedGatewayFee);
            }

            $this->auditLogService->log(
                $payment->user,
                'registration.payment.completed',
                'MatchRegistration',
                $payable->id,
                ['payment_status' => 'unpaid'],
                [
                    'payment_status' => 'paid',
                    'payment_id' => $payment->id,
                    'gateway' => $payment->gateway,
                    'account_credit' => $creditUsed,
                    'gateway_fee' => $payment->amount_fee,
                    'gateway_fee_carried' => $carriedGatewayFee,
                    'amount_net' => $payment->amount_net,
                ],
            );

            FinancialTransaction::create([
                'type' => 'payment',
                'source_type' => 'match_registration',
                'source_id' => $payable->id,
                'user_id' => $payment->user_id,
                'amount' => $payment->amount,
                'description' => $payment->gateway === 'account_credit'
                    ? 'Match registration paid from account credit'
                    : 'Match registration payment via PayFast',
                'meta' => [
                    'payment_id' => $payment->id,
                    'm_payment_id' => $payment->m_payment_id,
                    'gateway_payment_id' => $payment->gateway_payment_id,
                    'match_id' => $payable->match_id,
                    'amount_gross' => $payment->amount_gross,
                    'amount_fee' => $payment->amount_fee,
                    'amount_net' => $payment->amount_net,
                ],
            ]);

            if ($payment->user) {
                try {
                    $payment->user->notify(new PaymentReceivedNotification($payment, 'registration'));
                } catch (\Throwable $e) {
                    Log::warning('Failed to send registration payment notification', ['error' => $e->getMessage()]);
                }

                // If a sponsor paid for someone else's entry, let the shooter
                // know their spot is now covered — the standard payment
                // receipt above only reaches the sponsor.
                if ($payable->user && $payment->user_id !== $payable->user_id) {
                    try {
                        $payable->user->notify(
                            new SponsoredEntryPaidNotification($payable, $payment, $payment->user)
                        );
                    } catch (\Throwable $e) {
                        Log::warning('Failed to send sponsored entry paid notification', ['error' => $e->getMessage()]);
                    }
                }
            }
        }

        if ($payable instanceof Membership) {
            // Defensively re-assert `membership_type = paid`. `joinMembership`
            // already flips it, but records that reached this point via a
            // different route (e.g. `payMembership` on an old membership that
            // predates the join-time fix, or a legacy `free` stub) would
            // otherwise stay classified as non-members after a successful
            // R-something payment.
            $payable->loadMissing('feeTier');

            // Early renewal: membership stayed active/paid while checkout ran.
            // Stack the new year onto the current expiry so unused days are kept.
            $isEarlyRenewal = $payable->payment_status === 'paid'
                && $payable->status === 'active'
                && $payable->expiry_date
                && $payable->expiry_date->copy()->startOfDay()->gte(now()->startOfDay());

            $updates = [
                'membership_type' => 'paid',
                'payment_status' => 'paid',
                'status' => 'active',
            ];

            if ($isEarlyRenewal) {
                $updates['expiry_date'] = $payable->computeRenewedExpiryDate()->toDateString();
            } else {
                // Fresh join or renewal of a lapsed/expired membership. The
                // new paid window is written HERE on confirmed payment, not
                // in joinMembership when checkout opened — see the comment
                // there. Stamping it on checkout caused a stalled payment
                // to silently drop every score the shooter earned under
                // the old paid window.
                //
                // Only move expiry_date forward. Preserve the historical
                // start_date on an existing membership so prior scores
                // inside the old paid period keep counting; only stamp
                // start_date = today when the row has no history at all
                // (brand-new signup).
                $months = $payable->feeTier?->duration_months ?? 12;
                $updates['expiry_date'] = now()->startOfDay()->addMonths($months)->toDateString();
                if (! $payable->start_date) {
                    $updates['start_date'] = now()->toDateString();
                }
            }

            $payable->update($updates);

            $membershipPayment = MembershipPayment::create([
                'membership_id' => $payable->id,
                'amount' => $payment->amount,
                'gateway_fee' => $payment->amount_fee,
                'payment_date' => now()->toDateString(),
                'payment_reference' => $payment->m_payment_id,
                'payment_method' => 'payfast',
                'status' => 'confirmed',
                'notes' => 'Online payment via PayFast (PF ID: '.$payment->gateway_payment_id.')',
            ]);

            $this->auditLogService->log(
                $payment->user,
                'membership.payment.completed',
                'Membership',
                $payable->id,
                ['payment_status' => $payable->getOriginal('payment_status')],
                ['payment_status' => 'paid', 'payment_id' => $payment->id],
            );

            FinancialTransaction::create([
                'type' => 'payment',
                'source_type' => 'membership',
                'source_id' => $payable->id,
                'user_id' => $payment->user_id,
                'amount' => $payment->amount,
                'description' => 'Membership payment via PayFast',
                'meta' => [
                    'payment_id' => $payment->id,
                    'm_payment_id' => $payment->m_payment_id,
                    'gateway_payment_id' => $payment->gateway_payment_id,
                    'saprf_number' => $payable->saprf_number,
                    'amount_gross' => $payment->amount_gross,
                    'amount_fee' => $payment->amount_fee,
                    'amount_net' => $payment->amount_net,
                ],
            ]);

            if ($payment->user) {
                try {
                    $payment->user->notify(new MembershipConfirmedNotification($payable, $membershipPayment));
                    $payment->user->notify(new PaymentReceivedNotification($payment, 'membership'));
                } catch (\Throwable $e) {
                    Log::warning('Failed to send membership confirmation notification', ['error' => $e->getMessage()]);
                }
            }
        }

        app(FinancialService::class)->clearCache();
    }
}
