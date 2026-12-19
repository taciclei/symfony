import json
import subprocess


CASES = {'late': 0, 'early': 2, 'shared': 0, 'empty': 2, 'sparse': 0, 'recovery': 0}


def verify(body, mode, native, worker=None, authoritative=None):
    actual = json.loads(body)
    expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'pops': CASES[mode], 'removed': True}
    if worker is None:
        expected.update(pid=actual['pid'], authoritative=actual['authoritative'])
    if actual != expected or actual['pid'] <= 0:
        raise RuntimeError(f'RequestStack pop {mode}: {actual!r}, expected {expected!r}')


def cli(root, php, extension):
    for native in (False, True):
        for opcache in (0, 1):
            command = [php, '-d', f'opcache.enable_cli={opcache}', '-d', 'opcache.file_update_protection=0']
            if native:
                command += ['-d', 'extension=' + str(extension)]
            for mode in CASES:
                result = subprocess.run([*command, str(root / 'rust/integration/request-stack-pop.php'), mode],
                                        cwd=root, capture_output=True, check=True, timeout=20)
                if result.stderr:
                    raise RuntimeError(f'RequestStack pop {mode}: {result.stderr!r}')
                verify(result.stdout, mode, native)
        print(f"CLI {'rust' if native else 'php'} RequestStack pop: {2 * len(CASES)} cases passed", flush=True)


def run(send, root, native, authoritative, worker):
    for mode in CASES:
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/request-stack-pop.php', 'SCRIPT_NAME': '/request-stack-pop.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/request-stack-pop.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode,
        }, b'')
        if status != 200 or b'Content-Type: application/json' not in headers or errors:
            raise RuntimeError(f'RequestStack pop {mode}: {status}, {headers!r}, {body!r}, {errors!r}')
        verify(body, mode, native, worker, authoritative)
    print(f"FPM {'rust' if native else 'php'} RequestStack pop: {len(CASES)} requests passed", flush=True)
