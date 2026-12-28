<?php

declare(strict_types=1);

// A bad line between a client and a server, for one test: php bad-line.php <listen> <server> <fault> <bytes> <times>
// It passes connections on, one at a time. The answer of each of the first <times> that is longer than <bytes>
// breaks off there (`cut`), or has the byte there changed (`flip`). It writes each request line to stderr.
[, $listen, $server, $fault, $at, $times] = $argv;
[$at, $times] = [(int) $at, (int) $times];
$line = stream_socket_server("tcp://$listen", $code, $error) ?: exit("$error\n");
while (is_resource($line)) {
    $client = @stream_socket_accept($line, -1);
    $target = $client === false ? false : @stream_socket_client("tcp://$server");
    if ($client === false || $target === false) {
        continue;
    }
    $request = '';
    while (!str_contains($request, "\r\n\r\n") && !feof($client)) {
        $request .= fread($client, 8192);
    }
    if ($request === '') {
        // The test only looked whether the line is there.
        fclose($client);
        fclose($target);
        continue;
    }
    fwrite(STDERR, strtok($request, "\r") . "\n");
    $length = preg_match('/^Content-Length: (\d+)/mi', $request, $match) === 1 ? (int) $match[1] : 0;
    $missing = strpos($request, "\r\n\r\n") + 4 + $length - strlen($request);
    fwrite($target, $request . ($missing > 0 ? stream_get_contents($client, $missing) : ''));
    for ($sent = 0; !feof($target); $sent += strlen($bytes)) {
        $bytes = (string) fread($target, 8192);
        if ($times > 0 && $sent <= $at && $sent + strlen($bytes) > $at) {
            $times--;
            if ($fault === 'cut') {
                fwrite($client, substr($bytes, 0, max(0, $at - $sent)));
                break;
            }
            $bytes[$at - $sent] = chr(ord($bytes[$at - $sent]) ^ 1);
        }
        @fwrite($client, $bytes);
    }
    fclose($client);
    fclose($target);
}
