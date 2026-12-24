import json
import subprocess


def cli(root, php, extension):
    normal = ['text/plain', 0.75, {'flag': '1', 'name': 'a b'}, 'text/plain;q=0.75; flag=1; name="a b"']
    cases = {
        'normal': (normal, None, ['shift']),
        'empty': (['', 1, [], ''], None, ['shift']),
        'shift-failure': (None, ['RuntimeException', 'Shift failed.'], ['shift']),
        'combine-failure': (None, ['TypeError', 'strtolower(): Argument #1 ($string) must be of type string, array given'], ['shift']),
        'create-failure': (None, ['TypeError', 'Symfony\\Component\\HttpFoundation\\AcceptHeaderItem::__construct(): Argument #1 ($value) must be of type string, array given'], ['shift']),
        'attribute-release': ({'x': 'new'}, None, ['release']),
        'attribute-failure': ({'x': 'new'}, ['RuntimeException', 'Attribute release failed.'], ['release']),
    }
    for native in (False, True):
        for mode, (result, error, calls) in cases.items():
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + [str(root / 'rust/integration/accept-item-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(process.stdout)
            expected = {'native': native, 'observed': native, 'result': result, 'error': error, 'calls': calls}
            if error and error[0] == 'TypeError':
                if actual['error'] and actual['error'][1].startswith(error[1]): actual['error'][1] = error[1]
            if actual != expected or process.stderr:
                raise RuntimeError(f'AcceptHeaderItem CLI {mode}: {actual!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} AcceptHeaderItem: {len(cases)} cases; factory sequence, empty input, conversion failures and attribute destruction passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    cases = {
        'normal': 'text/plain;q=0.5; name="a b"',
        'precision': 'text/plain;q=-IN; name="a b"',
        'nan': 'text/plain; name="a b"',
        'failure': 'new;q=0.25; name="a b"; first=yes',
        'sorted': 'application/json;q=0.9,text/plain;q=0.5; name="a b"',
        'recovery': 'text/plain;q=0.5; name="a b"',
    }
    for mode, expected_body in cases.items():
        file = directory / ('accept-item-' + mode + '.json')
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/accept-item-fpm.php', 'SCRIPT_NAME': '/accept-item-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/accept-item-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode, 'SYMFONY_ACCEPT_ITEM_FILE': file,
        }, b'')
        if not file.exists(): raise RuntimeError(f'AcceptHeaderItem FPM {mode} did not finish: {status}, {body!r}, {errors!r}')
        actual = json.loads(file.read_text())
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'error': 'TypeError' if mode == 'failure' else None}
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        expected_headers = ['Cache-Control: max-age=0, private', 'Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Content-Type: text/plain; charset=UTF-8']
        if mode == 'failure': expected_headers.append('X-Recovered: yes')
        if status != 200 or actual_headers != expected_headers or body != expected_body.encode() or errors or actual != expected:
            raise RuntimeError(f'AcceptHeaderItem FPM {mode}: {status}, {actual_headers!r}, {body!r}, {errors!r}, {actual!r}; expected={expected!r}, body={expected_body!r}')
    print(f"FPM {'rust' if native else 'php'} AcceptHeaderItem: {len(cases)} requests; quality precision, nonfinite values, sorting, partial failure and recovery passed", flush=True)
