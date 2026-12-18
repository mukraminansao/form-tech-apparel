<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

// Disposable browser-test database only. Never point this fixture at the app database.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.connections.pgsql.database') !== 'form_tech_e2e') {
    fwrite(STDERR, "Browser setup requires APP_ENV=testing and DB_DATABASE=form_tech_e2e.\n");
    exit(1);
}
Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('db:seed', ['--force' => true]);
$directory = base_path('.setup');
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
$credentials = ['email' => 'browser-staff@example.test', 'password' => bin2hex(random_bytes(24))];
User::create(['name' => 'Disposable Browser Staff', ...$credentials, 'is_admin' => true]);
file_put_contents($directory.'/browser-credentials.json', json_encode($credentials));
chmod($directory.'/browser-credentials.json', 0600);
echo "Disposable browser fixtures ready. No app data changed.\n";
