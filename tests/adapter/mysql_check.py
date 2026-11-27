import os,subprocess,tempfile,time
from pathlib import Path
base=Path(__file__).resolve().parents[2]
with tempfile.TemporaryDirectory(prefix='dhs-adapter-mysql-',dir='/tmp') as tmp:
 datadir=tmp+'/data'; socket=tmp+'/mysql.sock'
 with open(tmp+'/server.log','w') as log:
  init=subprocess.run(['mariadb-install-db','--no-defaults','--datadir='+datadir,'--auth-root-authentication-method=normal','--skip-test-db'],stdout=log,stderr=log)
  if init.returncode: print(Path(tmp+'/server.log').read_text()[-2500:]); raise SystemExit(init.returncode)
  server=subprocess.Popen(['mariadbd','--no-defaults','--datadir='+datadir,'--socket='+socket,'--skip-networking','--pid-file='+tmp+'/pid','--log-error='+tmp+'/error.log'],stdout=log,stderr=log)
  try:
   for _ in range(100):
    if Path(socket).exists(): break
    if server.poll() is not None: break
    time.sleep(.1)
   create=subprocess.run(['mysql','--no-defaults','--socket='+socket,'-uroot','-e','CREATE DATABASE adapter_fixture_test'],capture_output=True,text=True)
   if create.returncode:
    print(create.stderr); print(Path(tmp+'/error.log').read_text()[-2500:] if Path(tmp+'/error.log').exists() else 'No server log');raise SystemExit(1)
   env=dict(os.environ,DHS_TEST_MYSQL_DSN='mysql:unix_socket='+socket+';dbname=adapter_fixture_test')
   result=subprocess.run(['php',str(base/'tests/adapter/run.php')],env=env)
   if result.returncode: raise SystemExit(result.returncode)
   parallel=subprocess.run(['php',str(base/'tests/adapter/concurrency.php')],env=env)
   raise SystemExit(parallel.returncode)
  finally:
   server.terminate();server.wait(timeout=15)
