<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
DB::statement("SET application_name = 'race_worker'");
$path = isset($argv[4]) ? '/api/orders/'.$argv[2].'/'.$argv[4] : '/api/orders';
$request = Request::create($path, 'POST', [], [], [], [
    'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$argv[1],
    ...isset($argv[5]) ? ['HTTP_IDEMPOTENCY_KEY' => $argv[5]] : [],
], json_encode(['listing' => (int) $argv[2], 'quantity' => 1, 'key' => ($argv[3] ?? (string) Str::uuid())]));
$response = $kernel->handle($request);
echo $response->getStatusCode();
if ($response->getStatusCode() >= 500) {
    fwrite(STDERR, $response->getContent());
    exit(1);
}
