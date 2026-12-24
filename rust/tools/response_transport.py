import base64
import json
import os
from pathlib import Path
import pwd
import signal
import subprocess
import tempfile
import time


def header(value, replace=False, code=200):
    return ['header', base64.b64encode(value.encode() if isinstance(value, str) else value).decode(), replace, code]


def cli(root, php, extension):
    prefix = [['sent'], ['all', []]]
    cookie = lambda code=200: [['cookies', []], header('Set-Cookie: sid=value; path=/; httponly; samesite=lax', False, code)]
    plain = prefix + [header('X-Multi: a'), header('X-Multi: b'), header('content-TYPE: text/plain', True)]
    calls = {
        'plain': plain + cookie() + [header('HTTP/1.0 200 OK', True)],
        'unsupported': [['sent']], 'sent': [['sent']],
        'information': plain + cookie() + [['information', 103]] + prefix + cookie() + [['information', 103]]
            + prefix + [['remove', 'X-Multi'], header('X-Multi: b'), header('X-Multi: c'), ['remove', 'content-TYPE'], header('content-TYPE: text/html', True)]
            + cookie() + [['information', 103]] + prefix + cookie() + [header('HTTP/1.0 201 OK', True, 201)],
        'addition': prefix + [header('X-Multi: a')] + cookie() + [['information', 103]] + prefix + [header('X-Multi: b')] + cookie() + [['information', 103]],
        'convert': prefix + [header(b'X-Value: value\xff\0', False, 202)] + cookie(202) + [header('HTTP/1.0 202 Accepted', True, 202)],
        'iterator': prefix + [header('7: one'), header('7: two')] + cookie() + [header('HTTP/1.0 200 OK', True)],
        'scalar': prefix + cookie() + [header('HTTP/1.0 200 OK', True)],
        'throw': prefix + [header('X-First: one')],
        'fastcgi': [['send_headers', []], ['send_content', []], ['fastcgi']],
        'litespeed': [['send_headers', []], ['send_content', []], ['litespeed']],
        'both': [['send_headers', []], ['send_content', []], ['fastcgi']],
        'no-flush': [['send_headers', []], ['send_content', []]],
        'buffers-flags': [['buffers', True], ['end', 'flush']],
        'buffers-legacy': [['buffers', True], ['end', 'flush'], ['end', 'flush']],
        'buffers-clean': [['buffers', True], ['end', 'clean'], ['end', 'clean']],
        'buffers-sparse': [['buffers', True]], 'buffers-empty': [['buffers', True]],
    }
    for native in (False, True):
        for mode, expected_calls in calls.items():
            command = [php, '-d', 'zend.exception_ignore_args=0']
            if native:
                command += ['-d', 'extension=' + str(extension)]
            process = subprocess.run(command + [str(root / 'rust/integration/response-transport-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            operation = 'close_buffers' if mode.startswith('buffers-') else 'send' if mode in ('fastcgi', 'litespeed', 'both', 'no-flush') else 'headers'
            expected = {
                'native': native, 'paths': {key: native and key == operation for key in ('headers', 'send', 'close_buffers')},
                'calls': expected_calls,
                'sent': {'X-Multi': ['b', 'c'], 'content-TYPE': ['text/html'], 'X-Empty': []} if mode == 'information' else {'X-Multi': ['a', 'b']} if mode == 'addition' else [],
                'warnings': [[2, 'foreach() argument must be of type array|object, int given']] if mode == 'scalar' else [[2, 'Undefined array key 0']] if mode == 'buffers-sparse' else [[2, 'Undefined array key -1']] if mode == 'buffers-empty' else [],
                'error': ['RuntimeException', 'Conversion failed.'] if mode == 'throw' else None, 'collected': True,
            }
            if process.stderr or json.dumps(json.loads(process.stdout), sort_keys=True) != json.dumps(expected, sort_keys=True):
                raise RuntimeError(f'Response transport CLI {mode}: stdout={process.stdout!r}, stderr={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} response transport: {len(calls)} cases; information responses, changed headers, conversion, cleanup, finish selection and buffer capabilities passed", flush=True)


def run(send, root, native, authoritative, worker, directory, fallback=False):
    modes = ('fallback', 'barrier', 'fallback-no-flush', 'recovery') if fallback else ('plain', 'no-flush', 'finish', 'head', 'empty', 'conditional', 'late', 'invalid', 'cookie', 'information', 'override')
    for mode in modes:
        file = directory / (mode + '.json')
        parameters = {
            'SCRIPT_FILENAME': root / 'rust/integration/response-transport-fpm.php', 'SCRIPT_NAME': '/response-transport-fpm.php',
            'REQUEST_METHOD': 'HEAD' if mode == 'head' else 'GET', 'REQUEST_URI': '/response-transport-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80',
            'HTTP_HOST': 'origin.test', 'HTTP_X_CASE': mode, 'SYMFONY_TRANSPORT_FILE': file,
        }
        status, headers, body, errors = send(parameters, b'')
        deadline = time.monotonic() + 5
        while not file.exists() and time.monotonic() < deadline:
            time.sleep(0.01)
        if not file.exists():
            raise RuntimeError(f'Response transport {mode} did not continue after send(): status={status}, errors={errors!r}, body={body!r}')
        result = json.loads(file.read_text())
        if worker is None:
            worker = result['pid']
        expected_status = {'plain': 201, 'empty': 204, 'conditional': 304, 'override': 202}.get(mode, 200)
        expected_headers = [] if expected_status == 200 else [f'Status: {expected_status} ' + {201: 'Created', 204: 'No Content', 304: 'Not Modified', 202: 'Created'}[expected_status]]
        if mode == 'late':
            expected_headers += ['Content-type: text/html; charset=UTF-8']
        else:
            expected_headers += ['Date: Wed, 21 Oct 2015 07:28:00 GMT']
            if mode not in ('empty', 'conditional'):
                expected_headers += ['Content-Type: text/plain; charset=utf-8' if mode == 'head' else 'Content-type: text/plain;charset=UTF-8']
            expected_headers += ['X-Repeat: one', 'X-Repeat: two', 'Cache-Control: no-cache, private']
            expected_headers += {'head': ['Content-Length: 7'], 'conditional': ['ETag: "tag"'], 'cookie': ['Set-Cookie: sid=a%20b; path=/; httponly; samesite=lax']}.get(mode, [])
        expected_body = b'' if mode in ('head', 'empty', 'conditional') else b'earlypayload' if mode == 'late' else b'payload'
        preserved = mode in ('plain', 'no-flush', 'override', 'barrier', 'fallback-no-flush')
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {'headers': native, 'send': native and mode not in ('late', 'override'), 'close_buffers': native and mode in ('fallback', 'recovery')},
            'arguments': [[202]] if mode in ('late', 'override') else [[103], []] if mode == 'information' else [[]],
            'closed': [['ResponseTransportFpmResponse', [0, True]]] if mode in ('fallback', 'barrier', 'recovery') else [],
            'finish': not fallback, 'buffers': [mode != 'late', preserved or mode == 'late', not preserved],
            'status': 201 if mode == 'override' else expected_status,
            'warnings': [[2, 'Cannot modify header information - headers already sent by']] if mode == 'late' else [[2, 'Header may not contain more than a single header, new line detected']] if mode == 'invalid' else [],
        }
        actual_headers = [value.decode() for value in headers if not value.lower().startswith(b'x-powered-by:')]
        if status != expected_status or actual_headers != expected_headers or body != expected_body or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Response transport {mode}: status={status}, headers={actual_headers!r}, body={body!r}, errors={errors!r}, state={result!r}, expected_status={expected_status}, expected_headers={expected_headers!r}, expected_body={expected_body!r}, expected_state={expected!r}')
    print(f"FPM {'rust' if native else 'php'} response transport {'without finish function' if fallback else 'with finish function'}: {len(modes)} requests in one worker; wire headers/body, continuation and buffer lifecycle passed", flush=True)


def without_finish(exchange, root, executable, extension, native, authoritative):
    # Configure before OPcache compiles function_exists() in Response::send().
    with tempfile.TemporaryDirectory(prefix='sf-transport-', dir='/tmp') as temporary:
        directory = Path(temporary)
        address = directory / 'worker.sock'
        config = directory / 'fpm.conf'
        config.write_text(f'''[global]
error_log = {directory}/error.log
daemonize = no
[validation]
user = {pwd.getpwuid(os.getuid()).pw_name}
listen = {address}
listen.mode = 0600
pm = static
pm.max_children = 1
pm.max_requests = 0
catch_workers_output = yes
clear_env = yes
security.limit_extensions = .php
''')
        command = [executable, '-y', str(config), '-F', '-O', '-d', 'opcache.enable=1', '-d', 'opcache.file_update_protection=0', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'disable_functions=fastcgi_finish_request']
        if os.geteuid() == 0:
            command.append('-R')
        if native:
            command += ['-d', 'extension=' + str(extension)]
        with (directory / 'process.log').open('w+') as log:
            process = subprocess.Popen(command, cwd=root, stdout=log, stderr=subprocess.STDOUT)
            try:
                deadline = time.monotonic() + 15
                while not address.exists():
                    if process.poll() is not None or time.monotonic() > deadline:
                        log.seek(0)
                        raise RuntimeError('Response transport FPM startup failed: ' + log.read())
                    time.sleep(0.05)
                run(lambda parameters, body: exchange(address, parameters, body), root, native, authoritative, None, directory, True)
            finally:
                if process.poll() is None:
                    process.send_signal(signal.SIGQUIT)
                    try:
                        process.wait(timeout=10)
                    except subprocess.TimeoutExpired:
                        process.kill()
                        process.wait(timeout=5)
                if process.returncode != 0:
                    log.seek(0)
                    raise RuntimeError('Response transport FPM did not shut down cleanly: ' + log.read())
