<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

class ServiceSignInRequired extends AuthorizationException {}
