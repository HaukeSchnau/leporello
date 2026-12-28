<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\TestHooks;

/** A connection from the Site to another host. No request and no Content names that host: the code does, or an allowlist in it. */
final class Outbound
{
    /** @return resource|false a TLS connection to port 443 of $host, with its certificate verified */
    public static function connect(string $host, int $timeoutSeconds): mixed
    {
        $ca = TestHooks::outboundCa();
        $context = stream_context_create(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true, ...($ca === null ? [] : ['cafile' => $ca])]]);

        return @stream_socket_client('ssl://' . (TestHooks::outboundAddress() ?? "$host:443"), $errorCode, $error, $timeoutSeconds, STREAM_CLIENT_CONNECT, $context);
    }
}
