#!/usr/bin/env python3

import argparse
from concurrent.futures import ThreadPoolExecutor
from contextlib import contextmanager
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import xml.etree.ElementTree as ET


def read_results(path, expected_skips, expected_class_skips=frozenset()):
    root = ET.parse(path).getroot()
    top = root.find('testsuite') if root.tag == 'testsuites' else root
    if top is None or int(top.get('tests', '0')) == 0:
        raise RuntimeError('Refusing an empty component report')
    if any(int(top.get(name, '0')) for name in ('errors', 'failures')):
        raise RuntimeError('Component report failed')
    result, skipped, identities = [], set(), set()
    for case in top.findall('.//testcase'):
        identity = (case.get('class', case.get('classname', '')), case.attrib['name'])
        if identity in identities:
            raise RuntimeError('Duplicate test identity: '+repr(identity))
        identities.add(identity)
        if any(case.find(tag) is not None for tag in ('failure', 'error')):
            raise RuntimeError('Component test failed: '+repr(identity))
        is_skipped = case.find('skipped') is not None
        if is_skipped:
            skipped.add(identity)
        result.append((*identity, int(case.get('assertions', '0')), is_skipped))
    class_skips = set()
    for suite in top.iter('testsuite'):
        if suite.findall('testsuite') or suite.findall('testcase'):
            continue
        count = int(suite.get('tests', '0'))
        if count and count == int(suite.get('skipped', '0')) and not int(suite.get('assertions', '0')):
            class_skips.add((suite.attrib['name'], count))
    if class_skips != expected_class_skips:
        raise RuntimeError(f'Class skip inventory changed: {class_skips ^ expected_class_skips!r}')
    if skipped != expected_skips:
        raise RuntimeError(f'Test skip inventory changed: extra={skipped-expected_skips!r}; missing={expected_skips-skipped!r}')
    totals = tuple(int(top.attrib[key]) for key in ('tests', 'assertions', 'skipped'))
    missing = sum(count for _, count in class_skips)
    observed = (len(result)+missing, sum(row[2] for row in result), len(skipped)+missing)
    if totals != observed:
        raise RuntimeError(f'Totals do not match the complete report: {totals!r} != {observed!r}')
    return totals, sorted(result), sorted(class_skips)


@contextmanager
def private_redis(server_binary, client_binary, directory):
    for _ in range(100):
        with socket.socket() as port_socket, socket.socket() as bus_socket:
            # RedisArray 6.3.0 parses its host port through a signed short.
            port = 20000+secrets.randbelow(12768)
            try:
                port_socket.bind(('127.0.0.1', port))
                bus_socket.bind(('127.0.0.1', port+10000))
            except OSError:
                continue
            break
    else:
        raise RuntimeError('Unable to allocate private Redis ports')
    log_path = directory/'redis.log'
    with log_path.open('w') as log:
        server = subprocess.Popen([server_binary, '--bind', '127.0.0.1', '--port', str(port), '--save', '', '--appendonly', 'no', '--cluster-enabled', 'yes', '--cluster-announce-ip', '127.0.0.1', '--cluster-config-file', str(directory/'nodes.conf'), '--dir', str(directory)], stdout=log, stderr=subprocess.STDOUT)
        client = [client_binary, '-h', '127.0.0.1', '-p', str(port)]
        try:
            for command, marker in [(['ping'], 'PONG'), (['cluster', 'info'], 'cluster_state:ok')]:
                deadline = time.monotonic()+15
                while time.monotonic() < deadline:
                    if server.poll() is not None:
                        raise RuntimeError('Private Redis exited: '+log_path.read_text())
                    probe = subprocess.run(client+command, capture_output=True, text=True, timeout=2)
                    if marker in probe.stdout:
                        break
                    time.sleep(.05)
                else:
                    raise RuntimeError('Private Redis readiness failed: '+log_path.read_text())
                if command == ['ping']:
                    slots = subprocess.check_output(client+['cluster', 'addslotsrange', '0', '16383'], text=True, timeout=5)
                    if slots.strip() != 'OK':
                        raise RuntimeError('Unable to assign private Redis slots: '+slots)
            yield f'127.0.0.1:{port}'
        finally:
            if server.poll() is None:
                server.terminate()
                try:
                    server.wait(timeout=10)
                except subprocess.TimeoutExpired:
                    server.kill()
                    server.wait(timeout=5)


