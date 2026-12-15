<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use AfazTech\LinOps\{ServerConfig};
use AfazTech\LinOps\Exception\WorkerException;
use AfazTech\LinOps\Transport\WorkerPoolTransport;
use Amp\Sync\LocalSemaphore;
use function Amp\async;
use function Amp\delay;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$script=tempnam(sys_get_temp_dir(),'linops-worker-fixture-');
file_put_contents($script, <<<'WORKER'
<?php
while(($line=fgets(STDIN))!==false){
    $p=json_decode($line,true);
    if(($p['type']??'')==='close')break;
    $cmd=$p['commands'][0]??'';
    if($cmd==='slow')usleep(250000);
    if($cmd==='broken'){echo "invalid\n";fflush(STDOUT);continue;}
    if($cmd==='remote-error'){echo json_encode(['ok'=>false,'errorType'=>'AfazTech\\LinOps\\Exception\\AuthenticationException','error'=>'fixture failure'])."\n";fflush(STDOUT);continue;}
    echo json_encode(['ok'=>true,'results'=>[['command'=>$cmd,'success'=>true,'stdout'=>(string)getmypid(),'exitCode'=>0]]])."\n";fflush(STDOUT);
}
WORKER);
try{
    $a=new ServerConfig(host:'a.example',password:'fixture');
    $b=new ServerConfig(host:'b.example',password:'fixture');
    $pool=new WorkerPoolTransport(maxWorkers:2,workerScript:$script,semaphore:new LocalSemaphore(2),queueTimeout:.1);
    $first=async(fn()=>$pool->execute($a,['slow']));
    delay(.02);
    $waiting=async(function()use($pool,$a){try{$pool->execute($a,['wait']);return null;}catch(WorkerException $e){return $e;}});
    $other=async(fn()=>$pool->execute($b,['fast']));
    check($other->await()[0]->success,'same-key waiter does not block unrelated connection');
    $e=$waiting->await();check($e instanceof WorkerException&&$e->phase==='queue'&&$e->failure==='queue_timeout','queue timeout distinct from execution');
    check($first->await()[0]->success,'queue timeout does not kill active request');
    $before=$pool->execute($a,['fast'])[0]->stdout;
    try{$pool->execute($a,['broken']);throw new RuntimeException('expected invalid response');}
    catch(WorkerException $e){check($e->failure==='invalid_response'&&$e->phase==='execution','malformed response classified');}
    check($pool->execute($a,['fast'])[0]->stdout!==$before,'invalid worker replaced');
    try{$pool->execute($a,['remote-error']);throw new RuntimeException('expected worker error');}
    catch(WorkerException $e){check($e->remoteType==='AfazTech\\LinOps\\Exception\\AuthenticationException'&&$e->executionMs!==null,'remote exception type preserved');}
    check($pool->execute($a,['fast'])[0]->success,'locks released after worker failure');
    $pool->closeAll();
}finally{unlink($script);}
