<?php
declare(strict_types=1);
namespace AfazTech\LinOps\Tests\Unit;
use AfazTech\LinOps\Command\BatchCommandQueue;
use PHPUnit\Framework\TestCase;
use function Amp\async;
final class BatchCommandQueueTest extends TestCase
{
    public function testCoalescesIndependentRequests():void
    {
        $queue=new BatchCommandQueue();$calls=[];
        $dispatch=function(array $commands)use(&$calls):array{$calls[]=$commands;return array_map('strtoupper',$commands);};
        $a=async(fn()=>$queue->submit('same',['a','b'],$dispatch));
        $b=async(fn()=>$queue->submit('same',['c'],$dispatch));
        self::assertSame(['A','B'],$a->await());
        self::assertSame(['C'],$b->await());
        self::assertSame([['a','b','c']],$calls);
    }
}
