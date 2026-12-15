<?php
declare(strict_types=1);

namespace AfazTech\LinOps;

use function Amp\async;
use function Amp\Future\awaitAny;

/**
 * Bounded, reusable independent worker lanes. A lane owns its own resource
 * (e.g. a LinOps instance/SSH worker); do not return a shared instance
 * from the factory. A task is executed at most once.
 */
final class ParallelPool
{
    private array $lanes=[];
    private bool $active=false;
    private bool $closed=false;

    /** @param \Closure(int): mixed $factory
     *  @param (\Closure(mixed): void)|null $dispose */
    public function __construct(
        private readonly int $concurrency,
        private readonly \Closure $factory,
        private readonly ?\Closure $dispose=null,
    ) {
        if($concurrency<1||$concurrency>50)throw new \InvalidArgumentException('Concurrency must be between 1 and 50.');
    }

    /**
     * Yield keyed results in completion order. At most concurrency tasks are
     * in flight. Cancellation stops scheduling, but already-started tasks drain.
     * Each result includes a safe error type rather than a raw exception message.
     * Call close() after the last stream; lanes are retained between streams.
     *
     * @param array $items
     * @param callable(mixed,mixed,int|string): mixed $operation
     * @param (callable():bool)|null $shouldStop
     * @return \Generator<int|string,array{success:bool,value:mixed,error:?string,duration_ms:int}>
     */
    public function stream(array $items,callable $operation,?callable $shouldStop=null):\Generator
    {
        if($this->active||$this->closed)throw new \LogicException('Pool is already active or closed.');
        $this->active=true;
        $keys=array_keys($items);$next=0;$pending=[];
        $launch=function(int $lane)use(&$next,$keys,$items,$operation,$shouldStop,&$pending):void{
            if($next>=count($keys)||($shouldStop!==null&&$shouldStop()))return;
            $key=$keys[$next++];
            $pending[$lane]=['key'=>$key,'future'=>async(function()use($lane,$key,$items,$operation):array{
                $start=hrtime(true);
                try{
                    if(!array_key_exists($lane,$this->lanes))$this->lanes[$lane]=($this->factory)($lane);
                    $result=['success'=>true,'value'=>$operation($this->lanes[$lane],$items[$key],$key),'error'=>null];
                }catch(\Throwable $error){
                    $result=['success'=>false,'value'=>null,'error'=>$error::class];
                }
                return $result+['duration_ms'=>(int)((hrtime(true)-$start)/1000000)];
            })];
        };
        try{
            for($lane=0;$lane<$this->concurrency;$lane++)$launch($lane);
            while($pending!==[]){
                $ready=null;
                foreach($pending as $lane=>$task)if($task['future']->isComplete()){$ready=$lane;break;}
                if($ready===null){awaitAny(array_column($pending,'future'));continue;}
                $task=$pending[$ready];unset($pending[$ready]);
                $result=$task['future']->await();
                // Refill only when consumer resumes, so a cancellation requested
                // while processing a result is observed before another dispatch.
                yield $task['key']=>$result;
                $launch($ready);
            }
        }finally{
            // A consumer may break or throw. Do not close connections under
            // in-flight work, or allow another stream until all tasks settle.
            try{foreach($pending as $task)$task['future']->await();}
            finally{$this->active=false;}
        }
    }

    public function close():void
    {
        if($this->active)throw new \LogicException('Drain the active stream before closing the pool.');
        if($this->closed)return;
        $this->closed=true;$lanes=$this->lanes;$this->lanes=[];
        $first=null;
        if($this->dispose!==null)foreach($lanes as $lane){
            try{($this->dispose)($lane);}catch(\Throwable $e){$first??=$e;}
        }
        if($first!==null)throw $first;
    }
}
