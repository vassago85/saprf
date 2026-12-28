<?php

namespace App\Console\Commands;

use App\Enums\AnnouncementCategory;
use App\Enums\AnnouncementPriority;
use App\Enums\AnnouncementRetention;
use App\Enums\AnnouncementStatus;
use App\Enums\AudienceMode;
use App\Enums\AudienceType;
use App\Enums\DeliveryChannel;
use App\Enums\DeliveryStatus;
use App\Jobs\DispatchAnnouncementJob;
use App\Jobs\SendAnnouncementChunkJob;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\AnnouncementRecipient;
use App\Models\User;
use App\Services\Announcements\AudienceResolver;
use App\Services\GuestShooterService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One-off Chairman notice for the 2027 season (28 December 2026).
 *
 * Audience is every user with a membership row: paid members
 * (including lapsed and expired) plus free / non-member accounts.
 * The portal "Everyone" rule leaves free members out, so this
 * command adds a Free membership-type include as well.
 *
 * Placeholder import and managed-junior mailboxes are left off the
 * send: those addresses are not real inboxes. Members who already
 * have a recipient row from the portal send stay on that list.
 *
 * If the portal already published "Important information - 2027",
 * this command keeps that row, formats the body, and emails members
 * who were not on the original recipient list. It also resumes any
 * mail or push delivery that is still waiting, including an original
 * send that froze recipients and never handed them to the queue.
 * Anyone whose delivery already left the queue is not mailed again.
 *
 * Idempotent by stable title. Do not wire this into the Docker
 * entrypoint — run it once after the image that contains this
 * command is deployed:
 *
 *   docker exec saprf-app php artisan saprf:send-important-information-2027 --force
 */
class SendImportantInformation2027Command extends Command
{
    /**
     * Stable title used for the idempotency guard. Matches the notice
     * already published on the portal so a second send cannot create
     * a duplicate announcement.
     */
    public const NOTICE_TITLE = 'Important information - 2027';

    protected $signature = 'saprf:send-important-information-2027
        {--force : Skip the confirmation prompt}';

    protected $description = 'Email every SAPRF member, including free members, the Chairman\'s 2027 important-information notice (idempotent).';

    public function handle(AudienceResolver $resolver): int
    {
        $chair = $this->chair();
        if (! $chair) {
            return self::FAILURE;
        }

        $existing = Announcement::query()
            ->where('title', self::NOTICE_TITLE)
            ->where('status', '!=', AnnouncementStatus::Cancelled)
            ->first();

        $this->line("Sending as {$chair->name} (Chair) to every member, including lapsed accounts and free members.");

        if (! $this->option('force') && ! $this->confirm('Email the Chairman\'s 2027 important-information notice to every member, including free members, now?')) {
            $this->warn('Nothing sent.');

            return self::FAILURE;
        }

        if (! $existing) {
            $announcement = $this->createDraft($chair);
            $this->sendFiltered($announcement, $resolver);
            $this->info("Sent \"{$announcement->title}\" to every member, including free members.");

            return self::SUCCESS;
        }

        if ($existing->isRetracted()) {
            $this->error("\"{$existing->title}\" (#{$existing->id}) was retracted. Nothing sent.");

            return self::FAILURE;
        }

        $existing->forceFill([
            'body' => self::formattedBody(),
            'priority' => AnnouncementPriority::High,
            'retention' => AnnouncementRetention::Permanent,
            'deliver_via' => $this->deliverVia(),
        ])->save();

        $this->ensureBroadcastAudience($existing);

        if ($existing->status === AnnouncementStatus::Sending || $existing->status->isEditable()) {
            if ($this->sendFiltered($existing->fresh(), $resolver)) {
                $this->info("Sent \"{$existing->title}\" to every member, including free members.");

                return self::SUCCESS;
            }

            $existing->refresh();
        }

        $this->ensureOutboundDeliveriesForExistingRecipients($existing->fresh(), $resolver);

        $added = $this->addMissingEveryoneRecipients($existing->fresh(), $resolver);
        $pending = $this->pendingOutboundUserIds($existing->fresh());
        $toDispatch = $added->merge($pending)->unique()->values();

        if ($toDispatch->isEmpty()) {
            $this->info("Already {$existing->status->value}: \"{$existing->title}\" (#{$existing->id}). Every available member, including free members, is already on the recipient list. Body formatted. Nothing re-mailed.");

            return self::SUCCESS;
        }

        $this->dispatchMissingDeliveries($existing->fresh(), $toDispatch);

        if ($added->isEmpty()) {
            $this->info("Resumed queued mail for {$toDispatch->count()} member(s) on \"{$existing->title}\" (#{$existing->id}).");
        } else {
            $this->info("Emailed {$added->count()} additional member(s) who were missing from \"{$existing->title}\" (#{$existing->id}).");
        }

        return self::SUCCESS;
    }

