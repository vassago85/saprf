<?php

use App\Console\Commands\SendSeasonGreeting2026Command;
use App\Enums\AnnouncementCategory;
use App\Enums\AnnouncementRetention;
use App\Enums\AudienceType;
use App\Enums\DeliveryChannel;
use App\Models\Announcement;
use App\Models\User;

it('emails every member the Chairman season greeting once, with the PDF attached', function () {
    seedRoles();
    $chair = User::factory()->create();
    $chair->assignRole('chair');
    $member = User::factory()->create();
    giveActiveMembership($member);

    $this->artisan('saprf:send-season-greeting-2026', ['--force' => true])
        ->assertSuccessful();

    $announcement = Announcement::where('title', SendSeasonGreeting2026Command::NOTICE_TITLE)->firstOrFail();

    expect($announcement->category)->toBe(AnnouncementCategory::Announcement)
        ->and($announcement->retention)->toBe(AnnouncementRetention::Permanent)
        ->and($announcement->requires_acknowledgement)->toBeFalse()
        ->and($announcement->created_by)->toBe($chair->id)
        ->and($announcement->deliver_via)->toEqualCanonicalizing([
            DeliveryChannel::Database->value,
            DeliveryChannel::Mail->value,
            DeliveryChannel::WebPush->value,
        ])
        ->and($announcement->audiences()->first()->type)->toBe(AudienceType::All)
        ->and($announcement->attachments)->toHaveCount(1)
        ->and($announcement->attachments->first()->filename)->toBe('saprf-season-announcement-2026.pdf')
        ->and($announcement->attachments->first()->mime)->toBe('application/pdf');

    expect($announcement->body)
        ->toContain('Dear fellow shooters')
        ->toContain('2027 is a selection year')
        ->toContain('Important: 2027 calendar')
        ->toContain('Chairman, South African Precision Rifle Federation (SAPRF)');

    expect($announcement->recipients()->where('user_id', $member->id)->exists())->toBeTrue();

    $this->artisan('saprf:send-season-greeting-2026', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Nothing sent');

    expect(Announcement::where('title', SendSeasonGreeting2026Command::NOTICE_TITLE)->count())->toBe(1);
});

it('refuses to send the season greeting when the Chair role is unassigned', function () {
    seedRoles();
    $chair = User::factory()->create(['name' => 'Andries Lategan', 'exco_position' => 'Chair']);
    $chair->assignRole('exco');

    $this->artisan('saprf:send-season-greeting-2026', ['--force' => true])
        ->expectsOutputToContain('Andries Lategan')
        ->assertFailed();

    expect(Announcement::where('title', SendSeasonGreeting2026Command::NOTICE_TITLE)->exists())->toBeFalse();
});
