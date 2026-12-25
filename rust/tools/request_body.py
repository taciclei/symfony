import base64
import json


def cases():
    form = b"field=body&list%5B%5D=first&list%5B%5D=second"
    fields = {"field": "body", "list": ["first", "second"]}
    for method in ("POST", "PUT", "DELETE", "PATCH", "QUERY"):
        yield method + " form", method, "application/x-www-form-urlencoded", form, fields, form, [], False
    yield "lowercase put", "put", "application/x-www-form-urlencoded", form, [], form, [], False
    large = b"field=" + b"x" * 70000
    yield "large PUT form", "PUT", "application/x-www-form-urlencoded", large, {"field": "x" * 70000}, large, [], False
    multipart = (
        b"--native-boundary\r\nContent-Disposition: form-data; name=\"field\"\r\n\r\nbody\r\n"
        b"--native-boundary\r\nContent-Disposition: form-data; name=\"upload\"; filename=\"sample.txt\"\r\n"
        b"Content-Type: text/plain\r\n\r\nupload\x00bytes\r\n--native-boundary--\r\n"
    )
    for method in ("POST", "PUT", "PATCH"):
        yield method + " multipart", method, "multipart/form-data; boundary=native-boundary", multipart, {"field": "body"}, b"", {"upload": ["sample.txt", 12, base64.b64encode(b"upload\0bytes").decode(), True]}, False
    for method in ("GET", "POST", "PUT"):
        raw = b'{"large":9223372036854775808,"values":[true,null]}'
        yield method + " JSON", method, "application/json", raw, [], raw, [], False
    yield "invalid JSON", "POST", "application/json", b"{", [], b"{", [], False
    yield "empty JSON", "POST", "application/json", b"", [], b"", [], False
    yield "parse failure fallback", "PUT", "application/json", b'{"body":true}', {"fallback": "post"}, b'{"body":true}', {"seed": None}, True
    yield "multipart failure fallback", "PATCH", "multipart/form-data", b"missing-boundary", {"fallback": "post"}, b"missing-boundary", {"seed": None}, True


def run(send, root, native, authoritative, worker):
    count = 0
    for name, method, content_type, body, form, raw, files, fallback in cases():
        for resource_first in (False, True):
            status, result, errors = send({
                "SCRIPT_FILENAME": root / "rust/integration/request-body.php",
                "SCRIPT_NAME": "/request-body.php", "REQUEST_METHOD": method,
                "QUERY_STRING": "query=value", "HTTP_COOKIE": "cookie=value",
                "SERVER_PROTOCOL": "HTTP/1.1", "SERVER_NAME": "localhost", "SERVER_PORT": "80",
                "CONTENT_TYPE": content_type, "CONTENT_LENGTH": len(body),
                "HTTP_X_RESOURCE_FIRST": int(resource_first), "HTTP_X_SEED_FALLBACK": int(fallback),
            }, body)
            expected = {
                "pid": worker, "native": native, "factory_native": native and method not in ("PUT", "DELETE", "PATCH", "QUERY"), "content_native": False,
                "payload_native": False, "authoritative": authoritative,
                "query": {"query": "value"}, "cookies": {"cookie": "value"},
                "form": form, "files": files, "body": base64.b64encode(raw).decode(),
            }
            if form or not raw:
                expected["payload"] = {"data": form}
            elif raw.startswith(b'{"large"'):
                expected["payload"] = {"data": {"large": "9223372036854775808", "values": [True, None]}}
            else:
                expected["payload"] = {"error": ["Symfony\\Component\\HttpFoundation\\Exception\\JsonException", "Could not decode request body.", 4, 4]}
            if status != 200 or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
                raise RuntimeError(f"Request body {name}, resource_first={resource_first}: status={status}, errors={errors!r}, result={result!r}, expected={expected!r}")
            count += 1
    print(f"FPM {'rust' if native else 'php'} bodies: {count} requests; form, multipart, JSON, fallback and repeated streams passed", flush=True)
