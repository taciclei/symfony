import json


def run(send, root, native, authoritative, worker, directory):
    modes = ('json', 'jsonp', 'json-raw', 'json-error', 'json-callback-error', 'redirect', 'redirect-permanent', 'redirect-invalid', 'redirect-empty', 'json-recovery')
    for mode in modes:
        file = directory / (mode + '.json')
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/response-specialized.php', 'SCRIPT_NAME': '/response-specialized.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/response-specialized.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80',
            'HTTP_HOST': 'origin.test', 'HTTP_X_CASE': mode, 'SYMFONY_SPECIALIZED_FILE': file,
        }, b'')
        if not file.exists():
            raise RuntimeError(f'Specialized response {mode} did not finish: status={status}, errors={errors!r}, body={body!r}')
        result = json.loads(file.read_text())
        is_json = mode.startswith('json')
        jsonp = mode in ('jsonp', 'json-callback-error')
        expected_status = 200 if is_json else {'redirect': 301, 'redirect-permanent': 308, 'redirect-invalid': 404, 'redirect-empty': 302}[mode]
        expected_body = b'{"value":"\\u003Ctag\\u003E"}'
        if jsonp:
            expected_body = b'/**/client.done(' + expected_body + b');'
        elif mode == 'json-raw':
            expected_body = b'{"raw":1}'
        elif mode == 'json-recovery':
            expected_body = b'{"recovered":true}'
        if not is_json:
            escaped = '/rejected' if mode == 'redirect-invalid' else '/next?x=&lt;tag&gt;&amp;q=&quot;v&quot;'
            expected_body = f'''<!DOCTYPE html>
<html>
    <head>
        <meta charset="UTF-8" />
        <meta http-equiv="refresh" content="0;url='{escaped}'" />

        <title>Redirecting to {escaped}</title>
    </head>
    <body>
        Redirecting to <a href="{escaped}">{escaped}</a>.
    </body>
</html>'''.encode()
            if mode == 'redirect-empty':
                expected_body = b''
        expected_headers = [] if is_json else [f'Status: {expected_status} ' + {301: 'Moved Permanently', 308: 'Permanent Redirect', 404: 'Not Found', 302: 'Found'}[expected_status]]
        if mode != 'redirect':
            expected_headers += ['Cache-Control: public' if mode == 'redirect-permanent' else 'Cache-Control: no-cache, private']
        expected_headers += ['Date: Wed, 21 Oct 2015 07:28:00 GMT']
        if is_json:
            expected_headers += ['Content-type: text/javascript;charset=UTF-8' if jsonp else 'Content-Type: application/json']
        elif mode == 'redirect-empty':
            expected_headers += ['Content-type: text/html; charset=UTF-8']
        else:
            expected_headers += ['Location: ' + ('/rejected' if mode == 'redirect-invalid' else '/next?x=<tag>&q="v"'), 'Content-Type: text/html; charset=utf-8']
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {operation: native and enabled for operation, enabled in (
                ('json_initialize', is_json), ('json_callback', jsonp), ('json_data', is_json and mode != 'json-raw'),
                ('json_update', is_json), ('redirect_initialize', not is_json), ('redirect_target', not is_json),
            )},
            'error': {
                'json-error': ['InvalidArgumentException', 'Malformed UTF-8 characters, possibly incorrectly encoded'],
                'json-callback-error': ['InvalidArgumentException', 'The callback name is not valid.'],
                'redirect-invalid': ['InvalidArgumentException', 'The HTTP status code is not a redirect ("404" given).'],
                'redirect-empty': ['InvalidArgumentException', 'Cannot redirect to an empty URL.'],
            }.get(mode),
        }
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        if status != expected_status or actual_headers != expected_headers or body != expected_body or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Specialized response {mode}: status={status}, headers={actual_headers!r}, body={body!r}, errors={errors!r}, state={result!r}, expected_status={expected_status}, expected_headers={expected_headers!r}, expected_body={expected_body!r}, expected_state={expected!r}')
    print(f"FPM {'rust' if native else 'php'} specialized responses: {len(modes)} requests; JSON/JSONP, raw data, encoding/validation failure, redirects, cache headers and recovery passed", flush=True)
