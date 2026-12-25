import json


def run(send, root, native, authoritative, worker):
    for index, matched in enumerate((True, False, True, False, True, False, True, False)):
        parameters = {
            'SCRIPT_FILENAME': root / 'rust/integration/response-cache.php', 'SCRIPT_NAME': '/response-cache.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/response-cache.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80',
            'HTTP_HOST': 'origin.test', 'HTTP_X_CASE': index,
        }
        status, result, errors = send(parameters, b'')
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {operation: native and operation in ('ttl', 'set_ttl') for operation in ('cache_options', 'cache_test', 'cache_change', 'etag', 'ttl', 'set_ttl', 'age', 'max_age', 'date', 'vary')},
            'before': [90, 10, 80, True, True], 'vary': ['Accept-Encoding', 'Accept', 'Accept'], 'matched': matched,
            'after': [304 if matched else 200, '' if matched else 'body', 90 if index == 7 else 10, 0 if index == 7 else 80, not matched, index != 7, not matched],
        }
        if status != 200 or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Response cache case={index}: status={status}, errors={errors!r}, result={result!r}, expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} response cache: 8 requests; freshness, TTL setters, validators, precedence, 304 cleanup and expiration passed", flush=True)
