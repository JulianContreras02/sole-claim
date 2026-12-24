<?php

declare(strict_types=1);

// ENGINE=host:port FLAG=file php proxy.php
// Passes everything through and prints its port. When the flag exists, the next COMMIT reaches the engine, which confirms it,
// and the connection is cut before the answer arrives: the client cannot know whether it was committed.

$engine = (string) getenv('ENGINE');
$flag = (string) getenv('FLAG');
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
echo substr((string) stream_socket_get_name($server, false), 10), "\n";
/** @var array<int, array{resource, resource, bool}> $pairs */
$pairs = [];
for (;;) {
    $read = [$server, ...array_column($pairs, 0)];
    $write = $except = null;
    if (stream_select($read, $write, $except, 1) === 0) {
        continue;
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server);
            $upstream = stream_socket_client("tcp://$engine");
            if ($client === false || $upstream === false) {
                exit(1);
            }
            $pairs[(int) $client] = [$client, $upstream, true];
            $pairs[(int) $upstream] = [$upstream, $client, false];

            continue;
        }
        if (! isset($pairs[(int) $socket])) {
            continue;
        }
        [, $peer, $fromClient] = $pairs[(int) $socket];
        $bytes = (string) fread($socket, 65536);
        $cut = $bytes === '';
        if (! $cut) {
            fwrite($peer, $bytes);
            clearstatcache();
            if ($fromClient && stripos($bytes, 'COMMIT') !== false && is_file($flag)) {
                fread($peer, 65536); // the engine has answered: it is committed
                rename($flag, "$flag.done");
                $cut = true;
            }
        }
        if ($cut) {
            unset($pairs[(int) $socket], $pairs[(int) $peer]);
            fclose($socket);
            fclose($peer);
        }
    }
}
