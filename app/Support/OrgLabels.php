<?php

namespace App\Support;

use App\Models\School;

class OrgLabels
{
    protected static ?int $cachedSchoolId = null;
    protected static ?array $cachedLabels = null;

    /**
     * Get the label map for the active organization in session (or an explicit School/type).
     *
     * @return array<string, string>
     */
    public static function current(?School $school = null): array
    {
        if ($school) {
            return $school->labels();
        }

        $activeId = (int) session('active_school_id', 0);
        if ($activeId <= 0) {
            return School::labelsForType(School::TYPE_SCHOOL);
        }

        if (static::$cachedSchoolId === $activeId && static::$cachedLabels !== null) {
            return static::$cachedLabels;
        }

        $found = School::find($activeId);
        static::$cachedSchoolId = $activeId;
        static::$cachedLabels = $found
            ? $found->labels()
            : School::labelsForType(School::TYPE_SCHOOL);

        return static::$cachedLabels;
    }

    public static function get(string $key, ?School $school = null): string
    {
        $map = static::current($school);

        return $map[$key] ?? ucfirst(str_replace('_', ' ', $key));
    }

    public static function flush(): void
    {
        static::$cachedSchoolId = null;
        static::$cachedLabels = null;
    }
}
