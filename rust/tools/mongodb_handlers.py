import json
import os
import secrets
import subprocess

from mongodb_service import mongodb_service


def cli(root, php, extension):
    cases = json.loads((root/'rust/tests/Fixtures/MongoDbPolicyCases.json').read_text())
    for native in (False, True):
        command = [php, '-n']+(['-d', 'extension='+str(extension)] if native else [])
        for case, record in cases.items():
            result = subprocess.run(command+[str(root/'rust/integration/mongodb-policy-cli.php'), case], cwd=root, capture_output=True, text=True, timeout=15, check=True)
            actual = json.loads(result.stdout)
            expected = dict(record['expected'], native=native, sensitive=True, routes=record['routes'] if native else [])
            if result.stderr or actual != expected:
                raise RuntimeError(f'MongoDB CLI {case}: {result.stderr!r}, {actual!r}; expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} MongoDB policy: {len(cases)} cases passed", flush=True)


def run(send, root, native, authoritative, worker, directory, php, executable=None, extension=None):
    directory = directory/'mongodb'
    directory.mkdir()
    env = dict(os.environ)
    if extension:
        ini = directory/'ini'
        ini.mkdir()
        (ini/'mongodb.ini').write_text(f'extension="{extension}"\n')
        env['PHP_INI_SCAN_DIR'] = env.get('PHP_INI_SCAN_DIR', '')+os.pathsep+str(ini)
    cases = json.loads((root/'rust/tests/Fixtures/MongoDbFpmCases.json').read_text())
    database = 'sf_mongo_'+secrets.token_hex(8)
    with mongodb_service(php, executable, env.get('MONGODB_URI'), directory, env) as uri:
        try:
            for case, record in cases.items():
                status, headers, body, errors = send({
                    'SCRIPT_FILENAME': root/'rust/integration/mongodb-policy-fpm.php', 'SCRIPT_NAME': '/mongodb-policy-fpm.php',
                    'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/mongodb-policy-fpm.php', 'QUERY_STRING': '',
                    'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
                    'HTTP_X_CASE': case, 'SYMFONY_MONGODB_URI': uri, 'SYMFONY_MONGODB_DATABASE': database,
                    'HTTP_COOKIE': 'MONGOENGINE=engine' if case.startswith('session-') and case != 'session-seed' else '',
                }, b'')
                try:
                    actual = json.loads(body)
                except ValueError as error:
                    raise RuntimeError(f'MongoDB FPM {case}: {status}, {body!r}, {errors!r}') from error
                expected = dict(record['rust' if native else 'php'], pid=worker, native=native, authoritative=authoritative)
                cookies = expected.pop('cookies')
                actual_cookies = [h.decode() for h in headers if h.lower().startswith(b'set-cookie:')]
                if status != 200 or errors or actual != expected or actual_cookies != cookies:
                    raise RuntimeError(f'MongoDB FPM {case}: {status}, {errors!r}, {actual!r}, {actual_cookies!r}; expected={expected!r}, {cookies!r}')
        finally:
            drop = '$manager = new MongoDB\\Driver\\Manager($argv[1], ["serverSelectionTimeoutMS" => 1000]); $manager->executeCommand($argv[2], new MongoDB\\Driver\\Command(["dropDatabase" => 1]));'
            subprocess.run([php, '-r', drop, uri, database], env=env, capture_output=True, timeout=5, check=True)
        print(f"FPM {'rust' if native else 'php'} MongoDB policy: {len(cases)} requests; real persistence, expiration, deletion, collection, session engine, errors and recovery passed", flush=True)
