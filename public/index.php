<?php

declare(strict_types=1);

use App\Core\App;
use App\Http\Request;

require __DIR__ . '/../src/bootstrap.php';

$request = Request::capture();
$response = App::probe($request) ?? App::create()->handle($request);
$response->send();
