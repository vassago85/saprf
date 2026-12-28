<?php

use App\Console\Commands\SendImportantInformation2027Command;
use App\Enums\AnnouncementCategory;
use App\Enums\AnnouncementPriority;
use App\Enums\AnnouncementRetention;
use App\Enums\AnnouncementStatus;
use App\Enums\AudienceMode;
use App\Enums\AudienceType;
use App\Enums\DeliveryChannel;
use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use App\Models\AnnouncementRecipient;
use App\Models\Membership;
use App\Models\User;
use App\Services\Announcements\AnnouncementPublisher;
use Illuminate\Support\Facades\Notification;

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
        ->and($announcement->recipients()->where('user_id', $free->id)->exists())->toBeTrue();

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

it('refuses to send the 2027 notice when the Chair role is unassigned', function () {
    seedRoles();
    $chair = User::factory()->create(['name' => 'Andries Lategan', 'exco_position' => 'Chair']);
    $chair->assignRole('exco');

    $this->artisan('saprf:send-important-information-2027', ['--force' => true])
        ->expectsOutputToContain('Andries Lategan')
        ->assertFailed();

    expect(Announcement::where('title', SendImportantInformation2027Command::NOTICE_TITLE)->exists())->toBeFalse();
});
