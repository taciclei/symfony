import json
import subprocess


def cli(root, php, extension):
    cases = {
        'normal-has-magic': {'result': False, 'error': None, 'data': [], 'calls': [['read', ['flashes', 0]], ['read', ['flashes', 1]]], 'warnings': [], 'released': True},
        'normal-peek-magic': {'result': ['read-2'], 'error': None, 'data': [], 'calls': [['read', ['flashes', 0]], ['read', ['flashes', 1]], ['read', ['flashes', 2]]], 'warnings': [], 'released': True},
        'normal-get-magic': {'result': ['read-2'], 'error': None, 'data': [], 'calls': [['read', ['flashes', 0]], ['read', ['flashes', 1]], ['read', ['flashes', 2]], ['read', ['flashes', 3]], ['warning', None]], 'warnings': ['Indirect modification of overloaded property Symfony\\Component\\HttpFoundation\\Session\\Flash\\FlashCliMagic::$flashes has no effect'], 'released': True},
        'auto-peek-magic': {'result': ['read-2'], 'error': None, 'data': [], 'calls': [['read', ['flashes', 0]], ['read', ['flashes', 1]], ['read', ['flashes', 2]]], 'warnings': [], 'released': True},
        'auto-get-magic': {'result': ['read-3'], 'error': None, 'data': [], 'calls': [['read', ['flashes', 0]], ['read', ['flashes', 1]], ['read', ['flashes', 2]], ['read', ['flashes', 3]], ['read', ['flashes', 4]], ['warning', None]], 'warnings': ['Indirect modification of overloaded property Symfony\\Component\\HttpFoundation\\Session\\Flash\\AutoFlashCliMagic::$flashes has no effect'], 'released': True},
        'normal-has-temporary': {'result': False, 'error': None, 'data': [], 'calls': [['read', ['flashes', 0]], ['drop', None], ['read', ['flashes', 1]]], 'warnings': [], 'released': True},
        'normal-has-throw': {'result': None, 'error': ['RuntimeException', 'Release failed.'], 'data': [], 'calls': [['read', ['flashes', 0]], ['drop', None]], 'warnings': [], 'released': True},
        'normal-get-release': {'result': None, 'error': ['RuntimeException', 'Indirect write failed.'], 'data': [], 'calls': [['read', ['flashes', 0]], ['read', ['flashes', 1]], ['read', ['flashes', 2]], ['read', ['flashes', 3]], ['warning', None]], 'warnings': ['Indirect modification of overloaded property Symfony\\Component\\HttpFoundation\\Session\\Flash\\FlashCliMagic::$flashes has no effect'], 'released': True},
        'auto-peek-all-magic': {'result': {'item': ['read-1']}, 'error': None, 'data': [], 'calls': [['read', ['flashes', 0]], ['read', ['flashes', 1]]], 'warnings': [], 'released': True},
        'auto-peek-all-null': {'result': None, 'error': ['TypeError', 'Symfony\\Component\\HttpFoundation\\Session\\Flash\\AutoExpireFlashBag::peekAll(): Return value must be of type array, null returned'], 'data': [], 'calls': [['read', ['flashes', 0]], ['read', ['flashes', 1]]], 'warnings': [], 'released': True},
        'auto-has-invalid': {'result': None, 'error': ['TypeError', 'array_key_exists(): Argument #2 ($array) must be of type array, false given'], 'data': {'new': [], 'display': False}, 'calls': [], 'warnings': [], 'released': True},
        'auto-all-missing': {'result': None, 'error': ['TypeError', 'Symfony\\Component\\HttpFoundation\\Session\\Flash\\AutoExpireFlashBag::all(): Return value must be of type array, null returned'], 'data': {'new': [], 'display': []}, 'calls': [['warning', None]], 'warnings': ['Undefined array key "display"'], 'released': True},
        'normal-keys-hook': {'result': ['namespace-hook'], 'error': None, 'data': {'item': ['message']}, 'calls': [['keys', ['item']]], 'warnings': [], 'released': True},
        'auto-keys-hook': {'result': ['namespace-hook'], 'error': None, 'data': {'new': [], 'display': {'item': ['message']}}, 'calls': [['keys', ['item']]], 'warnings': [], 'released': True},
    }
    for native in (False, True):
        for mode, state in cases.items():
            expected = dict(state, native=native, observed=native and mode not in ('auto-has-invalid', 'normal-keys-hook', 'auto-keys-hook'))
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            result = subprocess.run(command + [str(root / 'rust/integration/flash-bag-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(result.stdout)
            if actual != expected or result.stderr:
                raise RuntimeError(f'FlashBag CLI {mode}: {actual!r}, errors={result.stderr!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} flash bags: {len(cases)} cases; fresh property reads, typed errors, warning order, namespace hooks and exception cleanup passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    first = {'notice': ['first'], 'empty': []}
    second = {'empty': [], 'next': ['second']}
    third = dict(second, last=['third'])
    recovered = {'recovered': ['after-failure']}
    read = [['first'], ['first'], ['default'], False]
    cases = {
        'normal': {
            'seed': ([], first, first),
            'read': (first, read, second),
            'expire': (second, ['second'], third),
            'consume': (third, third, []),
            'failure': ([], recovered, recovered),
            'recovery': (recovered, [['after-failure'], []], []),
            'final': ([], [['missing'], []], []),
        },
        'auto': {
            'seed': ([], [], {'new': first, 'display': []}),
            'read': (first, read, {'new': {'next': ['second']}, 'display': {'empty': []}}),
            'expire': ({'next': ['second']}, ['second'], {'new': {'last': ['third']}, 'display': {'next': ['second']}}),
            'consume': ({'last': ['third']}, {'last': ['third']}, {'new': [], 'display': []}),
            'failure': ([], [], {'new': recovered, 'display': []}),
            'recovery': (recovered, [['after-failure'], []], {'new': [], 'display': []}),
            'final': ([], [['missing'], []], {'new': [], 'display': []}),
        },
    }
    for kind, phases in cases.items():
        storage = directory / ('flash-session-' + kind)
        storage.mkdir()
        identifier = None
        for mode, (initial, result, stored) in phases.items():
            status, actual, errors = send({
                'SCRIPT_FILENAME': root / 'rust/integration/flash-bag-fpm.php', 'SCRIPT_NAME': '/flash-bag-fpm.php',
                'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/flash-bag-fpm.php', 'QUERY_STRING': '',
                'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
                'HTTP_COOKIE': '' if identifier is None else 'FLASHID=' + identifier,
                'HTTP_X_CASE': mode, 'HTTP_X_BAG': kind, 'SYMFONY_FLASH_PATH': storage,
            }, b'')
            if identifier is None:
                identifier = actual.get('id')
                if not isinstance(identifier, str) or not identifier:
                    raise RuntimeError(f'FlashBag FPM {kind}/{mode} has no session identifier: {actual!r}')
            expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'id': identifier, 'initial': initial, 'result': result, 'stored': stored, 'error': 'Presence failed.' if mode == 'failure' else None, 'closed': True}
            if status != 200 or errors or actual != expected:
                raise RuntimeError(f'FlashBag FPM {kind}/{mode}: {status}, {errors!r}, {actual!r}; expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} flash bags: 14 requests; persisted messages, delayed display, expiration, consumption, virtual failure and recovery passed", flush=True)
