<?php

declare(strict_types=1);

namespace AfazTech\LinOps\Tests\Unit;

use AfazTech\LinOps\System\RhelKernelPackageResolver;
use PHPUnit\Framework\TestCase;

final class RhelKernelPackageResolverTest extends TestCase
{
    public function testRhel8SelectsKernelCoreInsteadOfKernelMetaPackage(): void
    {
        $running = '4.18.0-553.201.1.el8_10.x86_64';
        $inventory = implode("\n", [
            "kernel\t4.18.0-553.el8_10.x86_64",
            "kernel-core\t{$running}",
            "kernel-modules\t{$running}",
        ]);

        self::assertSame('kernel-core', RhelKernelPackageResolver::packageForRunningKernel($inventory, $running));
    }

    public function testLegacyRhelSelectsKernelPackageWhenItMatchesRunningKernel(): void
    {
        $running = '3.10.0-1160.119.1.el7.x86_64';
        $inventory = "kernel\t{$running}\nkernel\t3.10.0-1160.118.1.el7.x86_64";

        self::assertSame('kernel', RhelKernelPackageResolver::packageForRunningKernel($inventory, $running));
    }

    public function testOracleUekSelectsItsOwnKernelPackageFamily(): void
    {
        $running = '5.15.0-205.149.5.el8uek.x86_64';
        $inventory = implode("\n", [
            "kernel\t4.18.0-553.el8_10.x86_64",
            "kernel-uek-core\t{$running}",
            "kernel-core\t4.18.0-553.201.1.el8_10.x86_64",
        ]);

        self::assertSame('kernel-uek-core', RhelKernelPackageResolver::packageForRunningKernel($inventory, $running));
    }

    public function testDoesNotSelectUnrelatedKernelPackages(): void
    {
        $running = '4.18.0-553.201.1.el8_10.x86_64';
        $inventory = implode("\n", [
            "kernel\t4.18.0-553.el8_10.x86_64",
            "kernel-modules\t{$running}",
            "kernel-devel\t{$running}",
        ]);

        self::assertNull(RhelKernelPackageResolver::packageForRunningKernel($inventory, $running));
    }

    public function testReturnsNullWhenRunningKernelIsNotInstalledInRpmInventory(): void
    {
        $inventory = "kernel-core\t4.18.0-553.211.1.el8_10.x86_64";

        self::assertNull(RhelKernelPackageResolver::packageForRunningKernel(
            $inventory,
            '4.18.0-553.201.1.el8_10.x86_64',
        ));
    }

    public function testEmptyRunningKernelNeverMatches(): void
    {
        self::assertNull(RhelKernelPackageResolver::packageForRunningKernel(
            "kernel-core\t4.18.0-553.201.1.el8_10.x86_64",
            '',
        ));
    }
}
