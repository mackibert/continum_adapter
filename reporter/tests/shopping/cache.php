<?php
declare(strict_types=1);
require_once __DIR__.'/audit.php';
require_once __DIR__.'/../../lib/shopping_audit_job.php';

$job=ShoppingAuditJob::create('cache-test',['sessions'=>1,'items'=>1,'z2'=>1,'max_session'=>1,'max_item'=>1]);
$path=(new ReflectionProperty($job,'path'))->getValue($job);
$commit=new ReflectionMethod($job,'commit');
$r=ShoppingAudit::assess([sessionRow()],[itemRow()],[orderRow()]);
$s=$job->state();
$s['done']=true; $s['coverage']=true; $s['sessions']=1; $s['items']=1;
$s['covered']=1; $s['states']['ok']=1;

// A killed writer can leave files for the next chunk, but no commit marker.
file_put_contents($path.'/1.rows','incomplete');
file_put_contents($path.'/1.index','not json');
check($job->state()['chunks']===0,'Uncommitted chunk is not visible');
check($job->detail('session',1)===null,'Uncommitted detail is not visible');
$commit->invoke($job,$s,[['record'=>$r,'search'=>'muster äpfel % literal']]);
$reopened=ShoppingAuditJob::open($job->id,'cache-test');
check($reopened->state()['chunks']===1,'Atomic commit published');
check($reopened->report('ÄPFEL','ok',1)['matched']===1,'Unicode literal search');
check($reopened->report('%','',1)['matched']===1,'Percent is literal');
check($reopened->report('','issues',1)['matched']===0,'Issue filter');
check($reopened->report('','',2)['rows']===[],'Page outside results');
check($reopened->detail('session',1)===$r,'Record offsets retrieve exact JSON');
check($reopened->detail('item',1)===null,'Kind distinguishes records');
check((fileperms($path)&0777)===0700,'Job directory is private');
check((fileperms($path.'/1.rows')&0777)===0600,'Results are private');

$denied=false;
try { ShoppingAuditJob::open($job->id,'wrong-owner'); } catch (RuntimeException) { $denied=true; }
check($denied,'Wrong session rejected');
$denied=false;
try { ShoppingAuditJob::open('../state','cache-test'); } catch (RuntimeException) { $denied=true; }
check($denied,'Path traversal rejected');
$lock=fopen($path.'/lock','r+'); flock($lock,LOCK_EX);
$audit=(new ReflectionClass(ShoppingAudit::class))->newInstanceWithoutConstructor();
$blocked=false;
try { $job->advance($audit); } catch (RuntimeException $e) { $blocked=str_contains($e->getMessage(),'bereits'); }
check($blocked,'Concurrent writer rejected immediately');
flock($lock,LOCK_UN); fclose($lock);
check($job->advance($audit)===$job->state(),'Completed job never queries source');

// Another uncommitted chunk must not affect reports from the committed state.
file_put_contents($path.'/2.index','broken');
check($job->report('','',1)['matched']===1,'Read ignores incomplete next chunk');
$s=$job->state(); $s['created']=time()-ShoppingAuditJob::TTL-1;
(new ReflectionMethod($job,'save'))->invoke($job,$s);
$expired=false;
try { ShoppingAuditJob::open($job->id,'cache-test'); } catch (RuntimeException) { $expired=true; }
check($expired,'Expired report rejected');
foreach (glob($path.'/*') as $file) unlink($file);
rmdir($path);
echo "File cache checks passed; $checks checks including assessment suite. No database connection used.\n";

$direct=ShoppingAuditJob::forSession('cache-single',$r);
check($direct->state()['done'] && $direct->state()['counts']['single_session'],'Single session uses complete scoped job');
$masked=$direct->detail('session',$r['id']);
check($masked!==null && $direct->report('','',1)['matched']===1,'Exact session remains available through shared details');
foreach ($masked['sessions'] as $head) if (!empty($head['iban'])) check(str_starts_with($head['iban'],'•••• '),'Direct source masks bank fields');
echo "Single-session cache checks passed.\n";
