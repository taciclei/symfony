import json
import subprocess


def cases(root):
    return json.loads((root/'rust/tests/Fixtures/UriSignerCases.json').read_text())


def check(case, record, native, output, **context):
    actual = json.loads(output)
    expected = dict(record['expected'], native=native, sensitive=True, routes=record['routes'] if native else [], **context)
    if actual != expected:
        raise RuntimeError(f'URI signer {case}: {actual!r}; expected={expected!r}')


def cli(root, php, extension):
    scenarios = cases(root)
    for native in (False, True):
        command = [php, '-n']+(['-d', 'extension='+str(extension)] if native else [])
        for case, record in scenarios.items():
            result = subprocess.run(command+[str(root/'rust/integration/uri-signer.php'), case], cwd=root, capture_output=True, text=True, timeout=15, check=True)
            if result.stderr:
                raise RuntimeError(f'URI signer CLI {case}: {result.stderr!r}')
            check(case, record, native, result.stdout)
        print(f"CLI {'rust' if native else 'php'} URI signer: {len(scenarios)} cases passed", flush=True)


def run(send, root, native, authoritative, worker):
    scenarios = cases(root)
    for case, record in scenarios.items():
        parameters = {
            'SCRIPT_FILENAME': root/'rust/integration/uri-signer.php', 'SCRIPT_NAME': '/uri-signer.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/uri-signer.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'REMOTE_ADDR': '127.0.0.1', 'HTTP_X_CASE': case,
        }
        status, headers, body, errors = send(parameters, b'')
        if status != 200 or errors:
            raise RuntimeError(f'URI signer FPM {case}: {status}, {errors!r}, {body!r}')
        # With OPcache the per-call comparator can see a late hash_equals override.
        check(case, record.get('fpm', record), native, body, pid=worker, authoritative=authoritative)
    print(f"FPM {'rust' if native else 'php'} URI signer: {len(scenarios)} requests; canonical bytes, secret rotation, clock, exceptions and recovery passed", flush=True)
