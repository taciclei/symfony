import json


def run(send, root, native, authoritative, worker):
    for index, code in enumerate((200, 200, 204, 205, 301, 200, 200, 200)):
        parameters = {
            'SCRIPT_FILENAME': root / 'rust/integration/response-core.php', 'SCRIPT_NAME': '/response-core.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/response-core.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80',
            'HTTP_HOST': 'origin.test', 'HTTP_X_CASE': index,
        }
        status, result, errors = send(parameters, b'')
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {operation: native and operation == 'initialize' for operation in ('initialize', 'status', 'matches', 'prepare', 'ie', 'render', 'safe')},
            'initial_mime': 'text/html', 'mime': '' if code == 204 else 'text/html',
            'invalid': ['The HTTP status code "99" is not valid.', 99, 'OK'],
            'status': code, 'version': '1.0' if index == 7 else '1.1', 'content': '' if index in (1, 2) else 'body',
            'type': None if code == 204 else 'text/plain; charset=utf-8', 'length': None if code == 204 else '4',
            'cache': None if index in (5, 6) else 'no-cache, private' if index == 7 else 'private',
            'pragma': 'no-cache' if index == 7 else None, 'expires': '-1' if index == 7 else None,
            'safe': 'safe' if index % 2 == 0 else None, 'vary': ['Prefer'], 'secure': index in (5, 6),
            'redirect': code == 301, 'render': [True, True],
        }
        if status != 200 or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Response case={index}: status={status}, errors={errors!r}, result={result!r}, expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} response: 8 requests; status recovery, HEAD, empty responses, secure cookies, protocol and rendering passed", flush=True)