def run_phpunit(command, root, env, label, parallel):
    print(f'Starting {label}', flush=True)
    if not parallel:
        subprocess.run(command, cwd=root, env=env, check=True)
        return

    # Announce the start immediately, then keep each worker's output together.
    command = [*command[:2], '--do-not-record-test-run-history', *command[2:]]
    started = time.monotonic()
    process = subprocess.run(command, cwd=root, env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)
    elapsed = time.monotonic()-started
    print(f'{label} (exit {process.returncode} after {elapsed:.2f}s)\n'+process.stdout.decode(errors='replace'), flush=True)
    process.check_returncode()


def report_comparison(results):
    tests, assertions, skipped = (sum(row[0][i] for row in results.values()) for i in range(3))
    if os.getenv('GITHUB_STEP_SUMMARY'):
        with open(os.environ['GITHUB_STEP_SUMMARY'], 'a') as summary:
            print('### HttpFoundation PHP and Rust comparison\n', file=summary)
            print(f'{len(results)} suites matched across {tests:,} tests, {assertions:,} assertions and {skipped} expected skips per backend.', file=summary)


def run_suites(suites, run, workers):
    if workers == 1:
        return {name: run(name) for name in suites}

    # A backend owns its PHP configuration and services until all its suites exit.
    with ThreadPoolExecutor(max_workers=workers) as pool:
        jobs = {name: pool.submit(run, name) for name in suites}
        return {name: job.result() for name, job in jobs.items()}


