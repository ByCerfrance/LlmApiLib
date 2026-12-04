<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Transport\Fixture;

// HTTP proxy that establishes the CONNECT tunnel, then hangs up before the origin answers.
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
$client = @stream_socket_accept($server, 5);

if ($client !== false) {
    while (($line = fgets($client)) !== false && trim($line) !== '') {
    }
    fwrite($client, "HTTP/1.1 200 Connection established\r\n\r\n");
    fclose($client);
}
