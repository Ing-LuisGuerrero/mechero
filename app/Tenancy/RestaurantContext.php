<?php

namespace App\Tenancy;

use App\Models\Team;
use LogicException;

final class RestaurantContext
{
    private ?Team $restaurant = null;

    public function establish(Team $restaurant): void
    {
        if ($this->restaurant !== null && ! $this->restaurant->is($restaurant)) {
            throw new LogicException('Cannot switch restaurants within an established context.');
        }

        $this->restaurant = $restaurant;
    }

    public function isEstablished(): bool
    {
        return $this->restaurant !== null;
    }

    public function restaurant(): Team
    {
        return $this->restaurant ?? throw new MissingRestaurantContext;
    }
}
