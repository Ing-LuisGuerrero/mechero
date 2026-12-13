<?php

namespace App\Http;

use App\Models\Team;
use SensitiveParameter;

class DashboardCookies extends PersonalAreaCookies
{
    public const string AREA = 'dashboard';

    public function restaurantBinding(Team $restaurant, #[SensitiveParameter] string $credential): string
    {
        return hash_hmac('sha256', $restaurant->id.':'.$restaurant->reactivation_version, $credential);
    }
}
