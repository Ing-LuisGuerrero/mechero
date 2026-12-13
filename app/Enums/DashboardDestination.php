<?php

namespace App\Enums;

use Illuminate\Http\Request;

/** Restaurant pages that can be reopened after sign-in without resuming a form or action. */
enum DashboardDestination: string
{
    case Home = 'dashboard';
    case Establishment = 'establishment.index';
    case Employees = 'employees';
    case Roles = 'roles';
    case Invitations = 'employee-invitations.index';
    case Terminals = 'terminal-management';

    /** @return array{}|array{dashboard: 1, restaurant?: string, section?: string} */
    public static function loginQuery(Request $request): array
    {
        if (! $request->boolean('dashboard')) {
            return [];
        }

        $restaurant = $request->query('restaurant');
        $section = $request->query('section', self::Home->value);
        $page = is_string($section) ? self::tryFrom($section) : null;
        if ($page && is_string($restaurant) && preg_match('/\A[\pL\pN_-]+\z/u', $restaurant)) {
            return ['dashboard' => 1, 'restaurant' => $restaurant, 'section' => $page->value];
        }

        return ['dashboard' => 1];
    }

    /** @param array{}|array{dashboard: 1, restaurant?: string, section?: string} $query */
    public static function fromLogin(array $query): ?string
    {
        if (! $query) {
            return null;
        }

        return isset($query['section'], $query['restaurant'])
            ? route($query['section'], ['current_team' => $query['restaurant']], false)
            : route('restaurants', absolute: false);
    }
}
