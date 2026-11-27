<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('DHS_API_REQUEST',true);require dirname(__DIR__).'/config.php';
$path=$argv[1]??'';$write=in_array('--apply',$argv,true);
if(!is_file($path)){fwrite(STDERR,"Aufruf: php events/import_places.php /pfad/orte.csv [--apply]\nCSV: postcode,city,latitude,longitude (UTF-8, Komma)\n");exit(1);}
$f=fopen($path,'rb');$header=fgetcsv($f,0,',','"','');
if($header!==['postcode','city','latitude','longitude']){fwrite(STDERR,"Ungültiger CSV-Header.\n");exit(1);}
$rows=[];$seen=[];
while(($row=fgetcsv($f,0,',','"',''))!==false){if(count($row)!==4||!preg_match('/^\d{5}$/D',$row[0])||trim($row[1])===''||!is_numeric($row[2])||!is_numeric($row[3])||abs((float)$row[2])>90||abs((float)$row[3])>180||isset($seen[$row[0]])){fwrite(STDERR,'Ungültige oder doppelte PLZ in Zeile '.(count($rows)+2).PHP_EOL);exit(1);}$seen[$row[0]]=true;$rows[]=$row;}
fclose($f);
if($write){$db=getDb();$db->beginTransaction();try{$q=$db->prepare('INSERT INTO dhs_event_places (postcode,city,latitude,longitude) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE city=VALUES(city),latitude=VALUES(latitude),longitude=VALUES(longitude)');foreach($rows as $row)$q->execute($row);$db->commit();}catch(Throwable $e){$db->rollBack();fwrite(STDERR,"Import fehlgeschlagen.\n");exit(1);}}
echo count($rows).($write?' Orte importiert.':' gültige Orte; Vorschau, nichts gespeichert.').PHP_EOL;
