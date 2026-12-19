from contextlib import contextmanager
import json
import os
import shutil
import socket
import subprocess
import time


def cli(root, php, extension):
    cases = {'construct-override': {'result': 'changed',
                        'error': None,
                        'warnings': [],
                        'events': [['keys', [{'prefix': 'p'}]], ['difference', [['prefix'], ['prefix', 'expiretime', 'ttl']]]],
                        'released': [['keys', [{'prefix': 'p'}]], ['difference', [['prefix'], ['prefix', 'expiretime', 'ttl']]]],
                        'options': {'prefix': 'changed'}},
 'construct-lifetime': {'result': None,
                        'error': ['LogicException', 'difference failed'],
                        'warnings': [],
                        'events': [['difference', [['prefix'], ['prefix', 'expiretime', 'ttl']]], ['drop', ['client']], ['drop', ['options']]],
                        'released': [['difference', [['prefix'], ['prefix', 'expiretime', 'ttl']]], ['drop', ['client']], ['drop', ['options']]],
                        'options': None},
 'construct-lifetime-args': {'result': None,
                             'error': ['LogicException', 'difference failed'],
                             'warnings': [],
                             'events': [['difference', [['prefix'], ['prefix', 'expiretime', 'ttl']]], ['drop', ['client']], ['drop', ['options']]],
                             'released': [['difference', [['prefix'], ['prefix', 'expiretime', 'ttl']]], ['drop', ['client']], ['drop', ['options']]],
                             'options': None},
 'read-object': {'result': 'value',
                 'error': None,
                 'warnings': [],
                 'events': [['get', [{'hex': '70ff6964'}]], ['string', ['data']], ['drop', ['data']]],
                 'released': [['get', [{'hex': '70ff6964'}]], ['string', ['data']], ['drop', ['data']]],
                 'options': None},
 'read-array-args': {'result': None,
                     'error': ['TypeError',
                               'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler\\MemcachedSessionHandler::doRead(): Return value must '
                               'be of type string|false, array returned'],
                     'warnings': [],
                     'events': [['get', [{'hex': '70ff6964'}]]],
                     'released': [['get', [{'hex': '70ff6964'}]]],
                     'options': None},
 'read-code-string': {'result': False,
                      'error': None,
                      'warnings': [],
                      'events': [['get', [{'hex': '70ff6964'}]], ['getResultCode', []]],
                      'released': [['get', [{'hex': '70ff6964'}]], ['getResultCode', []]],
                      'options': None},
 'read-reference-args': {'result': None,
                         'error': ['Error', 'MemcachedCliByReference::get(): Argument #1 ($key) could not be passed by reference'],
                         'warnings': [],
                         'events': [],
                         'released': [],
                         'options': None},
 'read-throw-args': {'result': None,
                     'error': ['LogicException', 'read failed'],
                     'warnings': [],
                     'events': [['get', [{'hex': '70ff6964'}]]],
                     'released': [['get', [{'hex': '70ff6964'}]]],
                     'options': None},
 'destroy-code-string': {'result': True,
                         'error': None,
                         'warnings': [],
                         'events': [['delete', [{'hex': '70ff6964'}]], ['getResultCode', []]],
                         'released': [['delete', [{'hex': '70ff6964'}]], ['getResultCode', []]],
                         'options': None},
 'destroy-code-bool': {'result': True,
                       'error': None,
                       'warnings': [],
                       'events': [['delete', [{'hex': '70ff6964'}]], ['getResultCode', []]],
                       'released': [['delete', [{'hex': '70ff6964'}]], ['getResultCode', []]],
                       'options': None},
 'destroy-code-other': {'result': False,
                        'error': None,
                        'warnings': [],
                        'events': [['delete', [{'hex': '70ff6964'}]], ['getResultCode', []]],
                        'released': [['delete', [{'hex': '70ff6964'}]], ['getResultCode', []]],
                        'options': None},
 'timestamp-empty': {'result': False,
                     'error': None,
                     'warnings': [],
                     'events': [['destroy', ['id']]],
                     'released': [['destroy', ['id']]],
                     'options': None},
 'timestamp-codec-match': {'result': False,
                           'error': None,
                           'warnings': [],
                           'events': [['encode', [[]]], ['destroy', ['id']]],
                           'released': [['encode', [[]]], ['destroy', ['id']]],
                           'options': None},
 'timestamp-codec-other': {'result': True,
                           'error': None,
                           'warnings': [],
                           'events': [['encode', [[]]], ['touch', [{'hex': '70ff6964'}, 21]]],
                           'released': [['encode', [[]]], ['touch', [{'hex': '70ff6964'}, 21]]],
                           'options': None},
 'timestamp-touch': {'result': True,
                     'error': None,
                     'warnings': [],
                     'events': [['touch', [{'hex': '70ff6964'}, 21]]],
                     'released': [['touch', [{'hex': '70ff6964'}, 21]]],
                     'options': None},
 'ttl-string-args': {'result': 1702592001,
                     'error': None,
                     'warnings': [],
                     'events': [['ttl', []], ['clock', []]],
                     'released': [['ttl', []], ['clock', []]],
                     'options': None},
 'ttl-nonnumeric-args': {'result': None,
                         'error': ['TypeError', 'Unsupported operand types: string + int'],
                         'warnings': [],
                         'events': [['ttl', []], ['clock', []]],
                         'released': [['ttl', []], ['clock', []]],
                         'options': None},
 'ttl-array-args': {'result': None,
                    'error': ['TypeError', 'Unsupported operand types: array + int'],
                    'warnings': [],
                    'events': [['ttl', []], ['clock', []]],
                    'released': [['ttl', []], ['clock', []]],
                    'options': None},
 'ttl-object-args': {'result': None,
                     'error': ['TypeError',
                               'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler\\MemcachedSessionHandler::getCompatibleTtl(): Return '
                               'value must be of type int, MemcachedCliValue returned'],
                     'warnings': [[8, 'Object of class MemcachedCliValue could not be converted to int']],
                     'events': [['ttl', []]],
                     'released': [['ttl', []], ['drop', ['ttl']]],
                     'options': None},
 'ttl-nan-args': {'result': None,
                  'error': ['TypeError',
                            'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler\\MemcachedSessionHandler::getCompatibleTtl(): Return '
                            'value must be of type int, float returned'],
                  'warnings': [],
                  'events': [['ttl', []]],
                  'released': [['ttl', []]],
                  'options': None},
 'ttl-infinity': {'result': 2147483647,
                  'error': None,
                  'warnings': [],
                  'events': [['ttl', []], ['clock', []]],
                  'released': [['ttl', []], ['clock', []]],
                  'options': None},
 'ttl-fraction-args': {'result': 1702592001,
                       'error': None,
                       'warnings': [[8192, 'Implicit conversion from float 1702592001.5 to int loses precision']],
                       'events': [['ttl', []], ['clock', []]],
                       'released': [['ttl', []], ['clock', []]],
                       'options': None},
 'ttl-float-cap': {'result': 2147483647,
                   'error': None,
                   'warnings': [],
                   'events': [['ttl', []], ['clock', []]],
                   'released': [['ttl', []], ['clock', []]],
                   'options': None},
 'ttl-clock-object-args': {'result': None,
                           'error': ['TypeError', 'Unsupported operand types: int + MemcachedCliValue'],
                           'warnings': [],
                           'events': [['ttl', []], ['clock', []], ['drop', ['clock']]],
                           'released': [['ttl', []], ['clock', []], ['drop', ['clock']]],
                           'options': None},
 'ttl-clock-nan': {'result': 2147483647,
                   'error': None,
                   'warnings': [],
                   'events': [['ttl', []], ['clock', []]],
                   'released': [['ttl', []], ['clock', []]],
                   'options': None},
 'ttl-clock-negative': {'result': -2144891646,
                        'error': None,
                        'warnings': [],
                        'events': [['ttl', []], ['clock', []]],
                        'released': [['ttl', []], ['clock', []]],
                        'options': None},
 'ttl-clock-string': {'result': 1702592001,
                      'error': None,
                      'warnings': [],
                      'events': [['ttl', []], ['clock', []]],
                      'released': [['ttl', []], ['clock', []]],
                      'options': None},
 'ttl-override': {'result': 42,
                  'error': None,
                  'warnings': [],
                  'events': [['ttl', []], ['clock', []], ['minimum', [1702592001, 2147483647]]],
                  'released': [['ttl', []], ['clock', []], ['minimum', [1702592001, 2147483647]]],
                  'options': None},
 'ttl-override-throw-args': {'result': None,
                             'error': ['LogicException', 'minimum failed'],
                             'warnings': [],
                             'events': [['ttl', []], ['clock', []], ['minimum', [1702592001, 2147483647]]],
                             'released': [['ttl', []], ['clock', []], ['minimum', [1702592001, 2147483647]]],
                             'options': None},
 'ttl-min-reference-args': {'result': None,
                            'error': ['Error',
                                      'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler\\min(): Argument #1 ($value) could not be '
                                      'passed by reference'],
                            'warnings': [],
                            'events': [['ttl', []], ['clock', []]],
                            'released': [['ttl', []], ['clock', []]],
                            'options': None},
 'ttl-late-min': {'result': [1702592001, 1702592001],
                  'error': None,
                  'warnings': [],
                  'events': [['ttl', []], ['clock', []]],
                  'released': [['ttl', []], ['clock', []]],
                  'options': None},
 'ttl-late-time': {'result': True, 'error': None, 'warnings': [], 'events': [['ttl', []]], 'released': [['ttl', []]], 'options': None}}
    for native in (False, True):
        for mode, state in cases.items():
            command = [php, '-n'] + (['-d', 'extension=' + str(extension)] if native else [])
            result = subprocess.run(command + [str(root / 'rust/integration/memcached-handler-cli.php'), mode], capture_output=True, text=True, check=True)
            expected = dict(state, native=native, observed=native, sensitive=native)
            actual = json.loads(result.stdout)
            if result.stderr or actual != expected:
                raise RuntimeError(f'Memcached handler CLI {mode}: {result.stderr!r}, {actual!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} Memcached handler: {len(cases)} cases passed", flush=True)


def protocol(host, port, command):
    with socket.create_connection((host, port), timeout=2) as connection:
        connection.sendall(command + b'\r\n')
        return connection.makefile('rb').readline().rstrip(b'\r\n')


@contextmanager
def private_memcached(executable, directory):
    binary = shutil.which(executable)
    if not binary:
        raise RuntimeError('Memcached handler lifecycle requires memcached')
    with socket.socket() as reservation:
        reservation.bind(('127.0.0.1', 0))
        port = reservation.getsockname()[1]
    command = [binary, '-l', '127.0.0.1', '-p', str(port), '-U', '0', '-m', '16', '-t', '1']
    if os.geteuid() == 0:
        command += ['-u', 'root']
    log_path = directory / 'memcached.log'
    with log_path.open('w') as log:
        server = subprocess.Popen(command, stdout=log, stderr=subprocess.STDOUT)
        try:
            deadline = time.monotonic() + 10
            while True:
                if server.poll() is not None or time.monotonic() > deadline:
                    raise RuntimeError('Private Memcached readiness failed: ' + log_path.read_text())
                try:
                    if protocol('127.0.0.1', port, b'version').startswith(b'VERSION '):
                        break
                except OSError:
                    pass
                time.sleep(.05)
            yield '127.0.0.1', port
        finally:
            if server.poll() is None:
                server.terminate()
                try:
                    server.wait(timeout=10)
                except subprocess.TimeoutExpired:
                    server.kill()
                    server.wait(timeout=5)


def run(send, root, native, authoritative, worker, directory, executable='memcached'):
    storage = directory / 'memcached-handler'
    storage.mkdir(exist_ok=True)
    with private_memcached(executable, storage) as (host, port):
        identifier = None
        cases = ['seed', 'warm', 'regenerate', 'failure', 'recovery', 'long', 'missing', 'destroy', 'empty', 'fresh']
        for mode in cases:
            status, headers, body, errors = send({
                'SCRIPT_FILENAME': root / 'rust/integration/memcached-handler-fpm.php', 'SCRIPT_NAME': '/memcached-handler-fpm.php',
                'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/memcached-handler-fpm.php', 'QUERY_STRING': '',
                'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
                'HTTP_COOKIE': '' if identifier is None else 'MEMCACHEDID=' + identifier,
                'HTTP_X_CASE': mode, 'SYMFONY_MEMCACHED_HANDLER_HOST': f'{host}:{port}',
            }, b'')
            try:
                actual = json.loads(body)
            except ValueError as error:
                raise RuntimeError(f'Memcached handler FPM {mode}: {status}, {body!r}, {errors!r}') from error
            current = actual.get('id')
            rotates = mode in ('regenerate', 'missing')
            if not isinstance(current, str) or not current or (identifier is not None and (current != identifier) != rotates):
                raise RuntimeError(f'Memcached handler FPM {mode}: unexpected identifier: {actual!r}')
            initial, count = {'seed': (0, 1), 'warm': (1, 1), 'regenerate': (1, 2), 'failure': (2, 3), 'recovery': (2, 3),
                              'long': (3, 4), 'missing': (0, 1), 'destroy': (1, 1), 'empty': (0, 0), 'fresh': (0, 1)}[mode]
            events = {
                'seed': ['get', 'code', 'ttl', 'set', 'quit'], 'warm': ['get', 'ttl', 'touch', 'quit'],
                'failure': ['get', 'ttl', 'set'],
                'regenerate': ['get', 'delete', 'quit', 'get', 'code', 'ttl', 'set', 'quit'],
                'missing': ['get', 'code', 'ttl', 'set', 'quit'],
                'destroy': ['get', 'delete', 'quit'], 'empty': ['get', 'code', 'quit'],
                'fresh': ['get', 'code', 'ttl', 'set', 'quit'],
            }.get(mode, ['get', 'ttl', 'set', 'quit'])
            operations = {'get': ['read'], 'ttl': ['ttl'], 'touch': ['timestamp'], 'delete': ['destroy'], 'set': [], 'code': [], 'quit': []}
            observed = sorted({'symfony_rust_memcached_handler_' + operation for event in events for operation in operations[event]}) if native else []
            stored = False if mode in ('destroy', 'empty') else f"count|i:{2 if mode == 'failure' else count};"
            expected = dict(pid=worker, native=native, observed=observed, authoritative=authoritative, initial=initial, count=count,
                            id=current, closed=True, events=events, stored=stored, foreign='keep', error='Memcached write refused.' if mode == 'failure' else None)
            cookies = [h.decode() for h in headers if h.lower().startswith(b'set-cookie:')]
            wanted = []
            if mode in ('seed', 'regenerate', 'missing', 'fresh'):
                wanted = ['Set-Cookie: MEMCACHEDID=' + current + '; path=/memcached; HttpOnly']
            elif mode == 'destroy':
                wanted = ['Set-Cookie: MEMCACHEDID=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0; path=/memcached; HttpOnly']
            if cookies != wanted:
                raise RuntimeError(f'Memcached handler FPM {mode}: unexpected cookies: {headers!r}')
            if status != 200 or errors or actual != expected:
                raise RuntimeError(f'Memcached handler FPM {mode}: {status}, {errors!r}, {actual!r}; expected={expected!r}')
            ttl = protocol(host, port, b'mg sessions:' + current.encode() + b' t')
            if mode in ('destroy', 'empty'):
                valid = ttl == b'EN'
            else:
                maximum = 2592100 if mode == 'long' else 180
                # Absolute expiration and the server's elapsed clock can differ by one tick.
                ceiling = maximum + (mode == 'long')
                valid = ttl.startswith(b'HD t') and maximum - 60 < int(ttl[4:]) <= ceiling
            if not valid:
                raise RuntimeError(f'Memcached handler FPM {mode}: expiration was not refreshed or removed: {ttl!r}')
            if mode == 'regenerate' and protocol(host, port, b'mg sessions:' + identifier.encode() + b' t') != b'EN':
                raise RuntimeError('Memcached regeneration retained the old session')
            identifier = None if mode in ('destroy', 'empty') else current
    print(f"FPM {'rust' if native else 'php'} Memcached handler: {len(cases)} requests; real persistence, expiration, refresh, regeneration and failure recovery passed", flush=True)
