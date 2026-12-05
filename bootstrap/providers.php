<?php

use App\Foundation\Modules;
use App\Providers\AppServiceProvider;

return [AppServiceProvider::class, ...Modules::providers()];
