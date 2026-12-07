#!/usr/bin/env python3
"""Disposable loopback RESP2 proxy: truncate a request or lose its confirmed reply."""
import socket
import sys
import time


def frame(stream, depth=0):
    if depth > 8:
        raise ValueError("RESP nesting limit")
    line = stream.readline(131073)
    if not line:
        return None, None
    if not line.endswith(b"\r\n"):
        raise ValueError("Incomplete RESP line")
    tag, body = line[:1], line[1:-2]
    if tag in (b"+", b"-", b":"):
        return line, body
    if tag not in (b"$", b"*"):
        raise ValueError("Expected RESP2")
    n = int(body)
    if n == -1:
        return line, None
    if n < 0:
        raise ValueError("Invalid RESP length")
    if tag == b"$":
        if n > 131072:
            raise ValueError("RESP bulk limit")
        payload = stream.read(n + 2)
        if len(payload) != n + 2 or not payload.endswith(b"\r\n"):
            raise ValueError("Incomplete RESP bulk")
        return line + payload, payload[:-2]
    if n > 256:
        raise ValueError("RESP array limit")
    result, values = bytearray(line), []
    for _ in range(n):
        raw, value = frame(stream, depth + 1)
        if raw is None:
            raise ValueError("Incomplete RESP array")
        result.extend(raw)
        values.append(value)
    return bytes(result), values


def main():
    port, target = int(sys.argv[1]), sys.argv[2]
    if not 1 <= port <= 65535 or target not in ("acquire", "renew", "release", "held"):
        raise ValueError("Invalid test arguments")
    fault = sys.argv[3] if len(sys.argv) > 3 else "drop"
    if fault not in ("drop", "partial-close", "partial-timeout", "request-close", "request-timeout", "reply-timeout"):
        raise ValueError("Invalid network fault")
    dropped = False
    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        listener.listen(4)
        print(listener.getsockname()[1], flush=True)
        # Keep accepting after the drop: an automatic reconnect/replay is observable.
        while True:
            client, _ = listener.accept()
            with client, socket.create_connection(("127.0.0.1", port), timeout=5) as server:
                client.settimeout(10)
                server.settimeout(5)
                with client.makefile("rb") as requests, server.makefile("rb") as replies:
                    while True:
                        raw, args = frame(requests)
                        if raw is None:
                            break
                        if not isinstance(args, list) or not args or not isinstance(args[0], bytes):
                            raise ValueError("Expected command array")
                        operation = None
                        if args[0].upper() == b"EVAL":
                            if len(args) != 7:
                                raise ValueError("Unexpected lease EVAL shape")
                            operation = args[4].decode("ascii")
                            print("EVAL " + operation, flush=True)
                        if not dropped and operation == target and fault.startswith("request-"):
                            # Forward the request except its final argument byte and CRLF.
                            # The server cannot execute an incomplete RESP bulk argument.
                            server.sendall(raw[:-3])
                            dropped = True
                            print("TRUNCATE " + operation, flush=True)
                            if fault == "request-timeout":
                                time.sleep(2.0)
                            break
                        server.sendall(raw)
                        response, _ = frame(replies)
                        if response is None:
                            raise ValueError("Redis closed before replying")
                        if not dropped and operation == target:
                            if response != b":1\r\n":
                                raise ValueError("Target mutation/inspection was not confirmed")
                            dropped = True
                            print("DROP " + operation, flush=True)
                            # In both partial cases deliver the real integer but no CRLF.
                            if fault in ("partial-close", "partial-timeout"):
                                client.sendall(response[:-2])
                            if fault in ("partial-timeout", "reply-timeout"):
                                # Keep the socket open beyond the client's read timeout.
                                time.sleep(2.0)
                            # Close only after the actual Redis success reply was read.
                            break
                        client.sendall(response)


if __name__ == "__main__":
    main()
