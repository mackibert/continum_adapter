<?php
require __DIR__.'/../../login_trace.php';
use Drupal\dhs_adapter\LoginTrace;
$root=sys_get_temp_dir().'/dhs-trace-test-'.bin2hex(random_bytes(6));
LoginTrace::begin(' TEST@example.test ',$root,'test');
LoginTrace::event('credentials.parsed',['password'=>'DO_NOT_LOG','token'=>'SECRET','ok'=>true]);
$stream=new class {
 public $pos=3;
 function isSeekable(){return true;}
 function tell(){return $this->pos;}
 function rewind(){$this->pos=0;}
 function read($n){$this->pos=99;return '{"token":"SECRET","password":"DO_NOT_LOG"}';}
 function seek($p){$this->pos=$p;}
};
$response=new class($stream) {
 function __construct(public $stream){}
 function getStatusCode(){return 200;}
 function getHeaderLine($name){return $name==='Content-Type'?'application/json':'';}
 function getBody(){return $this->stream;}
};
LoginTrace::response($response,'users/login');
$file=$root.'/test@example.test/login-'.gmdate('Y-m-d').'.jsonl';
$body=file_get_contents($file);
if (str_contains($body,'SECRET') || str_contains($body,'DO_NOT_LOG') || $stream->pos!==3) throw new RuntimeException('Secret disclosure or stream consumed');
$lines=array_map(fn($line)=>json_decode($line,true,512,JSON_THROW_ON_ERROR),file($file,FILE_IGNORE_NEW_LINES));
if(count($lines)!==3 || !$lines[2]['data']['token_present']) throw new RuntimeException('Missing events');
LoginTrace::begin('test@example.test','', 'disabled'); LoginTrace::event('disabled');
if(file_get_contents($file)!==$body) throw new RuntimeException('Disable failed');
unlink($file);rmdir(dirname($file));rmdir($root);
echo "Login trace checks passed: append, metadata, secret exclusion, stream position and opt-out.\n";
