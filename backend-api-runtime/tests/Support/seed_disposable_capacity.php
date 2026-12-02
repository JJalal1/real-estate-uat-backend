<?php

// Disposable CI only. This is not an artisan command or a deploy-time seeder.
if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('AQER_CAPACITY_DISPOSABLE') !== '20261025'
    || getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== 'aqer_capacity'
    || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_URL')) {
    fwrite(STDERR, "Disposable capacity preflight rejected.\n"); exit(1);
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$report = app(\Database\Seeders\DohaCapacityFixture::class)->seed();
file_put_contents(__DIR__.'/../../../capacity-fixture.json',json_encode($report,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
fwrite(STDOUT,"AQER_CAPACITY_FIXTURE ".json_encode(array_diff_key($report,['spatial_explain'=>true]))."\n");
