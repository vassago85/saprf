<?php

use App\Console\Commands\SendImportantInformation2027Command;
use App\Enums\AnnouncementCategory;
use App\Enums\AnnouncementPriority;
use App\Enums\AnnouncementRetention;
use App\Enums\AnnouncementStatus;
use App\Enums\AudienceMode;
use App\Enums\AudienceType;
use App\Enums\DeliveryChannel;
use App\Enums\DeliveryStatus;
use App\Jobs\DispatchScheduledAnnouncementsJob;
use App\Jobs\ResolveAudienceJob;
use App\Jobs\SendAnnouncementChunkJob;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\AnnouncementRecipient;
use App\Models\Membership;
use App\Models\User;
use App\Notifications\Channels\WebPushChannel;
use App\Notifications\FederationAnnouncementNotification;
use App\Services\Announcements\AnnouncementPublisher;
use App\Services\SettingsService;
use Illuminate\Bus\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

it('emails every member the formatted 2027 Chairman notice once, including lapsed accounts and free members', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $lapsed = User::factory()->create();
    Membership::create([
        'user_id' => $lapsed->id,
        'saprf_number' => 'L-2027',
        'membership_type' => 'paid',
        'status' => 'expired',
        'payment_status' => 'paid',
        'start_date' => now()->subYears(2)->toDateString(),
        'expiry_date' => now()->subMonth()->toDateString(),
    ]);

    $free = User::factory()->create();
    Membership::create([
        'user_id' => $free->id,
        'saprf_number' => 'F-2027',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $placeholder = User::factory()->create(['email' => 'stub.member@import.saprf.local']);
    Membership::create([
        'user_id' => $placeholder->id,
        'saprf_number' => 'F-STUB',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $junior = User::factory()->create([
        'email' => 'managed-junior-ab12cd@managed.saprf.co.za',
        'is_managed_account' => true,
        'parent_id' => $free->id,
    ]);
    Membership::create([
        'user_id' => $junior->id,
        'saprf_number' => 'F-JUNIOR',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful();

    $announcement = Announcement::where('title', SendImportantInformation2027Command::NOTICE_TITLE)->firstOrFail();

    expect($announcement->category)->toBe(AnnouncementCategory::Announcement)
        ->and($announcement->retention)->toBe(AnnouncementRetention::Permanent)
        ->and($announcement->priority)->toBe(AnnouncementPriority::High)
        ->and($announcement->requires_acknowledgement)->toBeFalse()
        ->and($announcement->created_by)->toBe($chair->id)
        ->and($announcement->deliver_via)->toEqualCanonicalizing([
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ])
        ->and($announcement->audiences()->pluck('type')->all())->toEqualCanonicalizing([
            AudienceType::All,
            AudienceType::MembershipType,
        ]);

    expect($announcement->body)
        ->toContain('Dear Shooters')
        ->toContain('## Rimfire')
        ->toContain('## Centre-fire')
        ->toContain('## PRS Pro series')
        ->toContain('## SAPRF and Protea colours')
        ->toContain('**Andries Lategan**')
        ->toContain('Chairman-SAPRF');

    expect($announcement->recipients()->where('user_id', $active->id)->exists())->toBeTrue()
        ->and($announcement->recipients()->where('user_id', $lapsed->id)->exists())->toBeTrue()
        ->and($announcement->recipients()->where('user_id', $free->id)->exists())->toBeTrue()
        ->and($announcement->recipients()->where('user_id', $placeholder->id)->exists())->toBeFalse()
        ->and($announcement->recipients()->where('user_id', $junior->id)->exists())->toBeFalse();

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Nothing re-mailed');

    expect(Announcement::where('title', SendImportantInformation2027Command::NOTICE_TITLE)->count())->toBe(1);
});

it('emails only the members missing from an already-sent portal notice', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $lapsed = User::factory()->create();
    Membership::create([
        'user_id' => $lapsed->id,
        'saprf_number' => 'L-GAP',
        'membership_type' => 'paid',
        'status' => 'expired',
        'payment_status' => 'paid',
        'start_date' => now()->subYears(2)->toDateString(),
        'expiry_date' => now()->subMonth()->toDateString(),
    ]);

    $free = User::factory()->create();
    Membership::create([
        'user_id' => $free->id,
        'saprf_number' => 'F-GAP',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $placeholder = User::factory()->create(['email' => 'gap.stub@import.saprf.local']);
    Membership::create([
        'user_id' => $placeholder->id,
        'saprf_number' => 'F-GAP-STUB',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Draft,
        'created_by' => $chair->id,
    ]);

    $announcement->audiences()->create([
        'type' => AudienceType::ActiveMembers,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);

    app(AnnouncementPublisher::class)->sendNow($announcement);

    expect($announcement->fresh()->recipients()->where('user_id', $active->id)->exists())->toBeTrue()
        ->and($announcement->fresh()->recipients()->where('user_id', $lapsed->id)->exists())->toBeFalse()
        ->and($announcement->fresh()->recipients()->where('user_id', $free->id)->exists())->toBeFalse();

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('additional member');

    $announcement->refresh();

    expect($announcement->body)->toContain('## Rimfire')
        ->and($announcement->recipients()->where('user_id', $lapsed->id)->exists())->toBeTrue()
        ->and($announcement->recipients()->where('user_id', $free->id)->exists())->toBeTrue()
        ->and($announcement->recipients()->where('user_id', $placeholder->id)->exists())->toBeFalse()
        ->and($announcement->recipients()->count())->toBe(3);

    $activeRecipient = AnnouncementRecipient::query()
        ->where('announcement_id', $announcement->id)
        ->where('user_id', $active->id)
        ->firstOrFail();

    expect(AnnouncementDelivery::query()
        ->where('announcement_recipient_id', $activeRecipient->id)
        ->where('channel', DeliveryChannel::Mail)
        ->count())->toBe(1);
});

it('refuses to gap-fill a retracted 2027 notice', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $free = User::factory()->create();
    Membership::create([
        'user_id' => $free->id,
        'saprf_number' => 'F-RETRACT',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Draft,
        'created_by' => $chair->id,
    ]);

    $announcement->audiences()->create([
        'type' => AudienceType::ActiveMembers,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);

    app(AnnouncementPublisher::class)->sendNow($announcement);

    $announcement->forceFill([
        'retracted_at' => now(),
        'retracted_by' => $chair->id,
        'retraction_reason' => 'Sent in error — corrected version to follow.',
    ])->save();

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->expectsOutputToContain('retracted')
        ->assertFailed();

    expect($announcement->fresh()->body)->toBe('Dear Shooters')
        ->and($announcement->fresh()->recipients()->where('user_id', $free->id)->exists())->toBeFalse();
});

it('resumes original queued mail when the first send froze recipients but never dispatched', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => SendImportantInformation2027Command::formattedBody(),
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Sent,
        'created_by' => $chair->id,
        'published_at' => now(),
        'sent_at' => now(),
        'recipient_count' => 1,
    ]);

    $announcement->audiences()->create([
        'type' => AudienceType::All,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);
    $announcement->audiences()->create([
        'type' => AudienceType::MembershipType,
        'mode' => AudienceMode::Include,
        'value' => ['membership_type' => 'free'],
    ]);

    $recipient = AnnouncementRecipient::create([
        'announcement_id' => $announcement->id,
        'user_id' => $active->id,
    ]);
    AnnouncementDelivery::create([
        'announcement_recipient_id' => $recipient->id,
        'channel' => DeliveryChannel::Database,
        'status' => DeliveryStatus::Sent,
        'sent_at' => now(),
    ]);
    AnnouncementDelivery::create([
        'announcement_recipient_id' => $recipient->id,
        'channel' => DeliveryChannel::Mail,
        'status' => DeliveryStatus::Queued,
    ]);
    AnnouncementDelivery::create([
        'announcement_recipient_id' => $recipient->id,
        'channel' => DeliveryChannel::WebPush,
        'status' => DeliveryStatus::Queued,
    ]);

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Resumed queued mail');

    Notification::assertSentTo($active, FederationAnnouncementNotification::class);
});

it('emails missing members even when the portal send has frozen recipients but not dispatched yet', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $free = User::factory()->create();
    Membership::create([
        'user_id' => $free->id,
        'saprf_number' => 'F-WINDOW',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Sending,
        'created_by' => $chair->id,
        'published_at' => now(),
    ]);

    $announcement->audiences()->create([
        'type' => AudienceType::ActiveMembers,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);

    app(AnnouncementPublisher::class)->freezeRecipients($announcement);

    expect($announcement->fresh()->status)->toBe(AnnouncementStatus::Sent)
        ->and($announcement->fresh()->recipients()->where('user_id', $free->id)->exists())->toBeFalse();

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful();

    Notification::assertSentTo($active, FederationAnnouncementNotification::class);
    Notification::assertSentTo($free, FederationAnnouncementNotification::class);
    Notification::assertSentToTimes($active, FederationAnnouncementNotification::class, 1);
    Notification::assertSentToTimes($free, FederationAnnouncementNotification::class, 1);
});

it('resumes original mail that is still queued after part of the fan-out finished', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $mailed = User::factory()->create();
    giveActiveMembership($mailed);

    $waiting = User::factory()->create();
    giveActiveMembership($waiting);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => SendImportantInformation2027Command::formattedBody(),
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Sent,
        'created_by' => $chair->id,
        'published_at' => now(),
        'sent_at' => now(),
        'recipient_count' => 2,
    ]);

    $announcement->audiences()->create([
        'type' => AudienceType::All,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);
    $announcement->audiences()->create([
        'type' => AudienceType::MembershipType,
        'mode' => AudienceMode::Include,
        'value' => ['membership_type' => 'free'],
    ]);

    foreach ([$mailed, $waiting] as $user) {
        $recipient = AnnouncementRecipient::create([
            'announcement_id' => $announcement->id,
            'user_id' => $user->id,
        ]);
        AnnouncementDelivery::create([
            'announcement_recipient_id' => $recipient->id,
            'channel' => DeliveryChannel::Database,
            'status' => DeliveryStatus::Sent,
            'sent_at' => now(),
        ]);
        AnnouncementDelivery::create([
            'announcement_recipient_id' => $recipient->id,
            'channel' => DeliveryChannel::Mail,
            'status' => $user->is($mailed) ? DeliveryStatus::Sent : DeliveryStatus::Queued,
            'sent_at' => $user->is($mailed) ? now() : null,
        ]);
        AnnouncementDelivery::create([
            'announcement_recipient_id' => $recipient->id,
            'channel' => DeliveryChannel::WebPush,
            'status' => $user->is($mailed) ? DeliveryStatus::Failed : DeliveryStatus::Queued,
        ]);
    }

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Resumed queued mail');

    Notification::assertSentTo($waiting, FederationAnnouncementNotification::class);
    Notification::assertNotSentTo($mailed, FederationAnnouncementNotification::class);
});

it('resumes queued gap-fill mail when a previous run added recipients but did not dispatch', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $free = User::factory()->create();
    Membership::create([
        'user_id' => $free->id,
        'saprf_number' => 'F-RETRY',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Draft,
        'created_by' => $chair->id,
    ]);

    $announcement->audiences()->create([
        'type' => AudienceType::ActiveMembers,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);

    app(AnnouncementPublisher::class)->sendNow($announcement);
    $announcement->refresh();

    $recipient = AnnouncementRecipient::create([
        'announcement_id' => $announcement->id,
        'user_id' => $free->id,
    ]);
    $recipient->forceFill([
        'created_at' => $announcement->sent_at->copy()->addSeconds(2),
        'updated_at' => $announcement->sent_at->copy()->addSeconds(2),
    ])->save();

    AnnouncementDelivery::create([
        'announcement_recipient_id' => $recipient->id,
        'channel' => DeliveryChannel::Database,
        'status' => DeliveryStatus::Sent,
        'sent_at' => now(),
    ]);
    AnnouncementDelivery::create([
        'announcement_recipient_id' => $recipient->id,
        'channel' => DeliveryChannel::Mail,
        'status' => DeliveryStatus::Queued,
    ]);
    AnnouncementDelivery::create([
        'announcement_recipient_id' => $recipient->id,
        'channel' => DeliveryChannel::WebPush,
        'status' => DeliveryStatus::Queued,
    ]);

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Resumed queued mail');

    Notification::assertSentTo($free, FederationAnnouncementNotification::class);
});

it('resumes gap-fill mail after a run committed recipients but did not dispatch chunk jobs', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $free = User::factory()->create();
    Membership::create([
        'user_id' => $free->id,
        'saprf_number' => 'F-RETRY-INTERRUPT',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Draft,
        'created_by' => $chair->id,
    ]);

    $announcement->audiences()->create([
        'type' => AudienceType::ActiveMembers,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);

    app(AnnouncementPublisher::class)->sendNow($announcement);
    $announcement->refresh();

    Bus::fake([SendAnnouncementChunkJob::class]);

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful();

    $recipient = AnnouncementRecipient::query()
        ->where('announcement_id', $announcement->id)
        ->where('user_id', $free->id)
        ->firstOrFail();

    $mail = AnnouncementDelivery::query()
        ->where('announcement_recipient_id', $recipient->id)
        ->where('channel', DeliveryChannel::Mail)
        ->firstOrFail();

    expect($mail->status)->toBe(DeliveryStatus::Queued);

    Notification::assertNotSentTo($free, FederationAnnouncementNotification::class);

    Facade::clearResolvedInstance(Dispatcher::class);
    Bus::swap(new Dispatcher(app()));

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Resumed queued mail');

    Notification::assertSentTo($free, FederationAnnouncementNotification::class);
});

it('does not send a chunk job twice for a delivery that already left the queue', function () {
    Notification::fake();
    seedRoles();

    $exco = User::factory()->create(['email_verified_at' => now()]);
    $exco->assignRole(['exco', 'member']);
    $member = User::factory()->create();
    giveActiveMembership($member);

    $announcement = Announcement::create([
        'title' => 'Chunk idempotency',
        'body' => 'Body',
        'category' => AnnouncementCategory::Announcement,
        'priority' => 'normal',
        'status' => AnnouncementStatus::Sending,
        'created_by' => $exco->id,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
        ],
    ]);
    $announcement->audiences()->create([
        'type' => AudienceType::ActiveMembers,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);

    app(AnnouncementPublisher::class)->freezeRecipients($announcement);

    $job = new SendAnnouncementChunkJob(
        $announcement->id,
        DeliveryChannel::Mail->value,
        [$member->id],
    );
    $job->handle(app(SettingsService::class), app(WebPushChannel::class));
    $job->handle(app(SettingsService::class), app(WebPushChannel::class));

    Notification::assertSentToTimes($member, FederationAnnouncementNotification::class, 1);

    $delivery = AnnouncementDelivery::query()
        ->join('announcement_recipients', 'announcement_recipients.id', '=', 'announcement_deliveries.announcement_recipient_id')
        ->where('announcement_recipients.announcement_id', $announcement->id)
        ->where('announcement_recipients.user_id', $member->id)
        ->where('announcement_deliveries.channel', DeliveryChannel::Mail)
        ->select('announcement_deliveries.*')
        ->firstOrFail();

    AnnouncementDelivery::query()->whereKey($delivery->id)->update([
        'status' => DeliveryStatus::Sending->value,
        'updated_at' => now()->subMinutes(SendAnnouncementChunkJob::STALE_CLAIM_MINUTES + 1),
        'sent_at' => null,
    ]);

    $job->handle(app(SettingsService::class), app(WebPushChannel::class));

    Notification::assertSentToTimes($member, FederationAnnouncementNotification::class, 2);
});

it('resumes a 2027 send that stopped while the notice was still sending', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Sending,
        'created_by' => $chair->id,
    ]);

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful();

    $announcement->refresh();

    expect($announcement->status)->toBe(AnnouncementStatus::Sent)
        ->and($announcement->recipients()->where('user_id', $active->id)->exists())->toBeTrue();

    Notification::assertSentTo($active, FederationAnnouncementNotification::class);
});