    public static function formattedBody(): string
    {
        return <<<'MD'
Dear Shooters

With our selection year approaching for Centre-fire next year and the IPRF rimfire World Championship which will be held from **September 6–12, 2027**, at the EHUNT Shooting Center in Švenčionys, Lithuania, will make 2027 an exciting year for all our SAPRF shooters.

## Rimfire

Our Rimfire needs to prepare for a very challenging IPRF World Championship, the same and even more challenging as what we have experienced in 2025.

## Centre-fire

Centre-fire will go through a very tough selection year with various 2 day matches as well as strenuous 1 day 10 stage matches. We will obviously prepare our shooters for the 2028 IPRF World Cup in South Africa during our selection year and during the first half of 2028.

## PRS Pro series

Pieter Neethling is now representing the PRS Pro series in South Africa, which is the USA brand of PRS shooting with direct affiliation to the USA. Shooting various Pro series matches (at least 1 in USA) will allow you to be invited to the USA PRS finale. This was run under SAPRF in the past, but is now a total separate entity with no affiliation to SAPRF.

## SAPRF and Protea colours

SAPRF will continue without any interruption or any changes to our shooting sport and will continue shooting SAPRF matches as before in centre-fire and rimfire and select and award Protea colours for the shooters that will represent South Africa at the IPRF World championship. Any shooter can shoot both, but SAPRF is the only body that will be able to select and award Protea Colours to shooters that represent South Africa. SAPRF hope to produce many more world class shooters that will represent South Africa at the IPRF world champs.

May you all have a prosperous 2027, with good health and a wonderful competitive shooting year ahead.

Kindest regards

**Andries Lategan**
Chairman-SAPRF
MD;
    }

    private function chair(): ?User
    {
        $chair = User::role('chair')->orderBy('id')->first();
        if ($chair) {
            return $chair;
        }

        $byPosition = User::query()
            ->whereRaw('LOWER(TRIM(exco_position)) IN (?, ?, ?)', ['chair', 'chairman', 'chairperson'])
            ->first();

        $this->error($byPosition
            ? "{$byPosition->name} ({$byPosition->email}) is ExCo Chair by position but does not have the Chair role. Give them the Chair role under Users, then run this again."
            : 'No Chair account found. This notice has to be sent by the Chair.');

        return null;
    }

    private function createDraft(User $chair): Announcement
    {
        $announcement = Announcement::create([
            'title' => self::NOTICE_TITLE,
            'body' => self::formattedBody(),
            'category' => AnnouncementCategory::Announcement,
            'retention' => AnnouncementRetention::Permanent,
            'priority' => AnnouncementPriority::High,
            'requires_acknowledgement' => false,
            'deliver_via' => $this->deliverVia(),
            'status' => AnnouncementStatus::Draft,
            'created_by' => $chair->id,
        ]);

        $this->ensureBroadcastAudience($announcement);

        return $announcement;
    }

    /**
     * @return list<string>
     */
    private function deliverVia(): array
    {
        return [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ];
    }

