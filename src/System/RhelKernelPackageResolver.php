<?php

declare(strict_types=1);

namespace AfazTech\LinOps\System;

/**
 * Resolves the RPM package family that owns the currently running kernel.
 *
 * RHEL 8+ installs the actual bootable version in kernel-core while kernel is
 * often only a meta-package. Oracle UEK and alternative kernel flavours use
 * their own package names, so the family is selected by an exact match against
 * uname -r instead of assuming that \`kernel\` is the bootable package.
 */
final class RhelKernelPackageResolver
{
    /** @var list<string> */
    private const PACKAGE_PRIORITY = [
        'kernel-uek-core',
        'kernel-rt-core',
        'kernel-debug-core',
        'kernel-ml-core',
        'kernel-lt-core',
        'kernel-core',
        'kernel-uek',
        'kernel-rt',
        'kernel-debug',
        'kernel-ml',
        'kernel-lt',
        'kernel',
    ];

    /**
     * Parse \`rpm -qa --qf '%{NAME}\\t%{VERSION}-%{RELEASE}.%{ARCH}\\n'\` output
     * and find the installed kernel package whose version exactly equals uname -r.
     */
    public static function packageForRunningKernel(string $rpmInventory, string $runningKernel): ?string
    {
        $runningKernel = trim($runningKernel);
        if ($runningKernel === '') {
            return null;
        }

        $matches = [];
        foreach (preg_split('/\r\n|\n|\r/', $rpmInventory) ?: [] as $line) {
            if ($line === '' || !str_contains($line, "\t")) {
                continue;
            }

            [$name, $version] = explode("\t", $line, 2);
            $name = trim($name);
            $version = trim($version);
            if ($version === $runningKernel && in_array($name, self::PACKAGE_PRIORITY, true)) {
                $matches[$name] = true;
            }
        }

        foreach (self::PACKAGE_PRIORITY as $packageName) {
            if (isset($matches[$packageName])) {
                return $packageName;
            }
        }

        // Do not compare against an unrelated meta-package or another kernel
        // flavour when the running kernel's owning package cannot be identified.
        return null;
    }
}
