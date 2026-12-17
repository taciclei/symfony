from contextlib import ExitStack
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import Mock, patch

spec = importlib.util.spec_from_file_location('mongodb_service', Path(__file__).resolve().parents[1] / 'tools/mongodb_service.py')
service = importlib.util.module_from_spec(spec)
spec.loader.exec_module(service)
gate_spec = importlib.util.spec_from_file_location('mongodb_gate', Path(__file__).resolve().parents[1] / 'tools/test-http-foundation.py')
gate = importlib.util.module_from_spec(gate_spec)
gate_spec.loader.exec_module(gate)


class MongoDbServiceTest(unittest.TestCase):
    def setUp(self):
        self.stack = ExitStack()
        self.addCleanup(self.stack.close)
        self.directory = Path(self.stack.enter_context(tempfile.TemporaryDirectory()))
        self.process = Mock()
        self.process.poll.return_value = None
        self.start = self.stack.enter_context(patch.object(service.subprocess, 'Popen', return_value=self.process))
        self.probe = self.stack.enter_context(patch.object(service.subprocess, 'run'))
        self.stack.enter_context(patch.object(service.time, 'sleep'))

    def test_requires_an_explicit_server(self):
        with self.assertRaisesRegex(RuntimeError, 'MONGODB_URI'):
            with service.mongodb_service('php', None, '', self.directory, {}):
                self.fail('Missing service was accepted')
        self.start.assert_not_called()
        self.probe.assert_not_called()

    def test_component_gate_rejects_a_missing_mongodb_extension(self):
        extension = self.directory/'symfony_rust.so'
        extension.touch()
        environment = {'php': '8.5.6', 'native': False, 'extensions': ['memcached', 'redis', 'pdo_sqlite', 'sockets', 'curl', 'fileinfo', 'session']}
        with patch.dict(sys.modules, mongodb_service=service), patch.object(sys, 'argv', ['test-http-foundation.py', '--extension', str(extension)]), patch.object(gate.shutil, 'which', side_effect=lambda name: '/private/'+name), patch.object(gate.subprocess, 'check_output', return_value=json.dumps(environment)):
            with self.assertRaisesRegex(RuntimeError, "missing=\\{'mongodb'\\}"):
                gate.main()
        self.start.assert_not_called()

    def test_existing_endpoint_is_probed_without_starting_or_stopping_it(self):
        uri = 'mongodb://127.0.0.1:27018'
        env = {'PHP_INI_SCAN_DIR': 'private'}
        with service.mongodb_service('php', None, uri, self.directory, env) as actual:
            self.assertEqual(uri, actual)
        self.start.assert_not_called()
        self.process.terminate.assert_not_called()
        self.assertEqual(uri, self.probe.call_args.args[0][-1])
        self.assertIs(env, self.probe.call_args.kwargs['env'])
        self.assertTrue(self.probe.call_args.kwargs['check'])
        self.assertEqual(3, self.probe.call_args.kwargs['timeout'])

    def test_unavailable_existing_endpoint_is_not_silently_skipped(self):
        self.probe.side_effect = subprocess.CalledProcessError(1, ['php'])
        with self.assertRaisesRegex(RuntimeError, 'MongoDB readiness'):
            with service.mongodb_service('php', None, 'mongodb://127.0.0.1:1', self.directory, {}):
                self.fail('Unreachable service was accepted')
        self.assertEqual(1, self.probe.call_count)

    def test_private_server_overrides_inherited_uri_and_is_stopped(self):
        with service.mongodb_service('php', '/private/mongod', 'mongodb://unused', self.directory, {}) as uri:
            command = self.start.call_args.args[0]
            self.assertEqual('/private/mongod', command[0])
            self.assertEqual('127.0.0.1', command[command.index('--bind_ip')+1])
            self.assertEqual(str(self.directory/'mongodb-data'), command[command.index('--dbpath')+1])
            self.assertIn('--nounixsocket', command)
            self.assertIn('directConnection=true', uri)
            self.assertEqual('mongodb://127.0.0.1:'+command[command.index('--port')+1]+'/?directConnection=true', uri)
            self.assertEqual(uri, self.probe.call_args.args[0][-1])
            self.process.terminate.assert_not_called()
        self.process.terminate.assert_called_once()
        self.process.wait.assert_called_once_with(timeout=10)
        self.process.kill.assert_not_called()

    def test_private_server_is_stopped_when_the_test_body_raises(self):
        with self.assertRaisesRegex(ValueError, 'test failed'):
            with service.mongodb_service('php', '/private/mongod', None, self.directory, {}):
                raise ValueError('test failed')
        self.process.terminate.assert_called_once()
        self.process.wait.assert_called_once_with(timeout=10)

    def test_private_startup_retries_the_php_probe(self):
        self.probe.side_effect = [subprocess.TimeoutExpired(['php'], 3), subprocess.CalledProcessError(1, ['php']), None]
        with service.mongodb_service('php', '/private/mongod', None, self.directory, {}):
            self.assertEqual(3, self.probe.call_count)
        self.process.terminate.assert_called_once()

    def test_private_startup_exit_fails_before_running_tests(self):
        self.process.poll.return_value = 48
        with self.assertRaisesRegex(RuntimeError, 'MongoDB exited'):
            with service.mongodb_service('php', '/private/mongod', None, self.directory, {}):
                self.fail('Exited service was accepted')
        self.probe.assert_not_called()
        self.process.terminate.assert_not_called()

    def test_readiness_timeout_stops_the_server(self):
        with patch.object(service.time, 'monotonic', side_effect=[0, 31]):
            with self.assertRaisesRegex(RuntimeError, 'MongoDB readiness'):
                with service.mongodb_service('php', '/private/mongod', None, self.directory, {}):
                    self.fail('Unready service was accepted')
        self.probe.assert_not_called()
        self.process.terminate.assert_called_once()

    def test_shutdown_timeout_kills_and_reaps_only_the_private_process(self):
        self.process.wait.side_effect = [subprocess.TimeoutExpired(['mongod'], 10), 0]
        with service.mongodb_service('php', '/private/mongod', None, self.directory, {}):
            pass
        self.process.terminate.assert_called_once()
        self.process.kill.assert_called_once()
        self.assertEqual([10, 5], [call.kwargs['timeout'] for call in self.process.wait.call_args_list])
