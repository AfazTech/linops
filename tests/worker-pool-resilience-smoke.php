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
    if(in_array($p['type'],['sftp_list','sftp_read','sftp_upload','sftp_download'],true)){
        if(($p['remotePath']??'')==='/slow')usleep(600000);
        echo json_encode(['ok'=>true,'entries'=>[],'data'=>base64_encode('test'),'bytes'=>4])."\n";fflush(STDOUT);continue;
    }
    $cmd=$p['commands'][0]??'';
    if($cmd==='slow')usleep(500000);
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
    check(!$first->isComplete(),'queue timeout fires before active request completes');
    check($first->await()[0]->success,'queue timeout does not kill active request');
    $before=$pool->execute($a,['fast'])[0]->stdout;
    try{$pool->execute($a,['broken']);throw new RuntimeException('expected invalid response');}
    catch(WorkerException $e){check($e->failure==='invalid_response'&&$e->phase==='execution','malformed response classified');}
    check($pool->execute($a,['fast'])[0]->stdout!==$before,'invalid worker replaced');
    try{$pool->execute($a,['remote-error']);throw new RuntimeException('expected worker error');}
    catch(WorkerException $e){check($e->remoteType==='AfazTech\\LinOps\\Exception\\AuthenticationException'&&$e->executionMs!==null,'remote exception type preserved');}
    check($pool->execute($a,['fast'])[0]->success,'locks released after worker failure');
    $pool->closeAll();

    $pool=new WorkerPoolTransport(maxWorkers:4,workerScript:$script,sftpTimeout:.15);
    $workers=new ReflectionProperty($pool,'workers');
    for($round=0;$round<20;$round++){
        $tasks=[];
        for($i=0;$i<4;$i++){
            $config=new ServerConfig(host:"fixture-$round-$i",password:'fixture');
            $tasks[]=async(fn()=>$pool->execute($config,['fast']));
        }
        foreach(\Amp\Future\await($tasks) as $response)if(!$response[0]->success)throw new RuntimeException('worker request failed');
        if(count($workers->getValue($pool))>4)throw new RuntimeException('Worker capacity exceeded during concurrent replacement');
    }
    check(true,'concurrent spawn and eviction respect capacity across 80 requests');
    $pool->closeAll();

    $pool=new WorkerPoolTransport(maxWorkers:1,workerScript:$script,sftpTimeout:.15);
    $before=$pool->execute($a,['fast'])[0]->stdout;
    foreach(['listDirectory','readFile'] as $method){
        try{
            if($method==='listDirectory')$pool->listDirectory($a,'/slow');
            else $pool->readFile($a,'/slow',100);
            throw new RuntimeException('expected SFTP deadline');
        }catch(WorkerException $e){check($e->phase==='execution'&&$e->failure==='execution_timeout',"$method deadline classified");}
    }
    check($pool->listDirectory($a,'/fast')===[]&&$pool->readFile($a,'/fast',100)==='test','SFTP recovery after deadline');
    check(!$pool->upload($a,'/fixture','/slow')->success&&!$pool->download($a,'/slow','/fixture')->success,'optional transfer deadlines');
    check($pool->execute($a,['fast'])[0]->stdout!==$before,'timed-out worker not reused');
    $pool->closeAll();

    // Test both internally cancellable permits and legacy injected Amp permits.
    foreach([new \AfazTech\LinOps\Support\CancellableSemaphore(1),new LocalSemaphore(1)] as $sem){
        $held=$sem->acquire();
        $pool=new WorkerPoolTransport(maxWorkers:2,workerScript:$script,semaphore:$sem,queueTimeout:.1);
        $start=hrtime(true);
        try{
            $pool->execute($a,['fast']);
            throw new RuntimeException('expected shared semaphore timeout');
        }catch(WorkerException $e){
            check($e->failure==='queue_timeout'&&hrtime(true)-$start<1000000000,'shared semaphore queue timeout without release');
        }
        $held->release();
        check($pool->execute($a,['fast'])[0]->success,'abandoned semaphore waiter does not leak permit');
        $pool->closeAll();
    }

    // A worker that never reads stdin must not block cancellation on a large request.
    file_put_contents($script,'<?php sleep(10);');
    $pool=new WorkerPoolTransport(maxWorkers:1,workerScript:$script);
    $started=hrtime(true);
    try{
        $pool->execute($a,[str_repeat('x',2*1024*1024)],cancellation:new \Amp\TimeoutCancellation(.15));
        throw new RuntimeException('expected cancellation during write');
    }catch(\Amp\CancelledException){
        check(hrtime(true)-$started<2000000000,'backpressured IPC write is cancellable');
    }
    check(count($workers->getValue($pool))===0,'cancelled IPC worker removed');
    $pool->closeAll();
}finally{unlink($script);}
