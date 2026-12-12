import json
import subprocess


def cli(root, php, extension):
    cases = {
        'move-ok': {'options': [], 'state': {'result': 'destination', 'error': None, 'calls': [['valid', None], ['target', None], ['pathname', None], ['move', ['source1', 'destination']], ['mask', False], ['permissions', ['destination', 416, False]]], 'warnings': [['chmod failed', False], ['outer handler', True]]}, 'stderr': ''},
        'move-false': {'options': [], 'state': {'result': None, 'error': ['Symfony\\Component\\HttpFoundation\\File\\Exception\\FileException', 'Could not move the file "source2" to "destination" (Upload denied).'], 'calls': [['valid', None], ['target', None], ['pathname', None], ['move', ['source1', 'destination']], ['pathname', None], ['strip', '<b>Upload denied</b>']], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'move-throw': {'options': [], 'state': {'result': None, 'error': ['RuntimeException', 'Upload transfer failed.'], 'calls': [['valid', None], ['target', None], ['pathname', None], ['move', ['source1', 'destination']]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'valid-registered': {'options': [], 'state': {'result': True, 'error': None, 'calls': [['pathname', None], ['uploaded', 'source']], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'valid-local': {'options': [], 'state': {'result': False, 'error': None, 'calls': [['pathname', None], ['uploaded', 'source']], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'extension-known': {'options': [], 'state': {'result': 'json', 'error': None, 'calls': [['available', 'Symfony\\Component\\Mime\\MimeTypes'], ['mime', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'extension-unknown': {'options': [], 'state': {'result': None, 'error': None, 'calls': [['available', 'Symfony\\Component\\Mime\\MimeTypes'], ['mime', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'extension-missing': {'options': [], 'state': {'result': None, 'error': ['LogicException', 'You cannot guess the extension as the Mime component is not installed. Try running "composer require symfony/mime".'], 'calls': [['available', 'Symfony\\Component\\Mime\\MimeTypes']], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error-1': {'options': [], 'state': {'result': 'The file "client" exceeds your upload_max_filesize ini directive (limit is 2048 KiB).', 'error': None, 'calls': [['limits', [['int', 8388608], ['int', 2097152]]], ['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error-2': {'options': [], 'state': {'result': 'The file "client" exceeds the upload limit defined in your form.', 'error': None, 'calls': [['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error-3': {'options': [], 'state': {'result': 'The file "client" was only partially uploaded.', 'error': None, 'calls': [['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error-4': {'options': [], 'state': {'result': 'No file was uploaded.', 'error': None, 'calls': [['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error-5': {'options': [], 'state': {'result': 'The file "client" was not uploaded due to an unknown error.', 'error': None, 'calls': [['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error-6': {'options': [], 'state': {'result': 'File could not be uploaded: missing temporary directory.', 'error': None, 'calls': [['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error-7': {'options': [], 'state': {'result': 'The file "client" could not be written on disk.', 'error': None, 'calls': [['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error-8': {'options': [], 'state': {'result': 'File upload was stopped by a PHP extension.', 'error': None, 'calls': [['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'error--1': {'options': [], 'state': {'result': 'The file "client" was not uploaded due to an unknown error.', 'error': None, 'calls': [['filename', None]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'limits-unlimited': {'options': ['-d', 'post_max_size=0', '-d', 'upload_max_filesize=0'], 'state': {'result': ['int', 9223372036854775807], 'error': None, 'calls': [['limits', [['int', 9223372036854775807], ['int', 9223372036854775807]]]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'limits-post-unlimited': {'options': ['-d', 'post_max_size=0', '-d', 'upload_max_filesize=2K'], 'state': {'result': ['int', 2048], 'error': None, 'calls': [['limits', [['int', 9223372036854775807], ['int', 2048]]]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'limits-upload-unlimited': {'options': ['-d', 'post_max_size=3K', '-d', 'upload_max_filesize=0'], 'state': {'result': ['int', 3072], 'error': None, 'calls': [['limits', [['int', 3072], ['int', 9223372036854775807]]]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'limits-min': {'options': ['-d', 'post_max_size=64K', '-d', 'upload_max_filesize=32K'], 'state': {'result': ['int', 32768], 'error': None, 'calls': [['limits', [['int', 65536], ['int', 32768]]]], 'warnings': [['outer handler', True]]}, 'stderr': ''},
        'limits-overflow': {'options': ['-d', 'post_max_size=0', '-d', 'upload_max_filesize=9007199254740993K'], 'state': {'result': ['float', 9.223372036854776e+18], 'error': None, 'calls': [['limits', [['int', 9223372036854775807], ['float', 9.223372036854776e+18]]]], 'warnings': [['outer handler', True]]}, 'stderr': 'Warning: Invalid "upload_max_filesize" setting. Invalid quantity "9007199254740993K": value is out of range, using overflow result for backwards compatibility in Unknown on line 0\n'},
    }
    common = ['-d', 'post_max_size=8M', '-d', 'upload_max_filesize=2M', '-d', 'display_errors=stderr', '-d', 'log_errors=0']
    for native in (False, True):
        for mode, case in cases.items():
            expected = dict(case['state'], native=native, observed=native)
            command = [php] + (['-d', 'extension=' + str(extension)] if native else [])
            process = subprocess.run(command + common + case['options'] + [str(root / 'rust/integration/uploaded-file-cli.php'), mode], cwd=root, capture_output=True, text=True, check=True, timeout=20)
            actual = json.loads(process.stdout)
            if actual != expected or process.stderr != case['stderr']:
                raise RuntimeError(f'UploadedFile CLI {mode}: {actual!r}, errors={process.stderr!r}, expected={expected!r}')
        print(f"CLI {'rust' if native else 'php'} UploadedFile: {len(cases)} cases; transfer cleanup, upload registration, MIME guards, error messages, INI limits and overflow types passed", flush=True)


def run(send, root, native, authoritative, worker, directory):
    file_class = 'Symfony\\Component\\HttpFoundation\\File\\File'
    exception = 'Symfony\\Component\\HttpFoundation\\File\\Exception\\'
    unknown = 'The file "client" was not uploaded due to an unknown error.'
    cases = {
        'upload': (['entry.bin', 'folder/entry.bin', 'application/octet-stream', 0, True, '', file_class, '0', '6100ff30', False], None, ['init', 'valid', 'move']),
        'form-size': (['entry.bin', 'folder/entry.bin', 'application/octet-stream', 2, False, 'The file "entry.bin" exceeds the upload limit defined in your form.', exception + 'FormSizeFileException'], exception + 'FormSizeFileException', ['move']),
        'empty-field': ([None, 4, False, 'No file was uploaded.', [exception + 'NoFileException', 'No file was uploaded.']], exception + 'NoFileException', ['move']),
        'local-test': ([file_class, '0', '6100ff', False], None, ['init', 'move']),
        'unregistered': ([False, '', [exception + 'FileException', unknown]], exception + 'FileException', ['init', 'valid', 'move']),
        'unknown': ([False, unknown, [exception + 'FileException', unknown]], exception + 'FileException', ['move']),
        'mime': (['json', True, ''], None, ['init', 'extension']),
        'recovery': ([False, '', [exception + 'FileException', unknown]], exception + 'FileException', ['init', 'valid', 'move']),
    }
    work = directory / 'upload-work'
    work.mkdir(exist_ok=True)
    for mode, (result, error, observed) in cases.items():
        output = directory / ('upload-' + mode + '.json')
        parameters = {
            'SCRIPT_FILENAME': root / 'rust/integration/uploaded-file-fpm.php', 'SCRIPT_NAME': '/uploaded-file-fpm.php',
            'REQUEST_METHOD': 'GET', 'REQUEST_URI': '/uploaded-file-fpm.php', 'QUERY_STRING': '',
            'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'localhost', 'SERVER_PORT': '80', 'HTTP_HOST': 'localhost',
            'HTTP_X_CASE': mode, 'SYMFONY_UPLOAD_DIRECTORY': work, 'SYMFONY_UPLOAD_RESULT': output,
        }
        payload = b''
        if mode in ('upload', 'form-size', 'empty-field'):
            boundary = b'symfony-upload-policy-boundary'
            payload = b'--' + boundary + b'\r\nContent-Disposition: form-data; name="MAX_FILE_SIZE"\r\n\r\n' + (b'1' if mode == 'form-size' else b'1024') + b'\r\n'
            name = b'' if mode == 'empty-field' else b'folder/entry.bin'
            payload += b'--' + boundary + b'\r\nContent-Disposition: form-data; name="document"; filename="' + name + b'"\r\nContent-Type: application/octet-stream\r\n\r\n'
            payload += (b'' if mode == 'empty-field' else b'a\0\xff0') + b'\r\n--' + boundary + b'--\r\n'
            parameters.update(REQUEST_METHOD='POST', CONTENT_TYPE='multipart/form-data; boundary=' + boundary.decode(), CONTENT_LENGTH=str(len(payload)))
        status, headers, body, errors = send(parameters, payload)
        if not output.exists(): raise RuntimeError(f'UploadedFile FPM {mode} did not finish: {status}, {body!r}, {errors!r}')
        actual = json.loads(output.read_text())
        expected = {'pid': worker, 'native': native, 'authoritative': authoritative, 'observed': {key: native and key in observed for key in ('init', 'valid', 'move', 'extension')}, 'error': error}
        actual_headers = [header.decode() for header in headers if not header.lower().startswith(b'x-powered-by:')]
        expected_headers = ['Date: Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control: max-age=0, private', 'Content-Type: application/json']
        expected_body = json.dumps(result, separators=(',', ':')).encode()
        if status != 200 or actual_headers != expected_headers or body != expected_body or errors or actual != expected or any(work.iterdir()):
            raise RuntimeError(f'UploadedFile FPM {mode}: {status}, {actual_headers!r}, {body!r}, {errors!r}, {actual!r}; expected={expected!r}, body={expected_body!r}')
    print(f"FPM {'rust' if native else 'php'} UploadedFile: {len(cases)} requests; registered uploads, form limits, empty fields, local moves, client MIME, rejection and recovery passed", flush=True)
