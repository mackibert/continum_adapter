<?php
declare(strict_types=1);
namespace Dhs\Rest;

final class Application {
    public function __construct(private Store $store, private Auth $auth, private array $config = []) {}
    public static function routes(): array {
        return [
            'POST /users/login'=>'Mitglieder-Login', 'GET /users/login'=>'Shop-Login mit Rücksprung', 'POST /ba/login'=>'Beauftragten-Login',
            'POST /users/logout'=>'Abmeldung', 'GET /users/details'=>'Mitgliedsdaten', 'GET /users/details/quick'=>'Mitgliedsdaten',
            'POST /users/requestPasswordReset'=>'Passwortreset anfordern', 'POST /users/password'=>'Passwort ändern',
            'POST /users/password/token'=>'Passwortreset einlösen', 'POST /users/email'=>'E-Mail-Freischaltung',
            'POST /users/confirmFromLetter'=>'Brieffreischaltung', 'GET /users/login/ott'=>'Einmal-Anmeldung',
            'GET /users/mails'=>'Eigene Mails', 'GET /users/orders'=>'Eigene Bestellungen', 'GET /users/donations'=>'Eigene Spenden',
            'POST /users/changerequest'=>'Änderungswunsch', 'GET /ba/details'=>'Eigenes Beauftragtenprofil',
        ] + Shop::routes() + Consultation::routes();
    }
    public static function match(string $method, string $path): ?array {
        foreach (self::routes() as $route=>$label) {
            [$verb,$pattern]=explode(' ',$route,2);
            if ($method!==$verb) continue;
            $expected=explode('/',$pattern); $actual=explode('/',$path); $params=[];
            if (count($expected)!==count($actual)) continue;
            foreach ($expected as $i=>$part) {
                if (preg_match('/^\{(\w+)\}$/D',$part,$m)) {
                    if ($actual[$i]==='') continue 2;
                    $params[$m[1]]=rawurldecode($actual[$i]);
                } elseif ($part!==$actual[$i]) continue 2;
            }
            return [$route,$params];
        }
        return null;
    }
    public function handle(Request $r): Response {
        $match=self::match($r->method,$r->path);
        if (!$match) throw new ApiError(404,['error'=>'REST-Schnittstelle nicht vorhanden.']);
        [$key,$params]=$match;
        if (isset(Shop::routes()[$key])) return (new Shop($this->store))->handle($r,$params);
        if (isset(Consultation::routes()[$key])) return (new Consultation($this->store,$this->auth,$this->config['upload_dir']??''))->handle($r);
        switch ($key) {
            case 'POST /users/login': return $this->auth->login($r);
            case 'GET /users/login':
                $success=$this->auth->callback(Request::text($r->query,'callback',2048));
                $failure=$this->auth->callback(Request::text($r->query,'callback_fail',2048));
                $credentials=['email'=>Request::text($r->query,'email'),'password'=>Request::text($r->query,'password',1024)];
                try {
                    $login=$this->auth->login(new Request('POST','/users/login',$r->headers,json_encode($credentials,JSON_THROW_ON_ERROR),[],$r->ip));
                } catch (ApiError $e) {
                    if (!in_array($e->status,[401,403],true)) throw $e;
                    $response=new Response(308,null,['Location'=>$failure]);
                    $response->monitorOutcome='failure';
                    return $response;
                }
                $separator=str_contains($success,'?')?'&':'?';
                return new Response(308,null,['Location'=>$success.$separator.'token='.rawurlencode($login->body['token'])]);
            case 'POST /ba/login': return $this->auth->login($r,'ba');
            case 'POST /users/logout': return $this->auth->logout($r);
            case 'GET /users/details': case 'GET /users/details/quick': return new Response(200,Auth::view($this->auth->current($r)));
            case 'POST /users/requestPasswordReset': return $this->auth->requestReset($r);
            case 'POST /users/password': return $this->auth->changePassword($r);
            case 'POST /users/password/token': return $this->auth->changePassword($r,'password_reset');
            case 'POST /users/email': return $this->auth->changePassword($r,'registration');
            case 'POST /users/confirmFromLetter': return $this->auth->letter($r);
            case 'GET /users/login/ott': return $this->auth->ottLogin($r);
            case 'GET /users/orders': return $this->orders($r);
            case 'GET /users/donations': return $this->donations($r);
            case 'GET /users/mails': return $this->mails($r);
            case 'POST /users/changerequest': return $this->changeRequest($r);
            case 'GET /ba/details':
                $user=$this->auth->current($r,'ba');
                $view=[];
                foreach (explode(' ','addressaddition city country email fax firstname lastname maincontact memberid mobile phone salutation street title zipcode') as $field) $view[$field]=(string)($user[$field]??'');
                $view['lksk']=$this->store->all('SELECT kreis,sitz FROM lksk WHERE b_nr = ? OR memberid = ? OR b_nr = ? OR memberid = ?',[(string)($user['baid']??''),(string)($user['baid']??''),$user['memberid'],$user['memberid']]);
                return new Response(200,$view);
        }
        throw new \LogicException('Route without handler');
    }
    private function orders(Request $r): Response {
        $user=$this->auth->current($r);
        $rows=$this->store->all("SELECT * FROM z2 WHERE email = ? AND identifikation IS NOT NULL AND identifikation <> '' ORDER BY timestamp DESC, id DESC",[$user['email']]);
        $orders=[]; $totals=[];
        foreach ($rows as $row) {
            $id=(string)$row['identifikation'];
            if (!isset($orders[$id])) {
                $orders[$id]=['date'=>$row['timestamp']??'','order_id'=>$id,'status'=>trim((string)($row['bearbeitet']??''))?:'in Bearbeitung','total'=>'0,00','items'=>[]];
                $totals[$id]=0;
            }
            $cents=(int)round((float)($row['betrag']??0)*100);
            $amount=(int)($row['anzahlprivate']??0);
            $orders[$id]['items'][]=['name'=>$row['mediumcodierung']??'','amount'=>(string)$amount,'price'=>number_format($cents/100,2,',','.')];
            $totals[$id]+=$cents*$amount;
        }
        foreach ($orders as $id=>&$order) $order['total']=number_format($totals[$id]/100,2,',','.');
        return new Response(200,array_values($orders));
    }
    private function mails(Request $r): Response {
        $user=$this->auth->current($r);
        $cols=$this->store->columns('mailer');
        $recipient=in_array('recipient',$cols,true)?'recipient':'address';
        $date=in_array('sent_at',$cols,true)?'sent_at':'timestamp';
        $rows=$this->store->all("SELECT * FROM mailer WHERE `$recipient` = ? ORDER BY `$date` DESC, id DESC",[$user['email']]);
        $items=[];
        foreach ($rows as $row) {
            $items[]=['date'=>$row[$date]??'','from'=>$row['from_email']??$row['from_name']??($this->config['mail_from']??''),'subject'=>$row['subject']??'','body'=>Mime::body((string)($row['content']??''),(string)($row['content_text']??''))];
        }
        return new Response(200,$items);
    }
    private function donations(Request $r): Response {
        $user=$this->auth->current($r);
        if (!$this->store->hasTable('reporter_transactions')) return new Response(200,[]);
        $rows=$this->store->all('SELECT transaction_id,amount,rhythm,receipt_status,created_at,raw_json FROM reporter_transactions WHERE LOWER(email) = LOWER(?) ORDER BY created_at DESC, id DESC',[$user['email']]);
        $items=[];
        foreach ($rows as $row) {
            $raw=json_decode((string)($row['raw_json']??''),true);
            $url=is_array($raw)?$this->receiptUrl($raw):'';
            $amount=trim((string)($row['amount']??''));
            if ($amount!=='' && is_numeric(str_replace(',','.',$amount))) $amount=number_format((float)str_replace(',','.',$amount),2,',','.');
            $items[]=[
                'transaction_id'=>(string)($row['transaction_id']??''),
                'amount'=>$amount,
                'rhythm'=>(string)($row['rhythm']??''),
                'date'=>(string)($row['created_at']??''),
                'receipt_status'=>(string)($row['receipt_status']??''),
                'receipt_url'=>$url,
            ];
        }
        return new Response(200,$items);
    }
    private function receiptUrl(array $data): string {
        foreach ($data as $key=>$value) {
            if (is_array($value)) {
                $nested=$this->receiptUrl($value);
                if ($nested!=='') return $nested;
                continue;
            }
            if (!is_string($value) || !preg_match('~^https://~i',$value)) continue;
            $name=strtolower((string)$key);
            if (str_contains($name,'receipt') || str_contains($name,'quittung') || str_contains($name,'bescheinigung')) return $value;
        }
        return '';
    }
    private function changeRequest(Request $r): Response {
        $user=$this->auth->current($r); $data=$r->json();
        $recipient=(string)($this->config['change_recipient']??'');
        if (!filter_var($recipient,FILTER_VALIDATE_EMAIL)) throw new ApiError(503,['error'=>'Empfänger für Änderungswünsche nicht eingerichtet.']);
        $subject=$this->store->subject($user); $this->store->rate('change:'.$subject,5,3600);
        $fields=['salutation','firstName','lastName','email','street','houseNumber','zipcode','city','country','birthdate','note'];
        $html='<p>Änderungswunsch des angemeldeten Mitglieds '.htmlspecialchars((string)($user['userid']??$user['id']),ENT_QUOTES,'UTF-8').'</p><dl>';
        foreach ($fields as $key) if (isset($data[$key])) {
            if (!is_string($data[$key]) || strlen($data[$key])>4000) throw new ApiError(400,['error'=>'Ungültiges Feld: '.$key]);
            $html.='<dt>'.$key.'</dt><dd>'.htmlspecialchars($data[$key],ENT_QUOTES,'UTF-8').'</dd>';
        }
        $this->store->enqueue($recipient,'Änderungswunsch Mitglied',$html.'</dl>');
        return new Response();
    }
}
