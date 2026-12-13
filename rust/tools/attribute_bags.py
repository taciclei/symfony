import json
import subprocess


def cli(root, php, extension):
    cases = {
        'clone-inline': {'result': {'x': 1}, 'error': None, 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', {'x': 1}]]},
        'clone-graph': {'result': {'number': 2}, 'error': None, 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', 2], ['decode', {'graph': 2}]]},
        'clone-null-value': {'result': None, 'error': ['TypeError', 'Symfony\\Component\\HttpFoundation\\Session\\Attribute\\AttributeBag::deepClone(): Return value must be of type object|array, null returned'], 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', 2]]},
        'clone-invalid-payload': {'result': None, 'error': ['TypeError', 'array_key_exists(): Argument #2 ($array) must be of type array, false given'], 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', 2]]},
        'payload-scalar': {'result': None, 'error': None, 'data': [], 'isolated': [], 'payloads': [], 'calls': []},
        'payload-static-array': {'result': None, 'error': None, 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', {'x': 1}]]},
        'payload-graph': {'result': {'graph': 2}, 'error': None, 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', 2]]},
        'payload-refusal': {'result': None, 'error': None, 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', 2]]},
        'payload-throw': {'result': None, 'error': ['LogicException', 'Encoding failed.'], 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', 2]]},
        'payload-invalid': {'result': None, 'error': ['TypeError', 'array_key_exists(): Argument #2 ($array) must be of type array, false given'], 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', 2]]},
        'debug-get-cached-null': {'result': [{'number': 1}, {'number': 1}], 'error': None, 'data': {'item': {'number': 1}}, 'isolated': [], 'payloads': {'item': None}, 'calls': [['encode', 1]]},
        'debug-all-snapshot': {'result': {'first': {'number': 1}, 'second': {'number': 3}, 'added': 4}, 'error': None, 'data': {'first': {'number': 1}, 'second': {'number': 3}, 'added': 4}, 'isolated': [], 'payloads': {'first': {'graph': 1}, 'second': {'graph': 2}}, 'calls': [['encode', 1], ['encode', 2]]},
        'isolated-all-live': {'result': {'first': {'number': 1}, 'second': {'number': 3}}, 'error': None, 'data': {'first': {'number': 1}, 'second': {'number': 3}, 'added': 4}, 'isolated': {'first': {'number': 1}, 'second': {'number': 3}}, 'payloads': [], 'calls': [['encode', 1], ['decode', {'graph': 1}], ['encode', 3], ['decode', {'graph': 3}]]},
        'replace-serialize-failure': {'result': None, 'error': ['LogicException', 'Encoding failed.'], 'data': {'first': {'number': 1}}, 'isolated': {'first': {'number': 1}}, 'payloads': [], 'calls': [['encode', 1], ['decode', {'graph': 1}], ['encode', 2]]},
        'clear-merge-hook': {'result': 'from-hook', 'error': None, 'data': [], 'isolated': [], 'payloads': [], 'calls': [['merge', [['item'], ['item']]]]},
        'report-equal': {'result': None, 'error': None, 'data': {'item': {'number': 2}, 'null': {'number': 3}}, 'isolated': [], 'payloads': {'item': {'graph': {'number': 1}}}, 'calls': [['encode', 2], ['serialize', {'number': 1}], ['serialize', {'number': 1}]]},
        'report-change': {'result': None, 'error': None, 'data': {'item': {'number': 2}, 'null': {'number': 3}}, 'isolated': [], 'payloads': {'item': {'graph': 2}}, 'calls': [['encode', 2], ['serialize', 2], ['serialize', 1], ['deprecate', ['symfony/http-foundation', '8.2', 'Saving changes made to the value of session attribute "%s" without calling "set()" afterwards is deprecated; call "set()" with the changed value instead.', ['item']]], ['encode', 2]]},
        'report-null-missing': {'result': None, 'error': None, 'data': {'item': {'number': 2}, 'null': {'number': 3}}, 'isolated': [], 'payloads': {'null': None, 'missing': {'graph': 1}}, 'calls': []},
        'report-throw': {'result': None, 'error': ['RuntimeException', 'Report failed.'], 'data': {'item': {'number': 2}, 'null': {'number': 3}}, 'isolated': [], 'payloads': {'item': {'graph': 2}}, 'calls': [['encode', 2], ['serialize', 2], ['serialize', 1], ['deprecate', ['symfony/http-foundation', '8.2', 'Saving changes made to the value of session attribute "%s" without calling "set()" afterwards is deprecated; call "set()" with the changed value instead.', ['item']]], ['encode', 2]]},
        'report-lifetime': {'result': None, 'error': ['RuntimeException', 'Report failed.'], 'data': [], 'isolated': [], 'payloads': [], 'calls': [['encode', 2], ['serialize', 'fresh'], ['serialize', 'old'], ['deprecate', ['symfony/http-foundation', '8.2', 'Saving changes made to the value of session attribute "%s" without calling "set()" afterwards is deprecated; call "set()" with the changed value instead.', ['item']]], ['drop', 'old'], ['drop', 'fresh']]},
        'report-serialize-throw': {'result': None, 'error': ['LogicException', 'Serialization failed.'], 'data': {'item': {'number': 2}, 'null': {'number': 3}}, 'isolated': [], 'payloads': {'item': {'graph': 1}}, 'calls': [['encode', 2], ['serialize', 2], ['serialize', 1]]},
    }
    for native in (False, True):
        for mode, state in cases.items():
            expected = dict(state, native=native, observed=native and mode not in ('payload-scalar', 'report-null-missing'))
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            result = subprocess.run(command + [str(root / 'rust/integration/attribute-bag-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(result.stdout)
            if actual != expected or result.stderr:
                raise RuntimeError(f'AttributeBag CLI {mode}: {actual!r}, errors={result.stderr!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} AttributeBag: {len(cases)} cases; clone codecs, null cache hits, live/snapshot values, partial writes, report comparisons and destruction order passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    storage = directory / 'attribute-session'
    storage.mkdir()
    identifier = None
    cases = {
        'seed': ([], [2, 1, True], {'item': 1}),
        'read': (['item'], [1, 3, 1, True], {'item': 1}),
        'write': (['item'], [5, 4], {'item': 4}),
        'debug': (['item'], [4, 6], {'item': 6}),
        'failure': (['item'], [['first'], 7], {'first': 7}),
        'remove': (['first'], [9, [], False], []),
        'clear': ([], [[0, 'keep'], 12, 11, []], []),
        'recovery': ([], [True, 13, 13], {'item': 13}),
    }
    notice = 'Since symfony/http-foundation 8.2: Saving changes made to the value of session attribute "item" without calling "set()" afterwards is deprecated; call "set()" with the changed value instead.'
    for mode, (initial, result, stored) in cases.items():
        status, actual, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/attribute-bag-fpm.php', 'SCRIPT_NAME': '/attribute-bag-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/attribute-bag-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_COOKIE': '' if identifier is None else 'ATTRSID=' + identifier,
            'HTTP_X_CASE': mode, 'SYMFONY_ATTRIBUTE_PATH': storage,
        }, b'')
        current = actual.get('id')
        if not isinstance(current, str) or not current:
            raise RuntimeError(f'AttributeBag FPM {mode} has no session identifier: {actual!r}')
        if identifier is not None and (identifier != current) != (mode in ('clear', 'recovery')):
            raise RuntimeError(f'AttributeBag FPM {mode} changed session identifier rotation: {actual!r}')
        identifier = current
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'id': identifier, 'initial': initial, 'result': result, 'stored': stored, 'notices': [notice] if mode == 'debug' else [], 'error': 'Encode failed.' if mode == 'failure' else None, 'closed': True}
        if status != 200 or errors or actual != expected:
            raise RuntimeError(f'AttributeBag FPM {mode}: {status}, {errors!r}, {actual!r}; expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} AttributeBag: {len(cases)} requests; real session persistence, isolated/shared values, implicit-change reports, partial replacement, remove/clear and recovery passed", flush=True)
