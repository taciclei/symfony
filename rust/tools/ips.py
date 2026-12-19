import json
import subprocess


def cli(root, php, extension):
    cases = {
        'v4-zero': {'result': True, 'error': None, 'calls': [['filter', ['1.2.3.4', 1048576]], ['filter', ['2.3.4.5', 1048576]]], 'warnings': []},
        'v4-double-zero': {'result': True, 'error': None, 'calls': [['filter', ['1.2.3.4', 1048576]], ['number', '2.3.4.5'], ['number', '1.2.3.4'], ['number', '2.3.4.5']], 'warnings': []},
        'v4-invalid-mask': {'result': False, 'error': None, 'calls': [['filter', ['1.2.3.4', 1048576]]], 'warnings': []},
        'v4-changing': {'result': True, 'error': None, 'calls': [['filter', ['1.2.3.4', 1048576]], ['number', '2.3.4.5'], ['number', '1.2.3.4'], ['number', '2.3.4.5']], 'warnings': []},
        'v4-second-false': {'result': True, 'error': None, 'calls': [['filter', ['0.0.0.0', 1048576]], ['number', '2.3.4.5'], ['number', '0.0.0.0'], ['number', '2.3.4.5']], 'warnings': []},
        'v4-signed': {'result': True, 'error': None, 'calls': [['filter', ['1.2.3.4', 1048576]], ['number', '2.3.4.5'], ['number', '1.2.3.4'], ['number', '2.3.4.5']], 'warnings': []},
        'v4-warm': {'result': [False, False], 'error': None, 'calls': [['filter', ['1.2.3.4', 1048576]], ['number', '2.3.4.5'], ['number', '1.2.3.4'], ['number', '2.3.4.5']], 'warnings': []},
        'v6-zero': {'result': True, 'error': None, 'calls': [['filter', ['::1', 2097152]], ['filter', ['::2', 2097152]], ['pack', ['::2', False]], ['words', ['n*', '00000000000000000000000000000002']]], 'warnings': []},
        'v6-double-zero': {'result': False, 'error': None, 'calls': [['filter', ['::1', 2097152]], ['filter', ['::2', 2097152]]], 'warnings': []},
        'v6-zero-lifetime': {'result': True, 'error': None, 'calls': [['filter', ['::1', 2097152]], ['filter', ['::2', 2097152]], ['pack', ['::2', False]], ['words', ['n*', '00000000000000000000000000000002']], ['drop', []]], 'warnings': []},
        'v6-invalid-mask': {'result': False, 'error': None, 'calls': [['filter', ['::1', 2097152]], ['filter', ['::2', 2097152]]], 'warnings': []},
        'v6-pack-false': {'result': False, 'error': None, 'calls': [['filter', ['::1', 2097152]], ['filter', ['::2', 2097152]], ['pack', ['::2', False]], ['words', ['n*', '']], ['pack', ['::1', False]], ['words', ['n*', '00000000000000000000000000000001']]], 'warnings': [['pack failed', False]]},
        'v6-short': {'result': True, 'error': None, 'calls': [['filter', ['::1', 2097152]], ['filter', ['::2', 2097152]], ['pack', ['::2', False]], ['words', ['n*', '00000000']], ['pack', ['::1', False]], ['words', ['n*', '00000000']]], 'warnings': [['Undefined array key 3', True], ['Undefined array key 3', True], ['Undefined array key 4', True], ['Undefined array key 4', True], ['Undefined array key 5', True], ['Undefined array key 5', True], ['Undefined array key 6', True], ['Undefined array key 6', True], ['Undefined array key 7', True], ['Undefined array key 7', True], ['Undefined array key 8', True], ['Undefined array key 8', True]]},
        'embedded-teredo': {'result': '8.8.8.8', 'error': None, 'calls': [['pack', ['2001:0:4136:e378:8000:63bf:f7f7:f7f7', False]], ['render', '08080808']], 'warnings': []},
        'embedded-6to4': {'result': '8.8.8.8', 'error': None, 'calls': [['pack', ['2002:808:808::1', False]], ['render', '08080808']], 'warnings': []},
        'embedded-nat64': {'result': '8.8.8.8', 'error': None, 'calls': [['pack', ['64:ff9b::808:808', False]], ['render', '08080808']], 'warnings': []},
        'embedded-compatible': {'result': None, 'error': None, 'calls': [['pack', ['::8.8.8.8', False]]], 'warnings': []},
        'embedded-zero': {'result': None, 'error': None, 'calls': [['pack', ['::ffff:8.8.8.8', False]], ['render', '08080808']], 'warnings': []},
        'anonymize-invalid': {'result': None, 'error': ['TypeError', 'Unsupported operand types: bool & string'], 'calls': [['pack', ['bad', True]], ['pack', ['ffff:ffff:ffff:ffff:0000:0000:0000:0000', True]]], 'warnings': []},
        'anonymize-mask-false': {'result': None, 'error': ['TypeError', 'Unsupported operand types: string & bool'], 'calls': [['pack', ['1.2.3.4', True]], ['pack', ['255.255.255.0', True]]], 'warnings': []},
        'anonymize-mapped': {'result': '[::ffff:1.2.3.0]', 'error': None, 'calls': [['pack', ['::ffff:1.2.3.4', True]], ['pack', ['::ffff:ffff:ff00', True]], ['render', '00000000000000000000ffff01020300']], 'warnings': []},
        'anonymize-wrapped': {'result': '[1.2.3.0]', 'error': None, 'calls': [['pack', ['1.2.3.4', True]], ['pack', ['255.255.255.0', True]], ['render', '01020300']], 'warnings': []},
        'anonymize-render-false': {'result': '[]', 'error': None, 'calls': [['pack', ['1.2.3.4', True]], ['pack', ['255.255.255.0', True]], ['render', '01020300']], 'warnings': []},
        'private': {'result': False, 'error': None, 'calls': [['filter', ['64:ff9b::808:808', 0]], ['pack', ['64:ff9b::808:808', False]], ['render', '08080808'], ['filter', ['8.8.8.8', 1048576]], ['number', '127.0.0.0'], ['number', '8.8.8.8'], ['number', '127.0.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '10.0.0.0'], ['number', '8.8.8.8'], ['number', '10.0.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '192.168.0.0'], ['number', '8.8.8.8'], ['number', '192.168.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '192.0.0.0'], ['number', '8.8.8.8'], ['number', '192.0.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '192.0.2.0'], ['number', '8.8.8.8'], ['number', '192.0.2.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '198.51.100.0'], ['number', '8.8.8.8'], ['number', '198.51.100.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '203.0.113.0'], ['number', '8.8.8.8'], ['number', '203.0.113.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '172.16.0.0'], ['number', '8.8.8.8'], ['number', '172.16.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '169.254.0.0'], ['number', '8.8.8.8'], ['number', '169.254.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '192.88.99.0'], ['number', '8.8.8.8'], ['number', '192.88.99.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '198.18.0.0'], ['number', '8.8.8.8'], ['number', '198.18.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '0.0.0.0'], ['number', '8.8.8.8'], ['number', '0.0.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '240.0.0.0'], ['number', '8.8.8.8'], ['number', '240.0.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '100.64.0.0'], ['number', '8.8.8.8'], ['number', '100.64.0.0'], ['filter', ['8.8.8.8', 1048576]], ['number', '224.0.0.0'], ['number', '8.8.8.8'], ['number', '224.0.0.0'], ['filter', ['8.8.8.8', 1048576]], ['filter', ['8.8.8.8', 1048576]], ['number', 'fc00::'], ['filter', ['8.8.8.8', 1048576]], ['number', 'fe80::'], ['filter', ['8.8.8.8', 1048576]], ['number', 'fec0::'], ['filter', ['8.8.8.8', 1048576]], ['filter', ['8.8.8.8', 1048576]], ['filter', ['8.8.8.8', 1048576]], ['filter', ['8.8.8.8', 1048576]], ['filter', ['8.8.8.8', 1048576]], ['number', '2002::'], ['filter', ['8.8.8.8', 1048576]], ['number', '2001::'], ['filter', ['8.8.8.8', 1048576]], ['number', '2001:db8::'], ['filter', ['8.8.8.8', 1048576]], ['filter', ['8.8.8.8', 1048576]], ['filter', ['8.8.8.8', 1048576]], ['filter', ['8.8.8.8', 1048576]], ['number', 'ff00::']], 'warnings': []},
        'mapped': {'result': True, 'error': None, 'calls': [['filter', ['::ffff:10.2.3.4', 2097152]], ['pack', ['::ffff:10.2.3.4', False]], ['render', '0a020304'], ['filter', ['::ffff:10.2.3.4', 2097152]], ['filter', ['10.0.0.0', 2097152]], ['filter', ['10.2.3.4', 1048576]], ['number', '10.0.0.0'], ['number', '10.2.3.4'], ['number', '10.0.0.0']], 'warnings': []},
        'mapped-render-false': {'result': False, 'error': None, 'calls': [['filter', ['::ffff:10.2.3.4', 2097152]], ['pack', ['::ffff:10.2.3.4', False]], ['render', '0a020304'], ['filter', ['::ffff:10.2.3.4', 2097152]], ['filter', ['10.0.0.0', 2097152]], ['filter', ['', 1048576]]], 'warnings': []},
    }
    for native in (False, True):
        for mode, state in cases.items():
            expected = dict(state, native=native, observed=native)
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + [str(root / 'rust/integration/ip-utils-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(process.stdout)
            if actual != expected or process.stderr:
                raise RuntimeError(f'IpUtils CLI {mode}: {actual!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} IpUtils: {len(cases)} cases; codec order, CIDR spelling, cache hits, missing words, temporary lifetime, embedded hosts and binary masks passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    cases = {
        'trusted-mapped': ['8.8.8.8', True, True, True],
        'untrusted-mapped': ['::ffff:8.8.8.8', False, True, False],
        'embedded': [False, False, False, True, True, True],
        'anonymize': ['[::ffff:1.2.3.0]', '::1', '255.0.0.0'],
        'failure': ['ValueError', True],
        'cache': [502, 'entry501', 'entry500', False, False],
        'zero-masks': [True, True, True, False],
        'recovery': [False, True, False],
    }
    for mode, result in cases.items():
        output = directory / ('ip-' + mode + '.json')
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/ip-utils-fpm.php', 'SCRIPT_NAME': '/ip-utils-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/ip-utils-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode, 'SYMFONY_IP_RESULT': output,
        }, b'')
        if not output.exists(): raise RuntimeError(f'IpUtils FPM {mode} did not finish: {status}, {body!r}, {errors!r}')
        actual = json.loads(output.read_text())
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'initial': 0, 'error': 'ValueError' if mode == 'failure' else None}
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        expected_headers = ['Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control: max-age=0, private', 'Content-Type: application/json']
        expected_body = json.dumps(result, separators=(',', ':')).encode()
        if status != 200 or actual_headers != expected_headers or body != expected_body or errors or actual != expected:
            raise RuntimeError(f'IpUtils FPM {mode}: {status}, {actual_headers!r}, {body!r}, {errors!r}, {actual!r}; expected={expected!r}, body={expected_body!r}')
    print(f"FPM {'rust' if native else 'php'} IpUtils: {len(cases)} requests; trusted proxy separation, embedded hosts, anonymization, cache eviction, zero masks and request isolation passed", flush=True)
