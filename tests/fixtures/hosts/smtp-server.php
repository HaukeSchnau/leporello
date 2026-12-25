<?php

declare(strict_types=1);

// A stand-in for the client's mailbox: an SMTP server that takes mail only over TLS and only after
// AUTH, and writes each mail it accepts to <folder>/<n>.json as {from, to, data}. It makes its own
// certificate for 127.0.0.1 and writes it to <folder>/ca.pem, which the Site must trust.
//
// It listens on a port the system picks and writes the address to <folder>/address: a port that the test
// picked would be free for another server while this one makes its certificate.
//
// Arguments: the mode, the folder, and the user and password it accepts.
// The mode is `starttls`, `tls` (TLS from the first byte) or `plain`, a server that offers no TLS and
// takes AUTH unencrypted, which the Site must refuse to send its password to.
[, $mode, $folder, $user, $password] = $argv;

$config = "$folder/openssl.cnf";
file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nsubjectAltName = IP:127.0.0.1\nbasicConstraints = critical,CA:TRUE\nkeyUsage = critical,digitalSignature,keyCertSign\nextendedKeyUsage = serverAuth\n");
$options = ['config' => $config, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];
$key = openssl_pkey_new($options);
// openssl_csr_new() takes the key by reference.
$csrKey = $key;
$request = $key === false ? false : openssl_csr_new(['commonName' => '127.0.0.1'], $csrKey, $options);
$certificate = $key === false || !$request instanceof OpenSSLCertificateSigningRequest ? false : openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX));
if ($key === false || $certificate === false || !openssl_x509_export($certificate, $pem) || !openssl_pkey_export($key, $privateKey, null, $options) || !is_string($pem) || !is_string($privateKey)) {
    fwrite(STDERR, "Could not make a certificate\n");
    exit(1);
}
file_put_contents("$folder/server.pem", $pem . $privateKey);

$tls = ['ssl' => ['local_cert' => "$folder/server.pem", 'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER]];
$server = stream_socket_server(($mode === 'tls' ? 'tls' : 'tcp') . '://127.0.0.1:0', $errorCode, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create($tls));
if ($server === false) {
    fwrite(STDERR, "Could not listen: $error\n");
    exit(1);
}
file_put_contents("$folder/address", stream_socket_get_name($server, false));
// Written last, so a test that sees it knows the server listens.
file_put_contents("$folder/ca.pem.tmp", $pem);
rename("$folder/ca.pem.tmp", "$folder/ca.pem");

$count = 0;
for (;;) {
    // A client that refuses the certificate fails the handshake, and the server waits for the next one.
    $client = @stream_socket_accept($server, -1);
    if ($client === false) {
        continue;
    }
    stream_set_timeout($client, 10);
    $say = static function (string $line) use ($client): void {
        fwrite($client, "$line\r\n");
    };
    $encrypted = $mode === 'tls';
    $authenticated = false;
    $from = null;
    $to = [];
    $say('220 127.0.0.1 ESMTP test sink');
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        $verb = strtoupper(explode(' ', $line, 2)[0]);
        switch (true) {
            case $verb === 'EHLO':
                $say('250-127.0.0.1');
                $say($encrypted || $mode === 'plain' ? '250 AUTH PLAIN LOGIN' : '250 STARTTLS');
                break;
            case $verb === 'STARTTLS' && !$encrypted && $mode !== 'plain':
                $say('220 Go ahead');
                $encrypted = @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) === true;
                if (!$encrypted) {
                    break 2;
                }
                break;
            case $verb === 'AUTH' && !$encrypted && $mode !== 'plain':
                $say('530 Must issue a STARTTLS command first');
                break;
            case $verb === 'AUTH':
                $authenticated = $line === 'AUTH PLAIN ' . base64_encode("\0$user\0$password");
                $say($authenticated ? '235 Authentication successful' : '535 Authentication credentials invalid');
                break;
            case $verb === 'MAIL' && !$authenticated:
                $say('530 Authentication required');
                break;
            case $verb === 'MAIL':
                $from = preg_match('/<([^>]*)>/', $line, $match) === 1 ? $match[1] : null;
                $to = [];
                $say('250 OK');
                break;
            case $verb === 'RCPT' && $from !== null:
                $to[] = preg_match('/<([^>]*)>/', $line, $match) === 1 ? $match[1] : '';
                $say('250 OK');
                break;
            case $verb === 'DATA' && $to !== []:
                $say('354 End data with <CR><LF>.<CR><LF>');
                $data = '';
                while (($dataLine = fgets($client)) !== false && $dataLine !== ".\r\n") {
                    $data .= str_starts_with($dataLine, '.') ? substr($dataLine, 1) : $dataLine;
                }
                $count++;
                file_put_contents("$folder/$count.json.tmp", json_encode(['from' => $from, 'to' => $to, 'data' => $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
                rename("$folder/$count.json.tmp", "$folder/$count.json");
                [$from, $to] = [null, []];
                $say('250 OK queued');
                break;
            case $verb === 'QUIT':
                $say('221 Bye');
                break 2;
            default:
                $say('503 Bad sequence of commands');
        }
    }
    fclose($client);
}