def main():
    from mongodb_service import mongodb_service

    parser = argparse.ArgumentParser(description='Compare the complete unchanged HttpFoundation suite with private Redis and MongoDB services.')
    parser.add_argument('--php', default='php')
    parser.add_argument('--workers', type=int, choices=range(1, 5), default=1,
                        help='Maximum concurrent PHPUnit processes for one backend (default 1).')
    parser.add_argument('--extension', required=True, type=Path)
    parser.add_argument('--redis-extension', type=Path)
    parser.add_argument('--memcached-extension', type=Path)
    parser.add_argument('--mongodb-extension', type=Path)
    parser.add_argument('--mongodb-server')
    parser.add_argument('--redis-server', default='redis-server')
    parser.add_argument('--redis-cli', default='redis-cli')
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[2]
    extension = args.extension.resolve(strict=True)
    reports = root/'rust/reports'
    reports.mkdir(exist_ok=True)
    guard = [sys.executable, 'rust/tools/check-tests.py']
    subprocess.run(guard, cwd=root, check=True)
    binaries = [shutil.which(name) for name in (args.php, args.redis_server, args.redis_cli)]
    if not all(binaries):
        raise RuntimeError('PHP, redis-server and redis-cli are required')
    php, redis_server, redis_cli = binaries
    mongodb_server = shutil.which(args.mongodb_server) if args.mongodb_server else None
    if args.mongodb_server and not mongodb_server:
        raise RuntimeError('MongoDB server executable not found: '+args.mongodb_server)
    boundaries = {'boundary': 'ParameterBagBoundaryTest.php', 'filter': 'ParameterBagFilterBoundaryTest.php', 'reference': 'ParameterBagReferenceReturnTest.php', 'input': 'InputBagBoundaryTest.php', 'headers': 'HeaderBagBoundaryTest.php', 'response_headers': 'ResponseHeaderBagBoundaryTest.php', 'server': 'ServerBagBoundaryTest.php', 'files': 'FileBagBoundaryTest.php', 'construction': 'RequestConstructionBoundaryTest.php', 'uri': 'RequestUriBoundaryTest.php', 'body': 'RequestBodyBoundaryTest.php', 'globals': 'RequestGlobalsBoundaryTest.php', 'methods': 'RequestMethodBoundaryTest.php', 'publication': 'RequestPublicationBoundaryTest.php', 'proxy': 'RequestProxyBoundaryTest.php', 'network': 'RequestNetworkBoundaryTest.php', 'hosts': 'RequestHostBoundaryTest.php', 'paths': 'RequestPathBoundaryTest.php', 'assembly': 'RequestUriAssemblyBoundaryTest.php', 'pcre': 'RequestPcreBoundaryTest.php', 'formats': 'RequestFormatBoundaryTest.php', 'languages': 'RequestLanguageBoundaryTest.php', 'negotiation': 'RequestNegotiationBoundaryTest.php', 'sessions': 'RequestSessionBoundaryTest.php', 'locale': 'RequestLocaleBoundaryTest.php', 'render': 'RequestRenderBoundaryTest.php', 'response_core': 'ResponseCoreBoundaryTest.php', 'response_prepare': 'ResponsePrepareBoundaryTest.php', 'response_cache': 'ResponseCacheBoundaryTest.php', 'response_conditional': 'ResponseConditionalBoundaryTest.php', 'response_freshness': 'ResponseFreshnessBoundaryTest.php', 'response_transport': 'ResponseTransportBoundaryTest.php', 'json_response': 'JsonResponseBoundaryTest.php', 'redirect_response': 'RedirectResponseBoundaryTest.php', 'streamed_response': 'StreamedResponseBoundaryTest.php', 'streamed_json': 'StreamedJsonResponseBoundaryTest.php', 'sse_response': 'EventStreamResponseBoundaryTest.php', 'sse_event': 'ServerEventBoundaryTest.php', 'binary_initialization': 'BinaryFileInitializationBoundaryTest.php', 'binary_prepare': 'BinaryFilePrepareBoundaryTest.php', 'binary_send': 'BinaryFileSendBoundaryTest.php', 'cookies': 'CookiePolicyBoundaryTest.php', 'header_utils': 'HeaderUtilsBoundaryTest.php', 'header_query': 'HeaderQueryBoundaryTest.php', 'accept_item': 'AcceptHeaderItemBoundaryTest.php', 'accept_header': 'AcceptHeaderBoundaryTest.php', 'accept_match': 'AcceptHeaderMatchBoundaryTest.php', 'file': 'FileBoundaryTest.php', 'upload': 'UploadedFileBoundaryTest.php', 'upload_size': 'UploadedSizeBoundaryTest.php', 'ip_policy': 'IpPolicyBoundaryTest.php', 'ip_cache': 'IpCacheBoundaryTest.php', 'ip_anonymize': 'IpAnonymizeBoundaryTest.php', 'request_stack': 'RequestStackBoundaryTest.php', 'attribute_bag': 'AttributeBagBoundaryTest.php', 'flash_bags': 'FlashBagBoundaryTest.php', 'session_proxy': 'SessionBagProxyBoundaryTest.php', 'session_runtime': 'SessionBoundaryTest.php', 'metadata_bag': 'MetadataBagBoundaryTest.php', 'session_cookie': 'SessionUtilsBoundaryTest.php', 'native_session': 'NativeSessionLifecycleBoundaryTest.php', 'storage_bags': 'StorageBagBoundaryTest.php', 'storage_config': 'StorageConfigBoundaryTest.php', 'storage_proxy': 'StorageProxyBoundaryTest.php', 'storage_family': 'StorageFamilyBoundaryTest.php', 'core_handlers': 'CoreSessionHandlerBoundaryTest.php', 'handler_factory': 'HandlerFactoryBoundaryTest.php', 'redis_policy': 'RedisPolicyBoundaryTest.php', 'memcached_policy': 'MemcachedPolicyBoundaryTest.php', 'pdo_connection': 'PdoConnectionBoundaryTest.php', 'pdo_transaction': 'PdoTransactionBoundaryTest.php', 'pdo_schema': 'PdoSchemaBoundaryTest.php', 'pdo_lock': 'PdoLockBoundaryTest.php', 'pdo_statement': 'PdoStatementBoundaryTest.php', 'pdo_io': 'PdoIoBoundaryTest.php', 'pdo_mutation': 'PdoMutationBoundaryTest.php', 'mongodb_policy': 'MongoDbPolicyBoundaryTest.php', 'mongodb_process': 'MongoDbPolicyProcessTest.php', 'matcher_runtime': 'RequestMatcherRuntimeBoundaryTest.php', 'matcher_process': 'RequestMatcherRuntimeProcessTest.php', 'matcher_lists': 'RequestMatcherListBoundaryTest.php', 'matcher_lists_process': 'RequestMatcherListProcessTest.php', 'matcher_cache': 'MatcherCacheBoundaryTest.php', 'matcher_attribute_loop': 'MatcherAttributeLoopTest.php', 'matcher_short_plan': 'MatcherShortPlanTest.php', 'matcher_execution': 'MatcherExecutionTest.php', 'targeted_cache': 'TargetedCacheControlBoundaryTest.php', 'rate_limiter': 'RequestRateLimiterBoundaryTest.php', 'matcher_patterns': 'RequestMatcherPatternBoundaryTest.php', 'matcher_patterns_process': 'RequestMatcherPatternProcessTest.php', 'uri_digest': 'UriDigestBoundaryTest.php', 'uri_signer': 'UriSignerBoundaryTest.php', 'uri_signer_process': 'UriSignerProcessTest.php', 'url_dispatch': 'UrlDispatchBoundaryTest.php', 'url_helper': 'UrlHelperBoundaryTest.php', 'url_helper_process': 'UrlHelperProcessTest.php'}
    boundaries['duplicate_lifetime'] = 'RequestDuplicateLifetimeTest.php'
    boundaries['stack_lookup'] = 'RequestStackLookupTest.php'
    boundaries['stack_methods'] = 'RequestStackMethodsTest.php'
    boundaries['stack_preload'] = 'RequestStackPreloadTest.php'
    boundaries['stack_formats'] = 'RequestStackFormatsTest.php'
    boundaries['mime_registry'] = 'RequestMimeRegistryTest.php'
    boundaries['stack_pop'] = 'RequestStackPopTest.php'
    boundaries['stack_construction'] = 'RequestStackConstructionTest.php'
    boundaries['url_guard'] = 'UrlGuardTest.php'
    boundaries['url_plan'] = 'UrlPlanTest.php'
    boundaries['url_binding'] = 'UrlBindingTest.php'
    boundaries['uri_canonical'] = 'UriCanonicalTest.php'
    boundaries['initial_headers'] = 'InitialHeadersTest.php'
    boundaries['request_preparation'] = 'RequestPreparationTest.php'
    boundaries['input_string_methods'] = 'InputStringMethodsTest.php'
    boundaries['parameter_methods'] = 'ParameterBagMethodsTest.php'
    boundaries['parameter_lifetime'] = 'ParameterBagLifetimeTest.php'
    boundaries['form_clone'] = 'RequestFormCloneTest.php'
    boundaries['request_format_dispatch'] = 'RequestFormatDispatchTest.php'
    boundaries['request_bag_arguments'] = 'RequestBagArgumentsTest.php'
    boundaries['request_target'] = 'RequestTargetTest.php'
    boundaries['matcher_context'] = 'MatcherContextTest.php'
    boundaries['session_methods'] = 'RequestSessionMethodsTest.php'
    boundaries['session_preload'] = 'RequestSessionPreloadTest.php'
    boundaries['session_call'] = 'RequestSessionCallTest.php'
    boundaries['request_bag_clone'] = 'RequestBagCloneTest.php'
    boundaries['input_plain_write'] = 'InputBagPlainWriteTest.php'
    boundaries['session_dispatch'] = 'SessionDispatchTest.php'
    boundaries['session_object'] = 'SessionObjectTest.php'
    boundaries['session_access'] = 'SessionAccessTest.php'
    boundaries['bag_reads'] = 'BagReadTest.php'
    boundaries['header_lookup'] = 'HeaderLookupTest.php'
    boundaries['request_readers'] = 'RequestReadMethodsTest.php'
    boundaries['accept_list'] = 'RequestAcceptListTest.php'
    boundaries['method_reads'] = 'MethodReadTest.php'
    boundaries['network_reads'] = 'NetworkReadTest.php'
    boundaries['format_reads'] = 'FormatReadTest.php'
    boundaries['body_reads'] = 'BodyReadTest.php'
    boundaries['scalar_body'] = 'RequestScalarBodyTest.php'
    boundaries['integer_body'] = 'RequestIntegerBodyTest.php'
    boundaries['path_reads'] = 'PathReadTest.php'
    boundaries['negotiation_reads'] = 'NegotiationReadTest.php'
    boundaries['render_reads'] = 'RenderReadTest.php'
    boundaries['locale_dispatch'] = 'RequestLocaleDispatchTest.php'
    boundaries['request_preload'] = 'RequestPreloadTest.php'
    boundaries['request_path_suffix'] = 'RequestPathSuffixTest.php'
    boundaries['response_reads'] = 'ResponseReadTest.php'
    boundaries['response_status'] = 'ResponseStatusTest.php'
    boundaries['response_assignment'] = 'ResponseAssignmentTest.php'
    boundaries['cache_targets'] = 'CacheTargetBoundaryTest.php'
    boundaries['cache_directives'] = 'CacheControlMethodsTest.php'
    boundaries['cache_policy'] = 'CachePolicyTest.php'
    boundaries['matcher_reads'] = 'MatcherReadTest.php'
    boundaries['matcher_single'] = 'MatcherSingleRuleTest.php'
    boundaries['matcher_pair_lifetime'] = 'MatcherPairLifetimeTest.php'
    boundaries['matcher_path_reuse'] = 'MatcherPathReuseTest.php'
    boundaries['matcher_subject'] = 'MatcherSubjectTest.php'
    boundaries['parameter_constructor'] = 'ParameterBagConstructorTest.php'
    boundaries['header_constructor'] = 'HeaderBagConstructorTest.php'
    boundaries['limiter_reset'] = 'RequestLimiterResetTest.php'
    boundaries['direct_globals'] = 'DirectRequestGlobalsTest.php'
    boundaries['forwarded_flags'] = 'ForwardedFlagTest.php'
    boundaries['header_map'] = 'HeaderMapTest.php'
    boundaries['header_writes'] = 'ResponseHeaderWritesTest.php'
    boundaries['ip_warm_lookup'] = 'IpWarmLookupTest.php'
    boundaries['request_data_methods'] = 'RequestDataMethodsTest.php'
    boundaries['request_entity_tags'] = 'RequestEntityTagsTest.php'
    boundaries['request_object_body'] = 'RequestObjectBodyTest.php'
    boundaries['request_overrides'] = 'RequestOverrideListTest.php'
    boundaries['request_replacements'] = 'RequestReplacementsTest.php'
    boundaries['session_warm_read'] = 'SessionWarmReadTest.php'
    boundaries['status_hook_recovery'] = 'StatusHookRecoveryTest.php'
    boundaries['streamed_json_rows'] = 'StreamedJsonRowTest.php'
    with tempfile.TemporaryDirectory(prefix='sf-http-foundation-') as temporary:
        directory = Path(temporary)
        common_ini, native_ini = directory/'common', directory/'native'
        common_ini.mkdir()
        native_ini.mkdir()
        if args.redis_extension:
            redis_extension = args.redis_extension.resolve(strict=True)
            (common_ini/'redis.ini').write_text(f'extension="{redis_extension}"\n')
        if args.memcached_extension:
            memcached_extension = args.memcached_extension.resolve(strict=True)
            (common_ini/'memcached.ini').write_text(f'extension="{memcached_extension}"\n')
        if args.mongodb_extension:
            mongodb_extension = args.mongodb_extension.resolve(strict=True)
            (common_ini/'mongodb.ini').write_text(f'extension="{mongodb_extension}"\n')
        (native_ini/'symfony_rust.ini').write_text(f'extension="{extension}"\n')
        base_env = dict(os.environ)
        base_env['SYMFONY_RUST_TEST_EXTENSION'] = str(extension)
        base_env['PHP_INI_SCAN_DIR'] = base_env.get('PHP_INI_SCAN_DIR', '')+os.pathsep+str(common_ini)
        probe_code = "echo json_encode(['php' => PHP_VERSION, 'extensions' => get_loaded_extensions(), 'native' => extension_loaded('symfony_rust')]);"
        environment = json.loads(subprocess.check_output([php, '-r', probe_code], env=base_env, text=True))
        required = {'memcached', 'mongodb', 'redis', 'pdo_sqlite', 'sockets', 'curl', 'fileinfo', 'session'}
        features = {name.lower() for name in environment['extensions']}
        missing = required-features
        if missing or environment['native'] or not environment['php'].startswith('8.5.'):
            raise RuntimeError(f'Invalid PHP reference environment: missing={missing!r}, environment={environment!r}')
        ledger = json.loads((root/'rust/http-foundation-skips.json').read_text())
        expected_skips = {(row['class'], row['test']) for row in ledger if row['requires'] not in features}
        with mongodb_service(php, mongodb_server, base_env.get('MONGODB_URI'), directory, base_env) as mongodb_uri, private_redis(redis_server, redis_cli, directory) as address:
            base_env.update(REDIS_HOST=address, REDIS_CLUSTER_HOSTS=address, MONGODB_URI=mongodb_uri)
            print('MongoDB service is ready for the unchanged session handler tests', flush=True)
            redis_probe = '$r = new RedisArray([$argv[1]]); $ok = $r->set("sf-runner-probe", "ready") && "ready" === $r->get("sf-runner-probe"); $r->del("sf-runner-probe"); exit($ok ? 0 : 1);'
            print('Private Redis and RedisArray endpoint: '+address, flush=True)
            subprocess.run([php, '-r', redis_probe, address], env=base_env, check=True)
            results = {}
            for mode in ('php', 'rust'):
                env = dict(base_env)
                if mode == 'rust':
                    env['PHP_INI_SCAN_DIR'] += os.pathsep+str(native_ini)
                actual = json.loads(subprocess.check_output([php, '-r', probe_code], env=env, text=True))
                if actual['native'] != (mode == 'rust') or set(actual['extensions'])-{'symfony_rust'} != set(environment['extensions']):
                    raise RuntimeError('Backend or extension environment differs: '+mode)

                def run(suite):
                    report = reports/f'{mode}-HttpFoundation-{suite}.xml'
                    report.unlink(missing_ok=True)
                    command = [php, str(root/'vendor/bin/phpunit'), '--bootstrap', str(root/'vendor/autoload.php'), '--colors=never', '--fail-on-empty-test-suite', '--fail-on-warning', '--fail-on-risky', '--fail-on-deprecation', '--fail-on-phpunit-deprecation', '--log-junit', str(report)]
                    if suite == 'upstream':
                        command += ['--configuration', str(root/'src/Symfony/Component/HttpFoundation/phpunit.xml.dist')]
                    else:
                        command += ['--no-configuration', str(root/'rust/tests'/boundaries[suite])]
                    label = f'HttpFoundation: {mode}, {suite}; PHP {actual["php"]}'
                    run_phpunit(command, root, env, label, args.workers > 1)
                    return read_results(report, expected_skips if suite == 'upstream' else set())

                print(f'Running HttpFoundation with {args.workers} worker(s) for {mode}', flush=True)
                results[mode] = run_suites(('upstream', *boundaries), run, args.workers)
                subprocess.run(guard, cwd=root, check=True)
            for suite in ('upstream', *boundaries):
                if results['php'][suite] != results['rust'][suite]:
                    raise RuntimeError('PHP/native identities, assertions, skips or totals differ: '+suite)
                tests, assertions, skipped = results['php'][suite][0]
                print(f'MATCH: HttpFoundation {suite}: {tests} tests, {assertions} assertions, {skipped} inventoried upstream skips')
            report_comparison(results['php'])
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, RuntimeError, ValueError, KeyError, ET.ParseError, subprocess.SubprocessError) as error:
        print('HttpFoundation gate failed: '+str(error), file=sys.stderr)
        sys.exit(1)
