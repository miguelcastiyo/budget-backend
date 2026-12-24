<?php

declare(strict_types=1);

use App\Core\Config;
use App\Database\Connection;
use App\Mail\Mailer;
use App\Mail\PasswordResetDelivery;

require __DIR__ . '/../src/bootstrap.php';

try {
    $config = Config::load(dirname(__DIR__));
    $delivery = new PasswordResetDelivery(Connection::make($config), $config, new Mailer($config));
    $counts = $delivery->run();
} catch (Throwable $error) {
    fwrite(STDERR, json_encode(['event' => 'password_reset_delivery_failed', 'error_type' => $error::class]) . PHP_EOL);
    exit(1);
}

echo json_encode(['event' => 'password_reset_delivery_completed'] + $counts) . PHP_EOL;
exit($counts['retrying'] > 0 ? 1 : 0);
