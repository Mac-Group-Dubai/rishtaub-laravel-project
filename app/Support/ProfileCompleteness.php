<?php

namespace App\Support;

use App\Models\Profile;

class ProfileCompleteness
{
    // Same list as PROFILE_REQUIRED in the live site (src/lib/db.ts)
    public const REQUIRED = [
        'first_name', 'last_name', 'dob', 'gender', 'city', 'country',
        'religion', 'education', 'profession', 'about',
    ];

    // Names of the required fields that are still empty, in the live order
    public static function missing(Profile $profile): array
    {
        return array_values(array_filter(self::REQUIRED, function (string $field) use ($profile) {
            $value = $profile->{$field};

            return $value === null || trim((string) $value) === '';
        }));
    }
}
