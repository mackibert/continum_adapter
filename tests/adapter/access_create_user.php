<?php
require __DIR__.'/../../adapter_access.php';
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE user (uid INTEGER PRIMARY KEY,id INTEGER UNIQUE,email TEXT,userid TEXT,username TEXT,password TEXT,access_token TEXT,onetimetoken TEXT,status TEXT,role TEXT,source TEXT,firstname TEXT,lastname TEXT,street TEXT,zipcode TEXT,city TEXT,timestamp TEXT)');
$lookup=fn()=>['firstname'=>'Example','mitgliedsnummer'=>'42'];
if(!adapterAccessEnsureUser($db,'test@example.test',$lookup)) throw new RuntimeException('Not created');
$row=$db->query('SELECT * FROM user')->fetch(PDO::FETCH_ASSOC);
if($row['password']!=='oxQWRtaW' || $row['id']!==42 || $row['firstname']!=='Example') throw new RuntimeException('Wrong defaults');
$db->exec("UPDATE user SET password='existing'");
if(adapterAccessEnsureUser($db,'TEST@example.test',$lookup)) throw new RuntimeException('Duplicate');
if($db->query('SELECT password FROM user')->fetchColumn()!=='existing') throw new RuntimeException('Password overwritten');
adapterAccessEnsureUser($db,'other@example.test',fn()=>[]);
if((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn()!==2) throw new RuntimeException('Fallback failed');
echo "User creation checks passed.\n";
