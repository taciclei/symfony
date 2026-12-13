import json
import subprocess


def cli(root, php, extension):
    cases = {
        'overflow-get': {'result': None, 'error': ['TypeError', 'Cannot increment a reference held by property Symfony\\Component\\HttpFoundation\\Session\\SessionBagProxy::$usageIndex of type ?int past its maximal value'], 'index': 9223372036854775807, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': []},
        'overflow-empty': {'result': None, 'error': ['TypeError', 'Cannot increment a reference held by property Symfony\\Component\\HttpFoundation\\Session\\SessionBagProxy::$usageIndex of type ?int past its maximal value'], 'index': 9223372036854775807, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['key', None]]},
        'overflow-initialize': {'result': None, 'error': ['TypeError', 'Cannot increment a reference held by property Symfony\\Component\\HttpFoundation\\Session\\SessionBagProxy::$usageIndex of type ?int past its maximal value'], 'index': 9223372036854775807, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': []},
        'missing-index-get': {'result': None, 'error': ['Error', 'Typed property Symfony\\Component\\HttpFoundation\\Session\\SessionBagProxy::$usageIndex must not be accessed before initialization'], 'index': 0, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': []},
        'missing-reporter-get': {'result': None, 'error': ['Error', 'Typed property Symfony\\Component\\HttpFoundation\\Session\\SessionBagProxy::$usageReporter must not be accessed before initialization'], 'index': 1, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': []},
        'missing-bag-get': {'result': None, 'error': ['Error', 'Typed property Symfony\\Component\\HttpFoundation\\Session\\SessionBagProxy::$bag must not be accessed before initialization'], 'index': 1, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['report', [1, 0]]]},
        'missing-bag-empty': {'result': None, 'error': ['Error', 'Typed property Symfony\\Component\\HttpFoundation\\Session\\SessionBagProxy::$bag must not be accessed before initialization'], 'index': 0, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': []},
        'missing-data-empty': {'result': True, 'error': None, 'index': 0, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['key', None]]},
        'reporter-throw': {'result': None, 'error': ['RuntimeException', 'Report failed.'], 'index': 1, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['report', [1, 0]]]},
        'report-result-throw': {'result': None, 'error': ['RuntimeException', 'Result release failed.'], 'index': 1, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['report', [1, 0]], ['drop', None]]},
        'magic-reporter': {'result': True, 'error': None, 'index': 1, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['magic', ['missing', []]]]},
        'private-reporter': {'result': True, 'error': None, 'index': 1, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['private', 0]]},
        'null-reporter': {'result': True, 'error': None, 'index': 1, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': []},
        'key-throw-empty': {'result': None, 'error': ['RuntimeException', 'Key failed.'], 'index': 0, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['key', None]]},
        'typed-index': {'result': None, 'error': ['TypeError', 'Cannot assign null to reference held by property ProxyCliCounter::$index of type int'], 'index': 1, 'data': {'probe': {'stored': True}}, 'input': {'input': True}, 'calls': [['report', [1, 0]]]},
        'initialize-binding-throw': {'result': None, 'error': ['RuntimeException', 'Binding release failed.'], 'index': 1, 'data': [], 'input': {'input': True}, 'calls': [['report', [1, 0]], ['key', None], ['drop', None]]},
    }
    for native in (False, True):
        for mode, state in cases.items():
            expected = dict(state, native=native, observed=native and mode != 'null-reporter')
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            result = subprocess.run(command + [str(root / 'rust/integration/session-proxy-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(result.stdout)
            if actual != expected or result.stderr:
                raise RuntimeError(f'SessionBagProxy CLI {mode}: {actual!r}, errors={result.stderr!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} SessionBagProxy: {len(cases)} cases; overflow, uninitialized properties, scoped callables, typed references and failure order passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    storage = directory / 'proxy-session'
    storage.mkdir()
    identifier = None
    one = {'value': 1}
    two = {'value': 2}
    three = {'value': 3}
    after = dict(three, after=True)
    local = {'value': 9, 'local': True}
    final = {'value': 5, 'after': True}
    cases = {
        'seed': ([], one, one, one, 5, [5]),
        'read': (one, [False, 1], one, one, 6, [5, 6]),
        'suspended': (one, [True, -1, False, 0], two, two, 1, [0, 1]),
        'reentrant': (two, three, three, three, 6, [5, 6]),
        'throw': (three, after, after, after, 6, [5, 6]),
        'absent': (after, True, after, after, 4, []),
        'rebind': (after, [True, local, False], local, after, 7, [5, 6, 7]),
        'recovery': (after, final, final, final, 5, [5]),
    }
    for mode, (initial, result, active, stored, index, reports) in cases.items():
        status, actual, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/session-proxy-fpm.php', 'SCRIPT_NAME': '/session-proxy-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/session-proxy-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_COOKIE': '' if identifier is None else 'PROXYID=' + identifier,
            'HTTP_X_CASE': mode, 'SYMFONY_PROXY_PATH': storage,
        }, b'')
        if identifier is None:
            identifier = actual.get('id')
            if not isinstance(identifier, str) or not identifier:
                raise RuntimeError(f'SessionBagProxy FPM {mode} has no session identifier: {actual!r}')
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'id': identifier, 'initial': initial, 'before': 4, 'index': index, 'reports': [[value, 0, native] for value in [1, 2, 3, 4] + reports], 'result': result, 'active': active, 'stored': stored, 'error': 'Report failed.' if mode == 'throw' else None, 'closed': True}
        if status != 200 or errors or actual != expected:
            raise RuntimeError(f'SessionBagProxy FPM {mode}: {status}, {errors!r}, {actual!r}; expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} SessionBagProxy: {len(cases)} requests; shared counters, negative suppression, nested/throwing reporters, reference rebinding, persistence and recovery passed", flush=True)
