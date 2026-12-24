import json
import subprocess


def locale(root, php, extension):
    capability = subprocess.run([php, '-n', '-r', 'exit(class_exists("Locale", false) ? 1 : 0);'], cwd=root, capture_output=True, text=True, timeout=20)
    if capability.returncode or capability.stderr:
        raise RuntimeError('Isolated Locale checks require a PHP CLI without static intl; provide --locale-php with the same PHP ABI.')
    for native in (False, True):
        for mode in ('absent', 'normal', 'exception', 'error'):
            command = [php, '-n']
            if native:
                command += ['-d', 'extension=' + str(extension)]
            process = subprocess.run(command + [str(root / 'rust/integration/request-locale.php'), mode], cwd=root, check=True, capture_output=True, text=True, timeout=20)
            calls = [] if mode == 'absent' else ['fr'] if mode == 'error' else ['fr', 'en']
            expected = {
                'native': native, 'calls': calls, 'autoload': [], 'paths': [native] * len(calls),
                'locale': 'fr' if mode == 'error' else 'en', 'default': 'fr' if mode == 'error' else 'de',
                'error': ['Error', 'Locale error.'] if mode == 'error' else None,
            }
            if process.stderr or json.loads(process.stdout) != expected:
                raise RuntimeError(f'Locale {mode}: stdout={process.stdout!r}, stderr={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} locale: absent class, autoload avoidance, success, caught exception and uncaught error passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    storage = directory / 'request-session'
    storage.mkdir()
    identifier = None
    cases = [
        ('', False, False, 0, None, None),
        ('', False, False, 0, None, None),
        ('other=value', False, True, 1, None, None),
        ('', False, False, 1, 1, None),
        ('saved', True, True, 1, 2, None),
        ('saved', None, False, 2, 3, 'Factory failed.'),
        ('saved', False, False, 0, None, None),
        ('saved', True, True, 1, 4, None),
    ]
    for index, (cookie, previous, initialized, calls, counter, failure) in enumerate(cases):
        if cookie == 'saved':
            if not identifier:
                raise RuntimeError('The preceding request did not publish a session id.')
            cookie = 'RUSTSID=' + identifier
        parameters = {
            'SCRIPT_FILENAME': root / 'rust/integration/request-state.php', 'SCRIPT_NAME': '/request-state.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/request-state.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80',
            'HTTP_HOST': 'origin.test', 'HTTP_COOKIE': cookie, 'HTTP_X_CASE': index, 'SYMFONY_SESSION_PATH': storage,
        }
        status, result, errors = send(parameters, b'')
        current = result.get('id')
        if counter is not None:
            if not isinstance(current, str) or not current or identifier is not None and current != identifier:
                raise RuntimeError(f'Session persistence changed identifier: {result!r}')
            identifier = current
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {operation: native for operation in ('session', 'has_session', 'previous_session', 'default_locale', 'render')},
            'initial': [False, False, False], 'missing': ['Symfony\\Component\\HttpFoundation\\Exception\\SessionNotFoundException', 'Session has not been set.'],
            'previous': previous, 'initialized': initialized, 'calls': calls, 'counter': counter,
            'id': identifier if counter is not None else None, 'failure': failure, 'locale': ['en', 'de'],
            'render': [True, True, bool(cookie)],
        }
        if status != 200 or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Request state case={index}: status={status}, errors={errors!r}, result={result!r}, expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} state: {len(cases)} requests; lazy factories, persisted sessions, failure recovery, locale and rendering passed", flush=True)
