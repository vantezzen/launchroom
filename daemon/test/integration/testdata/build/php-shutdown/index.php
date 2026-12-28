<?php

if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/slow') {
    for ($i = 0; $i < 30; $i++) {
        usleep(100_000);
    }

    echo "done\n";

    return;
}

echo "ok\n";
