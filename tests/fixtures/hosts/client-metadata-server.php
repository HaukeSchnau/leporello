<?php

declare(strict_types=1);

// A stand-in for the hosts that serve OAuth Client ID Metadata Documents, since tests have no network.
// The Site under test connects here for every outbound fetch (LEPORELLO_TEST_OUTBOUND_ADDRESS).
//
//   php client-metadata-server.php <folder>
//
// It listens on a port the system picks, for the reason smtp-server.php gives, and writes the address to
// <folder>/address. It writes <folder>/cert.pem, a self-signed certificate for the allowlisted hosts that the Site's PHP
// trusts through LEPORELLO_TEST_OUTBOUND_CA, then serves <folder>/documents.json, a map from URL to document,
// read afresh on every request. Each connection appends a line to <folder>/connections.log as soon
// as it is accepted, before TLS, so a test sees any attempt to fetch, whatever host it was for. A POST gets a 200, and
// <folder>/posts.jsonl a line with its URL and body.
[, $folder] = $argv;

$config = "$folder/openssl.cnf";
file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nsubjectAltName = DNS:claude.ai, DNS:chatgpt.com, DNS:api.indexnow.org\nbasicConstraints = critical,CA:TRUE\nkeyUsage = critical,digitalSignature,keyCertSign\nextendedKeyUsage = serverAuth\n");
$options = ['config' => $config, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];
$key = openssl_pkey_new($options);
// openssl_csr_new() takes the key by reference.
$csrKey = $key;
$request = $key === false ? false : openssl_csr_new(['commonName' => 'claude.ai'], $csrKey, $options);
$certificate = $key === false || !$request instanceof OpenSSLCertificateSigningRequest ? false : openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX));
if ($key === false || $certificate === false || !openssl_x509_export($certificate, $pem) || !openssl_pkey_export($key, $privateKey, null, $options) || !is_string($pem) || !is_string($privateKey)) {
    fwrite(STDERR, "Could not make a certificate\n");
    exit(1);
}
file_put_contents("$folder/server.pem", $pem . $privateKey);

// Plain TCP, with TLS switched on per connection after it is logged. Accepted sockets inherit the certificate.
$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => "$folder/server.pem"]]));
if ($server === false) {
    fwrite(STDERR, "Could not listen: $error\n");
    exit(1);
}
file_put_contents("$folder/address", stream_socket_get_name($server, false));
// Written last, so a caller that waits for it finds the server listening.
file_put_contents("$folder/cert.pem.tmp", $pem);
rename("$folder/cert.pem.tmp", "$folder/cert.pem");

for (;;) {
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }
    file_put_contents("$folder/connections.log", "connection\n", FILE_APPEND);
    stream_set_timeout($client, 5);
    // A client that refuses the certificate fails the handshake, and the server waits for the next one.
    if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($client);
        continue;
    }
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $head .= $line;
    }
    $host = preg_match('/^Host: *([^\r\n]+)/mi', $head, $match) === 1 ? $match[1] : '';
    if (preg_match('~\APOST (\S+) HTTP/1\.[01]\r\n~', $head, $match) === 1) {
        $body = stream_get_contents($client, preg_match('/^Content-Length: *(\d+)/mi', $head, $length) === 1 ? (int) $length[1] : 0);
        file_put_contents("$folder/posts.jsonl", json_encode(['url' => "https://$host$match[1]", 'body' => json_decode((string) $body, true)], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
        fwrite($client, "HTTP/1.0 200 OK\r\nContent-Length: 0\r\n\r\n");
        fclose($client);
        continue;
    }
    $path = preg_match('~\AGET (\S+) HTTP/1\.[01]\r\n~', $head, $match) === 1 ? $match[1] : '';
    $documents = json_decode((string) @file_get_contents("$folder/documents.json"), true);
    $document = is_array($documents) ? $documents["https://$host$path"] ?? null : null;
    fwrite($client, $document === null
        ? "HTTP/1.0 404 Not Found\r\nContent-Length: 0\r\n\r\n"
        : "HTTP/1.0 200 OK\r\nContent-Type: application/json\r\nCache-Control: public, max-age=300\r\nContent-Length: " . strlen((string) json_encode($document, JSON_UNESCAPED_SLASHES)) . "\r\n\r\n" . json_encode($document, JSON_UNESCAPED_SLASHES));
    fclose($client);
}
