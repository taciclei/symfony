import json
import subprocess


CASES = {
    'early': ['contains', 'starts', 'scheme', 'contains', 'starts'],
    'contains': ['starts', 'scheme', 'contains', 'starts'],
    'starts': ['scheme', 'contains', 'starts'],
    'scheme': ['contains', 'starts'],
    'relative': ['contains', 'starts', 'scheme'],
    'recovery': [],
}


def verify(body, mode, native, worker=None, authoritative=None):
    actual = json.loads(body)
    overridden = 'scheme' in CASES[mode]
    expected = {
        'pid': worker if worker is not None else actual['pid'],
        'authoritative': authoritative if authoritative is not None else actual['authoritative'],
        'native': native, 'checks': CASES[mode] * 2, 'calls': 2 if overridden else 4,
        'results': ['modified' if overridden else '/file', '/file'] * 2,
    }
    if actual != expected or actual['pid'] <= 0:
        raise RuntimeError(f'URL guard {mode}: {actual!r}, expected {expected!r}')


def cli(root, php, extension):
    for native in (False, True):
        for opcache in (0, 1):
            command = [php, '-d', f'opcache.enable_cli={opcache}', '-d', 'opcache.file_update_protection=0']
            if native:
                command += ['-d', 'extension=' + str(extension)]
            for mode in CASES:
                result = subprocess.run([*command, str(root / 'rust/integration/url-guard.php'), mode],
                                        cwd=root, capture_output=True, check=True, timeout=20)
                if result.stderr:
                    raise RuntimeError(f'URL guard {mode}: {result.stderr!r}')
                verify(result.stdout, mode, native)
        print(f"CLI {'rust' if native else 'php'} URL guard: {2 * len(CASES)} cases passed", flush=True)


def run(send, root, native, authoritative, worker):
    for mode in CASES:
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/url-guard.php', 'SCRIPT_NAME': '/url-guard.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/url-guard.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode,
        }, b'')
        if status != 200 or b'Content-Type: application/json' not in headers or errors:
            raise RuntimeError(f'URL guard {mode}: {status}, {headers!r}, {body!r}, {errors!r}')
        verify(body, mode, native, worker, authoritative)
    print(f"FPM {'rust' if native else 'php'} URL guard: {len(CASES)} requests passed", flush=True)
