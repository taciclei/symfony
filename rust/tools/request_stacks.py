import json
import subprocess


def cli(root, php, extension):
    cases = {
        'current-magic': {'result': 'second', 'error': None, 'calls': [['read', ['requests', 0]], ['read', ['requests', 1]]], 'warnings': [], 'remaining': None},
        'parent-magic': {'result': 'third', 'error': None, 'calls': [['read', ['requests', 0]], ['read', ['requests', 1]]], 'warnings': [], 'remaining': None},
        'main-magic': {'result': 'third', 'error': None, 'calls': [['read', ['requests', 0]], ['read', ['requests', 1]]], 'warnings': [], 'remaining': None},
        'session-magic': {'result': 'second', 'error': None, 'calls': [['read', ['requests', 0]], ['read', ['requests', 1]], ['has', ['second', 0]], ['session', 'second']], 'warnings': [], 'remaining': None},
        'pop-magic': {'result': 'second', 'error': None, 'calls': [['read', ['requests', 0]], ['read', ['requests', 1]], ['warning', None], ['pop', [0, 1]]], 'warnings': ['Indirect modification of overloaded property Symfony\\Component\\HttpFoundation\\StackCliMagic::$requests has no effect'], 'remaining': None},
        'empty-magic': {'result': None, 'error': None, 'calls': [['read', ['requests', 0]]], 'warnings': [], 'remaining': None},
        'main-missing': {'result': None, 'error': None, 'calls': [['warning', None]], 'warnings': ['Undefined array key 0'], 'remaining': {'4': 'first'}},
        'null-index': {'result': [None, None, None], 'error': None, 'calls': [], 'warnings': [], 'remaining': [None]},
        'pop-hook': {'result': 'second', 'error': None, 'calls': [['pop', [0, 1]]], 'warnings': [], 'remaining': ['first', 'inserted']},
        'pop-throw': {'result': None, 'error': ['RuntimeException', 'Pop failed.'], 'calls': [['pop', [0, 1]]], 'warnings': [], 'remaining': ['first', 'second', 'inserted']},
        'pop-empty': {'result': None, 'error': None, 'calls': [], 'warnings': [], 'remaining': []},
    }
    for native in (False, True):
        for mode, state in cases.items():
            expected = dict(state, native=native, observed=native and mode not in ('null-index', 'pop-empty'))
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            result = subprocess.run(command + [str(root / 'rust/integration/request-stack-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(result.stdout)
            if actual != expected or result.stderr:
                raise RuntimeError(f'RequestStack CLI {mode}: {actual!r}, errors={result.stderr!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} RequestStack: {len(cases)} cases; repeated property reads, sparse/null offsets, overloaded writes, pop hooks, exceptions and session capture passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    cases = {
        'nested': [['/child', '/main', '/main', 'child'], True, None, 'main'],
        'exception': ['Child failed.', True, None, 'main'],
        'missing': ['Symfony\\Component\\HttpFoundation\\Exception\\SessionNotFoundException', True],
        'formats': [['application/stack'], []],
        'clone': [True, None, True],
        'streamed': ['/main', None, 'main'],
        'streamed-failure': ['/main', None, 'main'],
        'recovery': [True, None, 'main'],
    }
    for mode, value in cases.items():
        output = directory / ('stack-' + mode + '.json')
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/request-stack-fpm.php', 'SCRIPT_NAME': '/request-stack-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/request-stack-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode, 'SYMFONY_STACK_RESULT': output,
        }, b'')
        if not output.exists(): raise RuntimeError(f'RequestStack FPM {mode} did not finish: {status}, {body!r}, {errors!r}')
        actual = json.loads(output.read_text())
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'initial': True, 'initial_format': [], 'after_handle': True, 'after_send': True, 'error': 'Stream failed.' if mode == 'streamed-failure' else None}
        expected_headers = ['Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control: max-age=0, private', 'Content-Type: application/json']
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        expected_body = json.dumps(value, separators=(',', ':')).encode()
        if status != 200 or actual_headers != expected_headers or body != expected_body or errors or actual != expected:
            raise RuntimeError(f'RequestStack FPM {mode}: {status}, {actual_headers!r}, {body!r}, {errors!r}, {actual!r}; expected={expected!r}, body={expected_body!r}')
    print(f"FPM {'rust' if native else 'php'} RequestStack: {len(cases)} requests; nested kernels, exception cleanup, sessions, format reset, clones, streamed reentry and recovery passed", flush=True)
