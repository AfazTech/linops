# LinOps

asynchronous PHP library for Linux server management over SSH.

LinOps gives you a single, type-safe API for inspecting and operating Linux
servers — locally or over SSH — with first-class support for streaming output,
interactive sessions, SFTP transfers, control panel detection, firewall
detection, and running under `sudo`. Blocking phpseclib calls are isolated in
dedicated worker processes so your application's event loop stays responsive
under load.

## Features

- **SSH & local execution** through the same API (`ServerConfig::local()` for
  the current host, `ServerConfig` for remote).
- **Host-key verification before credentials are sent** (`STRICT`, `TOFU`,
  `INSECURE` policies).
- **Async multi-server pool** with bounded concurrency
  (`ServerPool::collect()` preserves input order, `ServerPool::stream()`
  yields results as they complete).
- **System inspection** — host info, CPU load, memory, disks with inode usage,
  hardware inventory (CPU, memory modules, disks, SMART health, BIOS,
  motherboard).
- **Network inspection** — addresses (IPv4/IPv6, subnet, broadcast, private
  flags), routes, DNS, interface traffic rates.
- **Service management** — list, status, and explicit restart.
- **Control-panel detection** — cPanel/WHM, Plesk, DirectAdmin, HestiaCP,
  ISPConfig, Virtualmin/Webmin, CloudPanel, CyberPanel, aaPanel, 1Panel,
  FASTPANEL, VestaCP, Sentora, Froxlor, Webuzo, Enhance.
- **Firewall detection** with precedence (CSF > firewalld > ufw > nftables >
  iptables), plus a `getActiveFirewall()` helper.
- **Process & port inspection** — `ps` and `ss`/`netstat`.
- **Log & login history** — `last`, `lastb`, `tail -f`, `journalctl -f` with a
  bounded follow window.
- **SFTP** — atomic uploads and downloads (temp + rename), plus size-guarded
  `readFile()`.
- **Three output modes for command execution** — `CAPTURE`, `STREAM`,
  `INTERACTIVE` — selected via `OutputMode`.