it('resumes the original fan-out when mail was frozen but never dispatched', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Sending,
        'created_by' => $chair->id,
    ]);
    $announcement->audiences()->create([
        'type' => AudienceType::ActiveMembers,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);

    app(AnnouncementPublisher::class)->freezeRecipients($announcement);

    expect($announcement->fresh()->status)->toBe(AnnouncementStatus::Sent);

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Resumed queued mail');

    Notification::assertSentTo($active, FederationAnnouncementNotification::class);
});

it('emails original recipients when a portal-first send froze only in-app delivery', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
        ],
        'status' => AnnouncementStatus::Sending,
        'created_by' => $chair->id,
    ]);
    $announcement->audiences()->create([
        'type' => AudienceType::ActiveMembers,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);

    app(AnnouncementPublisher::class)->freezeRecipients($announcement);

    $recipient = AnnouncementRecipient::query()
        ->where('announcement_id', $announcement->id)
        ->where('user_id', $active->id)
        ->firstOrFail();

    expect($announcement->fresh()->status)->toBe(AnnouncementStatus::Sent)
        ->and(AnnouncementDelivery::query()
            ->where('announcement_recipient_id', $recipient->id)
            ->where('channel', DeliveryChannel::Mail)
            ->exists())->toBeFalse();

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful();

    expect(AnnouncementDelivery::query()
        ->where('announcement_recipient_id', $recipient->id)
        ->where('channel', DeliveryChannel::Mail)
        ->exists())->toBeTrue()
        ->and(AnnouncementDelivery::query()
            ->where('announcement_recipient_id', $recipient->id)
            ->where('channel', DeliveryChannel::WebPush)
            ->exists())->toBeTrue();

    Notification::assertSentTo($active, FederationAnnouncementNotification::class);
});

