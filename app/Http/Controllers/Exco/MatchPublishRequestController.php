<?php

namespace App\Http\Controllers\Exco;

use App\Enums\MatchPublishStatus;
use App\Http\Controllers\Controller;
use App\Models\MatchEvent;
use App\Navigation\SidebarMenu;
use App\Notifications\MatchPublishApprovedNotification;
use App\Notifications\MatchPublishRejectedNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\View\View;

/**
 * ExCo workspace for MD publish requests.
 *
 * Index: everything currently `publish_status = pending`, with just
 * enough context for the approver to click Approve / Reject from this
 * page (match name, submitter, date, venue, fees). Deeper editing
 * lives in the match workspace — approvers link through when they
 * need the fuller picture.
 *
 * Approve: flips the request to `approved`, moves the match to
 * `open` (via the same column sync the rest of the workspace uses),
 * stamps the decider + time, and emails the submitter.
 *
 * Reject: flips the request to `rejected`, records the reason, leaves
 * the match as `draft`, and emails the submitter with the reason so
 * they can fix it and resubmit without having to log in first.
 */
class MatchPublishRequestController extends Controller
{
    public function index(): View
    {
        $requests = MatchEvent::query()
            ->where('publish_status', MatchPublishStatus::Pending)
            ->with(['publishRequester', 'province'])
            ->orderBy('publish_requested_at')
            ->get();

        SidebarMenu::clearBadge('match_publish_requests');

        return view('exco.match-publish-requests.index', [
            'requests' => $requests,
        ]);
    }

    public function approve(Request $request, MatchEvent $match): RedirectResponse
    {
        $this->authorize('decidePublishRequest', $match);

        if ($match->publish_status !== MatchPublishStatus::Pending) {
            return redirect()->route('exco.match-publish-requests.index')
                ->with('error', 'That match is not waiting for approval.');
        }

        $submitter = $match->publishDecisionRecipient();

        $match->fill([
            'publish_status' => MatchPublishStatus::Approved,
            'publish_decided_by' => $request->user()->id,
            'publish_decided_at' => now(),
            'publish_rejection_reason' => null,
            'status' => 'open',
            // The `saving` hook keeps `published` in sync with status.
        ])->save();

        if ($submitter) {
            Notification::send(
                $submitter,
                new MatchPublishApprovedNotification($match, $request->user()),
            );
        }

        SidebarMenu::clearBadge('match_publish_requests');

        return redirect()->route('exco.match-publish-requests.index')
            ->with('success', 'Approved. '.$match->name.' is now open for entries.');
    }

    public function reject(Request $request, MatchEvent $match): RedirectResponse
    {
        $this->authorize('decidePublishRequest', $match);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:4', 'max:500'],
        ]);

        if ($match->publish_status !== MatchPublishStatus::Pending) {
            return redirect()->route('exco.match-publish-requests.index')
                ->with('error', 'That match is not waiting for approval.');
        }

        $submitter = $match->publishDecisionRecipient();

        $match->fill([
            'publish_status' => MatchPublishStatus::Rejected,
            'publish_decided_by' => $request->user()->id,
            'publish_decided_at' => now(),
            'publish_rejection_reason' => $validated['reason'],
            // Status stays `draft`.
        ])->save();

        if ($submitter) {
            Notification::send(
                $submitter,
                new MatchPublishRejectedNotification($match, $request->user(), $validated['reason']),
            );
        }

        SidebarMenu::clearBadge('match_publish_requests');

        return redirect()->route('exco.match-publish-requests.index')
            ->with('success', 'Rejected. The MD has been notified with your reason.');
    }
}
