<?php
declare(strict_types=1);
namespace Dhs\Rest;
require_once dirname(__DIR__, 2).'/adapter_access.php';

final class Auth {
    public function __construct(private Store $store, private Jwt $jwt, private \Closure $memberCheck, private array $config = []) {}
    public static function cleanEmail(array $user): string { return explode('___',(string)$user['email'])[0]; }
    public static function memberNumber(array $user): string {
        $number=(string)($user['userid']??'');
        return ($number==='' || str_contains($number,'@'))?(string)($user['id']??''):$number;
    }
    public function eligible(array $user, string $kind = 'user'): void {
        if ($kind==='ba') {
            if (in_array(strtolower((string)($user['status']??'')),['blocked','inactive','gesperrt','deleted'],true)) throw new ApiError(403,['error'=>'Zugang gesperrt.']);
            return;
        }
        if (!in_array(strtolower((string)($user['status']??'')),['blocked','inactive','gesperrt','deleted'],true) && \adapterAccessAllowed($this->store->db, (string)($user['email']??''))) return;
        if (in_array(strtolower((string)($user['status']??'')),['blocked','inactive','gesperrt','kein mitglied','deleted'],true)) throw new ApiError(403,['error'=>'Zugang gesperrt.']);
        $result=($this->memberCheck)($user);
        if (($result['ok']??false)!==true) throw new ApiError(503,['error'=>'Mitgliedsprüfung derzeit nicht verfügbar.']);
        if (($result['allowed']??false)!==true) throw new ApiError(403,['error'=>'Kein gültiger Mitgliedszugang.']);
    }
    private function legacyPassword(string $input, string $stored): bool {
        if ($stored==='') return false;
        if ((password_get_info($stored)['algoName']??'unknown')!=='unknown') return password_verify($input,$stored);
        return ($this->config['legacy_password_login']??false) && hash_equals($stored,$input);
    }
    public function login(Request $r, string $kind = 'user'): Response {
        $data=$r->json();
        $identity=trim(Request::text($data,$kind==='ba'?'baid':'email'));
        $password=Request::text($data,'password',1024);
        $this->store->rate('login-ip:'.$r->ip,3000,900);
        $this->store->rate('login:'.$kind.':'.strtolower($identity),10,900);
        $users=$this->store->find($identity,$kind);
        if (count($users)!==1) throw new ApiError(401,['error'=>'Ungültige Zugangsdaten.']);
        $user=$users[0]; $subject=$this->store->subject($user,$kind);
        $credential=$this->store->credential($subject);
        if ($credential && !hash_equals($credential['principal'], $kind==='ba'?(string)$user['memberid']:(string)$user['email'])) throw new ApiError(401,['error'=>'Kontozuordnung geändert. Bitte Zugang neu einrichten.']);
        $valid=$credential?password_verify($password,$credential['password_hash']):$this->legacyPassword($password,(string)($user['password']??''));
        if (!$valid) throw new ApiError(401,['error'=>'Ungültige Zugangsdaten.']);
        $this->eligible($user,$kind);
        return $this->store->transaction(function() use($subject,$password,$user,$kind) {
            $this->store->saveInitialCredential($subject,password_hash($password,PASSWORD_DEFAULT));
            $current=$this->store->lockCredential($subject);
            // A simultaneous password reset must not issue a session for the old password.
            if (!password_verify($password,$current['password_hash'])) throw new ApiError(401,['error'=>'Ungültige Zugangsdaten.']);
            return new Response(200,['token'=>$this->issue($user,$kind)]);
        });
    }
    public function issue(array $user, string $kind = 'user'): string {
        $subject=$this->store->subject($user,$kind);
        $credential=$this->store->lockCredential($subject);
        $version=(int)($credential['version']??0);
        $claims=['sub'=>$kind==='ba'?(string)$user['memberid']:(string)$user['email'],'username'=>$kind==='ba'?(string)$user['memberid']:(string)$user['email'],'userid'=>(string)($user['access_token']??''),'hint'=>'dhs_adapter','subject'=>$subject,'kind'=>$kind,'version'=>$version];
        $token=$this->jwt->issue($claims); $parsed=$this->jwt->verify($token);
        $this->store->run('INSERT INTO adapter_sessions (token_hash,subject,version,expires_at) VALUES (?,?,?,?)',[hash('sha256',$token),$subject,$version,$parsed['exp']]);
        return $token;
    }
    public function current(Request $r, string $kind = 'user'): array {
        if (!preg_match('/^Bearer ([A-Za-z0-9_.-]+)$/D',$r->header('Authorization'),$m)) throw new ApiError(401,['error'=>'Anmeldung erforderlich.']);
        $claims=$this->jwt->verify($m[1]);
        $session=$this->store->one('SELECT * FROM adapter_sessions WHERE token_hash = ?',[hash('sha256',$m[1])]);
        if (!$session || $session['revoked_at']!==null || (int)$session['expires_at']<=time() || ($claims['kind']??'')!==$kind || ($claims['subject']??'')!==$session['subject']) throw new ApiError(401,['error'=>'Sitzung abgelaufen oder widerrufen.']);
        $credential=$this->store->credential($session['subject']);
        if ((int)$session['version']!==(int)($credential['version']??0)) throw new ApiError(401,['error'=>'Sitzung widerrufen.']);
        $user=$this->store->user($session['subject']);
        if (!$user || !hash_equals($claims['sub'],$kind==='ba'?(string)$user['memberid']:(string)$user['email'])) throw new ApiError(401,['error'=>'Benutzerzuordnung nicht mehr gültig.']);
        $this->eligible($user,$kind);
        return $user;
    }
    public function logout(Request $r): Response {
        if (!preg_match('/^Bearer (.+)$/D',$r->header('Authorization'),$m)) throw new ApiError(401,['error'=>'Anmeldung erforderlich.']);
        $this->jwt->verify($m[1]);
        $this->store->run('UPDATE adapter_sessions SET revoked_at = ? WHERE token_hash = ? AND revoked_at IS NULL',[time(),hash('sha256',$m[1])]);
        return new Response();
    }
    public static function view(array $user): array {
        $fields=['id','salutation','firstname','lastname','street','streetno','zipcode','city','birthdate','email','title','country','status','newsletter'];
        $out=array_intersect_key($user,array_flip($fields));
        $out['id']=(int)($user['uid']??$user['id']??0);
        $out['cleanEmail']=self::cleanEmail($user);
        $out['mitgliedsnummer']=self::memberNumber($user);
        foreach (['accountNonExpired','accountNonLocked','credentialsNonExpired','enabled'] as $flag) $out[$flag]=true;
        $out['authorities']=[];
        return $out;
    }
    public static function password(string $password): void {
        $errors=[]; $len=mb_strlen($password);
        if ($len<8) $errors[]='Das Kennwort ist zu kurz (mindestens 8 Zeichen)';
        if ($len>32) $errors[]='Das Kennwort ist zu lang (maximal 32 Zeichen)';
        if (!preg_match('/[0-9]/',$password)) $errors[]='Das Kennwort muss mindestens eine Zahl enthalten';
        if (!preg_match('/[a-zA-Z]/',$password)) $errors[]='Das Kennwort muss mindestens einen Buchstaben enthalten';
        if (!preg_match('/[()\[\]{}?!$§#%=*+~.,;:<>_\-]/u',$password)) $errors[]='Das Kennwort muss mindestens ein Sonderzeichen enthalten';
        if ($errors) throw new ApiError(400,$errors);
    }
    public function callback(string $url): string {
        $parts=parse_url($url);
        $allowed=$this->config['callback_origins']??[];
        $origin=isset($parts['scheme'],$parts['host'])?strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port'])?':'.$parts['port']:''):'';
        if (!in_array($origin,$allowed,true) || !in_array($parts['scheme']??'', ['http','https'],true) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/',$url)) throw new ApiError(400,['error'=>'Ungültige Rücksprungadresse.']);
        return $url;
    }
    public function requestReset(Request $r): Response {
        $data=$r->json(); $identity=trim(Request::text($data,'email'));
        $link=$this->callback(Request::text($data,'passwordResetLink',2048));
        if (!preg_match('/[?&]ott=$/D',$link)) throw new ApiError(400,['error'=>'Rücksprungadresse muss mit ott= enden.']);
        $this->store->rate('reset-ip:'.$r->ip,20,3600);
        $this->store->rate('reset:'.strtolower($identity),3,3600);
        $users=$this->store->find($identity);
        // No account enumeration and no token in HTTP response.
        if (count($users)===1) {
            $user=$users[0];
            $this->store->transaction(function() use($user,$link) {
                $subject=$this->store->subject($user);
                $token=$this->store->token($subject,'password_reset',1800);
                $url=htmlspecialchars($link.rawurlencode($token),ENT_QUOTES,'UTF-8');
                $this->store->enqueue(self::cleanEmail($user),'Passwort zurücksetzen','<p>Sie haben ein neues Passwort angefordert.</p><p><a href="'.$url.'">Passwort festlegen</a></p><p>Der Link ist 30 Minuten gültig und einmal verwendbar.</p>');
            });
        }
        return new Response();
    }
    public function changePassword(Request $r, ?string $purpose = null): Response {
        $subject = ''; $user = []; $token = '';
        if ($purpose===null) {
            $user=$this->current($r); $subject=$this->store->subject($user);
            $decoded=json_decode($r->body,true);
            $password=is_string($decoded)?$decoded:(is_array($decoded)?Request::text($decoded,'password',1024):$r->body);
        } else {
            $password=Request::text($r->json(),'password',1024);
            $this->store->rate('token-ip:'.$r->ip,30,900);
            $token=$r->header('OTT');
            if (!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new ApiError(404,['error'=>'Ungültiges Token.']);
        }
        self::password($password); $hash=password_hash($password,PASSWORD_DEFAULT);
        return $this->store->transaction(function() use($purpose,$subject,$user,$token,$hash) {
            if ($purpose!==null) {
                $subject=$this->store->consume($token,$purpose); $user=$this->store->user($subject);
                if (!$user) throw new ApiError(404,['error'=>'Benutzer nicht vorhanden.']);
                $this->eligible($user);
            }
            $this->store->changePassword($subject,$hash);
            $this->store->enqueue(self::cleanEmail($user),'Ihr Passwort wurde geändert','<p>Ihr Passwort wurde geändert. Falls Sie dies nicht veranlasst haben, kontaktieren Sie bitte die Herzstiftung.</p>');
            return $purpose===null?new Response():new Response(200,['token'=>$this->issue($user)]);
        });
    }
    public function ottLogin(Request $r): Response {
        $token=(string)($r->query['ott']??'');
        $this->store->rate('ott-ip:'.$r->ip,30,900);
        return $this->store->transaction(function() use($token) {
            $subject=$this->store->consume($token,'login'); $user=$this->store->user($subject);
            if (!$user) throw new ApiError(404,['error'=>'Benutzer nicht vorhanden.']);
            $this->eligible($user);
            return new Response(200,['token'=>$this->issue($user)]);
        });
    }
    public function letter(Request $r): Response {
        $data=$r->json(); $token=Request::text($data,'onetimetoken');
        $email=Request::text($data,'email'); $password=Request::text($data,'password',1024);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new ApiError(400,['error'=>'Ungültige E-Mail-Adresse.']);
        self::password($password); $this->store->rate('letter-ip:'.$r->ip,20,900);
        return $this->store->transaction(function() use($data,$token,$email,$password) {
            $subject=$this->store->consume($token,'letter'); $user=$this->store->user($subject);
            // Keep the documented legacy letter identifier (user.id).
            if (!$user || (string)$user['id']!==(string)($data['mitgliedsnummer']??'')) throw new ApiError(404,['error'=>'Ungültige Briefdaten.']);
            $this->eligible($user);
            if ($this->store->one('SELECT email FROM user WHERE email = ? AND `'.$this->store->key('user').'` <> ?',[$email,$user[$this->store->key('user')]])) throw new ApiError(409,['error'=>'E-Mail-Adresse bereits vergeben.']);
            $this->store->run('UPDATE user SET email = ? WHERE `'.$this->store->key('user').'` = ?',[$email,$user[$this->store->key('user')]]);
            $user['email']=$email;
            $this->store->changePassword($subject,password_hash($password,PASSWORD_DEFAULT));
            $this->store->enqueue($email,'Ihr Mitgliedszugang','<p>Ihr Mitgliedszugang wurde eingerichtet.</p>');
            return new Response(200,['token'=>$this->issue($user)]);
        });
    }
}
