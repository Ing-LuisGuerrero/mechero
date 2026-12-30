<?php

namespace App\Http;

use App\Data\ServiceDevice;
use App\Enums\AreaCookiePurpose;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use SensitiveParameter;

class PersonalServiceCookies extends PersonalAreaCookies
{
    public const string AREA = 'personal_service';

    public function device(Request $request, #[SensitiveParameter] string $credential): ServiceDevice
    {
        $profile = $this->credential($request, AreaCookiePurpose::RecentApprovers);
        if ($profile === null) {
            $profile = hash_hmac('sha256', self::AREA.'-approvers', $credential);
            if ($request->routeIs('service.approvals')) {
                Cookie::queue($this->issue($request, $profile, AreaCookiePurpose::RecentApprovers));
            }
        }

        return ServiceDevice::personal($credential, $profile);
    }
}
