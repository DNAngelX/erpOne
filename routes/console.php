<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('foundation:relay-outbox')->everyTenSeconds()->withoutOverlapping(1);
