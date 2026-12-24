import json
import subprocess


def cli(root, php, extension):
    cases = {'beginTransaction-guard-error': {'events': [['get', 'inTransaction'], ['caught']],
                                  'error': ['PDOException', 'guard failed', None],
                                  'warnings': [],
                                  'state': None,
                                  'active': 'unset',
                                  'gc': False,
                                  'released': False},
 'commit-guard-error': {'events': [['get', 'inTransaction'], ['caught']],
                        'error': ['PDOException', 'guard failed', None],
                        'warnings': [],
                        'state': None,
                        'active': 'unset',
                        'gc': False,
                        'released': False},
 'rollback-guard-error': {'events': [['get', 'inTransaction'], ['caught']],
                          'error': ['PDOException', 'guard failed', None],
                          'warnings': [],
                          'state': None,
                          'active': 'unset',
                          'gc': False,
                          'released': False},
 'begin-driver-object': {'events': [['get', 'driver'], ['drop', 'value'], ['caught']],
                         'error': ['TypeError',
                                   'Value of type TransactionCliValue returned from '
                                   'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler\\PdoSessionHandler::__get() must be '
                                   'compatible with unset property '
                                   'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Handler\\PdoSessionHandler::$driver of type '
                                   'string',
                                   None],
                         'warnings': [],
                         'state': None,
                         'active': False,
                         'gc': False,
                         'released': False},
 'begin-driver-mutation': {'events': [['get', 'driver'],
                                      ['get', 'driver'],
                                      ['exec', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'],
                                      ['begin'],
                                      ['drop', 'handler']],
                           'error': None,
                           'warnings': [],
                           'state': None,
                           'active': True,
                           'gc': False,
                           'released': True},
 'begin-publish-hook': {'events': [['get', 'inTransaction'], ['begin'], ['set', 'inTransaction', True], ['caught']],
                        'error': ['PDOException', 'publication failed', None],
                        'warnings': [],
                        'state': None,
                        'active': 'unset',
                        'gc': False,
                        'released': False},
 'commit-reset-hook': {'events': [['get', 'inTransaction'],
                                  ['commit'],
                                  ['set', 'inTransaction', False],
                                  ['get', 'inTransaction'],
                                  ['rollback'],
                                  ['set', 'inTransaction', False],
                                  ['caught']],
                       'error': ['PDOException', 'publication failed', None],
                       'warnings': [],
                       'state': None,
                       'active': 'unset',
                       'gc': False,
                       'released': False},
 'close-late-shift': {'events': [['execute', 'unlock'], ['drop', 'unlock'], ['drop', 'handler']],
                      'error': None,
                      'warnings': [],
                      'state': None,
                      'active': False,
                      'gc': False,
                      'released': True},
 'close-shift-alias': {'events': [['shift'], ['execute', 'unlock'], ['shift'], ['drop', 'unlock'], ['drop', 'handler']],
                       'error': None,
                       'warnings': [],
                       'state': ['retained'],
                       'active': False,
                       'gc': False,
                       'released': True},
 'close-lifetime': {'events': [['execute', 'first'], ['drop', 'first'], ['execute', 'second'], ['drop', 'second'], ['drop', 'handler']],
                    'error': None,
                    'warnings': [],
                    'state': None,
                    'active': False,
                    'gc': False,
                    'released': True},
 'close-destructor-reentry': {'events': [['execute', 'first'],
                                         ['drop', 'first'],
                                         ['execute', 'second'],
                                         ['drop', 'second'],
                                         ['execute', 'added'],
                                         ['drop', 'added'],
                                         ['drop', 'handler']],
                              'error': None,
                              'warnings': [],
                              'state': None,
                              'active': False,
                              'gc': False,
                              'released': True},
 'close-reentry': {'events': [['execute', 'first'], ['execute', 'second'], ['drop', 'second'], ['drop', 'first'], ['drop', 'handler']],
                   'error': None,
                   'warnings': [],
                   'state': None,
                   'active': False,
                   'gc': False,
                   'released': True},
 'close-unlock-throw': {'events': [['execute', 'first'], ['drop', 'first'], ['caught'], ['drop', 'handler'], ['drop', 'second']],
                        'error': ['PDOException', 'unlock failed', None],
                        'warnings': [],
                        'state': None,
                        'active': False,
                        'gc': False,
                        'released': True},
 'close-prepare-throw': {'events': [['prepare', 'DELETE FROM sessions WHERE sess_lifetime < :time'], ['caught'], ['drop', 'handler']],
                         'error': ['PDOException', 'prepare failed', None],
                         'warnings': [],
                         'state': None,
                         'active': False,
                         'gc': False,
                         'released': True},
 'close-clock': {'events': [['prepare', 'DELETE FROM sessions WHERE sess_lifetime < :time'],
                            ['clock', False],
                            ['bind', ':time', 123, 1],
                            ['execute', 'gc'],
                            ['drop', 'handler']],
                 'error': None,
                 'warnings': [],
                 'state': None,
                 'active': False,
                 'gc': False,
                 'released': True}}
    observations = {'beginTransaction-guard-error': ['begin'],
 'commit-guard-error': ['commit'],
 'rollback-guard-error': ['rollback'],
 'begin-driver-object': ['begin'],
 'begin-driver-mutation': ['begin'],
 'begin-publish-hook': ['begin'],
 'commit-reset-hook': ['commit', 'finish', 'rollback'],
 'close-late-shift': ['close'],
 'close-shift-alias': ['close'],
 'close-lifetime': ['close'],
 'close-destructor-reentry': ['close'],
 'close-reentry': ['close'],
 'close-unlock-throw': ['close'],
 'close-prepare-throw': ['close'],
 'close-clock': ['close']}
    for native in (False, True):
        for mode, state in cases.items():
            command = [php, '-n'] + (['-d', 'extension=' + str(extension)] if native else [])
            result = subprocess.run(command + [str(root / 'rust/integration/pdo-transaction-cli.php'), mode], capture_output=True, text=True, check=True)
            expected = dict(state, native=native, observed=observations[mode] if native else [], sensitive=True)
            actual = json.loads(result.stdout)
            if result.stderr or actual != expected:
                raise RuntimeError(f'PDO transaction CLI {mode}: {result.stderr!r}, {actual!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} PDO transaction: {len(cases)} cases passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    storage = directory / 'pdo-transaction'
    storage.mkdir(exist_ok=True)
    cases = {'seed': (0, '1'), 'warm': (1, '2'), 'rollback': (2, '2'), 'recovery': (2, '3'), 'gc': (3, '4'),
             'failed-read': (None, '4'), 'recovery-read': (4, '5'), 'destroy': (5, None), 'fresh': (0, '1')}
    for mode, (initial, value) in cases.items():
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/pdo-transaction-fpm.php', 'SCRIPT_NAME': '/pdo-transaction-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/pdo-transaction-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode, 'SYMFONY_PDO_TRANSACTION_DIR': storage,
        }, b'')
        try:
            actual = json.loads(body)
        except ValueError as error:
            raise RuntimeError(f'PDO transaction FPM {mode}: {status}, {body!r}, {errors!r}') from error
        events = ['BEGIN IMMEDIATE TRANSACTION', 'COMMIT', 'shift']
        operations = ['begin', 'close', 'commit', 'finish']
        error = None
        if mode == 'rollback':
            events = ['BEGIN IMMEDIATE TRANSACTION', 'COMMIT', 'ROLLBACK']
            operations.append('rollback')
            error = 'commit failed'
        elif mode == 'failed-read':
            events = ['BEGIN IMMEDIATE TRANSACTION', 'ROLLBACK', 'shift']
            operations = ['begin', 'close', 'rollback']
            error = 'SQLSTATE[HY000]: General error: 1 no such table: txn_sessions'
        elif mode == 'gc':
            events.append('gc')
        expected = dict(pid=worker, native=native, authoritative=authoritative, observed=sorted(operations) if native else [],
                        events=events, error=error, initial=initial, rows={} if value is None else {'transaction-session': value}, active=False, gc=False)
        cookies = [h.decode() for h in headers if h.lower().startswith(b'set-cookie:')]
        wanted = ['Set-Cookie: TRANSACTIONID=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0; path=/transaction; HttpOnly'] if mode == 'destroy' else []
        if status != 200 or errors or actual != expected or cookies != wanted:
            raise RuntimeError(f'PDO transaction FPM {mode}: {status}, {errors!r}, {actual!r}; expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} PDO transaction: {len(cases)} requests; real SQLite commit, rollback, deferred GC and recovery passed", flush=True)