    private function ensureBroadcastAudience(Announcement $announcement): void
    {
        $hasEveryone = $announcement->audiences()
            ->where('type', AudienceType::All)
            ->where('mode', AudienceMode::Include)
            ->exists();

        if (! $hasEveryone) {
            $announcement->audiences()->create([
                'type' => AudienceType::All,
                'mode' => AudienceMode::Include,
                'value' => [],
            ]);
        }

        $hasFreeMembers = $announcement->audiences()
            ->where('type', AudienceType::MembershipType)
            ->where('mode', AudienceMode::Include)
            ->get()
            ->contains(fn ($rule) => ($rule->value['membership_type'] ?? null) === 'free');

        if (! $hasFreeMembers) {
            $announcement->audiences()->create([
                'type' => AudienceType::MembershipType,
                'mode' => AudienceMode::Include,
                'value' => ['membership_type' => 'free'],
            ]);
        }
    }

    private function sendFiltered(Announcement $announcement, AudienceResolver $resolver): bool
    {
        $userIds = $this->broadcastUserIds($announcement->fresh(), $resolver);
        $frozen = false;

        DB::transaction(function () use ($announcement, $userIds, &$frozen) {
            $locked = Announcement::query()
                ->whereKey($announcement->id)
                ->lockForUpdate()
                ->firstOrFail();

            // A due scheduled notice can already have ResolveAudienceJob
            // queued. If that job finished first, keep its snapshot and
            // let the gap-fill path add anyone the portal send missed.
            if ($locked->status === AnnouncementStatus::Sent) {
                return;
            }

            $locked->forceFill([
                'status' => AnnouncementStatus::Sending,
                'published_at' => $locked->published_at ?? now(),
            ])->save();

            foreach ($userIds as $userId) {
                $recipient = AnnouncementRecipient::firstOrCreate([
                    'announcement_id' => $locked->id,
                    'user_id' => $userId,
                ]);

                $this->seedDeliveryRow($recipient, DeliveryChannel::Database, markSent: true);

                if ($locked->deliversVia(DeliveryChannel::Mail)) {
                    $this->seedDeliveryRow($recipient, DeliveryChannel::Mail);
                }

                if ($locked->deliversVia(DeliveryChannel::WebPush)) {
                    $this->seedDeliveryRow($recipient, DeliveryChannel::WebPush);
                }
            }

            $locked->forceFill([
                'status' => AnnouncementStatus::Sent,
                'sent_at' => $locked->sent_at ?? now(),
                'recipient_count' => $userIds->count(),
            ])->save();

            $frozen = true;
        });

        if (! $frozen) {
            return false;
        }

        DispatchAnnouncementJob::dispatch($announcement->id);

        return true;
    }

    /**
     * A portal send can freeze recipients under a narrower deliver_via
     * than this command enables. Existing members with a real inbox
     * still need mail or push rows, without creating a second send for
     * a channel that already left the queue.
     */
    private function ensureOutboundDeliveriesForExistingRecipients(Announcement $announcement, AudienceResolver $resolver): void
    {
        $eligible = $this->broadcastUserIds($announcement, $resolver);

        if ($eligible->isEmpty()) {
            return;
        }

        $recipients = $announcement->recipients()
            ->whereIn('user_id', $eligible)
            ->get();

        foreach ($recipients as $recipient) {
            $this->seedDeliveryRow($recipient, DeliveryChannel::Database, markSent: true);

            if ($announcement->deliversVia(DeliveryChannel::Mail)) {
                $this->seedDeliveryRow($recipient, DeliveryChannel::Mail);
            }

            if ($announcement->deliversVia(DeliveryChannel::WebPush)) {
                $this->seedDeliveryRow($recipient, DeliveryChannel::WebPush);
            }
        }
    }

