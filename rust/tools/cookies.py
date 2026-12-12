import datetime
import json
import subprocess


def cli(root, php, extension):
    modes = ('parse-positive', 'parse-saturated', 'parse-future', 'parse-past', 'parse-zero', 'relative-dst', 'age-capture', 'age-underflow', 'age-overflow', 'cleared-zero', 'cleared-reread', 'render-delete', 'render-zero')
    maximum = 9223372036854775807
    for native in (False, True):
        for mode in modes:
            now, result, error, expire, calls, operation = 1000, None, None, 0, [], 'parse'
            if mode.startswith('parse-'):
                if mode == 'parse-saturated': now = maximum - 5
                expire = {'parse-positive': 1060, 'parse-saturated': maximum, 'parse-future': 1000, 'parse-past': 12, 'parse-zero': 1}[mode]
                calls = [['time', now]]
            elif mode == 'relative-dst':
                now = int(datetime.datetime(2026, 10, 25, 0, 30, tzinfo=datetime.timezone.utc).timestamp())
                operation, expire, calls = 'expires', now + 30, [['time', now]]
            elif mode.startswith('age-'):
                operation = 'age'
                initial = {'age-capture': 1010, 'age-underflow': -maximum - 1, 'age-overflow': maximum}[mode]
                expire, result = (888, 10) if mode == 'age-capture' else (initial, 0)
                if mode == 'age-overflow':
                    now, result, error = -1, None, ['TypeError', 'Symfony\\Component\\HttpFoundation\\Cookie::getMaxAge(): Return value must be of type int, float returned']
                calls = [['expire', initial], ['time', now]]
            elif mode.startswith('cleared-'):
                operation, result = 'cleared', mode == 'cleared-reread'
                expire, calls = (1, [['expire', 1], ['expire', 0], ['time', now]]) if result else (0, [['expire', 0]])
            else:
                operation = 'render'
                if mode == 'render-delete':
                    date = datetime.datetime.fromtimestamp(now - 31536001, datetime.timezone.utc).strftime('%a, %d %b %Y %H:%M:%S GMT')
                    result, calls = 'x=deleted; expires=' + date + '; Max-Age=0; path=/; httponly; samesite=lax', [['time', now]]
                else: result, calls = 'x=0; path=/; httponly; samesite=lax', [['expire', 0]]
            expected = {'native': native, 'paths': {name: native and name == operation for name in ('parse', 'expires', 'age', 'cleared', 'render')}, 'result': result, 'error': error, 'expire': expire, 'calls': calls}
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + [str(root / 'rust/integration/cookie-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            if process.stderr or json.dumps(json.loads(process.stdout), sort_keys=True) != json.dumps(expected, sort_keys=True):
                raise RuntimeError(f'Cookie CLI {mode}: output={process.stdout!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} cookies: {len(modes)} cases; clock capture, overflow, DST, deletion, zero values and repeated property reads passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    deleted = datetime.datetime.fromtimestamp(946684800 - 31536001, datetime.timezone.utc).strftime('%a, %d %b %Y %H:%M:%S GMT')
    cookie_headers = {
        'plain': ['a%20b=space%20%FF; path=/; samesite=none; partitioned'],
        'secure': ['__Host-Http-id=0; path=/; secure; httponly; samesite=lax'],
        'replace': ['x=two; path=/; samesite=lax', 'x=other; path=/other; samesite=none'],
        'clear': ['gone=deleted; expires=' + deleted + '; Max-Age=0; path=/; secure; httponly; samesite=none; partitioned'],
        'expired': ['x=v; expires=Sat, 01 Jan 2000 00:00:00 GMT; Max-Age=0; path=/; httponly'],
        'invalid': ['kept=v; path=/'],
        'head': ['x=one; path=/; samesite=lax'],
        'recovery': ['x=one; path=/; samesite=lax'],
    }
    for mode, cookies in cookie_headers.items():
        file = directory / ('cookie-' + mode + '.json')
        status, headers, body, errors = send({
            'SCRIPT_FILENAME': root / 'rust/integration/cookie-fpm.php', 'SCRIPT_NAME': '/cookie-fpm.php',
            'REQUEST_METHOD': 'HEAD' if mode == 'head' else 'GET', 'REQUEST_URI': '/cookie-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80', 'HTTP_HOST': 'origin.test',
            'HTTP_X_CASE': mode, 'SYMFONY_COOKIE_FILE': file,
        }, b'')
        if not file.exists(): raise RuntimeError(f'Cookie FPM {mode} did not finish: status={status}, errors={errors!r}, body={body!r}')
        actual = json.loads(file.read_text())
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'error': 'The cookie name "__Host-x" uses the "__Host-" prefix, which requires the cookie path to be "/".' if mode == 'invalid' else None}
        expected_headers = ['Date: Sat, 01 Jan 2000 00:00:00 GMT', 'Cache-Control: max-age=0, private', 'Content-Type: text/plain; charset=utf-8'] + ['Set-Cookie: ' + value for value in cookies]
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        expected_body = b'' if mode == 'head' else b'cookies'
        if status != 200 or actual_headers != expected_headers or body != expected_body or errors or actual != expected:
            raise RuntimeError(f'Cookie FPM {mode}: status={status}, headers={actual_headers!r}, body={body!r}, errors={errors!r}, state={actual!r}, expected_headers={expected_headers!r}, expected_body={expected_body!r}, expected_state={expected!r}')
    print(f"FPM {'rust' if native else 'php'} cookies: {len(cookie_headers)} requests; exact repeated headers, encoding, HTTPS defaults, expiration, deletion, failure, HEAD and recovery passed", flush=True)
