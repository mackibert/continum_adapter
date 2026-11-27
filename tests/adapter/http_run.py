#!/usr/bin/env python3
"""Start and stop a loopback PHP fixture; only synthetic data in a temporary DB."""
import os
import socket
import subprocess
import tempfile
import time
from pathlib import Path

base=Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='dhs-adapter-http-',dir='/tmp') as tmp:
    env=dict(os.environ,DHS_ADAPTER_HTTP_TEST='1',DHS_ADAPTER_HTTP_DB=tmp+'/fixture.sqlite')
    env.pop('DHS_TEST_MYSQL_DSN',None)
    with socket.socket() as probe:
        probe.bind(('127.0.0.1',0))
        port=probe.getsockname()[1]
    with open(tmp+'/server.log','w') as log:
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}',str(base/'tests/adapter/http_router.php')],env=env,stdout=log,stderr=log)
        try:
            time.sleep(.5)
            if server.poll() is not None:
                print(Path(tmp+'/server.log').read_text());raise SystemExit(1)
            result=subprocess.run(['python3',str(base/'tests/adapter/http_check.py'),f'http://127.0.0.1:{port}'])
            if result.returncode: print(Path(tmp+'/server.log').read_text())
            raise SystemExit(result.returncode)
        finally:
            server.terminate();server.wait(timeout=5)