    /**
     * Add members who belong on the broadcast list but were not frozen
     * when the portal send ran. That list is Everyone plus free
     * members with a real inbox. Existing recipient rows stay
     * untouched so nobody is mailed twice.
     *
     * @return Collection<int, int>
     */
    private function addMissingEveryoneRecipients(Announcement $announcement, AudienceResolver $resolver): Collection
    {
        $everyone = $this->broadcastUserIds($announcement, $resolver);
        $already = $announcement->recipients()->pluck('user_id')->map(fn ($id) => (int) $id);
        $missing = $everyone->diff($already)->values();

        if ($missing->isEmpty()) {
            return $missing;
        }

        DB::transaction(function () use ($announcement, $missing) {
            foreach ($missing as $userId) {
                $recipient = AnnouncementRecipient::firstOrCreate([
                    'announcement_id' => $announcement->id,
                    'user_id' => $userId,
                ]);

                $this->seedDeliveryRow($recipient, DeliveryChannel::Database, markSent: true);

                if ($announcement->deliversVia(DeliveryChannel::Mail)) {
                    $this->seedDeliveryRow($recipient, DeliveryChannel::Mail);
                }

                if ($announcement->deliversVia(DeliveryChannel::WebPush)) {
                    $this->seedDeliveryRow($recipient, DeliveryChannel::WebPush);
                }
            }

            $announcement->forceFill([
                'recipient_count' => $announcement->recipients()->count(),
            ])->save();
        });

        return $missing;
    }

    /**
     * Recipient rows alone do not mean the mail went out. A retry
     * resumes every member whose mail or push is still waiting,
     * including the original fan-out if that dispatcher never ran.
     *
     * @return Collection<int, int>
     */
    private function pendingOutboundUserIds(Announcement $announcement): Collection
    {
        return AnnouncementRecipient::query()
            ->where('announcement_id', $announcement->id)
            ->whereHas('deliveries', function ($query) {
                $query->whereIn('channel', [DeliveryChannel::Mail, DeliveryChannel::WebPush])
                    ->whereIn('status', [DeliveryStatus::Queued, DeliveryStatus::Sending]);
            })
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    /**
     * @return Collection<int, int>
     */
    private function broadcastUserIds(Announcement $announcement, AudienceResolver $resolver): Collection
    {
        $ids = $resolver->resolve($announcement->audiences()->get());

        if ($ids->isEmpty()) {
            return $ids;
        }

        return User::query()
            ->whereIn('id', $ids)
            ->get(['id', 'email'])
            ->filter(fn (User $user) => $this->hasAvailableEmail($user))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->sort()
            ->values();
    }

    private function hasAvailableEmail(User $user): bool
    {
        $email = strtolower(trim((string) $user->email));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        if (str_ends_with($email, '@'.GuestShooterService::PLACEHOLDER_EMAIL_DOMAIN)) {
            return false;
        }

        return ! str_ends_with($email, '@managed.saprf.co.za');
    }

    /**
     * @param  Collection<int, int>  $userIds
     */
    private function dispatchMissingDeliveries(Announcement $announcement, Collection $userIds): void
    {
        foreach ([DeliveryChannel::Mail, DeliveryChannel::WebPush] as $channel) {
            if (! $announcement->deliversVia($channel)) {
                continue;
            }

            foreach ($userIds->chunk(DispatchAnnouncementJob::CHUNK_SIZE) as $chunk) {
                SendAnnouncementChunkJob::dispatch(
                    $announcement->id,
                    $channel->value,
                    $chunk->values()->all(),
                );
            }
        }
    }

    private function seedDeliveryRow(
        AnnouncementRecipient $recipient,
        DeliveryChannel $channel,
        bool $markSent = false,
    ): AnnouncementDelivery {
        return AnnouncementDelivery::firstOrCreate(
            [
                'announcement_recipient_id' => $recipient->id,
                'channel' => $channel,
            ],
            [
                'status' => $markSent ? DeliveryStatus::Sent : DeliveryStatus::Queued,
                'sent_at' => $markSent ? now() : null,
            ],
        );
    }
}
