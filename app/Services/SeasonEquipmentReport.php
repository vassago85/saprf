<?php

namespace App\Services;

use App\Models\RifleConfiguration;
use App\Models\Score;
use App\Models\Standing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class SeasonEquipmentReport
{
    private const LIMIT = 10;

    /**
     * @var array<int, array{key: string, label: string, source: string}>
     */
    private const FIELDS = [
        ['key' => 'rifle_brand', 'label' => 'Rifle brand', 'source' => 'rifle_brand'],
        ['key' => 'scope_brand', 'label' => 'Scope brand', 'source' => 'scope_brand'],
        ['key' => 'chassis', 'label' => 'Chassis', 'source' => 'chassis_description'],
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
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forYear(int $year): array
    {
        $scorers = $this->scorers($year);
        $rifles = $this->rifles(
            $scorers->keys()->map(fn ($id) => (int) $id)->all(),
            $this->topTenIds($year),
        );

        $groups = [
            'everyone' => $this->everyoneGroup($scorers, $rifles),
            'centrefire' => $this->topTenGroup($year, 'PRS', 'Centrefire top 10', $rifles),
            'rimfire' => $this->topTenGroup($year, 'PR22', 'Rimfire top 10', $rifles),
        ];

        $lines = [];
        foreach (self::FIELDS as $field) {
            $rendered = [];
            $any = false;
            foreach ($groups as $key => $group) {
                $block = $this->rankField($group['pairs'], $field['source']);
                $block['size'] = $group['size'];
                $block['published'] = $group['published'];
                $rendered[$key] = $block;
                $any = $any || $block['shared'] > 0;
            }
            if ($any) {
                $lines[] = [
                    'key' => $field['key'],
                    'label' => $field['label'],
                    'groups' => $rendered,
                ];
            }
        }

        return [
            'year' => $year,
            'years' => $this->years(),
            'shooters' => $scorers->count(),
            'shared_rifles' => $groups['everyone']['shared_people'],
            'groups' => [
                'everyone' => ['label' => 'Everyone who shot', 'size' => $groups['everyone']['size'], 'published' => true],
                'centrefire' => ['label' => 'Centrefire top 10', 'size' => $groups['centrefire']['size'], 'published' => $groups['centrefire']['published']],
                'rimfire' => ['label' => 'Rimfire top 10', 'size' => $groups['rimfire']['size'], 'published' => $groups['rimfire']['published']],
            ],
            'lines' => $lines,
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
    private function everyoneGroup(Collection $scorers, Collection $rifles): array
    {
        $pairs = [];
        $shared = [];
        foreach ($scorers as $userId => $seriesList) {
            foreach ($seriesList as $series) {
                $rifle = $rifles->get($userId.'|'.$series);
                if ($rifle === null) {
                    continue;
                }
                $pairs[] = [(int) $userId, $rifle];
                $shared[(int) $userId] = true;
            }
        }

        return [
            'size' => $scorers->count(),
            'published' => true,
            'shared_people' => count($shared),
            'pairs' => $pairs,
        ];
    }

    /**
     * @param  Collection<string, RifleConfiguration>  $rifles
     * @return array{size: int, published: bool, shared_people: int, pairs: array<int, array{0: int, 1: RifleConfiguration}>}
     */
    private function topTenGroup(int $year, string $series, string $label, Collection $rifles): array
    {
        unset($label);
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
            'shared_people' => 0,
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
     * @param  array<int, array{0: int, 1: RifleConfiguration}>  $pairs
     * @return array{shared: int, rows: array<int, array{label: string, count: int}>}
     */
    private function rankField(array $pairs, string $source): array
    {
        $usersByKey = [];
        $spellings = [];
        $shared = [];

        foreach ($pairs as [$userId, $rifle]) {
            $normalized = $this->normalize($this->rawValue($rifle, $source));
            if ($normalized === null) {
                continue;
            }
            $key = mb_strtolower($normalized);
            $usersByKey[$key][$userId] = true;
            $spellings[$key][$normalized][$userId] = true;
            $shared[$userId] = true;
        }

        $rows = [];
        foreach ($usersByKey as $key => $users) {
            $rows[] = [
                'label' => $this->preferredSpelling($spellings[$key]),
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
            default => $rifle->{$source},
        };
    }

    private function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($value)) ?? '';

        return $collapsed === '' ? null : $collapsed;
    }

    /**
     * @param  array<string, array<int, bool>>  $spellings
     */
    private function preferredSpelling(array $spellings): string
    {
        $best = null;
        $bestCount = -1;
        foreach ($spellings as $spelling => $users) {
            $count = count($users);
            if ($count > $bestCount || ($count === $bestCount && ($best === null || strcmp($spelling, $best) < 0))) {
                $best = $spelling;
                $bestCount = $count;
            }
        }

        return (string) $best;
    }
}
