import json
import subprocess


def cli(root, php, extension):
    cases = {'setter-id': {'result': None,
                   'error': None,
                   'arguments': None,
                   'escaped': '42',
                   'events': [['status', None], ['set', 'original'], ['drop', 'set-result']],
                   'released': [['status', None], ['set', 'original'], ['drop', 'set-result']]},
     'setter-name': {'result': None,
                     'error': None,
                     'arguments': None,
                     'escaped': '42',
                     'events': [['status', None], ['set', 'original'], ['drop', 'set-result']],
                     'released': [['status', None], ['set', 'original'], ['drop', 'set-result']]},
     'setter-throw': {'result': None,
                      'error': ['RuntimeException', 'Setter failed.'],
                      'arguments': None,
                      'escaped': '42',
                      'events': [['status', None], ['set', 'original']],
                      'released': [['status', None], ['set', 'original']]},
     'setter-throw-args': {'result': None,
                           'error': ['RuntimeException', 'Setter failed.'],
                           'arguments': ['42'],
                           'escaped': '42',
                           'events': [['status', None], ['set', 'original']],
                           'released': [['status', None], ['set', 'original']]},
     'setter-result-throw': {'result': None,
                             'error': ['RuntimeException', 'Release failed: set-result'],
                             'arguments': None,
                             'escaped': '42',
                             'events': [['status', None], ['set', 'original'], ['drop', 'set-result']],
                             'released': [['status', None], ['set', 'original'], ['drop', 'set-result']]},
     'status-result-throw': {'result': None,
                             'error': ['RuntimeException', 'Release failed: status'],
                             'arguments': None,
                             'escaped': 'before',
                             'events': [['status', None], ['drop', 'status']],
                             'released': [['status', None], ['drop', 'status']]},
     'generated-string': {'result': 'created-id',
                          'error': None,
                          'arguments': None,
                          'escaped': 'before',
                          'events': [['create', None], ['string', None], ['drop', 'id']],
                          'released': [['create', None], ['string', None], ['drop', 'id']]},
     'generated-string-throw': {'result': None,
                                'error': ['TypeError',
                                          'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Proxy\\SessionHandlerProxy::create_sid(): '
                                          'Return value must be of type string, StorageProxyCliString returned'],
                                'arguments': None,
                                'escaped': 'before',
                                'events': [['create', None], ['string', None], ['drop', 'id']],
                                'released': [['create', None], ['string', None], ['drop', 'id']]},
     'generated-empty': {'result': None,
                         'error': ['RuntimeException', 'Unable to create a session ID.'],
                         'arguments': None,
                         'escaped': 'before',
                         'events': [['create', None], ['drop', 'empty']],
                         'released': [['create', None], ['drop', 'empty']]},
     'generated-empty-throw': {'result': None,
                               'error': ['RuntimeException', 'Empty release failed.'],
                               'arguments': None,
                               'escaped': 'before',
                               'events': [['create', None], ['drop', 'empty']],
                               'released': [['create', None], ['drop', 'empty']]},
     'generated-object': {'result': None,
                          'error': ['TypeError',
                                    'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Proxy\\SessionHandlerProxy::create_sid(): '
                                    'Return value must be of type string, StorageProxyCliValue returned'],
                          'arguments': None,
                          'escaped': 'before',
                          'events': [['create', None], ['drop', 'id']],
                          'released': [['create', None], ['drop', 'id']]},
     'generated-error': {'result': None,
                         'error': ['RuntimeException', 'Generation failed.'],
                         'arguments': None,
                         'escaped': 'before',
                         'events': [['create', None]],
                         'released': [['create', None]]},
     'generated-error-args': {'result': None,
                              'error': ['RuntimeException', 'Generation failed.'],
                              'arguments': None,
                              'escaped': 'before',
                              'events': [['create', None]],
                              'released': [['create', None]]},
     'validation-result': {'result': True,
                           'error': None,
                           'arguments': None,
                           'escaped': 'before',
                           'events': [['handler', 1],
                                      ['handler', 2],
                                      ['validate', 'private-id'],
                                      ['drop', 'validation'],
                                      ['proxy-drop', None]],
                           'released': [['handler', 1],
                                        ['handler', 2],
                                        ['validate', 'private-id'],
                                        ['drop', 'validation'],
                                        ['proxy-drop', None]]},
     'validation-result-throw': {'result': None,
                                 'error': ['RuntimeException', 'Release failed: validation'],
                                 'arguments': None,
                                 'escaped': 'before',
                                 'events': [['handler', 1],
                                            ['handler', 2],
                                            ['validate', 'private-id'],
                                            ['drop', 'validation'],
                                            ['proxy-drop', None]],
                                 'released': [['handler', 1],
                                              ['handler', 2],
                                              ['validate', 'private-id'],
                                              ['drop', 'validation'],
                                              ['proxy-drop', None]]},
     'validation-result-throw-args': {'result': None,
                                      'error': ['RuntimeException', 'Release failed: validation'],
                                      'arguments': None,
                                      'escaped': 'before',
                                      'events': [['handler', 1],
                                                 ['handler', 2],
                                                 ['validate', 'private-id'],
                                                 ['drop', 'validation'],
                                                 ['proxy-drop', None]],
                                      'released': [['handler', 1],
                                                   ['handler', 2],
                                                   ['validate', 'private-id'],
                                                   ['drop', 'validation'],
                                                   ['proxy-drop', None]]},
     'update-error': {'result': None,
                      'error': ['TypeError',
                                'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Proxy\\SessionHandlerProxy::updateTimestamp(): '
                                'Return value must be of type bool, StorageProxyCliValue returned'],
                      'arguments': None,
                      'escaped': 'before',
                      'events': [['handler', 1],
                                 ['handler', 2],
                                 ['update', ['private-id', 'data']],
                                 ['drop', 'timestamp'],
                                 ['proxy-drop', None]],
                      'released': [['handler', 1],
                                   ['handler', 2],
                                   ['update', ['private-id', 'data']],
                                   ['drop', 'timestamp'],
                                   ['proxy-drop', None]]},
     'update-error-args': {'result': None,
                           'error': ['TypeError',
                                     'Symfony\\Component\\HttpFoundation\\Session\\Storage\\Proxy\\SessionHandlerProxy::updateTimestamp(): '
                                     'Return value must be of type bool, StorageProxyCliValue returned'],
                           'arguments': None,
                           'escaped': 'before',
                           'events': [['handler', 1],
                                      ['handler', 2],
                                      ['update', ['private-id', 'data']],
                                      ['drop', 'timestamp'],
                                      ['proxy-drop', None]],
                           'released': [['handler', 1],
                                        ['handler', 2],
                                        ['update', ['private-id', 'data']],
                                        ['drop', 'timestamp'],
                                        ['proxy-drop', None]]}}
    for native in (False, True):
        for mode, state in cases.items():
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            result = subprocess.run(command + [str(root / 'rust/integration/storage-proxy-cli.php'), mode], capture_output=True, text=True, check=True)
            actual = json.loads(result.stdout)
            expected = dict(state, native=native, observed=native, sensitive=native)
            if result.stderr or actual != expected:
                raise RuntimeError(f'Session handler proxy CLI {mode}: {result.stderr!r}, {actual!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} session handler proxies: {len(cases)} cases passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    storage = directory / 'storage-proxy'
    storage.mkdir(exist_ok=True)
    identifier = None
    cases = ['seed', 'unchanged', 'fallback', 'regenerate', 'failure', 'recovery']
    events = {
        'seed': ['status', 'open', 'create', 'read', 'status', 'status', 'virtual-write', 'write', 'close'],
        'unchanged': ['status', 'status', 'open', 'validate', 'read', 'status', 'status', 'update', 'close'],
        'fallback': ['status', 'status', 'open', 'read', 'status', 'status', 'virtual-write', 'write', 'close'],
        'regenerate': ['status', 'status', 'open', 'validate', 'read', 'status', 'status', 'destroy', 'close', 'open', 'create', 'validate', 'read', 'virtual-write', 'write', 'close'],
        'failure': ['status', 'status', 'open', 'validate', 'read', 'status', 'status', 'update', 'close'],
        'recovery': ['status', 'status', 'open', 'validate', 'read', 'status', 'status', 'virtual-write', 'write', 'close'],
    }
    counts = {'seed': (0, 1), 'unchanged': (1, 1), 'fallback': (1, 1), 'regenerate': (1, 2), 'failure': (2, 2), 'recovery': (2, 3)}
    for mode in cases:
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/storage-proxy-fpm.php', 'SCRIPT_NAME': '/storage-proxy-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/storage-proxy-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_COOKIE': '' if identifier is None else 'PROXYID=' + identifier,
            'HTTP_X_CASE': mode, 'SYMFONY_STORAGE_PROXY_PATH': storage,
        }, b'')
        actual = json.loads(body)
        current = actual.get('id')
        if not isinstance(current, str) or not current or (identifier is not None and (current != identifier) != (mode == 'regenerate')):
            raise RuntimeError(f'Session handler proxy FPM {mode}: unexpected identifier: {actual!r}')
        if mode == 'regenerate' and (storage / ('sess_' + identifier)).exists():
            raise RuntimeError('Session regeneration kept the old file.')
        identifier = current
        initial, count = counts[mode]
        expected = dict(pid=worker, native=native, observed=native, authoritative=authoritative, id=identifier,
                        initial=initial, count=count, events=events[mode], closed=True,
                        guards=['Cannot change the ID of an active session.', 'Cannot change the name of an active session.'],
                        error='Timestamp refused.' if mode == 'failure' else None)
        cookies = [value.decode() for value in headers if value.lower().startswith(b'set-cookie: proxyid=')]
        if cookies != ['Set-Cookie: PROXYID=' + identifier + '; path=/proxy']:
            raise RuntimeError(f'Session handler proxy FPM {mode}: unexpected cookies: {headers!r}')
        if (storage / ('sess_' + identifier)).read_bytes() != f'count|i:{count};'.encode():
            raise RuntimeError(f'Session handler proxy FPM {mode}: incorrect persisted counter.')
        if status != 200 or errors or actual != expected:
            raise RuntimeError(f'Session handler proxy FPM {mode}: {status}, {errors!r}, {actual!r}; expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} session handler proxies: {len(cases)} requests; lazy writes, fallback, regeneration, active guards, failed timestamps and recovery passed", flush=True)
