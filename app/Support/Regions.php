<?php

namespace App\Support;

class Regions
{
    /**
     * @return array<string, list<string>>
     */
    public static function all(): array
    {
        $decoded = json_decode((string) file_get_contents(database_path('data/regions.json')), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array<string, string>
     */
    public static function provinces(): array
    {
        $names = array_keys(self::all());

        return array_combine($names, $names) ?: [];
    }

    /**
     * @return array<string, string>
     */
    public static function cities(?string $province): array
    {
        $cities = self::all()[$province] ?? [];

        return array_combine($cities, $cities) ?: [];
    }

    public static function provinceOf(string $city): ?string
    {
        foreach (self::all() as $province => $cities) {
            if (in_array($city, $cities, true)) {
                return $province;
            }
        }

        return null;
    }
}