- **PTY-aware streaming** that forwards stdin to interactive prompts (e.g.
  `yum`'s `[y/N]`) and never splits the completion marker across chunks.
- **`openShell()`** for a pure interactive session, like `ssh user@host`.
- **Sudo support** via `ServerConfig(sudo: true, sudoUser: 'www-data')`, using
  `sudo -n` (requires NOPASSWD in sudoers).
- **Secrets are never leaked** — `__debugInfo()`, `getIdentifier()`, and
  `getConnectionKey()` redact passwords, keys, and passphrases.

## Requirements

- PHP 8.2 or newer
- Extensions: `ext-json`, `ext-filter`, `ext-hash`
- Composer
- A remote SSH server with an interactive shell (for streaming / PTY features)
  or SFTP subsystem enabled (for file transfers)

## Installation

```bash
composer require afaztech/linops
```

## Quick start

```php
<?php

use AfazTech\LinOps\LinOps;
use AfazTech\LinOps\ServerConfig;
use AfazTech\LinOps\Support\HostKeyPolicy;

$config = new ServerConfig(
    host: '10.0.0.10',
    port: 22,
    username: 'deploy',
    privateKey: '/home/deploy/.ssh/id_ed25519',
    hostKeyPolicy: HostKeyPolicy::TOFU, // store on first use
);

$linops = new LinOps($config);

$host = $linops->getHostInfo();
echo $host->hostname, ' / ', $host->distributionId, "\n";

$load = $linops->getCpuLoad(1.0);
echo 'CPU usage: ', $load->usagePercent, "%\n";

foreach ($linops->getDisks() as $disk) {
    printf("%s mounted at %s — %.1f%% used\n",
        $disk->filesystem, $disk->mountPoint, $disk->usagePercent);
}

$linops->close();
```

## Core concepts

### `ServerConfig`

Immutable configuration for one server (SSH or local). Validated in the
constructor: timeouts must be positive, credentials must be explicit, and
local mode skips SSH-specific validation.

```php
$config = new ServerConfig(
    host: '10.0.0.10',
    port: 22,
    username: 'root',
    password: 'secret',              // OR privateKey, not both
    connectionTimeout: 10.0,
    commandTimeout: 30.0,
    hostKeyPolicy: HostKeyPolicy::STRICT,
    knownHostsFile: null,            // defaults to ~/.ssh/known_hosts
    label: 'web-01',                 // used in results and logs
    sudo: false,                     // wrap commands with `sudo -n`
    sudoUser: null,                  // e.g. 'www-data'
);

// Local execution — no SSH, no credentials.
$local = ServerConfig::local();
```

**Host key policies**

- `STRICT` — the host key must already be in `known_hosts` and match exactly.
  This is the default and is what you want in production.
- `TOFU` — trust on first use: unknown hosts are written to `known_hosts`, and
  subsequent connections still enforce an exact match.
- `INSECURE` — do not verify. Only use for isolated test environments.
  `ServerConfig::local()` selects this automatically because there is no
  remote host key to verify.

**Sudo**

When `sudo: true` is set, every command dispatched through `CommandExecutor`
and through `executeCommand(STREAM|INTERACTIVE)` is wrapped as
`sudo -n <command>` (or `sudo -n -u <sudoUser> <command>`). `-n` means no
password prompt is ever attempted, so the command fails fast if the sudoers
entry lacks `NOPASSWD`. `openShell()` is **not** wrapped — use
`sudo -i` inside the shell if you need elevation.

### `LinOps`

A facade bound to a single `ServerConfig`. Lazily creates a
`WorkerPoolTransport` with one worker process; you can inject your own pool.

### `ServerPool`

Fans a callback out across many servers with bounded concurrency:

```php
use AfazTech\LinOps\ServerPool;

$pool = new ServerPool(concurrency: 20);

// Collect all results (input order preserved by default).
$results = $pool->collect($servers, function (ServerConfig $server) {
    return (new LinOps($server))->getHostInfo()->toArray();
});

// Stream results as they complete (completion order).
foreach ($pool->stream($servers, function (ServerConfig $server) {
    return (new LinOps($server))->getCpuLoad()->toArray();
}) as $index => $result) {
    if ($result->success) {
        printf("[%d] %s => %s\n", $index, $result->serverIdentifier, json_encode($result->data));
    }
}
```

## Inspecting a server

```php
// System
$linops->getHostInfo(): HostInfo
$linops->getCpuLoad(float $sampleInterval = 1.0): CpuLoadInfo
$linops->getMemory(): MemoryInfo
$linops->getDisks(?array $mountPoints = null, bool $includePseudo = false): list<DiskInfo>
$linops->getDiskUsage(...): list<array<string, mixed>>   // df-style raw bytes
$linops->getHardwareInfo(): HardwareInfo
$linops->needsReboot(): bool

// Network
$linops->getAddresses(): list<NetworkAddressInfo>
$linops->getRoutes(): list<RouteInfo>
$linops->getDnsConfig(): DnsConfigInfo
$linops->getTraffic(?array $interfaces = null, float $sampleInterval = 1.0): list<InterfaceTrafficInfo>

// Control panels & firewalls
$linops->detectControlPanels(): list<ControlPanelInfo>
$linops->detectFirewalls(): list<FirewallInfo>
$linops->getActiveFirewall(): ?FirewallInfo

// Processes & ports
$linops->listProcesses(): list<ProcessInfo>
$linops->listListeningPorts(): list<ListeningPort>

// Logs & logins
$linops->lastLogins(int $limit = 20): list<LoginRecord>
$linops->getFailedLogins(int $limit = 20): list<LoginRecord>
$linops->tailFile(string $path, float $duration = 60.0): string
$linops->journalFollow(string $unit, float $duration = 60.0): string

// Services
$linops->listServices(?string $pattern = null): list<ServiceStatus>
$linops->getServiceStatus(string $service): ServiceStatus
$linops->restartService(string $service): ServiceRestartResult
```

Every inspection method returns an immutable result object with a `toArray()`
helper. Failures are represented either by an empty list, or by fields such as
`supported: false` / `error: "..."` on the result — never by a thrown
exception unless the connection itself is broken.

## SFTP

```php
use AfazTech\LinOps\Result\SftpTransferResult;

// Upload (atomic: writes to <remote>.tmp.XXXX then mv -f).
$result = $linops->upload('/tmp/build.tar.gz', '/opt/app/build.tar.gz');
if (!$result->success) {
    fwrite(STDERR, $result->error . "\n");
} else {
    echo "Uploaded {$result->bytesTransferred} bytes in {$result->duration}s\n";
}

// Download (atomic: writes to <local>.tmp.XXXX then rename).
$linops->download('/var/log/syslog', '/tmp/syslog');

// Read into memory with a hard size cap (default 10 MiB).
$content = $linops->readFile('/etc/nginx/nginx.conf', 64 * 1024);
```

`readFile()` performs an SFTP `stat()` before transferring any bytes, so
oversized files raise a `LinOpsException` and never enter PHP memory.

In local mode, all three methods fall back to plain file copies and reads.

SFTP always uses its own SSH connection, separate from the exec channel.
Reusing a long-lived `SSH2` object for SFTP does not work reliably in
phpseclib3 and produces silent `"SFTP put failed"` errors — LinOps opens a
dedicated SFTP session lazily on first use, and verifies the host key before
authenticating there too.

## Command execution

```php
use AfazTech\LinOps\OutputMode;

// Blocking, returns full output.
$result = $linops->execute('uptime');
echo $result->stdout;

$results = $linops->executeMany(['uptime', 'id', 'df -h']);
```

For long-running or interactive commands, use `executeCommand()`:

```php
// CAPTURE — buffer and return.
$result = $linops->executeCommand('systemctl status nginx', OutputMode::CAPTURE);

// STREAM — real-time chunks; stdout/stderr in the result are null.
$linops->executeCommand(
    'journalctl -u nginx -f',
    OutputMode::STREAM,
    function (string $stream, string $data) {
        fwrite($stream === 'stderr' ? STDERR : STDOUT, $data);
    },
    timeout: 30.0,
);

// INTERACTIVE — forward stdin. If STDIN is a TTY it is used automatically.
$linops->executeCommand(
    'yum update',
    OutputMode::INTERACTIVE,
    function (string $stream, string $data) {
        fwrite($stream === 'stderr' ? STDERR : STDOUT, $data);
    },
    timeout: 3600.0,
);
```

### Fallback behaviour

If the server refuses the PTY shell channel during `STREAM` or `INTERACTIVE`,
LinOps does **not** silently retry via `exec()`. That would re-run the
command on a fresh connection (dangerous for non-idempotent commands such as
`yum update`) and would drop the interactive capability without warning. You
can opt in explicitly:

```php
$linops->executeCommand(
    'yum update -y',
    OutputMode::STREAM,
    $onChunk,
    allowFallback: true, // only safe for idempotent commands
);
```

Even when fallback is enabled, a `WorkerException` is thrown if the PTY write
fails. If the connection dies *after* the command has started, LinOps does not
retry — the exit code is `-1` and a message is streamed to `stderr`.

## Interactive shell

```php
$linops->openShell(
    onChunk: function (string $stream, string $data) {
        fwrite($stream === 'stderr' ? STDERR : STDOUT, $data);
    },
    timeout: 3600.0,
);
```

`openShell()` opens a PTY shell with no command, giving you the equivalent of
`ssh user@host`. There is no exec fallback: if the server refuses the shell
channel, a `WorkerException` is thrown. For elevation, type `sudo -i` inside
the shell.

For raw-mode keystroke forwarding (Ctrl+C, Tab, arrow keys) see the
accompanying `run-yum.php` and `run-yum-shell.php` scripts — they switch the
local terminal into raw mode before calling `executeCommand(INTERACTIVE)` /
`openShell()`.

## Security notes

- **Host key verified before credentials.** `SshConnector` calls
  `getServerPublicHostKey()` and runs the host key through
  `HostKeyVerifier` *before* `login()`, so a spoofed server cannot capture your
  password or key material.
- **Secrets are redacted.** `ServerConfig::__debugInfo()` returns `***` for
  `password`, `privateKey`, and `privateKeyPassphrase`.
  `getConnectionKey()` is a SHA-256 of host/port/username/mode only.
- **No sudo password handling.** `sudo -n` is used exclusively. If your sudoers
  policy requires a password, use `openShell()` and type it interactively.
- **SFTP is subject to the same host-key policy.** The dedicated SFTP
  connection goes through the same `SshConnector` and verification path.
- **Fallback is opt-in.** Silent `exec()` fallback is disabled by default and
  must be requested via `allowFallback: true`.

## Architecture

```
┌──────────────┐    ┌─────────────────────┐    ┌──────────────────────┐
│  Application │───▶│  LinOps / ServerPool│───▶│ CommandExecutor      │
└──────────────┘    └─────────────────────┘    └──────────────────────┘
                                                         │
                          ┌──────────────────────────────┴──────────────┐
                          ▼                                             ▼
                 ┌─────────────────────┐                    ┌───────────────────┐
                 │ WorkerPoolTransport │                    │ LocalCommandRunner│
                 └─────────────────────┘                    └───────────────────┘
                          │
                          ▼
                 ┌─────────────────────┐      JSON over stdio
                 │  worker.php         │◀────────────────────┐
                 │  (blocking phpseclib)│                     │
                 └─────────────────────┘                     │
                          ▲                                   │
                 ┌────────┴─────────┐                         │
                 │ streaming-worker │─────────────────────────┘
                 │  (PTY + exec)    │
                 └──────────────────┘
```

- Blocking phpseclib work is confined to isolated worker processes, one per
  connection key.
- `WorkerPoolTransport` uses a global `LocalSemaphore` for total concurrency
  and a `LocalMutex` per server so two requests never interleave on the same
  worker's stdin/stdout.
- Workers are evicted with LRU semantics; a worker currently serving a
  request is never evicted.
- On cancellation, `WorkerHandle::readLine()` invalidates the worker and kills
  the process so a subsequent request cannot read a stale response.


## License

MIT. See [LICENSE](LICENSE).
## Shared-session operations and hosting

`batch(['host' => fn(LinOps $l) => $l->getHostInfo(), 'memory' => fn(LinOps $l) => $l->getMemory()])` executes named operations on the same instance and worker. Results keep their original types. It reuses the SSH connection and coalesces compatible independent command requests into one worker request per wave. Commands still execute serially on the shared SSH channel and it does not promise simultaneous channels. A failed operation is reported separately. `hosting()` provides read-only account, home and database metadata for cPanel and DirectAdmin over SSH; DirectAdmin database attribution is inferred from username prefixes and sizes are estimates. `createPanelLoginUrl()` generates temporary administrator URLs (HTTP or HTTPS, never log the URL); `jetBackup()` provides read-only paginated JetBackup API data. Do not persist raw destination configuration or login URLs. Backup policy belongs to the calling application.

`ServerConfig(hostKeyFingerprint: 'SHA256:...')` pins an explicit host key before authentication, independently of known_hosts. `listDirectory()` and `walkDirectory()` reuse the existing SFTP transport (local mode uses local filesystem metadata), with bounded traversal and no symlink following. The legacy worker-based SFTP methods do not inherit elevated shell privileges; use the dedicated session API below.

Native SSH `suUser` / `suPassword` options support captured commands and interactive shells (`openPtySession` / `openShell`). Passwords are sent only to a detected PAM prompt over the authenticated PTY. Captured commands preserve stdout/stderr using private temporary files and bounded framing. A failed/ambiguous elevation never runs commands as the original user. Streaming arbitrary commands with SU is explicitly unsupported. Linux util-linux su and GNU base64 are required for captured SU. Batch callbacks are scheduled concurrently and compatible command requests are coalesced, with one serialized SSH worker per connection. Independent callbacks should not depend on execution order.

For privileged SSH file inspection, `RemoteDirectoryListing::index()` accepts a successful command executor and returns a bounded, symlink-free directory index from GNU find. SFTP callers can use `DirectoryListing::sftp()` with an existing authenticated client. The backup policy and archive filtering remain outside LinOps.

### Privileged persistent SFTP

`openSftpSession()` honors `ServerConfig::suUser` and `suPassword`. It first
authenticates the original SSH account (including host-key verification), then
authenticates SU and verifies the target account. A binary-safe raw PTY starts
the remote OpenSSH sftp-server as that account; the same session handles all
file operations, without a second SSH login or repeated SU authentication.

```php
$session = (new LinOps($config))->openSftpSession();
try {
    $entries = $session->listDirectory('/root');
} finally {
    $session->close();
}
```

This requires Linux util-linux SU, a working PTY, and an external OpenSSH
sftp-server binary in a standard system location. An internal-sftp-only
installation without an external binary is not supported. Wrong SU credentials,
identity mismatch or failed SFTP startup aborts the connection; no fallback to
the initial SSH account. Ordinary SFTP with no SU configuration retains the
native phpseclib client. Legacy worker-based methods are unchanged. Elevated
sessions use synchronous SFTP v3 requests and may transfer more slowly than
native pipelined SFTP over high-latency links. Run blocking session operations
in a dedicated worker and close the session explicitly.

`tests/su-sftp-live.php` exercises a disposable loopback SSH/SU fixture:
ordinary login denied, invalid SU password, protected directory metadata,
binary transfers, create/rename/copy/delete, symlink rejection and session close.
It requires explicit fixture environment variables; never use production paths.

## Bounded parallel hosting audits

`batch()` continues to serialize commands on a single SSH worker. For real concurrency use independent reusable lanes with `ParallelPool`. A lane must own its own LinOps instance; never share one instance across lanes. The caller sets both server and account limits and should start conservatively on production hosts.

```php
use AfazTech\LinOps\ParallelPool;
$pool = new ParallelPool(10, fn () => new LinOps($config), fn (LinOps $lane) => $lane->close());
try {
    foreach ($pool->stream($users, fn (LinOps $lane, string $user) =>
        $lane->hosting()->cpanelDatabaseInventories([$user])) as $index => $result) {
        // Consume independent results as they finish; persist them outside the lane.
    }
} finally {
    $pool->close();
}
```

Each stream schedules at most the configured number of tasks, retains keyed results, isolates errors, and does not replay a failed task. An optional stop callback prevents further scheduling while draining active tasks. The pool reuses its lanes across streams. Do not close a pool while a stream is active. If you break out of a stream, release the generator (unset it if stored in a variable), then call drain() or close() from normal execution. Pending work is also drained before a new stream starts. Generator destruction does not perform asynchronous waits.

`HostingInspector::cpanelDatabaseInventories($users, $kinds)` frames up to ten accounts' cPanel UAPI results in one remote shell execution, using the same read-only API calls. Empty inventories and unverified inventories remain distinct. The batch is bounded; incomplete or duplicate framing cannot prove absence. `account($inventory, $user, $localSqlFallback, $cpanelInventory, true)` optionally uses validated database metadata from the same audit and combines getent/readlink/du into one SSH execution. Do not reuse stale inventories between audits. Existing methods retain their default behavior. Real-server throughput and resource pressure require benchmarking.


### Command execution and inspection failures

Raw execute, executeMany, and capture APIs still return CommandResult, preserving the exit code and any captured output. Use hasCompleteOutput() or requireStdout(operation) before parsing stdout: success must be true, exitCode must be zero, stdout must be present, and stdout must not be truncated. Empty successful stdout is valid. Local capture reports stdoutTruncated/stderrTruncated independently; SSH timeout or missing exit status is not success.

Metadata inspectors reject failed or incomplete captured commands using CommandExecutionException (a LinOpsException), instead of treating failures as an empty inventory, no panel, or zero metrics. Multi-section hardware, firewall, virtualization and control-panel probes also require their end marker. Optional source probes may still be unavailable by design; for example, inode values remain null when inode collection fails. Service status retains explicit error results. Raw command execution and bounded streaming/log-follow retain their separate output contracts. Existing callers should catch LinOpsException at their inspection boundaries; do not convert it to successful empty data. No command or raw remote response is embedded in the checked-output exception.

### Worker pool request isolation
Connection waiters acquire their per-key mutex before capacity/shared semaphore slots. The worker registry serializes process creation and eviction so concurrent connection churn cannot exceed the configured pool capacity, even with a larger injected semaphore. Optional `queueTimeout` bounds lock acquisition independently of remote command timeouts. SSH execute requests have an IPC watchdog (connection allowance + per-command timeout and margin) started only after locks are acquired. Interrupted and invalid responses invalidate the worker; no command is automatically replayed. WorkerException exposes safe phase/failure/remoteType/queueMs/executionMs metadata. Do not log raw worker messages or request payloads. SFTP list/read have a default IPC watchdog (two connection timeouts + command timeout + 10 seconds). Optional `sftpTimeout` sets an absolute execution deadline for all SFTP operations, including transfers; upload/download retain their existing timeout behavior when it is omitted. A timed-out transfer may have left a temporary file or completed remotely; it is never automatically replayed. Cancellation also interrupts a backpressured worker stdin write.

## Persistent SFTP sessions

Use `$session = $linops->openSftpSession()` in a long-lived worker. Call `listDirectory`, `readFile`, `writeFile`, `upload`, `download`, `rename`, `copy`, `mkdir`, `delete`, or `rmdir` on that session and close it in a finally block. The session owns a dedicated authenticated connection, uses the configured host-key policy and does not reconnect automatically. Operations are synchronous and must be serialized; isolate them from an asynchronous event loop. Upload/download use local files; copy uses a temporary local file. Path checks are not atomic against concurrent remote changes. Writes are not atomic. The caller manages idle timeout and authorization. No FTP/FTPS support is added by this API.
