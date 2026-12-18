<?php

use App\Services\AddCatalogColorways;
use Illuminate\Contracts\Console\Kernel;

// Add the owner-approved colorways without reseeding/resetting a working store.
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
echo json_encode(app(AddCatalogColorways::class)->apply(), JSON_PRETTY_PRINT)."\n";
