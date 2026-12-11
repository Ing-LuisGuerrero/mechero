<?php

namespace Tests;

use App\Models\Team;
use App\Models\User;
use App\Services\DashboardSessions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function dashboardAs(User $user, Team $restaurant): static
    {
        config(['auth.guards.dashboard.allow_insecure_cookies' => true]);
        $credential = app(DashboardSessions::class)->authenticateWithPassword($user->email, 'password');

        return $this->withCookie('mechero_dashboard_local', $credential)
            ->withSession(['_token' => 'test-csrf'])
            ->withHeaders(['Origin' => 'http://localhost', 'X-CSRF-TOKEN' => 'test-csrf',
                'X-Dashboard-Context' => hash_hmac('sha256', (string) $restaurant->id, $credential)]);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
