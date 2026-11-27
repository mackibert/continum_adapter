#!/usr/bin/env python3
"""Exercise the actual admin page and endpoints with an isolated config, never the real .env."""
import os
import re
import socket
import subprocess
import tempfile
import time
from pathlib import Path

base=Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='dhs-adapter-ui-',dir='/tmp') as tmp:
    root=Path(tmp)
    (root/'sessions').mkdir(mode=0o700)
    config=(base/'config.php').read_text()
    config=config.replace("'/data/app/vhosts/adapter/sessions'",repr(tmp+'/sessions'))
    begin=config.index('$parentEnvPath =')
    end=config.index('// Hilfsfunktion für Umgebungsvariablen',begin)
    config=config[:begin]+"$env = ['REST_ENABLED'=>'1','REST_MONITOR_DIR'=>"+repr(tmp+'/monitor')+"];\n"+config[end:]
    begin=config.index('function getDb(): PDO {')
    end=config.index('// KIS-Datenbankverbindung',begin)
    config=config[:begin]+"function getDb(): PDO { return new PDO('sqlite:"+tmp+"/fixture.sqlite'); }\n"+config[end:]
    (root/'config.php').write_text(config)
    page=(base/'adapter_services.php').read_text().replace('__DIR__',repr(str(base)))
    page=page.replace("require_once "+repr(str(base))+" . '/config.php';", "require_once "+repr(tmp+'/config.php')+";\n$_SESSION['admin_logged_in'] = ($_GET['test_role']??'admin') !== 'guest';\n$_SESSION['admin_role'] = ($_GET['test_role']??'admin');\n$_SESSION['admin_modules'] = [];\n")
    (root/'page.php').write_text(page)
    router="""<?php
if (PHP_SAPI!=='cli-server' || getenv('DHS_ADAPTER_HTTP_TEST')!=='1') exit;
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if (str_starts_with($path,'/rest/')) { require HTTP_ROUTER; exit; }
if ($path==='/adapter_services.php') { require PAGE; exit; }
if (in_array($path,['/assets/adapter-services/monitor.css','/assets/adapter-services/monitor.js'],true)) {
    header('Content-Type: '.(str_ends_with($path,'.css')?'text/css':'application/javascript'));
    readfile(BASE.$path); exit;
}
http_response_code(404);
""".replace('HTTP_ROUTER',repr(str(base/'tests/adapter/http_router.php'))).replace('PAGE',repr(tmp+'/page.php')).replace('BASE',repr(str(base)))
    (root/'router.php').write_text(router)
    env=dict(os.environ,DHS_ADAPTER_HTTP_TEST='1',DHS_ADAPTER_HTTP_DB=tmp+'/fixture.sqlite')
    env.pop('DHS_TEST_MYSQL_DSN',None)
    subprocess.run(['php','-r','require $argv[1]; fixture("sqlite:".getenv("DHS_ADAPTER_HTTP_DB"));',str(base/'tests/adapter/fixtures.php')],env=env,check=True)
    with socket.socket() as probe:
        probe.bind(('127.0.0.1',0));port=probe.getsockname()[1]
    with (root/'server.log').open('w') as log:
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(base),tmp+'/router.php'],env=env,stdout=log,stderr=log)
        try:
            time.sleep(.5)
            if server.poll() is not None: raise RuntimeError('Fixture server failed')
            result=subprocess.run(['node',str(base/'tests/adapter/ui_check.cjs'),f'http://127.0.0.1:{port}'])
            if result.returncode: print((root/'server.log').read_text())
            raise SystemExit(result.returncode)
        finally:
            server.terminate();server.wait(timeout=5)
