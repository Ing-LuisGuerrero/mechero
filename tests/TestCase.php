<?php

namespace Tests;

use App\Http\DashboardCookies;
use App\Models\Branch;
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
            ->withHeaders(['Origin' => url('/'), 'X-CSRF-TOKEN' => 'test-csrf',
                'X-Dashboard-Context' => app(DashboardCookies::class)->restaurantBinding($restaurant->fresh(), $credential)]);
    }

    protected function withdrawRestaurant(Team $restaurant): void
    {
        $index = route('establishment.index', $restaurant);
        $revision = $this->get($index)->assertOk()->inertiaProps('availability.revision');
        $this->post(route('establishment.withdraw', $restaurant), [
            'revision' => $revision, 'confirmed' => true, 'password' => 'password',
        ])->assertRedirect($index)->assertSessionHasNoErrors();
    }

    protected function closeBranch(Team $restaurant, Branch $branch): void
    {
        $index = route('establishment.index', $restaurant);
        $branches = $this->get($index)->assertOk()->inertiaProps('branches');
        $review = collect($branches)->sole('slug', $branch->slug);
        $this->post(route('establishment.close', [$restaurant, $branch->slug]), [
            'revision' => $review['closureRevision'], 'confirmed' => true, 'password' => 'password',
        ])->assertRedirect($index)->assertSessionHasNoErrors();
    }

    protected function reopenBranch(Team $restaurant, Branch $branch): void
    {
        $index = route('establishment.index', $restaurant);
        $closed = $this->get($index)->assertOk()->inertiaProps('closedBranches');
        $review = collect($closed)->sole('slug', $branch->slug);
        $this->post(route('establishment.reopen', [$restaurant, $branch->slug]), [
            'revision' => $review['revision'], 'confirmed' => true,
        ])->assertRedirect($index)->assertSessionHasNoErrors();
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
