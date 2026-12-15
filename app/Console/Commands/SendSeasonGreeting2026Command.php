<?php

namespace App\Console\Commands;

use App\Enums\AnnouncementCategory;
use App\Enums\AnnouncementPriority;
use App\Enums\AnnouncementRetention;
use App\Enums\AnnouncementStatus;
use App\Enums\AudienceMode;
use App\Enums\AudienceType;
use App\Enums\DeliveryChannel;
use App\Models\Announcement;
use App\Models\AnnouncementAttachment;
use App\Models\User;
use App\Services\Announcements\AnnouncementPublisher;
use Illuminate\Console\Command;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;

/**
 * One-off season greeting from the Chairman (15 December 2026).
 *
 * Audience is "Everyone": every user with a real SAPRF membership,
 * including lapsed and expired members. That is the federation-wide
 * list of shooters and user accounts the announcement pipeline can
 * email. Accounts with no membership row are not on that list.
 *
 * Idempotent by stable title. Do not wire this into the Docker
 * entrypoint — run it once after the image that contains the PDF
 * is deployed:
 *
 *   docker exec saprf-app php artisan saprf:send-season-greeting-2026 --force
 */
class SendSeasonGreeting2026Command extends Command
{
    /**
     * Stable title used for the idempotency guard. Do not change after
     * the notice has been sent in production.
     */
    public const NOTICE_TITLE = 'Season greetings from the Chairman';

    private const PDF_FILENAME = 'saprf-season-announcement-2026.pdf';

    protected $signature = 'saprf:send-season-greeting-2026
        {--force : Skip the confirmation prompt}';

    protected $description = 'Email every SAPRF member the Chairman\'s December 2026 season greeting, with the PDF attached (idempotent).';

    public function handle(AnnouncementPublisher $publisher): int
    {
        $existing = Announcement::query()
            ->where('title', self::NOTICE_TITLE)
            ->where('status', '!=', AnnouncementStatus::Cancelled)
            ->first();

        if ($existing) {
            $this->info("Already {$existing->status->value}: \"{$existing->title}\" (#{$existing->id}). Nothing sent.");

            return self::SUCCESS;
        }

        $pdfPath = public_path('publications/'.self::PDF_FILENAME);
        if (! is_file($pdfPath)) {
            $this->error("Missing PDF at {$pdfPath}. Deploy the season announcement PDF before firing this notice.");

            return self::FAILURE;
        }

        $chair = User::role('chair')->orderBy('id')->first();
        if (! $chair) {
            $byPosition = User::query()
                ->whereRaw('LOWER(TRIM(exco_position)) IN (?, ?, ?)', ['chair', 'chairman', 'chairperson'])
                ->first();

            $this->error($byPosition
                ? "{$byPosition->name} ({$byPosition->email}) is ExCo Chair by position but does not have the Chair role. Give them the Chair role under Users, then run this again."
                : 'No Chair account found. This notice has to be sent by the Chair.');

            return self::FAILURE;
        }

        $this->line("Sending as {$chair->name} (Chair) to every member, including lapsed accounts.");

        if (! $this->option('force') && ! $this->confirm('Email the Chairman\'s season greeting, with the PDF attached, to every member now?')) {
            $this->warn('Nothing sent.');

            return self::FAILURE;
        }

        $announcement = Announcement::create([
            'title' => self::NOTICE_TITLE,
            'body' => <<<'MD'
15 December 2026

**A message to all SAPRF shooters**

Dear fellow shooters

We have come to the end of another long season of a very successful precision rifle shooting series. Enjoy your well-deserved holiday, drive safely and rest well. May you and your family have a Merry Christmas, and we hope to see you early next year on the shooting range.

**2027 is a selection year**

Next year is our selection year for the 2028 South African team that will participate in the IPRF World Champs. Bring your best performance from day 1, as I want every division to be on the podium at the 2028 IPRF World Champs.

**Important: 2027 calendar**

Our provisional calendar for next year was published earlier, but we will incorporate some changes early next year to accommodate some of our planned 2 day matches.

The notice is attached to this email.

Yours faithfully

Chairman, South African Precision Rifle Federation (SAPRF)
MD,
            'category' => AnnouncementCategory::Announcement,
            'retention' => AnnouncementRetention::Permanent,
            'priority' => AnnouncementPriority::Normal,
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
            'type' => AudienceType::All,
            'mode' => AudienceMode::Include,
            'value' => [],
        ]);

        $stored = Storage::disk('announcements')->putFileAs(
            (string) $announcement->id,
            new File($pdfPath),
            self::PDF_FILENAME,
        );

        AnnouncementAttachment::create([
            'announcement_id' => $announcement->id,
            'path' => $stored,
            'filename' => self::PDF_FILENAME,
            'mime' => 'application/pdf',
            'size' => filesize($pdfPath) ?: 0,
        ]);

        $publisher->sendNow($announcement);

        $this->info("Sent \"{$announcement->title}\" to every member. The PDF is attached to the email.");

        return self::SUCCESS;
    }
}
