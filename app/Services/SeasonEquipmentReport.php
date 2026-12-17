<?php

namespace App\Services;

use App\Models\RifleConfiguration;
use App\Models\Score;
use App\Models\Standing;
use App\Models\User;
use App\Support\ChassisName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class SeasonEquipmentReport
{
    public function __construct(private readonly GearNormaliser $gear) {}

    private const LIMIT = 10;

    /**
     * @var array<int, array{key: string, label: string, source: string}>
     */
    private const FIELDS = [
        ['key' => 'rifle_brand', 'label' => 'Rifle brand', 'source' => 'rifle_brand'],
        ['key' => 'scope_brand', 'label' => 'Scope brand', 'source' => 'scope_brand'],
        ['key' => 'chassis_make', 'label' => 'Chassis make', 'source' => 'chassis_make'],
        ['key' => 'chassis_model', 'label' => 'Chassis model', 'source' => 'chassis_model'],
        ['key' => 'action', 'label' => 'Action', 'source' => 'action_description'],
        ['key' => 'barrel', 'label' => 'Barrel', 'source' => 'barrel_description'],
        ['key' => 'trigger', 'label' => 'Trigger', 'source' => 'trigger_description'],
        ['key' => 'muzzle_brake', 'label' => 'Muzzle brake', 'source' => 'muzzle_brake_description'],
        ['key' => 'scope_mount', 'label' => 'Scope mount', 'source' => 'scope_mount_description'],
        ['key' => 'bipod', 'label' => 'Bipod', 'source' => 'bipod_description'],
        ['key' => 'magazine', 'label' => 'Magazine', 'source' => 'magazine_description'],
        ['key' => 'bag', 'label' => 'Bag', 'source' => 'bag_description'],
        ['key' => 'bullet', 'label' => 'Bullet manufacturer', 'source' => 'bullet_make'],
        ['key' => 'powder', 'label' => 'Powder', 'source' => 'powder_description'],
        ['key' => 'brass', 'label' => 'Brass', 'source' => 'brass_description'],
        ['key' => 'rangefinder', 'label' => 'Rangefinder', 'source' => 'rangefinder_description'],
        ['key' => 'chronograph', 'label' => 'Chronograph', 'source' => 'chronograph_description'],
        ['key' => 'tripod', 'label' => 'Tripod', 'source' => 'tripod_description'],
        ['key' => 'gunsmith', 'label' => 'Gunsmith', 'source' => 'gunsmith_description'],
    ];

    /**
     * @return array<int, int>
     */
    public function years(): array
    {
        return Score::query()
            ->whereNotNull('scores.user_id')
            ->whereIn('scores.status', ScoreValidationService::VISIBLE_STATUSES)
            ->join('matches', 'matches.id', '=', 'scores.match_id')
            ->whereIn('matches.match_type', ['PR22', 'PRS'])
            ->pluck('matches.match_date')
            ->map(fn ($date) => Carbon::parse($date)->year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function empty(): array
    {
        return [
            'year' => null,
            'years' => [],
            'shooters' => 0,
            'shared_rifles' => 0,
            'groups' => [],
            'lines' => [],
            'show_empty' => false,
            'participation' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forYear(int $year, bool $includeEmpty = false, bool $withParticipation = false): array
    {
        $scorers = $this->scorers($year);
        $rifles = $this->rifles(
            $scorers->keys()->map(fn ($id) => (int) $id)->all(),
            $this->topTenIds($year),
        );

        $groups = [
            'centrefire' => $this->seriesGroup($scorers, $rifles, 'PRS'),
            'centrefire_top' => $this->topTenGroup($year, 'PRS', $rifles),
            'rimfire' => $this->seriesGroup($scorers, $rifles, 'PR22'),
            'rimfire_top' => $this->topTenGroup($year, 'PR22', $rifles),
        ];

        $lines = [];
        foreach (self::FIELDS as $field) {
            $rendered = [];
            $any = false;
            foreach ($groups as $key => $group) {
                $block = $this->rankField($group['pairs'], $field['key'], $field['source']);
                $block['size'] = $group['size'];
                $block['published'] = $group['published'];
                $rendered[$key] = $block;
                $any = $any || $block['shared'] > 0;
            }
            if ($any || $includeEmpty) {
                $lines[] = [
                    'key' => $field['key'],
                    'label' => $field['label'],
                    'filled' => $any,
                    'groups' => $rendered,
                ];
            }
        }

        return [
            'year' => $year,
            'years' => $this->years(),
            'shooters' => $scorers->count(),
            'series' => [
                'centrefire' => [
                    'label' => 'Centrefire',
                    'shooters' => $groups['centrefire']['size'],
                    'shared' => $groups['centrefire']['shared_people'],
                ],
                'rimfire' => [
                    'label' => 'Rimfire',
                    'shooters' => $groups['rimfire']['size'],
                    'shared' => $groups['rimfire']['shared_people'],
                ],
            ],
            'groups' => [
                'centrefire' => ['label' => 'Full field', 'size' => $groups['centrefire']['size'], 'shared' => $groups['centrefire']['shared_people'], 'published' => true],
                'centrefire_top' => ['label' => 'Top 10', 'size' => $groups['centrefire_top']['size'], 'shared' => $groups['centrefire_top']['shared_people'], 'published' => $groups['centrefire_top']['published']],
                'rimfire' => ['label' => 'Full field', 'size' => $groups['rimfire']['size'], 'shared' => $groups['rimfire']['shared_people'], 'published' => true],
                'rimfire_top' => ['label' => 'Top 10', 'size' => $groups['rimfire_top']['size'], 'shared' => $groups['rimfire_top']['shared_people'], 'published' => $groups['rimfire_top']['published']],
            ],
            'lines' => $lines,
            'show_empty' => $includeEmpty,
            'participation' => $withParticipation ? $this->participation($year, $scorers) : null,
        ];
    }

    /**
     * Shooters keyed by user id, each value the series they scored.
     *
     * @return Collection<int, Collection<int, string>>
     */
    private function scorers(int $year): Collection
    {
        return Score::query()
            ->whereNotNull('scores.user_id')
            ->whereIn('scores.status', ScoreValidationService::VISIBLE_STATUSES)
            ->join('matches', 'matches.id', '=', 'scores.match_id')
            ->whereIn('matches.match_type', ['PR22', 'PRS'])
            ->whereYear('matches.match_date', $year)
            ->select('scores.user_id', 'matches.match_type')
            ->distinct()
            ->get()
            ->groupBy('user_id')
            ->map(fn (Collection $rows) => $rows->pluck('match_type')->unique()->values());
    }

    /**
     * @param  array<int, int>  $extraUserIds
     * @return Collection<string, RifleConfiguration>
     */
    private function rifles(array $scorerIds, array $extraUserIds): Collection
    {
        $ids = array_values(array_unique(array_merge($scorerIds, $extraUserIds)));
        if ($ids === []) {
            return collect();
        }

        return RifleConfiguration::query()
            ->whereIn('user_id', $ids)
            ->where('is_active', true)
            ->where('show_on_profile', true)
            ->whereIn('primary_series', ['PR22', 'PRS'])
            ->with(['make:id,name', 'opticMake:id,name'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (RifleConfiguration $rifle) => $rifle->user_id.'|'.$rifle->primary_series)
            ->map(fn (Collection $group) => $group->first());
    }

    /**
     * @param  Collection<int, Collection<int, string>>  $scorers
     * @param  Collection<string, RifleConfiguration>  $rifles
     * @return array{size: int, published: bool, shared_people: int, pairs: array<int, array{0: int, 1: RifleConfiguration}>}
     */
    private function seriesGroup(Collection $scorers, Collection $rifles, string $series): array
    {
        $pairs = [];
        $shared = [];
        $size = 0;
        foreach ($scorers as $userId => $seriesList) {
            if (! $seriesList->contains($series)) {
                continue;
            }
            $size++;
            $rifle = $rifles->get($userId.'|'.$series);
            if ($rifle === null) {
                continue;
            }
            $pairs[] = [(int) $userId, $rifle];
            $shared[(int) $userId] = true;
        }

        return [
            'size' => $size,
            'published' => true,
            'shared_people' => count($shared),
            'pairs' => $pairs,
        ];
    }

    /**
     * @param  Collection<string, RifleConfiguration>  $rifles
     * @return array{size: int, published: bool, shared_people: int, pairs: array<int, array{0: int, 1: RifleConfiguration}>}
     */
    private function topTenGroup(int $year, string $series, Collection $rifles): array
    {
        $base = Standing::query()
            ->where('series', $series)
            ->where('season', (string) $year)
            ->whereNull('province_id')
            ->whereNull('division_id');

        $published = (clone $base)->exists();
        $rows = (clone $base)
            ->whereNotNull('rank')
            ->where('rank', '<=', self::LIMIT)
            ->orderBy('rank')
            ->get(['user_id', 'rank'])
            ->unique('user_id');

        $pairs = [];
        foreach ($rows as $row) {
            $rifle = $rifles->get($row->user_id.'|'.$series);
            if ($rifle !== null) {
                $pairs[] = [(int) $row->user_id, $rifle];
            }
        }

        return [
            'size' => $rows->count(),
            'published' => $published,
            'shared_people' => count($pairs),
            'pairs' => $pairs,
        ];
    }

    /**
     * @return array<int, int>
     */
    private function topTenIds(int $year): array
    {
        return Standing::query()
            ->where('season', (string) $year)
            ->whereIn('series', ['PR22', 'PRS'])
            ->whereNull('province_id')
            ->whereNull('division_id')
            ->whereNotNull('rank')
            ->where('rank', '<=', self::LIMIT)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();
    }

    /**
     * @param  Collection<int, Collection<int, string>>  $scorers
     * @return array<string, mixed>
     */
    private function participation(int $year, Collection $scorers): array
    {
        $centrefire = 0;
        $rimfire = 0;
        $both = 0;
        foreach ($scorers as $seriesList) {
            $shotCentrefire = $seriesList->contains('PRS');
            $shotRimfire = $seriesList->contains('PR22');
            if ($shotCentrefire) {
                $centrefire++;
            }
            if ($shotRimfire) {
                $rimfire++;
            }
            if ($shotCentrefire && $shotRimfire) {
                $both++;
            }
        }

        $ids = $scorers->keys()->map(fn ($id) => (int) $id)->all();
        $provinces = [];
        $clubRows = [];
        $clubsListed = 0;
        $clubsUnlisted = 0;
        $divisions = [];
        $months = [];
        $matches = 0;
        $updatedAt = null;

        if ($ids !== []) {
            $users = User::query()
                ->whereIn('id', $ids)
                ->with(['province:id,name', 'club:id,name'])
                ->get(['id', 'province_id', 'club_id']);

            $provinceCounts = [];
            $clubCounts = [];
            foreach ($users as $user) {
                $provinceName = $user->province?->name ?? 'Not listed';
                $provinceCounts[$provinceName] = ($provinceCounts[$provinceName] ?? 0) + 1;
                if ($user->club?->name) {
                    $clubCounts[$user->club->name] = ($clubCounts[$user->club->name] ?? 0) + 1;
                } else {
                    $clubsUnlisted++;
                }
            }

            $provinces = $this->countRows($provinceCounts);
            $clubsListed = count($clubCounts);
            $clubRows = array_slice($this->countRows($clubCounts), 0, 8);

            $rows = Score::query()
                ->whereNotNull('scores.user_id')
                ->whereIn('scores.user_id', $ids)
                ->whereIn('scores.status', ScoreValidationService::VISIBLE_STATUSES)
                ->join('matches', 'matches.id', '=', 'scores.match_id')
                ->whereIn('matches.match_type', ['PR22', 'PRS'])
                ->whereYear('matches.match_date', $year)
                ->leftJoin('divisions', 'divisions.id', '=', 'scores.division_id')
                ->get([
                    'scores.user_id',
                    'scores.updated_at',
                    'matches.id as match_id',
                    'matches.match_date',
                    'divisions.name as division_name',
                ]);

            $matchIds = [];
            $monthUsers = [];
            $divisionUsers = [];
            foreach ($rows as $row) {
                $matchIds[(int) $row->match_id] = true;
                $month = Carbon::parse($row->match_date)->format('Y-m');
                $monthUsers[$month][(int) $row->user_id] = true;
                if (is_string($row->division_name) && $row->division_name !== '') {
                    $divisionUsers[$row->division_name][(int) $row->user_id] = true;
                }
                if ($row->updated_at !== null && ($updatedAt === null || $row->updated_at > $updatedAt)) {
                    $updatedAt = $row->updated_at;
                }
            }

            $matches = count($matchIds);
            ksort($monthUsers);
            foreach ($monthUsers as $month => $usersInMonth) {
                $months[] = [
                    'label' => Carbon::createFromFormat('Y-m', $month)->format('M'),
                    'count' => count($usersInMonth),
                ];
            }

            $divisionCounts = [];
            foreach ($divisionUsers as $name => $usersInDivision) {
                $divisionCounts[$name] = count($usersInDivision);
            }
            $divisions = $this->countRows($divisionCounts);
        }

        return [
            'unique' => $scorers->count(),
            'centrefire' => $centrefire,
            'rimfire' => $rimfire,
            'both' => $both,
            'matches' => $matches,
            'provinces' => $provinces,
            'months' => $months,
            'clubs' => [
                'total' => $clubsListed,
                'unlisted' => $clubsUnlisted,
                'rows' => $clubRows,
            ],
            'divisions' => $divisions,
            'updated_at' => $updatedAt === null
                ? null
                : Carbon::parse($updatedAt)->timezone('Africa/Johannesburg')->format('j F Y'),
        ];
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<int, array{label: string, count: int}>
     */
    private function countRows(array $counts): array
    {
        $rows = [];
        foreach ($counts as $label => $count) {
            $rows[] = ['label' => (string) $label, 'count' => $count];
        }

        usort($rows, function (array $a, array $b): int {
            if ($a['count'] !== $b['count']) {
                return $b['count'] <=> $a['count'];
            }

            return strcmp($a['label'], $b['label']);
        });

        return $rows;
    }

    /**
     * @param  array<int, array{0: int, 1: RifleConfiguration}>  $pairs
     * @return array{shared: int, rows: array<int, array{label: string, count: int}>}
     */
    private function rankField(array $pairs, string $column, string $source): array
    {
        $usersByLabel = [];
        $shared = [];

        foreach ($pairs as [$userId, $rifle]) {
            $raw = $this->rawValue($rifle, $source);
            $label = $column === 'chassis_model'
                ? $raw
                : $this->gear->normalise($column, $raw);
            if ($label === null) {
                continue;
            }
            $usersByLabel[$label][$userId] = true;
            $shared[$userId] = true;
        }

        $rows = [];
        foreach ($usersByLabel as $label => $users) {
            $rows[] = [
                'label' => $label,
                'count' => count($users),
            ];
        }

        usort($rows, function (array $a, array $b): int {
            if ($a['count'] !== $b['count']) {
                return $b['count'] <=> $a['count'];
            }

            return strcmp($a['label'], $b['label']);
        });

        return [
            'shared' => count($shared),
            'rows' => array_slice($rows, 0, self::LIMIT),
        ];
    }

    private function rawValue(RifleConfiguration $rifle, string $source): ?string
    {
        return match ($source) {
            'rifle_brand' => $rifle->make?->name,
            'scope_brand' => $rifle->opticMake?->name ?: $rifle->optic_make,
            'chassis_make' => ChassisName::from($rifle->chassis_description)->make,
            'chassis_model' => $this->chassisModelLabel($rifle),
            default => $rifle->{$source},
        };
    }

    private function chassisModelLabel(RifleConfiguration $rifle): ?string
    {
        $parsed = ChassisName::from($rifle->chassis_description);
        if ($parsed->model === null) {
            return null;
        }

        $make = $this->gear->normalise('chassis_make', $parsed->make);
        $column = $make === 'Gun Warrior' ? 'gun_warrior_chassis_model' : 'chassis_model';
        $model = $this->gear->normalise($column, $parsed->model);
        if ($model === null) {
            return null;
        }

        return $make === null ? $model : $make.' '.$model;
    }
}
