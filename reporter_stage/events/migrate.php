<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
define('DHS_API_REQUEST',true);require dirname(__DIR__).'/config.php';
try{$db=getDb();foreach(explode(';',file_get_contents(__DIR__.'/schema.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);$columns=$db->query('SHOW COLUMNS FROM dhs_events')->fetchAll(PDO::FETCH_COLUMN);
if(!in_array('legacy_event_id',$columns,true)) $db->exec('ALTER TABLE dhs_events ADD COLUMN legacy_event_id VARCHAR(100) NULL UNIQUE');
echo "Veranstaltungstabellen eingerichtet. Bestehende event-Daten unverändert.\n";}
catch(Throwable $e){fwrite(STDERR,'Migration fehlgeschlagen: '.get_class($e)."\n");exit(1);}
