<?php

namespace Tests;

use App\Models\Branch;
use App\Models\Team;
use App\Models\User;
use App\Services\DashboardAccess;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function freshAccountAs(User $user): static
    {
        session()->regenerate(true);
        session()->forget('password_hash_web');
        session()->put('dashboard_entry_versions', $user->teamMemberships()->pluck('dashboard_entry_version', 'id')->all());

        return $this->actingAs($user)->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    }

    protected function dashboardAs(User $user, Team $restaurant): static
    {
        config(['auth.allow_insecure_dashboard' => true]);

        return $this->freshAccountAs($user)
            ->withSession(['_token' => 'test-csrf'])
            ->withHeaders(['Origin' => url('/'), 'X-CSRF-TOKEN' => 'test-csrf',
                'X-Dashboard-Context' => app(DashboardAccess::class)->restaurantBinding($restaurant->fresh())]);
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
