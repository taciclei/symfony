import json


def run(send, root, native, authoritative, worker):
    cases = [
        (0, '/edge%20name/request-path.php/item?z=2&a=1', '/edge name/request-path.php', '', ['/edge%20name/request-path.php/item?z=2&a=1', '/edge%20name/request-path.php', '/edge%20name', '/item', 'http://origin.test/edge%20name/request-path.php/item?a=1&z=2', 'other/file:part']),
        (1, '/edge%20name/item', '/edge name/request-path.php', '', ['/edge%20name/item', '/edge%20name', '/edge%20name', '/item', 'http://origin.test/edge%20name/item?a=1&z=2', 'other/file:part']),
        (2, '//external/path', '//external/request-path.php', '', ['//external/path', '', '', '//external/path', 'http://origin.test//external/path?a=1&z=2', '../../other/file:part']),
        (3, '/edge/item', '/EDGE/request-path.php', '', ['/edge//item', '/edge', '/edge', '//item', 'http://origin.test/edge//item?a=1&z=2', '../other/file:part']),
        (4, '/edge/request-path.php/item', '/edge/request-path.php', '/proxy/', ['/edge/request-path.php/item', '/proxy/edge/request-path.php', '/proxy/edge', '/item', 'http://origin.test/proxy/edge/request-path.php/item?a=1&z=2', 'other/file:part']),
        (5, '/edge/request-path.php/item', '/edge/request-path.php', '//evil.test', ['/edge/request-path.php/item', '/edge/request-path.php', '/edge', '/item', 'http://origin.test/edge/request-path.php/item?a=1&z=2', 'other/file:part']),
        (6, '/ignored', '/request-path.php', '', ['/legacy/item?z=2&a=1', '', '', '/legacy/item', 'http://origin.test/legacy/item?a=1&z=2', '../other/file:part']),
        (7, 'http://proxy.invalid/edge/request-path.php/item?z=2&a=1#fragment', '/edge/request-path.php', '', ['/edge/request-path.php/item?z=2&a=1', '/edge/request-path.php', '/edge', '/item', 'http://origin.test/edge/request-path.php/item?a=1&z=2', 'other/file:part']),
    ]
    for case, uri, script, prefix, values in cases:
        parameters = {
            'SCRIPT_FILENAME': root / 'rust/integration/request-path.php',
            'SCRIPT_NAME': script, 'PHP_SELF': script, 'REQUEST_METHOD': 'GET', 'QUERY_STRING': 'z=2&a=1',
            'REMOTE_ADDR': '192.0.2.1', 'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80',
            'HTTP_HOST': 'origin.test', 'HTTP_X_CASE': case, 'REQUEST_URI': uri, 'HTTP_X_FORWARDED_PREFIX': prefix,
        }
        status, result, errors = send(parameters, b'')
        expected = {
            'pid': worker, 'native': native, 'paths': {operation: native and operation == 'assemble_uri' for operation in ('prepare_uri', 'iis', 'prepare_base', 'prepare_path', 'assemble_uri')},
            'authoritative': authoritative, 'values': values, 'remaining': [],
        }
        if status != 200 or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Request path case={case}: status={status}, errors={errors!r}, result={result!r}, expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} paths: {len(cases)} requests; encoded prefixes, IIS, proxy prefixes and URI assembly passed", flush=True)
