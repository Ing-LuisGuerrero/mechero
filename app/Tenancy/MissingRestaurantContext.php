<?php

namespace App\Tenancy;

use LogicException;

final class MissingRestaurantContext extends LogicException
{
    protected $message = 'No restaurant has been established for this operation.';
}
