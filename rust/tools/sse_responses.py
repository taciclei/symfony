import base64
import json
import subprocess


def cli(root, php, extension):
    head = b': note\nid: ab\nretry: 50\nevent: notice\n'
    first = head + b'data: one\n\n'
    cases = {
        'continue': (['callback', 'first', 'send', 'aborted', 'second', 'send', 'aborted', 'done', 'closed'], first + b'data: two\n\n', None),
        'abort-array': (['callback', 'send', 'aborted'], first, None),
        'abort-generator': (['callback', 'first', 'send', 'aborted', 'closed'], first, None),
        'aborted-error': (['callback', 'first', 'send', 'aborted', 'closed'], first, ['RuntimeException', 'Connection failed.']),
        'send-error': (['callback', 'send'], b'', ['RuntimeException', 'Send failed.']),
        'noniterable': (['callback'], b'', None),
        'invalid-event': (['callback'], b'', ['TypeError', 'type']),
        'current-error': (['callback', 'rewind', 'valid', 'current'], b'', ['RuntimeException', 'Current failed.']),
        'unused-key': (['callback', 'rewind', 'valid', 'current', 'send', 'aborted', 'next', 'valid'], first, None),
        'forced-data': (['callback', 'send', 'aborted', 'send', 'aborted'], head + b'data: coerced\n\ndata: two\n\n', None),
    }
    for native in (False, True):
        for mode, (steps, output, error) in cases.items():
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + [str(root / 'rust/integration/sse-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            sent = mode not in ('send-error', 'noniterable', 'invalid-event', 'current-error')
            expected = {'native': native, 'paths': {'events': native, 'send': native and sent, 'head': native and sent, 'data': native and sent}, 'steps': steps, 'error': error, 'output': base64.b64encode(output).decode()}
            if process.stderr or json.dumps(json.loads(process.stdout), sort_keys=True) != json.dumps(expected, sort_keys=True):
                raise RuntimeError(f'SSE CLI {mode}: output={process.stdout!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} SSE: {len(cases)} cases; connection abort, no iterator advance, partial failure, namespace hooks and console flush suppression passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    modes = ('events', 'retry', 'data', 'error', 'invalid', 'head', 'empty', 'recovery')
    for mode in modes:
        file = directory / ('sse-' + mode + '.json')
        ack = directory / ('sse-' + mode + '.ack')
        received = bytearray()

        def observe(chunk):
            received.extend(chunk)
            if b'data: first\n' in bytes(received).partition(b'\r\n\r\n')[2] and not ack.exists():
                ack.write_text('received')

        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/sse-fpm.php', 'SCRIPT_NAME': '/sse-fpm.php',
            'REQUEST_METHOD': 'HEAD' if mode == 'head' else 'GET', 'REQUEST_URI': '/sse-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80', 'HTTP_HOST': 'origin.test',
            'HTTP_X_CASE': mode, 'SYMFONY_SSE_FILE': file, 'SYMFONY_SSE_ACK': ack,
        }, b'', observe)
        if not file.exists():
            raise RuntimeError(f'SSE FPM {mode} did not finish: status={status}, errors={errors!r}, body={body!r}')
        actual = json.loads(file.read_text())
        suppressed = mode in ('head', 'empty')
        first = b': start\nid: i1\nretry: ' + (b'25' if mode == 'retry' else b'50') + b'\nevent: tick\ndata: first\n'
        expected_body = b'' if suppressed else b'retry: 50\ndata: recovered\n\n' if mode == 'recovery' else first + (b'data: second\n\n' if mode == 'data' else b'\n')
        if mode == 'events': expected_body += b'data: second\n\n'
        if mode == 'retry': expected_body += b'retry: 50\ndata: second\n\ndata: third\n\n'
        pieces = 0 if suppressed else 9 if mode == 'retry' else 6 if mode == 'events' else 4 if mode == 'data' else 3
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {name: native and (name == 'callback' or not suppressed and not (name == 'head' and mode == 'recovery')) for name in ('callback', 'events', 'send', 'head', 'data')},
            'steps': [] if suppressed else ['recovery', 'done'] if mode == 'recovery' else ['first', 'ack', 'second'] + ([] if mode in ('error', 'invalid') else ['third', 'done'] if mode == 'retry' else ['done']),
            'operations': ['close', 'flush'] * pieces, 'ack': not suppressed and mode != 'recovery',
            'error': ['RuntimeException', 'Event production failed.'] if mode == 'error' else ['TypeError', 'type'] if mode == 'invalid' else None,
        }
        expected_headers = (['Status: 204 No Content'] if mode == 'empty' else []) + ['Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Connection: keep-alive']
        if mode != 'empty': expected_headers += ['Content-Type: text/event-stream; charset=utf-8' if mode == 'head' else 'Content-type: text/event-stream;charset=UTF-8']
        expected_headers += ['Cache-Control: max-age=0, must-revalidate, no-cache, no-store, private', 'X-Accel-Buffering: no', 'Incremental: ?1', 'Pragma: no-cache', 'Expires: 0']
        if mode == 'head': expected_headers += ['Content-Length: 123']
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        if status != (204 if mode == 'empty' else 200) or actual_headers != expected_headers or body != expected_body or errors or json.dumps(actual, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'SSE FPM {mode}: status={status}, headers={actual_headers!r}, body={body!r}, errors={errors!r}, state={actual!r}, expected_headers={expected_headers!r}, expected_body={expected_body!r}, expected_state={expected!r}')
    print(f"FPM {'rust' if native else 'php'} SSE: {len(modes)} requests; acknowledged delivery, retry state, lazy data, partial failure, HEAD/204 and recovery passed", flush=True)
