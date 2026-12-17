<?php

namespace App\Services;

use App\Models\Division;
use App\Models\RifleConfiguration;
use App\Models\Score;
use App\Models\Standing;
use App\Models\User;
use App\Support\ChassisName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SeasonEquipmentReport
{
    public function __construct(private readonly GearNormaliser $gear) {}

    private const LIMIT = 10;

    /**
     * @var array<int, array{key: string, label: string, source: string}>
     */
    private const FIELDS = [
        ['key' => 'rifle_brand', 'label' => 'Rifle brand', 'source' => 'rifle_brand', 'noun' => 'brand'],
        ['key' => 'cartridge', 'label' => 'Cartridge', 'source' => 'cartridge', 'noun' => 'cartridge'],
        ['key' => 'scope_brand', 'label' => 'Scope brand', 'source' => 'scope_brand', 'noun' => 'brand'],
        ['key' => 'chassis_make', 'label' => 'Chassis make', 'source' => 'chassis_make', 'noun' => 'brand'],
        ['key' => 'chassis_model', 'label' => 'Chassis model', 'source' => 'chassis_model', 'noun' => 'model'],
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
     * The public season recap for one series and field scope.
     *
     * @return array<string, mixed>
     */
    public function page(int $year, string $series, string $scope, ?int $divisionId, ?string $chart): array
    {
        $series = $series === 'rimfire' ? 'rimfire' : 'centrefire';
        $scope = in_array($scope, ['all', 'top25', 'top10', 'podium'], true) ? $scope : 'all';
        $divisions = $this->divisions($year);
        if ($divisionId !== null && ! $divisions->contains('id', $divisionId)) {
            $divisionId = null;
        }

        $scorers = $this->scorers($year, $divisionId);
        $code = $series === 'rimfire' ? 'PR22' : 'PRS';
        $limit = match ($scope) {
            'podium' => 3,
            'top10' => 10,
            'top25' => 25,
            default => null,
        };
        $standingIds = $limit === null ? [] : $this->standingIds($year, $code, $limit, $divisionId);
        $rifles = $this->rifles(
            $scorers->keys()->map(fn ($id) => (int) $id)->all(),
            $standingIds,
        );
        $group = $limit === null
            ? $this->seriesGroup($scorers, $rifles, $code)
            : $this->rankedGroup($year, $code, $rifles, $limit, $divisionId);

        $lines = [];
        foreach (self::FIELDS as $field) {
            $block = $this->rankField($group['pairs'], $field['key'], $field['source']);
            if ($block['rows'] === []) {
                continue;
            }
            if ($field['key'] === 'cartridge' && $series === 'rimfire' && count($block['rows']) < 2) {
                continue;
            }
            $lines[$field['key']] = [
                'key' => $field['key'],
                'label' => $field['label'],
                'rows' => $this->capRows($block['rows'], $field['noun'] ?? 'entry'),
                'full' => $block['rows'],
            ];
        }

        $promoted = [];
        foreach (['rifle_brand', 'cartridge', 'chassis_make', 'scope_brand', 'action', 'barrel'] as $key) {
            if (isset($lines[$key])) {
                $promoted[] = $lines[$key];
                unset($lines[$key]);
            }
        }

        $brandRows = $this->rankField($group['pairs'], 'rifle_brand', 'rifle_brand')['rows'];
        $cartridgeRows = $this->rankField($group['pairs'], 'cartridge', 'cartridge')['rows'];
        $available = [];
        if ($brandRows !== []) {
            $available[] = 'brand';
        }
        if ($cartridgeRows !== []) {
            $available[] = 'cartridge';
        }
        $defaultChart = $series === 'rimfire' ? 'brand' : 'cartridge';
        if (! in_array($defaultChart, $available, true)) {
            $defaultChart = $available[0] ?? 'brand';
        }
        $selectedChart = in_array($chart, $available, true) ? $chart : $defaultChart;

        $size = (int) $group['size'];
        $shared = (int) $group['shared_people'];

        return [
            'year' => $year,
            'years' => $this->years(),
            'series' => $series,
            'series_label' => $series === 'rimfire' ? 'Rimfire' : 'Centrefire',
            'scope' => $scope,
            'scope_label' => match ($scope) {
                'podium' => 'Podium',
                'top10' => 'Top 10',
                'top25' => 'Top 25',
                default => 'All shooters',
            },
            'division_id' => $divisionId,
            'divisions' => $divisions->map(fn (Division $division) => [
                'id' => $division->id,
                'name' => $division->name,
            ])->all(),
            'headlines' => $this->headlines($year),
            'winners' => [
                'centrefire' => $this->winnerRigs($year, 'PRS', $divisionId),
                'rimfire' => $this->winnerRigs($year, 'PR22', $divisionId),
            ],
            'group' => [
                'key' => $this->groupKey($series, $scope),
                'size' => $size,
                'shared' => $shared,
                'published' => $group['published'],
                'completion' => $size > 0 ? (int) round($shared / $size * 100) : 0,
            ],
            'chart' => [
                'default' => $defaultChart,
                'selected' => $selectedChart,
                'available' => $available,
                'segments' => $this->chartSegments($selectedChart === 'cartridge' ? $cartridgeRows : $brandRows),
            ],
            'promoted' => $promoted,
            'more' => array_values($lines),
        ];
    }

    /**
     * Shooters who listed one normalised gear value.
     *
     * @return array<string, mixed>|null
     */
    public function drilldown(int $year, string $series, string $scope, ?int $divisionId, string $category, string $brand): ?array
    {
        $field = null;
        foreach (self::FIELDS as $candidate) {
            if ($candidate['key'] === $category) {
                $field = $candidate;
                break;
            }
        }
        if ($field === null) {
            return null;
        }

        $page = $this->page($year, $series, $scope, $divisionId, null);
        $rows = [];
        foreach (array_merge($page['promoted'], $page['more']) as $line) {
            if ($line['key'] === $category) {
                $rows = $line['full'];
                break;
            }
        }
        if ($category === 'cartridge' && $rows === []) {
            $code = $page['series'] === 'rimfire' ? 'PR22' : 'PRS';
            $scorers = $this->scorers($year, $page['division_id']);
            $limit = match ($page['scope']) {
                'podium' => 3,
                'top10' => 10,
                'top25' => 25,
                default => null,
            };
            $ids = $limit === null ? [] : $this->standingIds($year, $code, $limit, $page['division_id']);
            $rifles = $this->rifles($scorers->keys()->map(fn ($id) => (int) $id)->all(), $ids);
            $group = $limit === null
                ? $this->seriesGroup($scorers, $rifles, $code)
                : $this->rankedGroup($year, $code, $rifles, $limit, $page['division_id']);
            $rows = $this->rankField($group['pairs'], 'cartridge', 'cartridge')['rows'];
        }

        $matched = false;
        foreach ($rows as $row) {
            if ($row['label'] === $brand) {
                $matched = true;
                break;
            }
        }

        $code = $page['series'] === 'rimfire' ? 'PR22' : 'PRS';
        $scorers = $this->scorers($year, $page['division_id']);
        $limit = match ($page['scope']) {
            'podium' => 3,
            'top10' => 10,
            'top25' => 25,
            default => null,
        };
        $standingIds = $limit === null ? [] : $this->standingIds($year, $code, $limit, $page['division_id']);
        $rifles = $this->rifles($scorers->keys()->map(fn ($id) => (int) $id)->all(), $standingIds);
        $group = $limit === null
            ? $this->seriesGroup($scorers, $rifles, $code)
            : $this->rankedGroup($year, $code, $rifles, $limit, $page['division_id']);

        $userIds = [];
        foreach ($group['pairs'] as [$userId, $rifle]) {
            $raw = $this->rawValue($rifle, $field['source']);
            $label = $field['key'] === 'chassis_model'
                ? $raw
                : $this->gear->normalise($field['key'], $raw);
            if ($label === $brand) {
                $userIds[] = $userId;
            }
        }

        $users = User::query()->whereIn('id', $userIds)->with('membership')->get()->keyBy('id');
        $ranks = Standing::query()
            ->where('season', (string) $year)
            ->where('series', $code)
            ->whereNull('province_id')
            ->when(
                $page['division_id'],
                fn ($query) => $query->where('division_id', $page['division_id']),
                fn ($query) => $query->whereNull('division_id'),
            )
            ->whereIn('user_id', $userIds === [] ? [0] : $userIds)
            ->get()
            ->keyBy('user_id');

        $shooters = [];
        foreach ($userIds as $userId) {
            $user = $users->get($userId);
            if ($user === null) {
                continue;
            }
            $standing = $ranks->get($userId);
            $shooters[] = [
                'name' => $user->name,
                'url' => $this->profileUrl($user, $year),
                'place' => $standing?->rank === null ? null : (int) $standing->rank,
            ];
        }
        usort($shooters, function (array $a, array $b): int {
            if ($a['place'] === $b['place']) {
                return strcmp($a['name'], $b['name']);
            }
            if ($a['place'] === null) {
                return 1;
            }
            if ($b['place'] === null) {
                return -1;
            }

            return $a['place'] <=> $b['place'];
        });

        return [
            'year' => $year,
            'series' => $page['series'],
            'series_label' => $page['series_label'],
            'scope' => $page['scope'],
            'scope_label' => $page['scope_label'],
            'division_id' => $page['division_id'],
            'category' => $category,
            'category_label' => $field['label'],
            'brand' => $brand,
            'listed' => $matched,
            'shooters' => $shooters,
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
                $block['rows'] = array_slice($block['rows'], 0, self::LIMIT);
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
    private function scorers(int $year, ?int $divisionId = null): Collection
    {
        return Score::query()
            ->whereNotNull('scores.user_id')
            ->whereIn('scores.status', ScoreValidationService::VISIBLE_STATUSES)
            ->join('matches', 'matches.id', '=', 'scores.match_id')
            ->whereIn('matches.match_type', ['PR22', 'PRS'])
            ->whereYear('matches.match_date', $year)
            ->when($divisionId, fn ($query) => $query->where('scores.division_id', $divisionId))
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
            ->with(['make:id,name', 'model:id,name', 'calibre:id,name', 'opticMake:id,name', 'opticModel:id,name'])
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
     * @return array<int, int>
     */
    private function standingIds(int $year, string $series, int $rankLimit, ?int $divisionId): array
    {
        return $this->standingQuery($year, $series, $divisionId)
            ->whereNotNull('rank')
            ->where('rank', '<=', $rankLimit)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();
    }

    /**
     * @param  Collection<string, RifleConfiguration>  $rifles
     * @return array{size: int, published: bool, shared_people: int, pairs: array<int, array{0: int, 1: RifleConfiguration}>}
     */
    private function rankedGroup(int $year, string $series, Collection $rifles, int $rankLimit, ?int $divisionId): array
    {
        $base = $this->standingQuery($year, $series, $divisionId);
        $published = (clone $base)->exists();
        $rows = (clone $base)
            ->whereNotNull('rank')
            ->where('rank', '<=', $rankLimit)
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

    private function standingQuery(int $year, string $series, ?int $divisionId)
    {
        return Standing::query()
            ->where('series', $series)
            ->where('season', (string) $year)
            ->whereNull('province_id')
            ->when(
                $divisionId,
                fn ($query) => $query->where('division_id', $divisionId),
                fn ($query) => $query->whereNull('division_id'),
            );
    }

    private function groupKey(string $series, string $scope): string
    {
        return match ($scope) {
            'podium' => $series.'_podium',
            'top10' => $series.'_top',
            'top25' => $series.'_top25',
            default => $series,
        };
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
     * @return Collection<int, Division>
     */
    private function divisions(int $year): Collection
    {
        $ids = Score::query()
            ->whereNotNull('scores.user_id')
            ->whereNotNull('scores.division_id')
            ->whereIn('scores.status', ScoreValidationService::VISIBLE_STATUSES)
            ->join('matches', 'matches.id', '=', 'scores.match_id')
            ->whereIn('matches.match_type', ['PR22', 'PRS'])
            ->whereYear('matches.match_date', $year)
            ->distinct()
            ->pluck('scores.division_id');

        return Division::query()->whereIn('id', $ids)->ordered()->get(['id', 'name']);
    }

    /**
     * @return array<string, mixed>
     */
    private function headlines(int $year): array
    {
        $hasHostClub = Schema::hasColumn('matches', 'club_id');
        $columns = [
            'scores.user_id',
            'scores.match_id',
            'scores.raw_meta',
            'matches.name as match_name',
        ];
        if ($hasHostClub) {
            $columns[] = 'matches.club_id';
        }

        $scores = Score::query()
            ->whereNotNull('scores.user_id')
            ->whereIn('scores.status', ScoreValidationService::VISIBLE_STATUSES)
            ->join('matches', 'matches.id', '=', 'scores.match_id')
            ->whereIn('matches.match_type', ['PR22', 'PRS'])
            ->whereYear('matches.match_date', $year)
            ->get($columns);

        $users = [];
        $fields = [];
        $clubs = [];
        $stages = 0;
        $rounds = 0;
        $sawStages = false;
        $sawRounds = false;
        $byMatch = [];

        foreach ($scores as $score) {
            $userId = (int) $score->user_id;
            $matchId = (int) $score->match_id;
            $users[$userId] = true;
            $fields[$matchId]['name'] = (string) $score->match_name;
            $fields[$matchId]['users'][$userId] = true;
            if ($hasHostClub && $score->club_id) {
                $clubs[(int) $score->club_id] = true;
            }
            $byMatch[$matchId][] = $score;
        }

        foreach ($byMatch as $matchScores) {
            $stageShots = [];
            $stageUsers = [];
            foreach ($matchScores as $score) {
                $meta = is_array($score->raw_meta) ? $score->raw_meta : [];
                $stageRows = $meta['impact']['stages'] ?? null;
                if (! is_array($stageRows)) {
                    continue;
                }
                foreach ($stageRows as $stage) {
                    if (! is_array($stage)) {
                        continue;
                    }
                    $key = (string) ($stage['id'] ?? '');
                    if ($key === '' || $key === '0') {
                        $key = trim((string) ($stage['name'] ?? ''));
                    }
                    if ($key === '') {
                        continue;
                    }
                    $sawStages = true;
                    $maxShots = (int) ($stage['max_shots'] ?? 0);
                    $stageShots[$key] = max($stageShots[$key] ?? 0, $maxShots);
                    $stageUsers[$key][(int) $score->user_id] = true;
                }
            }
            $stages += count($stageShots);
            foreach ($stageShots as $key => $maxShots) {
                if ($maxShots > 0) {
                    $sawRounds = true;
                    $rounds += $maxShots * count($stageUsers[$key] ?? []);
                }
            }
        }

        $sizes = [];
        $biggest = null;
        foreach ($fields as $field) {
            $count = count($field['users']);
            $sizes[] = $count;
            if ($biggest === null || $count > $biggest['count']) {
                $biggest = ['name' => $field['name'], 'count' => $count];
            }
        }

        $provinceCount = 0;
        if ($users !== []) {
            $provinceCount = User::query()
                ->whereIn('id', array_keys($users))
                ->whereNotNull('province_id')
                ->pluck('province_id')
                ->unique()
                ->count();
        }

        $matchCount = count($fields);

        return [
            'shooters' => count($users),
            'matches' => $matchCount,
            'stages' => $sawStages ? $stages : null,
            'rounds' => $sawRounds ? $rounds : null,
            'clubs' => $hasHostClub ? count($clubs) : null,
            'provinces' => $provinceCount,
            'biggest' => $biggest,
            'average_field' => $matchCount > 0 ? round(array_sum($sizes) / $matchCount, 1) : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function winnerRigs(int $year, string $series, ?int $divisionId): array
    {
        $rows = $this->standingQuery($year, $series, $divisionId)
            ->where('rank', 1)
            ->with('user.membership')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $tied = $rows->count() > 1;
        $rifles = $this->rifles([], $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $cards = [];
        foreach ($rows as $standing) {
            $user = $standing->user;
            if ($user === null) {
                continue;
            }
            $rifle = $rifles->get($user->id.'|'.$series);
            $cards[] = [
                'name' => $user->name,
                'url' => $this->profileUrl($user, $year),
                'place' => $tied ? 'T1' : '1',
                'fields' => $this->rigFields($rifle),
            ];
        }

        return $cards;
    }

    /**
     * @return array<int, array{label: string, value: string}>
     */
    private function rigFields(?RifleConfiguration $rifle): array
    {
        $dash = '—';
        if ($rifle === null) {
            return [
                ['label' => 'Rifle', 'value' => $dash],
                ['label' => 'Chassis', 'value' => $dash],
                ['label' => 'Scope', 'value' => $dash],
                ['label' => 'Barrel', 'value' => $dash],
                ['label' => 'Action', 'value' => $dash],
                ['label' => 'Ammo', 'value' => $dash],
                ['label' => 'Bipod', 'value' => $dash],
            ];
        }

        $rifleName = trim(implode(' ', array_filter([
            $this->gear->normalise('rifle_brand', $rifle->make?->name),
            $rifle->model?->name,
        ])));
        $scope = trim(implode(' ', array_filter([
            $this->gear->normalise('scope_brand', $rifle->opticMake?->name ?: $rifle->optic_make),
            $rifle->opticModel?->name ?: $rifle->optic_model,
        ])));
        $ammo = $this->gear->normalise('cartridge', $rifle->calibre?->name);
        $bullet = $this->gear->normalise('bullet', $rifle->bullet_make);
        if ($ammo !== null && $bullet !== null) {
            $ammo .= ' · '.$bullet;
        }
        $chassis = $this->chassisModelLabel($rifle) ?? $this->gear->normalise('chassis_make', ChassisName::from($rifle->chassis_description)->make);

        return [
            ['label' => 'Rifle', 'value' => $rifleName !== '' ? $rifleName : $dash],
            ['label' => 'Chassis', 'value' => $chassis ?? $dash],
            ['label' => 'Scope', 'value' => $scope !== '' ? $scope : $dash],
            ['label' => 'Barrel', 'value' => $this->gear->normalise('barrel', $rifle->barrel_description) ?? $dash],
            ['label' => 'Action', 'value' => $this->gear->normalise('action', $rifle->action_description) ?? $dash],
            ['label' => 'Ammo', 'value' => $ammo ?? $dash],
            ['label' => 'Bipod', 'value' => $this->gear->normalise('bipod', $rifle->bipod_description) ?? $dash],
        ];
    }

    private function profileUrl(User $user, int $year): string
    {
        $number = $user->membership?->saprf_number;
        if (is_string($number) && $number !== '') {
            return route('shooters.show.season', ['saprfNumber' => $number, 'season' => $year]);
        }

        return route('standings.shooter', ['season' => (string) $year, 'user' => $user->id]);
    }

    /**
     * @param  array<int, array{label: string, count: int}>  $rows
     * @return array<int, array{label: string, count: int, other: bool}>
     */
    private function capRows(array $rows, string $noun): array
    {
        $head = array_slice($rows, 0, 8);
        $tail = array_slice($rows, 8);
        $capped = [];
        foreach ($head as $row) {
            $capped[] = ['label' => $row['label'], 'count' => $row['count'], 'other' => false];
        }
        if ($tail !== []) {
            $capped[] = [
                'label' => 'Other ('.count($tail).' '.Str::plural($noun, count($tail)).')',
                'count' => array_sum(array_column($tail, 'count')),
                'other' => true,
            ];
        }

        return $capped;
    }

    /**
     * @param  array<int, array{label: string, count: int}>  $rows
     * @return array<int, array{label: string, count: int, pct: float, color: string, offset: float}>
     */
    private function chartSegments(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $top = array_slice($rows, 0, 5);
        $rest = array_slice($rows, 5);
        if ($rest !== []) {
            $top[] = [
                'label' => 'Other',
                'count' => array_sum(array_column($rest, 'count')),
            ];
        }

        $total = array_sum(array_column($top, 'count'));
        if ($total < 1) {
            return [];
        }

        $colors = ['#047857', '#059669', '#34d399', '#6ee7b7', '#a7f3d0', '#d6d3d1'];
        $segments = [];
        $used = 0.0;
        $cursor = 25.0;
        foreach ($top as $index => $row) {
            $last = $index === count($top) - 1;
            $pct = $last ? round(100 - $used, 2) : round($row['count'] / $total * 100, 2);
            $used += $pct;
            $segments[] = [
                'label' => $row['label'],
                'count' => $row['count'],
                'pct' => $pct,
                'color' => $colors[$index] ?? '#d6d3d1',
                'offset' => $cursor,
            ];
            $cursor -= $pct;
        }

        return $segments;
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
            'rows' => $rows,
        ];
    }

    private function rawValue(RifleConfiguration $rifle, string $source): ?string
    {
        return match ($source) {
            'rifle_brand' => $rifle->make?->name,
            'cartridge' => $rifle->calibre?->name,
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
