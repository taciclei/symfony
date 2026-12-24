import json
import subprocess


def cli(root, php, extension):
    cases = {'scalar': {'error': None,
                'escaped': '/kept',
                'events': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']],
                'after_exception': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']],
                'released': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']]},
     'replace': {'error': None,
                 'escaped': 'replacement',
                 'events': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']],
                 'after_exception': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']],
                 'released': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']]},
     'object': {'error': None,
                'escaped': 'StorageConfigReferenceValue',
                'events': [['write', 'session.name', 'StorageConfigReferenceValue']],
                'after_exception': [['write', 'session.name', 'StorageConfigReferenceValue']],
                'released': [['write', 'session.name', 'StorageConfigReferenceValue'], ['drop']]},
     'throw': {'error': ['RuntimeException', 'Reference callback failed.'],
               'escaped': 'StorageConfigReferenceValue',
               'events': [['write', 'session.name', 'StorageConfigReferenceValue']],
               'after_exception': [['write', 'session.name', 'StorageConfigReferenceValue']],
               'released': [['write', 'session.name', 'StorageConfigReferenceValue'], ['drop']]},
     'throw-args': {'error': ['RuntimeException', 'Reference callback failed.'],
                    'escaped': 'StorageConfigReferenceValue',
                    'events': [['write', 'session.name', 'StorageConfigReferenceValue']],
                    'after_exception': [['write', 'session.name', 'StorageConfigReferenceValue']],
                    'released': [['write', 'session.name', 'StorageConfigReferenceValue'], ['drop']]},
     'typed': {'error': None,
               'escaped': '/kept',
               'events': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']],
               'after_exception': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']],
               'released': [['write', 'session.name', 'SID'], ['write', 'session.cookie_path', '/kept']]}}
    for native in (False, True):
        for mode, state in cases.items():
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            result = subprocess.run(command + [str(root / 'rust/tests/Fixtures/StorageConfigReferenceProbe.php'), mode], capture_output=True, text=True, check=True)
            actual = json.loads(result.stdout)
            expected = dict(state, native=native, observed=native)
            if result.stderr or actual != expected:
                raise RuntimeError(f'Session configuration references {mode}: {result.stderr!r}, {actual!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} session configuration references: {len(cases)} cases passed", flush=True)
