from contextlib import contextmanager
import socket
import subprocess
import time


def ping(php, uri, env):
    code = "$manager = new MongoDB\\Driver\\Manager($argv[1], ['serverSelectionTimeoutMS' => 500, 'connectTimeoutMS' => 500]); $manager->executeCommand('admin', new MongoDB\\Driver\\Command(['ping' => 1]));"
    subprocess.run([php, '-r', code, uri], env=env, check=True, capture_output=True, timeout=3)


@contextmanager
def mongodb_service(php, executable, uri, directory, env):
    if not executable:
        if not uri:
            raise RuntimeError('MongoDB requires --mongodb-server or a dedicated MONGODB_URI')
        try:
            ping(php, uri, env)
        except (subprocess.CalledProcessError, subprocess.TimeoutExpired) as error:
            raise RuntimeError('MongoDB readiness failed for MONGODB_URI') from error
        yield uri
        return

    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        port = listener.getsockname()[1]
    uri = f'mongodb://127.0.0.1:{port}/?directConnection=true'
    data = directory/'mongodb-data'
    data.mkdir()
    log_path = directory/'mongodb.log'
    command = [executable, '--bind_ip', '127.0.0.1', '--port', str(port), '--dbpath', str(data), '--nounixsocket', '--quiet', '--wiredTigerCacheSizeGB', '0.25', '--setParameter', 'diagnosticDataCollectionEnabled=false']
    with log_path.open('w') as log:
        server = subprocess.Popen(command, stdout=log, stderr=subprocess.STDOUT)
        try:
            deadline = time.monotonic()+30
            while time.monotonic() < deadline:
                if server.poll() is not None:
                    raise RuntimeError('Private MongoDB exited: '+log_path.read_text()[-4000:])
                try:
                    ping(php, uri, env)
                    break
                except (subprocess.CalledProcessError, subprocess.TimeoutExpired):
                    time.sleep(.05)
            else:
                raise RuntimeError('Private MongoDB readiness failed: '+log_path.read_text()[-4000:])
            yield uri
        finally:
            if server.poll() is None:
                server.terminate()
                try:
                    server.wait(timeout=10)
                except subprocess.TimeoutExpired:
                    server.kill()
                    server.wait(timeout=5)
