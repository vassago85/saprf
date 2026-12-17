<?php

namespace App\Services;

class GearNormaliser
{
    public function normalise(string $column, ?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($raw)) ?? '';
        if ($collapsed === '') {
            return null;
        }

        $key = mb_strtolower($collapsed);
        $aliases = config('gear_aliases.'.$column, []);

        if (is_array($aliases) && isset($aliases[$key])) {
            return $aliases[$key];
        }

        return mb_convert_case($key, MB_CASE_TITLE, 'UTF-8');
    }
}
