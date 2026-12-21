<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

foreach (['APP_SECRET', 'TOTP_KEY'] as $name) {
    $_SERVER[$name] = bin2hex(random_bytes(32));
}
