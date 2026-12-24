import json
import subprocess


def cli(root, php, extension):
    cases = {
        'split': ([[['da']], [['en'], ['q', '0.8']]], [['scan', 'da, en;q="0.8"'], ['unquote', 'da'], ['unquote', 'en'], ['unquote', 'q'], ['unquote', '"0.8"']], [], None),
        'split-empty': ([['']], [['scan', '""'], ['unquote', '""'], ['unquote', '""']], [[2, 'Uninitialized string offset 0', True]], None),
        'quote-token': ('token', [['match', 'token']], [], None),
        'quote-limit': ('"token"', [['match', 'token'], ['escape', 'token']], [], None),
        'quote-escaped': ('"a\\"b"', [['match', 'a"b'], ['escape', 'a"b']], [], None),
        'disposition': ("attachment; filename=foo.pdf; filename*=utf-8''f%C3%B6%C3%B6.pdf", [['match', 'foo.pdf'], ['encode', 'föö.pdf'], ['match', 'foo.pdf'], ['match', "utf-8''f%C3%B6%C3%B6.pdf"]], [], None),
        'query-custom': ({'a.b': 'one&two', 'b': {'x': 'v'}}, [['decode', 'a.b'], ['decode', 'b[x]'], ['encode', '[x]'], ['parse', '612e62=one%26two&62%5Bx%5D=v']], [], None),
        'query-ignore': ({'a.b': ['one&two'], 'b[x]': ['v', 'last']}, [['decode', 'a.b'], ['decode', 'one&two'], ['decode', 'b[x]'], ['decode', 'v'], ['decode', 'b[x]'], ['decode', 'last']], [], None),
        'query-limit': ({'a': '1', 'b': '2'}, [['decode', 'a'], ['decode', 'b'], ['decode', 'c'], ['parse', '61=1&62=2&63=3']], [[2, 'variables', False]], None),
        'query-depth': ({'ok': 'y'}, [['decode', 'a[b][c][d]'], ['encode', '[b][c][d]'], ['decode', 'ok'], ['parse', '61%5Bb%5D%5Bc%5D%5Bd%5D=x&6f6b=y']], [[2, 'nesting', False]], None),
        'query-separators': ({'a': 'x', '0': ''}, [['decode', 'a'], ['decode', 'b'], ['parse', '61=x;y&62=z']], [[2, 'variables', False], [2, 'hex', True]], None),
        'query-empty': (None, [], [], ['ValueError', 'explode(): Argument #1 ($separator) must not be empty']),
        'decode-failure': (None, [['decode', 'a'], ['decode', 'fail']], [], ['RuntimeException', 'Decode failed.']),
    }
    for native in (False, True):
        for mode, (result, calls, warnings, error) in cases.items():
            expected = {'native': native, 'observed': native, 'result': result, 'error': error, 'calls': calls, 'warnings': warnings}
            command = [php, '-d', 'max_input_vars=2', '-d', 'max_input_nesting_level=2', '-d', 'arg_separator.input=&;', '-d', 'display_errors=0'] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + [str(root / 'rust/integration/header-utils-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            if process.stderr or json.dumps(json.loads(process.stdout), sort_keys=True) != json.dumps(expected, sort_keys=True):
                raise RuntimeError(f'HeaderUtils CLI {mode}: output={process.stdout!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} HeaderUtils: {len(cases)} cases; codec order, PCRE/input limits, suppressed warnings, custom separators and failures passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    disposition = "attachment; filename=foo.txt; filename*=utf-8''f%C3%B6%C3%B6%20%25%25.txt"
    invalid = 'The filename fallback must only contain ASCII characters.'
    cases = {
        'forwarded': ['192.0.2.10', 'https://client.test:8443', 'a.b=one%20two&b=2'],
        'accept': 'text/html;q=0.8; level="a b",application/json;q=0.9',
        'cache': 'a,b "c"',
        'disposition': disposition,
        'query': [{'a_b': '2', 'x': {'y': 'v'}}, 'a.b=2&x%5By%5D=v'],
        'invalid': invalid,
        'recovery': {'a': '1', 'flag': True},
    }
    for mode, result in cases.items():
        file = directory / ('header-utils-' + mode + '.json')
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/header-utils-fpm.php', 'SCRIPT_NAME': '/header-utils-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/header-utils-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80', 'HTTP_HOST': 'origin.test',
            'HTTP_X_CASE': mode, 'SYMFONY_HEADER_UTILS_FILE': file,
        }, b'')
        if not file.exists(): raise RuntimeError(f'HeaderUtils FPM {mode} did not finish: status={status}, errors={errors!r}, body={body!r}')
        actual = json.loads(file.read_text())
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'error': invalid if mode == 'invalid' else None}
        cache = 'custom="a,b \\"c\\"", max-age=10, private' if mode == 'cache' else 'max-age=0, private'
        expected_headers = ['Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control: ' + cache, 'Content-Type: application/json']
        if mode == 'disposition': expected_headers.append('Content-Disposition: ' + disposition)
        if mode == 'invalid': expected_headers.append('X-Recovered: yes')
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        expected_body = json.dumps(result, separators=(',', ':')).encode()
        if status != 200 or actual_headers != expected_headers or body != expected_body or errors or actual != expected:
            raise RuntimeError(f'HeaderUtils FPM {mode}: status={status}, headers={actual_headers!r}, body={body!r}, errors={errors!r}, state={actual!r}, expected_headers={expected_headers!r}, expected_body={expected_body!r}, expected_state={expected!r}')
    print(f"FPM {'rust' if native else 'php'} HeaderUtils: {len(cases)} requests; Forwarded, Accept, quoted cache directives, downloads, query names, failure and recovery passed", flush=True)
