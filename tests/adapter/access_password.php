<?php
require __DIR__.'/../../adapter_access.php';
$db=new PDO('sqlite::memory:');
$db->exec('CREATE TABLE user (email TEXT, password TEXT)');
$q=$db->prepare('INSERT INTO user VALUES (?,?)');
foreach ([['a@example.test',null],['b@example.test',''],['c@example.test','existing'],['d@example.test',' ']] as $row) $q->execute($row);
foreach (['a','b','c','d'] as $name) adapterAccessInitializePassword($db,$name.'@example.test');
$rows=$db->query('SELECT password FROM user ORDER BY email')->fetchAll(PDO::FETCH_COLUMN);
if ($rows!==['oxQWRtaW','oxQWRtaW','existing',' ']) throw new RuntimeException('Password initialization failed');
if(adapterAccessInitializePassword($db,'a@example.test')!==0) throw new RuntimeException('Existing password changed');
echo "Password initialization checks passed.\n";
