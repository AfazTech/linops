<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use AfazTech\LinOps\ParallelPool;
use function Amp\delay;
function check(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
$created=0;$disposed=0;$active=0;$peak=0;$seen=[];
$pool=new ParallelPool(3,static function(int $id)use(&$created):object{$created++;return (object)['id'=>$id];},static function(object $lane)use(&$disposed):void{$disposed++;});
try{
    $results=iterator_to_array($pool->stream(['a'=>0.12,'b'=>0.01,'c'=>0.02,'d'=>0.01,'e'=>0.01],static function(object $lane,float $seconds,string $key)use(&$active,&$peak,&$seen):int{
        $active++;$peak=max($peak,$active);$seen[$key]=($seen[$key]??0)+1;
        try{delay($seconds);if($key==='c')throw new RuntimeException('SECRET');return $lane->id;}
        finally{$active--;}
    }));
    check($peak===3&&$created===3&&count($results)===5&&array_key_first($results)==='b','actual overlapping tasks and bounded lanes');
    check($results['c']['success']===false&&$results['c']['error']===RuntimeException::class&&max($seen)===1,'failure isolated, no replay');
    $stop=false;$scheduled=0;$results=[];
    foreach($pool->stream(range(1,20),static function()use(&$scheduled):int{$scheduled++;delay(0.01);return 1;},static function()use(&$stop):bool{return $stop;}) as $k=>$result){$results[$k]=$result;$stop=true;}
    check($scheduled===3&&count($results)===3&&$created===3,'stop scheduling drains in-flight tasks and reuses lanes');
    $early=$pool->stream(range(1,10),static function()use(&$active):int{$active++;try{delay(0.01);return 1;}finally{$active--;}});
    foreach($early as $result)break;
    unset($early);
    $pool->drain();
    check($active===0,'explicit drain after abandoned stream does not switch fibers in destructor');
    $early=$pool->stream(range(1,10),static function()use(&$active):int{$active++;try{delay(0.02);return 1;}finally{$active--;}});
    foreach($early as $result)break;
    unset($early);
    $res=iterator_to_array($pool->stream(['next'=>1],static function()use(&$active):int{if($active!==0)throw new RuntimeException('old lane still running');return 42;}));
    check($res['next']['success']&&$res['next']['value']===42,'new stream drains abandoned work before reusing lanes');
    try{
        foreach($pool->stream(range(1,10),static function()use(&$active):int{$active++;try{delay(0.02);return 1;}finally{$active--;}}) as $result)throw new LogicException('consumer stopped');
    }catch(LogicException $e){if($e->getMessage()!=='consumer stopped')throw $e;}
    $pool->drain();
    check($active===0,'consumer exception can safely drain pending tasks');
}finally{$pool->close();}
check($disposed===3,'all reusable lanes disposed');
