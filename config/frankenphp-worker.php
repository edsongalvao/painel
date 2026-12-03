<?php

declare(strict_types=1);

while (frankenphp_handle_request()) {
    require dirname(__DIR__) . '/public/index.php';
    gc_collect_cycles();
}
