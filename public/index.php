<?php

declare(strict_types=1);

use App\Core\App;
use App\Http\Request;

// An API never renders PHP errors into responses; they go to the error log.
ini_set('display_errors', '0');

require __DIR__ . '/../src/bootstrap.php';

App::serve(Request::capture())->send();
