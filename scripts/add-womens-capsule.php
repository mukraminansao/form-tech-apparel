<?php

use App\Services\AddWomensCapsule;
use Illuminate\Contracts\Console\Kernel;

// Add the approved capsule without resetting or reseeding existing records.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
echo json_encode(app(AddWomensCapsule::class)->apply(), JSON_PRETTY_PRINT)."\n";
