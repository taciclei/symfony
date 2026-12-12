import json
import subprocess


def cli(root, php, extension):
    start = [['open', 'php://output', 'w'], ['ignore', True]]
    writes = [['write', 'bcd'], ['aborted'], ['write', 'd'], ['aborted'], ['write', 'e'], ['aborted']]
    deletion = [['exists', 'source'], ['unlink', 'source']]
    modes = ('partial', 'zero', 'write-false', 'write-error', 'aborted', 'connection-error', 'open-false', 'missing', 'failed', 'zero-length', 'delete-error', 'temporary', 'replace')
    for native in (False, True):
        for mode in modes:
            calls, wire, error, opened, source, replacement = start + writes + [['close']] + deletion, 'bcde', None, False, False, True
            if mode == 'zero': calls = start + [['write', 'bcd'], ['aborted']] + writes + [['close']] + deletion
            elif mode == 'write-false': calls, wire = start + [['write', 'bcd'], ['close']] + deletion, ''
            elif mode in ('write-error', 'delete-error'):
                calls, wire, opened = start + [['write', 'bcd']] + deletion, '', True
                error = ['RuntimeException', 'Write failed.', None] if mode == 'write-error' else ['RuntimeException', 'Delete failed.', 'Write failed.']
                source = mode == 'delete-error'
            elif mode in ('aborted', 'connection-error'):
                calls, wire = start + [['write', 'bcd'], ['aborted']], 'bc'
                if mode == 'aborted': calls += [['close']]
                else: opened, error = True, ['RuntimeException', 'Connection failed.', None]
                calls += deletion
            elif mode == 'open-false': calls, wire, error = start + [['write', 'bcd']] + deletion, '', ['TypeError', 'type', None]
            elif mode == 'missing': calls, wire, error, opened = [start[0], ['exists', 'source']], '', ['RuntimeException', 'open', None], True
            elif mode in ('failed', 'zero-length'): calls, wire = deletion, ''
            elif mode == 'temporary': calls, source = start + writes + [['close']], True
            elif mode == 'replace': calls, source, replacement = start + writes + [['close'], ['exists', 'source'], ['unlink', 'replacement']], True, False
            expected = {'native': native, 'paths': {'send': native and mode not in ('failed', 'zero-length'), 'delete': native and mode != 'temporary'}, 'calls': calls, 'wire': wire, 'error': error, 'open': opened, 'source': source, 'replacement': replacement}
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + [str(root / 'rust/integration/binary-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            if process.stderr or json.dumps(json.loads(process.stdout), sort_keys=True) != json.dumps(expected, sort_keys=True):
                raise RuntimeError(f'Binary CLI {mode}: output={process.stdout!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} binary responses: {len(modes)} cases; partial/zero/failed writes, aborts, open failures, deletion order/chaining and live paths passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    from urllib.parse import quote
    modes = ('full', 'range', 'suffix', 'invalid', 'head', 'empty', 'sendfile', 'accel', 'unmapped', 'temporary', 'delete', 'failed', 'missing', 'recovery')
    content = b'\0A0B\xff\n'
    for mode in modes:
        file = directory / ('binary-' + mode + '.json')
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/binary-fpm.php', 'SCRIPT_NAME': '/binary-fpm.php',
            'REQUEST_METHOD': 'HEAD' if mode == 'head' else 'GET', 'REQUEST_URI': '/binary-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80', 'HTTP_HOST': 'origin.test',
            'HTTP_X_CASE': mode, 'SYMFONY_BINARY_FILE': file,
        }, b'')
        if not file.exists(): raise RuntimeError(f'Binary FPM {mode} did not finish: status={status}, errors={errors!r}, body={body!r}')
        actual = json.loads(file.read_text())
        expected_status = 206 if mode in ('range', 'suffix') else 416 if mode == 'invalid' else 204 if mode == 'empty' else 404 if mode == 'failed' else 200
        expected_body = content[1:4] if mode == 'range' else content[-2:] if mode == 'suffix' else b'' if mode in ('invalid', 'head', 'empty', 'sendfile', 'accel', 'failed', 'missing') else content
        state = [1, 3] if mode == 'range' else [4, 2] if mode == 'suffix' else [0, 0] if mode in ('head', 'empty', 'sendfile', 'accel', 'failed') else [0, -1]
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {operation: native and enabled for operation, enabled in (
                ('initialize', True), ('file', True), ('modified', mode == 'full'), ('disposition', True), ('prepare', True), ('if_range', mode == 'range'), ('send', True), ('delete', mode != 'temporary'),
            )},
            'state': state, 'exists': mode not in ('delete', 'missing'), 'error': ['RuntimeException', 'open'] if mode == 'missing' else None,
            'position': 6 if mode == 'temporary' else None, 'trust': mode in ('sendfile', 'accel', 'unmapped'),
        }
        expected_headers = {206: ['Status: 206 Partial Content'], 416: ['Status: 416 Range Not Satisfiable'], 204: ['Status: 204 No Content'], 404: ['Status: 404 Not Found']}.get(expected_status, []).copy()
        expected_headers += ['Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control: max-age=0, private']
        if mode not in ('empty', 'full'): expected_headers += ['Content-Type: application/octet-stream']
        if mode == 'full': expected_headers += ['Last-Modified: Sat, 01 Jan 2000 00:00:00 GMT']
        expected_headers += ["Content-Disposition: attachment; filename=f___.bin; filename*=utf-8''f%C3%B6%C3%B6%25.bin", 'ETag: "binary"']
        if mode == 'full': expected_headers += ['Content-Type: application/octet-stream']
        if mode not in ('empty', 'failed'): expected_headers += ['Content-Length: ' + ('3' if mode == 'range' else '2' if mode == 'suffix' else '6'), 'Accept-Ranges: bytes']
        if mode == 'range': expected_headers += ['Content-Range: bytes 1-3/6']
        if mode == 'suffix': expected_headers += ['Content-Range: bytes 4-5/6']
        if mode == 'invalid': expected_headers += ['Content-Range: bytes */6']
        if mode == 'sendfile': expected_headers += ['X-Sendfile: ' + quote(str(directory.resolve() / ('binary-' + mode + '.bin')), safe='/\\')]
        if mode == 'accel': expected_headers += ['X-Accel-Redirect: %2Fprotected%2Fbinary-accel.bin']
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        if status != expected_status or actual_headers != expected_headers or body != expected_body or errors or json.dumps(actual, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Binary FPM {mode}: status={status}, headers={actual_headers!r}, body={body!r}, errors={errors!r}, state={actual!r}, expected_headers={expected_headers!r}, expected_body={expected_body!r}, expected_state={expected!r}')
    print(f"FPM {'rust' if native else 'php'} binary responses: {len(modes)} requests; exact bytes, ranges, sendfile mappings, temporary files, deletion, suppressed/error bodies and recovery passed", flush=True)
