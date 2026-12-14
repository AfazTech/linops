<?php
declare(strict_types=1);
namespace AfazTech\LinOps\Command;

use Amp\DeferredFuture;
use Revolt\EventLoop;

/** Coalesces independent command requests in each event-loop wave. */
final class BatchCommandQueue
{
    private array $pending=[];
    private bool $scheduled=false;
    public function submit(string $key,array $commands,\Closure $dispatch):array
    {
        $future=new DeferredFuture();
        $this->pending[$key][]=['commands'=>$commands,'dispatch'=>$dispatch,'future'=>$future];
        if(!$this->scheduled){
            $this->scheduled=true;
            EventLoop::queue($this->flush(...));
        }
        return $future->getFuture()->await();
    }
    private function flush():void
    {
        $groups=$this->pending;$this->pending=[];$this->scheduled=false;
        foreach($groups as $requests){
            // Group by exact config and timeout. One worker IPC request, same SSH connection.
            $commands=[];
            foreach($requests as $request)array_push($commands,...$request['commands']);
            try{
                $results=($requests[0]['dispatch'])($commands);
                if(count($results)!==count($commands))throw new \RuntimeException('Incomplete batch response.');
                $offset=0;
                foreach($requests as $request){
                    $count=count($request['commands']);
                    $request['future']->complete(array_slice($results,$offset,$count));
                    $offset+=$count;
                }
            }catch(\Throwable $e){
                foreach($requests as $request)$request['future']->error($e);
            }
        }
    }
}