it('does not let a late audience resolve add placeholder recipients after the 2027 send', function () {
    seedRoles();
    Notification::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $placeholder = User::factory()->create(['email' => 'late.stub@import.saprf.local']);
    Membership::create([
        'user_id' => $placeholder->id,
        'saprf_number' => 'F-LATE',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful();

    $announcement = Announcement::where('title', SendImportantInformation2027Command::NOTICE_TITLE)->firstOrFail();

    (new ResolveAudienceJob($announcement->id))->handle(app(AnnouncementPublisher::class));

    expect($announcement->fresh()->recipients()->where('user_id', $placeholder->id)->exists())->toBeFalse();
});

it('does not let a due scheduled resolve add placeholders after the command freezes the 2027 notice', function () {
    seedRoles();
    Notification::fake();
    Queue::fake();

    $chair = User::factory()->create();
    $chair->assignRole('chair');

    $active = User::factory()->create();
    giveActiveMembership($active);

    $placeholder = User::factory()->create(['email' => 'scheduled.stub@import.saprf.local']);
    Membership::create([
        'user_id' => $placeholder->id,
        'saprf_number' => 'F-SCHED',
        'membership_type' => 'free',
        'status' => 'active',
        'payment_status' => 'paid',
        'start_date' => now()->toDateString(),
        'expiry_date' => now()->addYear()->toDateString(),
    ]);

    $announcement = Announcement::create([
        'title' => SendImportantInformation2027Command::NOTICE_TITLE,
        'body' => 'Dear Shooters',
        'category' => AnnouncementCategory::Announcement,
        'retention' => AnnouncementRetention::Permanent,
        'priority' => AnnouncementPriority::High,
        'requires_acknowledgement' => false,
        'deliver_via' => [
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ],
        'status' => AnnouncementStatus::Scheduled,
        'send_at' => now()->subMinute(),
        'created_by' => $chair->id,
    ]);
    $announcement->audiences()->create([
        'type' => AudienceType::All,
        'mode' => AudienceMode::Include,
        'value' => [],
    ]);
    $announcement->audiences()->create([
        'type' => AudienceType::MembershipType,
        'mode' => AudienceMode::Include,
        'value' => ['membership_type' => 'free'],
    ]);

    (new DispatchScheduledAnnouncementsJob)->handle();

    Queue::assertPushed(ResolveAudienceJob::class);
    expect($announcement->fresh()->status)->toBe(AnnouncementStatus::Scheduled);

    $queuedResolve = Announcement::query()->findOrFail($announcement->id);

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->assertSuccessful();

    expect($announcement->fresh()->status)->toBe(AnnouncementStatus::Sent)
        ->and($announcement->fresh()->recipients()->where('user_id', $placeholder->id)->exists())->toBeFalse();

    app(AnnouncementPublisher::class)->freezeRecipients($queuedResolve);
    (new ResolveAudienceJob($announcement->id))->handle(app(AnnouncementPublisher::class));

    $announcement->refresh();

    expect($announcement->recipients()->where('user_id', $active->id)->exists())->toBeTrue()
        ->and($announcement->recipients()->where('user_id', $placeholder->id)->exists())->toBeFalse();
});

it('refuses to send the 2027 notice when the Chair role is unassigned', function () {
    seedRoles();
    $chair = User::factory()->create(['name' => 'Andries Lategan', 'exco_position' => 'Chair']);
    $chair->assignRole('exco');

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->expectsOutputToContain('Andries Lategan')
        ->assertFailed();

    expect(Announcement::where('title', SendImportantInformation2027Command::NOTICE_TITLE)->exists())->toBeFalse();
});
