import base64
import json
import subprocess


def cli(root, php, extension):
    final = ['header', 'HTTP/1.0 200 OK', True, 200]
    cases = {
        'information': ([['sent'], ['information', 103], ['sent'], ['information', 103], ['sent'], final], [False, False, True, True, True]),
        'failed-final': ([['sent']], [True, True]),
        'failed-information': ([['sent'], ['sent'], ['information', 103], ['sent'], final], [False, False, True]),
        'out-of-range': ([['sent'], ['header', 'HTTP/1.0 99 OK', True, 99]], [True, True, True]),
        'chunks': ([['ob', True], ['flush'], ['ob', True], ['flush']], []),
        'chunks-fail': ([['ob', True]], []),
    }
    for native in (False, True):
        for mode, (calls, states) in cases.items():
            command = [php]
            if native:
                command += ['-d', 'extension=' + str(extension)]
            process = subprocess.run(command + [str(root / 'rust/integration/streamed-response-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            chunks = mode.startswith('chunks')
            expected = {
                'native': native, 'paths': {'headers': native and not chunks, 'content': native and chunks, 'chunks': native and chunks},
                'calls': calls, 'states': states,
                'errors': [['RuntimeException', 'Headers failed.']] if mode.startswith('failed-') else [['RuntimeException', 'Flush failed.']] if mode == 'chunks-fail' else [],
                'warnings': [[512, True, 'Expected flush warning.']] * 2 if mode == 'chunks' else [],
                'steps': ['first', 'second'] if mode == 'chunks' else ['first'] if mode == 'chunks-fail' else [],
                'output': base64.b64encode(b'one\xff\0two' if mode == 'chunks' else b'one\xff\0' if mode == 'chunks-fail' else b'').decode(),
            }
            if process.stderr or json.dumps(json.loads(process.stdout), sort_keys=True) != json.dumps(expected, sort_keys=True):
                raise RuntimeError(f'Streamed CLI {mode}: output={process.stdout!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} streamed responses: {len(cases)} cases; informational/final header guards, failure state, chunk flush suppression and partial output passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    modes = ('chunks', 'json', 'chunks-error', 'json-error', 'json-map', 'json-nested', 'head-chunks', 'head-json', 'empty-json', 'recovery')
    for mode in modes:
        is_json = 'json' in mode
        head = mode.startswith('head-')
        empty = mode == 'empty-json'
        streamed = not head and not empty
        file = directory / ('stream-' + mode + '.json')
        ack = directory / ('stream-' + mode + '.ack')
        received = bytearray()
        marker = b'"12":12' if mode == 'json-map' else b'"part":1' if is_json else b'first'

        def observe(chunk):
            received.extend(chunk)
            body = bytes(received).partition(b'\r\n\r\n')[2]
            if marker in body and not ack.exists():
                ack.write_text('received')

        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/streamed-response-fpm.php', 'SCRIPT_NAME': '/streamed-response-fpm.php',
            'REQUEST_METHOD': 'HEAD' if head else 'GET', 'REQUEST_URI': '/streamed-response-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80',
            'HTTP_HOST': 'origin.test', 'HTTP_X_CASE': mode, 'SYMFONY_STREAM_FILE': file, 'SYMFONY_STREAM_ACK': ack,
        }, b'', observe)
        if not file.exists():
            raise RuntimeError(f'Streamed FPM {mode} did not finish: status={status}, errors={errors!r}, body={body!r}')
        result = json.loads(file.read_text())
        expected_status = 204 if empty else 200
        expected_headers = ['Status: 204 No Content'] if empty else []
        expected_headers += ['Date: Wed, 21 Oct 2015 07:28:00 GMT']
        if not is_json:
            expected_headers += ['Content-Type: text/plain; charset=utf-8' if head else 'Content-type: text/plain;charset=UTF-8']
        expected_headers += ['Cache-Control: no-cache, private']
        if is_json and not empty:
            expected_headers += ['Content-Type: application/json']
        if head:
            expected_headers += ['Content-Length: 23' if is_json else 'Content-Length: 12']
        expected_body = {
            'chunks': b'first|second', 'json': b'[{"part":1},{"part":2}]',
            'chunks-error': b'first', 'json-error': b'[{"part":1},', 'json-map': b'{"12":12,"0":"value"}',
            'json-nested': b'{"items":[{"part":1},{"part":2}]}', 'recovery': b'recovered',
        }.get(mode, b'')
        steps = [] if not streamed else ['recovery', 'done'] if mode == 'recovery' else ['first', 'ack'] if mode == 'chunks-error' else ['first', 'ack', 'second'] if mode == 'json-error' else ['first', 'ack', 'second', 'done']
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {operation: native and enabled for operation, enabled in (
                ('initialize', True), ('headers', True), ('content', True), ('set_content', True), ('chunks', streamed and not is_json),
                ('json_type', is_json), ('json_start', is_json and streamed), ('json_data', is_json and streamed),
                ('json_array', mode == 'json-nested'), ('json_iterable', is_json and streamed),
            )},
            'steps': steps, 'ack': streamed and mode != 'recovery',
            'error': ['RuntimeException', 'Stream failed.'] if mode == 'chunks-error' else ['JsonException', 'Inf and NaN cannot be JSON encoded'] if mode == 'json-error' else None,
        }
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        if status != expected_status or actual_headers != expected_headers or body != expected_body or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Streamed FPM {mode}: status={status}, headers={actual_headers!r}, body={body!r}, errors={errors!r}, state={result!r}, expected_status={expected_status}, expected_headers={expected_headers!r}, expected_body={expected_body!r}, expected_state={expected!r}')
    print(f"FPM {'rust' if native else 'php'} streamed responses: {len(modes)} requests; acknowledged incremental chunks, JSON maps/nesting, partial failure, HEAD/204 suppression and recovery passed", flush=True)
