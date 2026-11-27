<?php
declare(strict_types=1);
require __DIR__.'/run.php';
function csrfToken(): string {return 'fixture-csrf';}
function layoutStart(string $title,string $active='',string $module=''): void {
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><title>'.e($title).'</title><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"></head><body class="p-4">';
    ordersNavigation($active);
}
function layoutEnd(...$args): void {echo '<script>window.bootstrap={Modal:{getOrCreateInstance:()=>({show(){document.querySelectorAll(".modal").forEach(e=>{e.style.display="block";e.classList.add("show")})}})}};</script></body></html>';}
$source=file_get_contents(__DIR__.'/../../bestellungen.php');
$constants=substr($source,strpos($source,'const ORD_TABLE'),strpos($source,'$action =')-strpos($source,'const ORD_TABLE'));
eval($constants.substr($source,strpos($source,'function ordColLabel')));
set_error_handler(static function($level,$message,$file,$line){throw new RuntimeException($message.' in '.basename($file).':'.$line);});
$group=['identifikation'=>'A','idf_key'=>'A','first_id'=>1,'line_count'=>2,'vorname'=>'Test','nachname'=>'Beispiel','email'=>'test@example.invalid','mnr'=>'','total_betrag'=>28,'paid_line_count'=>0,'zahlungsmethode'=>'VORKASSE','medium'=>'Artikel','timestamp'=>'2026-10-19 12:00:00'];
$state=['status'=>'partial','sent'=>1,'total'=>2,'http'=>null,'label'=>'Teilweise bestätigt · 1/2'];
ob_start();renderOrdList([$group],['A'=>[['id'=>1,...$group,'betrag'=>28]]],['A'=>$state],1,1,1,'','id','DESC');$html=ob_get_clean();
file_put_contents('/tmp/orders-cleanup-list.html',$html);
$source=file_get_contents(__DIR__.'/../../orderstatus.php');
$a=strpos($source,'function osParseDate');$b=strpos($source,'// ── Eingaben');eval(substr($source,$a,$b-$a));
$from='2026-10-12';$to='2026-10-19';$q='';$page=1;$totalPages=1;$total=2;$error=null;
$rows=[];foreach(['A','B'] as $ident)$rows[]=['identifikation'=>$ident,'order_date'=>'2026-10-19','transmit_date'=>null,'status'=>'partial','transfer'=>$state,'http_code'=>null,'request_body'=>null,'response_body'=>null,'error_message'=>null];
ob_start();eval(substr($source,strpos($source,"layoutStart('BC-Übertragung'")));$html=ob_get_clean();file_put_contents('/tmp/orders-cleanup-transfer.html',$html);
echo "Overview and transfer templates rendered without PHP warnings.\n";
