<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Transport\Fixture;

header('Content-Type: text/event-stream');

if (($_GET['mode'] ?? '') === 'silent') {
    // Nothing is sent, not even the headers.
    sleep(5);

    return;
}

if (($_GET['mode'] ?? '') === 'trickle') {
    // Events at a regular interval, in milliseconds; the stream ends with the last one.
    for ($event = 0; $event < (int) $_GET['count']; $event++) {
        if ($event > 0) {
            usleep((int) $_GET['interval'] * 1000);
        }
        echo 'data: ' . $event . "\n\n";
        flush();
    }

    return;
}
echo "data: first\n\n";
flush();
$deadline = microtime(true) + 5;
while (!is_file($_GET['signal'] ?? '') && microtime(true) < $deadline) {
    usleep(10000);
    clearstatcache();
}
echo is_file($_GET['signal'] ?? '') ? "data: progressive\n\n" : "data: buffered\n\n";
flush();
