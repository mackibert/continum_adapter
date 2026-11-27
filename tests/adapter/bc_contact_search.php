<?php
require __DIR__.'/../../bc_contact_search.php';
$filters=[];
$r=bcContactSearch("O'Neil",'all',function($filter) use (&$filters) { $filters[]=$filter; return [['no'=>'123','name'=>'Example']]; });
if(count($r['records'])!==1 || count($filters)!==7 || !str_contains($filters[0],"O''Neil")) throw new RuntimeException('Search mapping/deduplication/escaping');
$r=bcContactSearch('x','email',function(){throw new RuntimeException('Unavailable');});
if($r['ok'] || !$r['partial']) throw new RuntimeException('Failure handling');
$r=bcContactSearch('x','all',fn()=>array_map(fn($i)=>['no'=>(string)$i],range(1,30)));
if(count($r['records'])!==25 || !$r['partial']) throw new RuntimeException('Limit');
$r=bcContactSearch('x','status',function(){throw new RuntimeException('Must not run');});
if($r['records']!==[]) throw new RuntimeException('Field whitelist');
echo "BC search tests passed.\n";
