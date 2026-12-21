<?php

declare(strict_types=1);

// A stand-in for the outside HTTPS server that the doctor check probes: it answers every request
// with 204. Arguments: the address to listen on, and the PEM file with its certificate and key.
[, $address, $pem] = $argv;
$server = stream_socket_server("tls://$address", $errorCode, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $pem]]));
if ($server === false) {
    fwrite(STDERR, "Could not listen on $address: $error\n");
    exit(1);
}
for (;;) {
    // A client that refuses the certificate fails the handshake, and the server waits for the next one.
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }
    fread($client, 8192);
    fwrite($client, "HTTP/1.0 204 No Content\r\n\r\n");
    fclose($client);
}
