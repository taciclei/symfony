import json
import subprocess


def cli(root, php, extension):
    cases = {
        'target-existing': {'result': 'destination/base', 'error': None, 'calls': [['directory', 'destination///\\'], ['writable', 'destination///\\'], ['basename', None]], 'warnings': [['outer handler', True]]},
        'target-create': {'result': 'destination/name', 'error': None, 'calls': [['directory', 'destination///\\'], ['create', ['destination///\\', 511, True, False]], ['writable', 'destination///\\'], ['name', '..\\name']], 'warnings': [['outer handler', True]]},
        'target-race': {'result': 'destination/name', 'error': None, 'calls': [['directory', 'destination///\\'], ['create', ['destination///\\', 511, True, False]], ['directory', 'destination///\\'], ['writable', 'destination///\\'], ['name', '..\\name']], 'warnings': [['mkdir failed', False], ['outer handler', True]]},
        'target-collision': {'result': None, 'error': ['Symfony\\Component\\HttpFoundation\\File\\Exception\\FileException', 'Unable to create the "destination///\\" directory: a similarly-named file exists.'], 'calls': [['directory', 'destination///\\'], ['create', ['destination///\\', 511, True, False]], ['directory', 'destination///\\'], ['file', 'destination///\\']], 'warnings': [['mkdir failed', False], ['outer handler', True]]},
        'target-failure': {'result': None, 'error': ['Symfony\\Component\\HttpFoundation\\File\\Exception\\FileException', 'Unable to create the "destination///\\" directory.'], 'calls': [['directory', 'destination///\\'], ['create', ['destination///\\', 511, True, False]], ['directory', 'destination///\\'], ['file', 'destination///\\']], 'warnings': [['mkdir failed', False], ['outer handler', True]]},
        'target-denied': {'result': None, 'error': ['Symfony\\Component\\HttpFoundation\\File\\Exception\\FileException', 'Unable to write in the "destination///\\" directory.'], 'calls': [['directory', 'destination///\\'], ['writable', 'destination///\\']], 'warnings': [['outer handler', True]]},
        'move-ok': {'result': 'destination', 'error': None, 'calls': [['target', None], ['pathname', None], ['rename', ['source1', 'destination']], ['mask', False], ['permissions', ['destination', 416, False]]], 'warnings': [['chmod failed', False], ['outer handler', True]]},
        'move-false': {'result': None, 'error': ['Symfony\\Component\\HttpFoundation\\File\\Exception\\FileException', 'Could not move the file "source2" to "destination" (Transfer denied).'], 'calls': [['target', None], ['pathname', None], ['rename', ['source1', 'destination']], ['pathname', None], ['strip', '<b>Transfer denied</b>']], 'warnings': [['outer handler', True]]},
        'move-throw': {'result': None, 'error': ['RuntimeException', 'Transfer failed.'], 'calls': [['target', None], ['pathname', None], ['rename', ['source1', 'destination']]], 'warnings': [['outer handler', True]]},
        'read-empty': {'result': '', 'error': None, 'calls': [['pathname', None], ['read', 'source1']], 'warnings': [['outer handler', True]]},
        'read-zero': {'result': '30', 'error': None, 'calls': [['pathname', None], ['read', 'source1']], 'warnings': [['outer handler', True]]},
        'read-binary': {'result': '6100ff', 'error': None, 'calls': [['pathname', None], ['read', 'source1']], 'warnings': [['outer handler', True]]},
        'read-false': {'result': None, 'error': ['Symfony\\Component\\HttpFoundation\\File\\Exception\\FileException', 'Could not get the content of the file "source2".'], 'calls': [['pathname', None], ['read', 'source1'], ['pathname', None]], 'warnings': [['outer handler', True]]},
        'extension-null': {'result': None, 'error': None, 'calls': [['available', 'Symfony\\Component\\Mime\\MimeTypes'], ['mime', None]], 'warnings': [['outer handler', True]]},
        'extension-known': {'result': 'txt', 'error': None, 'calls': [['available', 'Symfony\\Component\\Mime\\MimeTypes'], ['mime', None]], 'warnings': [['outer handler', True]]},
        'extension-missing': {'result': None, 'error': ['LogicException', 'You cannot guess the extension as the Mime component is not installed. Try running "composer require symfony/mime".'], 'calls': [['available', 'Symfony\\Component\\Mime\\MimeTypes']], 'warnings': [['outer handler', True]]},
        'mime-missing': {'result': None, 'error': ['LogicException', 'You cannot guess the mime type as the Mime component is not installed. Try running "composer require symfony/mime".'], 'calls': [['available', 'Symfony\\Component\\Mime\\MimeTypes']], 'warnings': [['outer handler', True]]},
    }
    for native in (False, True):
        for mode, state in cases.items():
            expected = dict(state, native=native, observed=native)
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + [str(root / 'rust/integration/file-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(process.stdout)
            if actual != expected or process.stderr:
                raise RuntimeError(f'File CLI {mode}: {actual!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} File: {len(cases)} cases; directory races, permission masks, transfer failures, cleanup, binary content and MIME guards passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    file_class = 'Symfony\\Component\\HttpFoundation\\File\\File'
    upload_class = 'Symfony\\Component\\HttpFoundation\\File\\UploadedFile'
    cases = {
        'upload-binary': [upload_class, True, 'entry.bin', 'folder/entry.bin', 'application/octet-stream', 0, 4, '6100ff30', file_class, '0', '6100ff30', False, False],
        'upload-empty': [upload_class, True, 'entry.bin', 'folder/entry.bin', 'application/octet-stream', 0, 0, '', file_class, '0', '', False, False],
        'upload-zero': [upload_class, True, 'entry.bin', 'folder/entry.bin', 'application/octet-stream', 0, 1, '30', file_class, '0', '30', False, False],
        'local-test': [file_class, '0', '6100ff', False],
        'collision': [True, 'x'],
        'missing': [True],
        'recovery': [file_class, '0', '30', False],
    }
    work = directory / 'file-work'
    work.mkdir(exist_ok=True)
    for mode, result in cases.items():
        output = directory / ('file-' + mode + '.json')
        parameters = {
            'SCRIPT_FILENAME': root / 'rust/integration/file-fpm.php', 'SCRIPT_NAME': '/file-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/file-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode, 'SYMFONY_FILE_DIRECTORY': work, 'SYMFONY_FILE_RESULT': output,
        }
        payload = b''
        if mode.startswith('upload-'):
            content = {'upload-binary': b'a\0\xff0', 'upload-empty': b'', 'upload-zero': b'0'}[mode]
            boundary = b'symfony-file-upload-boundary'
            payload = b'--' + boundary + b'\r\nContent-Disposition: form-data; name="document"; filename="folder/entry.bin"\r\nContent-Type: application/octet-stream\r\n\r\n' + content + b'\r\n--' + boundary + b'--\r\n'
            parameters.update(REQUEST_METHOD='POST', CONTENT_TYPE='multipart/form-data; boundary=' + boundary.decode(), CONTENT_LENGTH=str(len(payload)))
        status, headers, body, errors = send(parameters, payload)
        if not output.exists(): raise RuntimeError(f'File FPM {mode} did not finish: {status}, {body!r}, {errors!r}')
        actual = json.loads(output.read_text())
        error = 'Symfony\\Component\\HttpFoundation\\File\\Exception\\' + ('FileException' if mode == 'collision' else 'FileNotFoundException') if mode in ('collision', 'missing') else None
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': native, 'error': error}
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        expected_headers = ['Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control: max-age=0, private', 'Content-Type: application/json']
        expected_body = json.dumps(result, separators=(',', ':')).encode()
        if status != 200 or actual_headers != expected_headers or body != expected_body or errors or actual != expected or any(work.iterdir()):
            raise RuntimeError(f'File FPM {mode}: {status}, {actual_headers!r}, {body!r}, {errors!r}, {actual!r}; expected={expected!r}, body={expected_body!r}')
    print(f"FPM {'rust' if native else 'php'} File: {len(cases)} requests; real multipart uploads, local transfers, binary contents, directory collisions, missing files and recovery passed", flush=True)
