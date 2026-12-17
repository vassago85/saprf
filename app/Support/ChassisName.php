<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Splits a free-text chassis line into a make and a model.
 * "AIM Engineering", "AIM" and "Aim Delta 22" share the make AIM.
 * "APW B-2 Spirit" and "APW B2 Spirit" share the model B2 Spirit.
 */
final class ChassisName
{
    /**
     * Lower-case alias => display make. Longer aliases are tried first.
     *
     * @var array<string, string>
     */
    private const MAKES = [
        'aim engineering' => 'AIM',
        'kinetic research group' => 'KRG',
        'kinetic research' => 'KRG',
        'masterpiece arms' => 'MPA',
        'mcmillan' => 'McMillan',
        'foundation' => 'Foundation',
        'grayboe' => 'Grayboe',
        'manners' => 'Manners',
        'magpul' => 'Magpul',
        'gun warrior' => 'Gun Warrior',
        'gunwarrior' => 'Gun Warrior',
        'warrrior' => 'Gun Warrior',
        'warrior' => 'Gun Warrior',
        'cadex' => 'Cadex',
        'vision' => 'Vision',
        'woox' => 'WOOX',
        'mdt' => 'MDT',
        'mpa' => 'MPA',
        'krg' => 'KRG',
        'aim' => 'AIM',
        'apw' => 'APW',
        'xlr' => 'XLR',
        'grs' => 'GRS',
        'pdc' => 'PDC',
    ];

    public function __construct(
        public readonly ?string $make,
        public readonly ?string $model,
    ) {}

    public static function from(?string $value): self
    {
        $cleaned = self::clean($value);
        if ($cleaned === null) {
            return new self(null, null);
        }

        $lower = mb_strtolower($cleaned);
        $aliases = self::MAKES;
        uksort($aliases, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($aliases as $alias => $canonical) {
            if ($lower === $alias) {
                return new self($canonical, null);
            }

            if (str_starts_with($lower, $alias.' ')) {
                $model = trim(mb_substr($cleaned, mb_strlen($alias)));

                return new self($canonical, $model === '' ? null : $model);
            }
        }

        return new self($cleaned, null);
    }

    private static function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $stripped = preg_replace('/(?<=\p{L}|\p{N})[\-–—](?=\p{L}|\p{N})/u', '', trim($value)) ?? '';
        $collapsed = preg_replace('/\s+/u', ' ', $stripped) ?? '';

        return $collapsed === '' ? null : $collapsed;
    }
}
