import json


def run(send, root, native, authoritative, worker):
    cases = [
        (0, ["192.0.2.1"], "origin.test", 8080, False, "HTTP/1.1", []),
        (1, ["198.51.100.1"], "public.test", 8443, True, "HTTP/2.0", []),
        (2, ["2001:db8::1"], "forward.test", 443, True, "HTTP/2.0", []),
        (3, ["0.0.0.0", "192.0.2.1"], "origin.test", 8080, False, "HTTP/2.0", ["Symfony\\Component\\HttpFoundation\\Exception\\ConflictingHeadersException"]),
        (4, ["192.0.2.1", "198.51.100.1"], "public.test", 8443, True, "HTTP/2.0", []),
        (5, ["192.0.2.1"], "origin.test", 8080, False, "HTTP/1.1", []),
        (6, ["192.0.2.1"], "", 8080, False, "HTTP/1.1", ["Symfony\\Component\\HttpFoundation\\Exception\\SuspiciousOperationException"]),
        (0, ["192.0.2.1"], "origin.test", 8080, False, "HTTP/1.1", []),
    ]
    for case, ips, host, port, secure, protocol, errors in cases:
        parameters = {
            "SCRIPT_FILENAME": root / "rust/integration/request-network.php",
            "SCRIPT_NAME": "/request-network.php", "REQUEST_METHOD": "GET", "QUERY_STRING": "",
            "REMOTE_ADDR": "192.0.2.1", "SERVER_PROTOCOL": "HTTP/1.1", "SERVER_NAME": "origin.test", "SERVER_PORT": "8080",
            "HTTP_HOST": "origin.test:8080", "HTTP_X_CASE": case, "HTTP_VIA": "2.0 proxy",
            "HTTP_X_FORWARDED_FOR": "198.51.100.1, 192.0.2.1", "HTTP_X_FORWARDED_HOST": "public.test:8443",
            "HTTP_X_FORWARDED_PORT": "8443", "HTTP_X_FORWARDED_PROTO": "https",
            "HTTP_FORWARDED": 'for="[2001:db8::1]:1234";host=forward.test;proto=https',
        }
        if case == 3:
            parameters["HTTP_FORWARDED"] = 'for=203.0.113.2;host=conflict.test;proto=http'
        status, result, stderr = send(parameters, b"")
        expected = {
            "pid": worker, "native": native, "paths": {operation: native for operation in ("client_ips", "host", "port", "secure", "protocol")},
            "authoritative": authoritative, "initial": [[], -1, []],
            "ips": ips, "host": host, "port": port, "secure": secure, "protocol": protocol, "errors": errors,
        }
        if status != 200 or stderr or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f"Request network case={case}: status={status}, stderr={stderr!r}, result={result!r}, expected={expected!r}")
    print(f"FPM {'rust' if native else 'php'} network: {len(cases)} requests; proxy trust, conflicts, hosts and request isolation passed", flush=True)
