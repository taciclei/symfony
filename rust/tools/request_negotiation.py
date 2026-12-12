import json


def run(send, root, native, authoritative, worker):
    cases = [
        ('application/json', 'fr-Latn-FR, en;q=0.8', ['fr_Latn_FR', 'en'], 'fr_Latn_BE', 'json', 'on', 'safe', True, '', '', False),
        ('application/custom', 'fr-FR, fr_fr;q=0.9, en;q=0.8', {'0': 'fr_FR', '2': 'en'}, 'fr_CA', 'custom', 'off', 'safe', False, 'no-cache', '', True),
        ('application/vnd.example+json', 'zh-Hans-TW', ['zh_Hans_TW'], 'zh_TW', 'json', 'on', 'safe;q=0', True, '', 'no-cache', True),
        ('text/xml;q=0.8, application/json;q=0.9', 'xx', ['xx'], 'fr_CA', 'json', 'on', 'SAFE', False, '', '', False),
        ('image/unknown', '', [], 'fr_CA', 'fallback', 'on', '', False, '', '', False),
        ('text/html', 'en', ['en'], 'en', 'html', 'on', 'safe', True, '', '', False),
        ('application/custom', 'fr', ['fr'], 'fr_CA', 'custom', 'off', 'safe', False, '', '', False),
        ('application/vnd.example+json', 'zh-TW', ['zh_TW'], 'zh_TW', 'json', 'on', 'safe', True, '', '', False),
    ]
    for index, (accept, language, languages, preferred, form, https, prefer, safe, cache, pragma, no_cache) in enumerate(cases):
        parameters = {
            'SCRIPT_FILENAME': root / 'rust/integration/request-negotiation.php',
            'SCRIPT_NAME': '/request-negotiation.php', 'REQUEST_METHOD': 'GET', 'QUERY_STRING': '',
            'REQUEST_URI': '/request-negotiation.php', 'SERVER_PROTOCOL': 'HTTP/1.1', 'SERVER_NAME': 'origin.test', 'SERVER_PORT': '80',
            'HTTP_HOST': 'origin.test', 'HTTPS': https, 'HTTP_ACCEPT': accept, 'HTTP_ACCEPT_LANGUAGE': language,
            'HTTP_ACCEPT_CHARSET': 'utf-8;q=0.8, 0;q=1', 'HTTP_ACCEPT_ENCODING': 'gzip;q=0.5, br;q=1',
            'HTTP_PREFER': prefer, 'HTTP_CACHE_CONTROL': cache, 'HTTP_PRAGMA': pragma,
        }
        status, result, errors = send(parameters, b'')
        expected = {
            'pid': worker, 'native': native, 'authoritative': authoritative,
            'paths': {operation: native for operation in ('format', 'mime', 'set_format', 'preferred_format', 'languages', 'preferred_language', 'accept_values', 'safe_content', 'no_cache')},
            'values': [None, None, 'application/json', form, languages, preferred, ['0', 'utf-8'], ['br', 'gzip'], safe, no_cache, form if form != 'fallback' else 'changed', safe],
        }
        if status != 200 or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f'Request negotiation case={index}: status={status}, errors={errors!r}, result={result!r}, expected={expected!r}')
    print(f"FPM {'rust' if native else 'php'} negotiation: {len(cases)} requests; formats, languages, HTTP preferences and worker isolation passed", flush=True)
