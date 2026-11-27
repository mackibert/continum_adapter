<?php
namespace Drupal\dhs_adapter;

/** Opt-in, bounded diagnostics. Never logs raw requests, responses or secrets. */
final class LoginTrace {
  private static $file = null;
  private static $attempt = '';
  private static $component = '';
  public static function begin($email, $root, $component): void {
    self::$file=null;
    try {
      $email=strtolower(trim((string)$email));
      // Restrict path components; unusual but valid mailboxes use a digest directory.
      $directory=preg_match('/^[a-z0-9][a-z0-9._+@-]{0,253}$/D',$email) && filter_var($email,FILTER_VALIDATE_EMAIL)
        ? $email : 'unknown-'.substr(hash('sha256',$email),0,20);
      if (!$root || $root[0]!=='/') return;
      self::$attempt=bin2hex(random_bytes(12));
      self::$component=$component;
      $folder=rtrim($root,'/').'/'.$directory;
      if (is_link($root) || is_link($folder)) return;
      if (!is_dir($folder) && !@mkdir($folder,0700,true) && !is_dir($folder)) { error_log('LoginTrace: directory unavailable'); return; }
      $file=$folder.'/login-'.gmdate('Y-m-d').'.jsonl';
      if (is_link($file)) return;
      self::$file=$file;
      self::event('trace.started');
    } catch (\Throwable $e) { error_log('LoginTrace: initialization failed'); }
  }
  public static function event(string $step, array $data=[]): void {
    if (!self::$file) return;
    try {
      // Only explicitly supported metadata can enter the log.
      $allowed=['status','content_type','challenge','route','exception','token_present','profile_present','session_started','shop_sid_present','allowed','found','ok','response_kind','error_category','bytes','method'];
      $safe=[];
      foreach ($allowed as $key) if (isset($data[$key]) && is_scalar($data[$key])) $safe[$key]=is_string($data[$key])?substr($data[$key],0,160):$data[$key];
      $line=json_encode(['time'=>gmdate('c'),'attempt'=>self::$attempt,'component'=>self::$component,'step'=>$step,'data'=>$safe],JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)."\n";
      if (@file_put_contents(self::$file,$line,FILE_APPEND|LOCK_EX)===false) error_log('LoginTrace: write failed');
      else @chmod(self::$file,0600);
    } catch (\Throwable $e) { error_log('LoginTrace: write failed'); }
  }
  public static function response($response, string $route): void {
    if (!self::$file) return;
    try {
      if (!$response) { self::event('adapter.no_response',['route'=>$route]); return; }
      $type=strtolower(explode(';',$response->getHeaderLine('Content-Type'))[0]);
      $meta=['status'=>$response->getStatusCode(),'route'=>$route,'content_type'=>in_array($type,['application/json','text/html','text/plain'])?$type:'other','challenge'=>strtolower($response->getHeaderLine('cf-mitigated'))==='challenge'];
      $stream=$response->getBody();
      // Never consume an unseekable response or expose an arbitrary error body.
      if ($stream->isSeekable()) {
        $pos=$stream->tell();
        try { $stream->rewind(); $body=$stream->read(8192); } finally { $stream->seek($pos); }
        $json=json_decode($body,true);
        $meta['response_kind']=is_array($json)?'json':($type==='text/html'?'html':'text');
        if (is_array($json)) $meta['token_present']=isset($json['token']) && is_string($json['token']) && $json['token']!=='';
        $message=is_array($json)?($json['error']??$json['message']??''):$body;
        // Emit known categories only; responses can contain passwords or JWTs.
        $known=['Access denied'=>'access_denied','Bad credentials'=>'bad_credentials','Unauthorized'=>'unauthorized','Ungültige Zugangsdaten.'=>'invalid_credentials','Kein gültiger Mitgliedszugang.'=>'membership_denied','Zugang gesperrt.'=>'account_blocked'];
        $meta['error_category']=is_string($message)?($known[trim($message)]??'unclassified'):'unclassified';
      }
      self::event('adapter.response',$meta);
    } catch (\Throwable $e) { self::event('adapter.diagnostic_failed',['exception'=>get_class($e)]); }
  }
}
