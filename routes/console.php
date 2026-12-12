<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('employees:deliver')->everyMinute()->withoutOverlapping();
