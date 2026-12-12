import json
import subprocess


def cli(root, php, extension):
    cases = {
        'sort-values': {'result': [['c', 'b', 'e', 'd', 'a'], True], 'error': None, 'calls': [['sort', ['a', 'b', 'c', 'd', 'e']], ['quality', 'b'], ['quality', 'a'], ['quality', 'b'], ['quality', 'c'], ['quality', 'd'], ['quality', 'a'], ['quality', 'd'], ['quality', 'b'], ['quality', 'e'], ['quality', 'a'], ['quality', 'e'], ['quality', 'd'], ['quality', 'e'], ['quality', 'b'], ['index', 'b'], ['index', 'e']], 'warnings': [], 'pcre': 0},
        'sort-reentrant': {'result': [['c', 'b', 'e', 'd', 'a'], True], 'error': None, 'calls': [['sort', ['a', 'b', 'c', 'd', 'e']], ['quality', 'b'], ['params', []], ['keys', []], ['quality', 'a'], ['quality', 'b'], ['quality', 'c'], ['quality', 'd'], ['quality', 'a'], ['quality', 'd'], ['quality', 'b'], ['quality', 'e'], ['quality', 'a'], ['quality', 'e'], ['quality', 'd'], ['quality', 'e'], ['quality', 'b'], ['index', 'b'], ['index', 'e']], 'warnings': [], 'pcre': 0},
        'sort-failure': {'result': [['a', 'b', 'c', 'd', 'e'], False], 'error': ['RuntimeException', 'Compare failed.'], 'calls': [['sort', ['a', 'b', 'c', 'd', 'e']], ['quality', 'b']], 'warnings': [], 'pcre': 0},
        'factory-normal': {'result': [['a', {'x': '1'}, 0], ['b', {'y': '2'}, 1]], 'error': None, 'calls': [['shift', ['a']], ['shift', ['b']], ['params', ['x']], ['keys', ['x']], ['match', '1'], ['params', ['y']], ['keys', ['y']], ['match', '2']], 'warnings': [], 'pcre': 0},
        'factory-failure': {'result': None, 'error': ['RuntimeException', 'Shift failed.'], 'calls': [['shift', ['a']], ['shift', ['b']]], 'warnings': [], 'pcre': 0},
        'filter-limit': {'result': [], 'error': None, 'calls': [['match', 'text/plain'], ['match', 'text/html']], 'warnings': [], 'pcre': 2},
        'filter-invalid': {'result': [], 'error': None, 'calls': [['match', 'text/plain'], ['warning', None], ['match', 'text/html'], ['warning', None]], 'warnings': [[2, 'pattern'], [2, 'pattern']], 'pcre': 1},
        'canonical-limit': {'result': 'x;a=c;d;b=a b', 'error': None, 'calls': [['params', ['B', 'a']], ['keys', ['b', 'a']], ['match', 'c;d'], ['match', 'a b']], 'warnings': [], 'pcre': 2},
        'canonical-array': {'result': 'x;a=Array;b="a b"', 'error': None, 'calls': [['params', ['B', 'a']], ['keys', ['b', 'a']], ['warning', None], ['match', 'a b']], 'warnings': [[2, 'array']], 'pcre': 0},
        'get-exact': {'result': ['text/plain', 0.1, 2], 'error': None, 'calls': [['shift', ['text/plain']], ['params', []], ['keys', []]], 'warnings': [], 'pcre': 0},
        'get-specificity': {'result': ['*/plain', 0.8, 0], 'error': None, 'calls': [['shift', ['text/plain']], ['params', ['a', 'extra']], ['keys', ['a', 'extra']], ['match', '1'], ['match', '2'], ['params', ['a', 'extra']], ['params', []], ['params', ['a', 'extra']], ['params', ['a']], ['params', ['a', 'extra']], ['params', []], ['select', ['*/plain', 'text/*;a=1', 'text/plain']], ['params', ['a']], ['params', []], ['params', []], ['params', ['a']], ['params', []], ['params', []]], 'warnings': [], 'pcre': 0},
        'get-tie': {'result': ['text/plain', 0.5, 0], 'error': None, 'calls': [['shift', ['text/plain']], ['params', ['a', 'b', 'extra']], ['keys', ['a', 'b', 'extra']], ['match', '1'], ['match', '1'], ['match', '2'], ['params', ['a', 'b', 'extra']], ['params', ['a']], ['params', ['a', 'b', 'extra']], ['params', ['b']], ['select', ['text/plain;a=1', 'text/plain;b=1']], ['params', ['b']], ['params', ['a']]], 'warnings': [], 'pcre': 0},
    }
    for native in (False, True):
        for mode, state in cases.items():
            expected = dict(state, native=native, observed=native)
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + [str(root / 'rust/integration/accept-header-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(process.stdout)
            if actual != expected or process.stderr:
                raise RuntimeError(f'AcceptHeader CLI {mode}: {actual!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} AcceptHeader: {len(cases)} cases; sort callbacks, reentrancy, factory failures, PCRE limits, canonical keys and candidate selection passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    cases = {
        'negotiate': ['json', ['application/json', 'text/html']],
        'specificity': ['*/plain', 0.8],
        'tie': [0, {'a': '1'}],
        'duplicate': ['a;q=0.5,b;q=0.5', ['b', 'a']],
        'canonical': [True, ['text/plain;a="x y";b=2']],
        'filter-invalid': [],
        'sort-failure': ['Compare failed.', ['second', 'first']],
        'recovery': [[], None],
    }
    for mode, result in cases.items():
        file = directory / ('accept-header-' + mode + '.json')
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/accept-header-fpm.php', 'SCRIPT_NAME': '/accept-header-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/accept-header-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode, 'SYMFONY_ACCEPT_HEADER_FILE': file,
        }, b'')
        if not file.exists(): raise RuntimeError(f'AcceptHeader FPM {mode} did not finish: {status}, {body!r}, {errors!r}')
        actual = json.loads(file.read_text())
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'error': 'Compare failed.' if mode == 'sort-failure' else None, 'warnings': 2 if mode == 'filter-invalid' else 0}
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        expected_headers = ['Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control: max-age=0, private', 'Content-Type: application/json']
        if mode == 'filter-invalid': expected_headers.append('X-Warnings: 2')
        if mode == 'sort-failure': expected_headers.append('X-Recovered: yes')
        expected_body = json.dumps(result, separators=(',', ':')).encode()
        if status != 200 or actual_headers != expected_headers or body != expected_body or errors or actual != expected:
            raise RuntimeError(f'AcceptHeader FPM {mode}: {status}, {actual_headers!r}, {body!r}, {errors!r}, {actual!r}; expected={expected!r}, body={expected_body!r}')
    print(f"FPM {'rust' if native else 'php'} AcceptHeader: {len(cases)} requests; negotiation, specificity, stable ties, canonical keys, warnings, sort failure and recovery passed", flush=True)
