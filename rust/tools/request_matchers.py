import json
import subprocess


def cli(root, php, extension):
    cases = json.loads((root/'rust/tests/Fixtures/MatcherRuntimeCases.json').read_text())
    for native in (False, True):
        command = [php, '-n']+(['-d', 'extension='+str(extension)] if native else [])
        for case, record in cases.items():
            result = subprocess.run(command+[str(root/'rust/integration/matcher-runtime-cli.php'), case], cwd=root, capture_output=True, text=True, timeout=15, check=True)
            actual = json.loads(result.stdout)
            expected = dict(record['expected'], native=native, sensitive=True, routes=record['routes'] if native else [])
            if result.stderr or actual != expected:
                raise RuntimeError(f'Request matcher CLI {case}: {result.stderr!r}, {actual!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} request matchers: {len(cases)} cases passed", flush=True)


def parameters(root, case):
    values = {
        'SCRIPT_FILENAME': root/'rust/integration/matcher-runtime-fpm.php', 'SCRIPT_NAME': '/matcher-runtime-fpm.php',
        'REQUEST_METHOD': 'POST' if case == 'method' else 'GET', 'REQUEST_URI': '/matcher-runtime-fpm.php',
        'QUERY_STRING': 'present=1' if case == 'query' else 'present=1&0=zero',
        'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
        'REMOTE_ADDR': '10.0.0.1' if case == 'proxy' else '127.0.0.1', 'HTTP_X_CASE': case,
    }
    if case != 'header':
        values['HTTP_X_REQUIRED'] = 'present'
    if case == 'scheme':
        values['HTTPS'] = 'on'
    if case == 'proxy':
        values['HTTP_X_FORWARDED_FOR'] = '192.0.2.14'
    return values


def run(send, root, native, authoritative, worker):
    cases = json.loads((root/'rust/tests/Fixtures/MatcherRuntimeFpmCases.json').read_text())
    for case, record in cases.items():
        status, headers, body, errors = send(parameters(root, case), b'')
        actual = json.loads(body)
        expected = dict(record['rust' if native else 'php'], pid=worker, native=native, authoritative=authoritative)
        expected_status = expected.pop('status')
        if status != expected_status or errors or actual != expected:
            raise RuntimeError(f'Request matcher FPM {case}: {status}, {errors!r}, {actual!r}; expected={expected_status}, {expected!r}')
    print(f"FPM {'rust' if native else 'php'} request matchers: {len(cases)} requests; ordered guards, HEAD, strict ports, headers, query, proxy addresses, exceptions and recovery passed", flush=True)
