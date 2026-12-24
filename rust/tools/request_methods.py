import json


def cases():
    for case, header, method in [(0, "put", "PUT"), (1, None, "PATCH"), (2, None, "POST"), (3, "TRACE", "POST"), (4, "BAD!", "POST"), (5, "CUSTOM", "CUSTOM"), (6, "BAD!", "POST"), (7, "BAD!", "POST")]:
        yield case, header, method, "GP", "EGPCS", {"_method": "PATCH", "shared": "post", "0": "q", "1": "p"}
    for order, variables, merged in [
        ("PG", "EGPCS", {"_method": "DELETE", "shared": "query", "0": "p", "1": "q"}),
        ("CGP", "EGPCS", {"_method": "PATCH", "shared": "post", "0": "c", "1": "q", "2": "p"}),
        ("xx", "EGPCS", {"_method": "PATCH", "shared": "post", "0": "q", "1": "p"}),
        ("", "SPGC", {"_method": "DELETE", "shared": "cookie", "0": "p", "1": "q", "2": "c"}),
        ("gCgP", "EGPCS", {"_method": "PATCH", "shared": "post", "0": "q", "1": "c", "2": "q", "3": "p"}),
    ]:
        yield 0, "put", "PUT", order, variables, merged


def run(send, root, native, authoritative, worker):
    count = 0
    body = b"_method=PATCH&shared=post&7=p"
    for case, header, method, order, variables, merged in cases():
        parameters = {
            "SCRIPT_FILENAME": root / "rust/integration/request-method.php",
            "SCRIPT_NAME": "/request-method.php", "REQUEST_METHOD": "POST",
            "QUERY_STRING": "_method=DELETE&shared=query&7=q", "HTTP_COOKIE": "shared=cookie; 7=c",
            "SERVER_PROTOCOL": "HTTP/1.1", "SERVER_NAME": "localhost", "SERVER_PORT": "80",
            "CONTENT_TYPE": "application/x-www-form-urlencoded", "CONTENT_LENGTH": len(body),
            "HTTP_X_CASE": case, "PHP_VALUE": f'request_order="{order}"\nvariables_order="{variables}"',
        }
        if header is not None:
            parameters["HTTP_X_HTTP_METHOD_OVERRIDE"] = header
        status, result, errors = send(parameters, body)
        expected = {
            "pid": worker, "native": native, "method_native": native, "publication_native": native,
            "authoritative": authoritative, "method": method, "real": "POST",
            "predicates": [False, method == "PUT", False],
            "error": ["Symfony\\Component\\HttpFoundation\\Exception\\SuspiciousOperationException", "Invalid HTTP method override."] if case == 6 else None,
            "request": merged, "files": {"marker": "untouched"},
            "query_string": "7=q&_method=DELETE&shared=query", "header": "one, two",
            "content_type": "application/x-www-form-urlencoded",
        }
        if status != 200 or errors or json.dumps(result, sort_keys=True) != json.dumps(expected, sort_keys=True):
            raise RuntimeError(f"Request methods case={case}, order={order!r}: status={status}, errors={errors!r}, result={result!r}, expected={expected!r}")
        count += 1
    print(f"FPM {'rust' if native else 'php'} methods/globals: {count} requests; override policy, publication order and numeric-key merging passed", flush=True)
