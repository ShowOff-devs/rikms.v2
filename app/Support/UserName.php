<?php

namespace App\Support;

use Illuminate\Support\Str;

class UserName
{
    /** @return array{name: string, first_name: string, last_name: ?string} */
    public static function attributes(string $fullName): array
    {
        $name = Str::squish($fullName);
        [$firstName, $lastName] = array_pad(explode(' ', $name, 2), 2, null);

        return ['name' => $name, 'first_name' => $firstName, 'last_name' => $lastName];
    }
}
