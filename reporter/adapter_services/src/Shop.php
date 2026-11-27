<?php
declare(strict_types=1);
namespace Dhs\Rest;
require_once dirname(__DIR__,2).'/lib/order_number_allocator.php';

final class Shop {
    public function __construct(private Store $s) {}
    public static function routes(): array {
        return array_fill_keys([
            'POST /shoppingsession/startsession','POST /shoppingsession','POST /shoppingsession_v2','POST /shoppingsession_v3','GET /shoppingsession',
            'GET /item','GET /item/grouped','GET /item/grouped_fk','POST /basket/add',
            'GET /basket/{basketid}','GET /basket/{basketid}/push/{itemid}','GET /basket/{basketid}/push/{itemid}/{imagebase}',
            'GET /basket/pull/{rowid}','GET /basket/remove/{rowid}','GET /basket/modify/{rowid}/{direction}','GET /basket/modify/{rowid}/amount/{amount}',
            'GET /basket/{sid}/complete',
        ],'Shop / Warenkorb');
    }
    private function sid(string $value): string {
        // Session identifiers are bearer capabilities; sequential order numbers are not sessions.
        if (!preg_match('/^[A-Za-z0-9,_-]{20,128}$/D',$value)) throw new ApiError(400,['error'=>'Ungültige Shop-Session.']);
        return $value;
    }
    private function session(string $sid): array {
        $row=$this->s->one('SELECT * FROM shoppingsession WHERE sessionid = ? ORDER BY id DESC',[$this->sid($sid)]);
        if (!$row) throw new ApiError(404,['error'=>'Shop-Session nicht vorhanden.']);
        return $row;
    }
    private function open(string $sid): array {
        $this->s->lock('shop:'.hash('sha256',$sid));
        if ($this->s->one('SELECT * FROM adapter_order_receipts WHERE session_hash = ?',[hash('sha256',$sid)])) throw new ApiError(409,['error'=>'Bestellung bereits abgeschlossen.']);
        return $this->session($sid);
    }
    public function handle(Request $r,array $p): Response {
        if ($r->path==='/shoppingsession/startsession') {
            $body=json_decode($r->body,true); $sid=$this->sid(is_string($body)?$body:$r->body);
            return $this->s->transaction(function() use($sid) {
                $this->s->lock('shop:'.hash('sha256',$sid));
                if (!$this->s->one('SELECT id FROM shoppingsession WHERE sessionid = ?',[$sid])) $this->s->insert('shoppingsession',['sessionid'=>$sid,'status'=>'new']);
                return new Response();
            });
        }
        if ($r->method==='GET' && $r->path==='/shoppingsession') return new Response(200,$this->session((string)($r->query['sessionid']??'')));
        if ($r->method==='POST' && str_starts_with($r->path,'/shoppingsession')) {
            $data=$r->json(); $sid=$this->sid(Request::text($data,'sessionid'));
            if (!isset($data['user']) || !is_array($data['user'])) throw new ApiError(400,['error'=>'Benutzerdaten fehlen.']);
            $user=$data['user']; $allowed=explode(' ','salutation company department firstname lastname street streetno zipcode city country streetneu housenumberneu zipcodeneu cityneu countryneu email title paymentmode iban bic holder datenschutz newsletter');
            if (isset($user['housenumber'])) $user['streetno']=$user['housenumber'];
            $fields=[];
            foreach ($allowed as $key) if (isset($user[$key])) {
                if (!is_string($user[$key]) || strlen($user[$key])>255) throw new ApiError(400,['error'=>'Ungültige Adressdaten.']);
                $fields[$key]=$user[$key];
            }
            if (!$fields) throw new ApiError(400,['error'=>'Adressdaten fehlen.']);
            return $this->s->transaction(function() use($sid,$fields) {
                $row=$this->open($sid);
                $set=implode(',',array_map(static fn($k)=>'`'.$k.'` = ?',array_keys($fields)));
                $this->s->run('UPDATE shoppingsession SET '.$set.' WHERE id = ?',[...array_values($fields),$row['id']]);
                return new Response();
            });
        }
        if (str_starts_with($r->path,'/item')) return new Response(200,$this->catalog($r->path));
        if (str_ends_with($r->path,'/complete')) return $this->complete($this->sid($p['sid']));
        if ($r->path==='/basket/add' || isset($p['itemid'])) {
            $data=$r->path==='/basket/add'?$r->json():[];
            $sid=$this->sid($p['basketid']??(string)($data['sessionIdentifier']??''));
            $item=(string)($p['itemid']??$data['itemId']??$data['item_id']??'');
            $qty=$data['amount']??1;
            if (!is_int($qty) || $qty<1 || $qty>10000) throw new ApiError(400,['error'=>'Ungültige Menge.']);
            return $this->s->transaction(function() use($sid,$item,$qty,$p) {
                $this->open($sid); $catalog=$this->resolve($item);
                if (!$catalog) throw new ApiError(400,['error'=>'Artikel nicht vorhanden.']);
                $rows=$this->s->all('SELECT * FROM shopping_item WHERE session_identifier = ? AND item_id = ? ORDER BY id',[$sid,$item]);
                $total=$qty+array_sum(array_column($rows,'amount'));
                if ($total>10000) throw new ApiError(400,['error'=>'Menge zu groß.']);
                if ($rows) {
                    $this->s->run('UPDATE shopping_item SET amount = ? WHERE id = ?',[$total,$rows[0]['id']]);
                    foreach (array_slice($rows,1) as $row) $this->s->run('DELETE FROM shopping_item WHERE id = ?',[$row['id']]);
                } else {
                    $this->s->insert('shopping_item',['row_id'=>bin2hex(random_bytes(24)),'item_id'=>$item,'price'=>$catalog['price'],'shipping'=>$catalog['shipping']??0,'amount'=>$qty,'session_identifier'=>$sid,'imagebase'=>$p['imagebase']??'']);
                }
                return new Response();
            });
        }
        if (isset($p['rowid'])) {
            if (!preg_match('/^[a-f0-9]{48}$/D',$p['rowid'])) throw new ApiError(404,['error'=>'Warenkorbzeile nicht vorhanden.']);
            return $this->s->transaction(function() use($p,$r) {
                $row=$this->s->one('SELECT * FROM shopping_item WHERE row_id = ?',[$p['rowid']]);
                if (!$row) throw new ApiError(404,['error'=>'Warenkorbzeile nicht vorhanden.']);
                $this->open($row['session_identifier']);
                $row=$this->s->one('SELECT * FROM shopping_item WHERE row_id = ?',[$p['rowid']]);
                if (!$row) throw new ApiError(404,['error'=>'Warenkorbzeile nicht vorhanden.']);
                if (str_contains($r->path,'/remove/') || str_contains($r->path,'/pull/')) {
                    $this->s->run('DELETE FROM shopping_item WHERE id = ?',[$row['id']]); return new Response();
                }
                if (isset($p['amount'])) {
                    if (!ctype_digit($p['amount']) || (int)$p['amount']<1 || (int)$p['amount']>10000) throw new ApiError(400,['error'=>'Ungültige Menge.']);
                    $qty=(int)$p['amount'];
                } else {
                    if (!in_array($p['direction'],['plus','minus'],true)) throw new ApiError(400,['error'=>'Ungültige Richtung.']);
                    $qty=max(1,min(10000,(int)$row['amount']+($p['direction']==='plus'?1:-1)));
                }
                $this->s->run('UPDATE shopping_item SET amount = ? WHERE id = ?',[$qty,$row['id']]);
                return new Response(200,isset($p['amount'])?round((float)$row['price']*$qty,2):$qty);
            });
        }
        $sid=$this->sid($p['basketid']??''); $this->session($sid);
        $items=$this->items($sid);
        return new Response(200,['id'=>null,'userid'=>null,'items'=>$items,'anzahl'=>count($items),'status'=>null]);
    }
    public function resolve(string $id): ?array {
        foreach (['item_id','id'] as $key) foreach (['item','item_ap'] as $table) {
            $item=$this->s->one('SELECT * FROM '.$table.' WHERE '.$key.' = ?',[$id]);
            if ($item) return $item;
        }
        return null;
    }
    private function catalog(string $path): array {
        $table=$path==='/item/grouped_fk'?'item_ap':'item';
        $order=$path==='/item'?'name':($table==='item_ap'?'sorting,id':'category,id');
        $rows=$this->s->all('SELECT * FROM '.$table.' ORDER BY '.$order); $result=[];
        foreach ($rows as $row) {
            $out=[];
            foreach (explode(' ','id name description price type item_id imagename downloadfile metadescription category content freedownload imagebase pdfbase') as $key) $out[$key]=$row[$key]??'';
            foreach (['isPDF'=>'is_pdf','isBestellbar'=>'is_bestellbar','isSichtbar'=>'is_sichtbar'] as $key=>$column) $out[$key]=$row[$column]??$row[strtolower($key)]??'';
            $out['row_id']=''; $out['amount']=0; $out['price']=(float)$out['price'];
            $result[]=$out;
        }
        return $result;
    }
    private function items(string $sid): array {
        $items=[];
        foreach ($this->s->all('SELECT * FROM shopping_item WHERE session_identifier = ? ORDER BY id',[$sid]) as $row) {
            $item=$this->resolve($row['item_id']);
            if (!$item) throw new ApiError(409,['error'=>'Ein Artikel ist nicht mehr verfügbar.']);
            $image=$row['imagebase']??'';
            if ($image!=='' && !str_starts_with($image,'/')) $image='/'.$image;
            $items[]=['id'=>null,'row_id'=>$row['row_id'],'item_id'=>$row['item_id'],'name'=>$item['name'],'description'=>$item['description']??'','amount'=>(int)$row['amount'],'price'=>(float)$row['price'],'shipping'=>(float)$row['shipping'],'type'=>'','imagebase'=>'https://www.herzstiftung.de'.$image,'downloadfile'=>$item['downloadfile']??''];
        }
        return $items;
    }
    private function complete(string $sid): Response {
        // Reserve and commit before the positions/outbox transaction. Retries reuse the session number.
        $session=$this->session($sid);
        $number=(new \OrderNumberAllocator($this->s->db))->reserveSession((int)$session['id']);
        return $this->s->transaction(function() use($sid,$number) {
            $this->s->lock('shop:'.hash('sha256',$sid));
            if ($this->s->one('SELECT * FROM adapter_order_receipts WHERE session_hash = ?',[hash('sha256',$sid)])) return new Response();
            $se=$this->session($sid); $items=$this->items($sid);
            if (!$items) throw new ApiError(400,['error'=>'Warenkorb ist leer.']);
            foreach (['email','firstname','lastname','street','zipcode','city','country'] as $key) if (trim((string)($se[$key]??''))==='') throw new ApiError(400,['error'=>'Bestelladresse unvollständig.']);
            if (!filter_var($se['email'],FILTER_VALIDATE_EMAIL)) throw new ApiError(400,['error'=>'Ungültige E-Mail-Adresse.']);
            if (!in_array(strtolower((string)($se['datenschutz']??'')),['1','true','on','yes','ja'],true)) throw new ApiError(400,['error'=>'Datenschutzbestätigung fehlt.']);
            $mode=strtolower((string)($se['paymentmode']??''));
            if (!in_array($mode,['lastschrift','vorkasse','rechnung'],true)) throw new ApiError(400,['error'=>'Ungültige Zahlungsart.']);
            if ($mode==='lastschrift' && (trim((string)($se['iban']??''))==='' || trim((string)($se['holder']??''))==='')) throw new ApiError(400,['error'=>'Bankdaten fehlen.']);
            if ((int)$se['ordernumber']!==$number) throw new ApiError(409,['error'=>'Sessionreservierung wurde verändert.']);
            $ident=($mode==='lastschrift'?'E':($mode==='vorkasse'?'V':'B')).'2020-'.$number;
            $sum=0; $maxShipping=0; $html='<p>Vielen Dank für Ihre Bestellung '.$ident.'.</p><ul>';
            foreach ($items as $item) {
                $cents=(int)round($item['price']*100); $sum+=$cents*$item['amount']; $maxShipping=max($maxShipping,(int)round($item['shipping']*100));
                $row=['timestamp'=>date('Y-m-d H:i:s'),'identifikation'=>$ident,'medium'=>$item['item_id'],'mediumcodierung'=>$item['name'],'anrede'=>$se['salutation']??'','titel'=>$se['title']??'','vorname'=>$se['firstname'],'nachname'=>$se['lastname'],'adresszusatz'=>$se['department']??'','strasse'=>trim($se['street'].' '.($se['streetno']??'')),'plz'=>$se['zipcode'],'ort'=>$se['city'],'land'=>$se['country'],'email'=>$se['email'],'zahlungsmethode'=>strtoupper($se['paymentmode']),'konto'=>$mode==='lastschrift'?$se['iban']:'','kontoinhaber'=>$mode==='lastschrift'?$se['holder']:'','bank'=>'','blz'=>$se['bic']??'','mnr'=>'','betrag'=>$item['price'],'anzahlprivate'=>$item['amount'],'firmaprivat'=>$se['company']??'','weitere_bestellungen'=>'','bearbeitet'=>'','institution'=>''];
                $columns=$this->s->columns('z2');
                foreach (['street_alt'=>'streetneu','plz_alt'=>'zipcodeneu','ort_alt'=>'cityneu','land_alt'=>'countryneu'] as $target=>$from) if (in_array($target,$columns,true)) $row[$target]=$se[$from]??'';
                $this->s->insert('z2',$row);
                $html.='<li>'.$item['amount'].' × '.htmlspecialchars($item['name'],ENT_QUOTES,'UTF-8').'</li>';
            }
            $country=strtoupper($se['country']);
            $europe=['AT','BE','DK','FI','FR','GR','IR','IT','LU','NL','NO','PL','PO','RO','SE','SI','ES','HU'];
            $shipping=$country==='DE'?($maxShipping<300?280:380):(in_array($country,$europe,true)?($maxShipping<300?370:1350):($maxShipping<300?370:1650));
            $html.='</ul><p>Artikel: '.number_format($sum/100,2,',','.').' €<br>Versand: '.number_format($shipping/100,2,',','.').' €<br>Gesamt: '.number_format(($sum+$shipping)/100,2,',','.').' €</p>';
            $this->s->enqueue($se['email'],'Ihre Bestellung '.$ident,$html);
            $this->s->run('INSERT INTO adapter_order_receipts (session_hash,order_number,created_at) VALUES (?,?,?)',[hash('sha256',$sid),$ident,time()]);
            $this->s->run('UPDATE shoppingsession SET status = ?, ordernumber = ? WHERE id = ?',['completed',$number,$se['id']]);
            return new Response();
        });
    }
}
