# run-remote.ps1 - drive the real-deployment benchmark on the Finnish VM.
#
# Usage (from Windows, after the OpenVPN connection is up):
#   .\scripts\run-remote.ps1 -Run                        # sync + composer + tmux launch
#   .\scripts\run-remote.ps1 -Run -Quick                 # smoke run (low iters)
#   .\scripts\run-remote.ps1 -Run -BootOnly              # boot probe only (minutes)
#   .\scripts\run-remote.ps1 -Run -MemOnly               # worker-memory probe only (seconds)
#   .\scripts\run-remote.ps1 -Run -MemOnly -MemRepeats 20  # more probes per endpoint
#   .\scripts\run-remote.ps1 -Run -Apps azera,laravel -Servers rr
#
#   # Measure a different PHP (must be a matching MAJOR.MINOR pair - run-http.php
#   # refuses a mismatch, because the dataset records one version for both servers):
#   .\scripts\run-remote.ps1 -Run -PhpCli php8.3 -PhpFpm php-fpm8.3
#
#   # PARTIAL re-measure: must name its own output (see -Out below), then splice:
#   .\scripts\run-remote.ps1 -Run -Apps cakephp -Out results/real-cakephp
#   .\scripts\run-remote.ps1 -Fetch -Apps cakephp -Out results/real-cakephp
#   php scripts/merge-app.php results/real-deployments results/real-cakephp cakephp
#   php scripts/report.php --dataset=results/real-deployments.json --publish=framework
#
#   .\scripts\run-remote.ps1 -Status                     # tail the run log
#   .\scripts\run-remote.ps1 -Fetch                      # scp results back
#
#   # TEMPLATE-ENGINE harness (minutes, no server, no pools):
#   .\scripts\run-remote.ps1 -Run   -ViewEngine
#   .\scripts\run-remote.ps1 -Fetch -ViewEngine
#   .\scripts\run-remote.ps1 -Run   -ViewEngine -VeIterations 200 -VeRuns 3   # smoke
#
#   # -Fetch refuses a run that did not finish cleanly, because what it fetches
#   # gets published. -AllowIncomplete overrides that, for inspection only.
#   .\scripts\run-remote.ps1 -Fetch -ViewEngine -AllowIncomplete
#
# Config via env vars or -SshTarget/-RemoteDir overrides:
#   BENCH_SSH       (default: competition@192.168.9.138 - LAN/VPN address of the VM)
#   BENCH_REMOTE_DIR (default: ~/workspace/azera-competition)
#
# ALWAYS PASS PARAMETERS AS `-Name value`, NEVER `-Name=value`.
#
# `powershell -File script.ps1 -Apps=laravel` does NOT bind `-Apps`; the whole
# token becomes a positional argument and every parameter silently keeps its
# DEFAULT. On 2026-12-02 that turned an intended one-app scratch validation into a
# full seven-app canonical run that began overwriting results/real-deployments.json
# - the failure mode is silent and points the unsafe way (the widest run, the
# canonical output). `[CmdletBinding(PositionalBinding = $false)]` below is the
# guard: it makes an unbound/unknown parameter a hard error instead.

[CmdletBinding(PositionalBinding = $false)]
param(
    [switch]$Run,
    [switch]$Status,
    [switch]$Fetch,
    [switch]$Quick,
    [switch]$BootOnly,
    [switch]$MemOnly,
    # Run the TEMPLATE-ENGINE harness (benchmarks/view-engine/run.php) instead
    # of the full-stack suite.
    #
    # A separate mode rather than a -Suite switch on the same path, because the
    # two measure different things and share almost no machinery: this one
    # boots no server, needs no nginx/volucer pool, and finishes in minutes.
    # It is the same `-Run`/`-Fetch` pairing so the sync and fetch conventions
    # (host-path leak check, no-host-.git rule, LF-only payload) are reused
    # rather than reinvented.
    [switch]$ViewEngine,
    # Fetch (and render) a view-engine run that did NOT finish cleanly.
    #
    # Off by default, and the default is the point: -Fetch is the step that
    # copies a dataset down and renders the page the operator then publishes, so
    # a failed run must not reach it silently. This exists only so a broken run
    # can be inspected without ssh-ing by hand.
    [switch]$AllowIncomplete,
    # Budget for the view-engine run. Stated rather than inherited: the numbers
    # published from this run are captioned with whatever it actually used.
    [int]$VeIterations = 10000,
    [int]$VeRuns = 30,
    [int]$VeItems = 200,
    # `clarity-open` (Clarity with the sandbox disabled) is a supported key but
    # NOT measured by default: across a full run on every page it was within
    # measurement noise of the sandboxed engine (sign flipping between pages), and
    # a controlled probe found the two indistinguishable. The published comparison
    # therefore shows one Clarity; the mode is mentioned in prose. Re-measure both
    # with -VeEngines 'native,clarity,clarity-open,plates,blade,twig,stempler,latte'.
    # `latte` IS in the default list: it is a full peer with its own templates,
    # unlike `clarity-open`, which is the same engine under a second policy.
    [string]$VeEngines = 'native,clarity,plates,blade,twig,stempler,latte',
    # Tag inserted into the dataset filename, e.g. 'r7-observguard' ->
    # results/view-engine-2026-09-22-r7-observguard-10000x30-items200.json.
    #
    # Necessary because the default name is keyed on DATE + BUDGET only, so a
    # second run at the same budget on the same day silently REPLACES the first
    # one. That is exactly what a before/after measurement needs to avoid: the
    # two runs are the two halves of the comparison and both must survive.
    [string]$VeTag = '',
    # Extra `-d` ini overrides for the harness AND every child it spawns, e.g.
    # 'opcache.jit=disable,opcache.jit_buffer_size=0' for a JIT-off arm.
    #
    # Without this a JIT A/B is impossible: run.php measures each cell in a CHILD
    # spawned with an explicit `-d opcache.enable_cli=1`, so a parent's
    # `php -d opcache.jit=...` never reaches the measured code. And the dataset
    # name must state the arm, or a JIT-off run and a JIT-on run land under names
    # that differ only by timestamp.
    [string]$VeIni = '',
    # Probes per endpoint for the -MemOnly pass. Stated rather than defaulted
    # in two places: whatever is sent is recorded per dataset row.
    [int]$MemRepeats = 10,
    # Explicit output prefix, for a PARTIAL re-measure. Without it a full-budget
    # `-Apps cakephp` run writes results/real-deployments.json - i.e. a
    # ONE-APP dataset replaces the six-app canonical one on the VM - and the
    # subsequent -Fetch would then publish that single-app file into docs/.
    # A partial run must therefore name its own scratch output, which is then
    # spliced locally by merge-app.php / merge-modes.php.
    [string]$Out = '',
    [string]$Apps = 'azera,laravel,symfony,spiral,codeigniter,cakephp,phalcon',
    # Comma-separated. PowerShell binds an actual array (`-Servers fpm,volucer-attach`) to a
    # [string] parameter by joining the elements with SPACES, giving "rr fpm volucer";
    # `explode(',')` then sees ONE unknown server, run-http.php rejects it, and because
    # the launcher only checks that the tmux session started, the failure surfaced as a
    # log from the PREVIOUS invocation. So the join is normalised back here instead of
    # relying on the caller to quote it: both "fpm,volucer-attach" and "fpm volucer-attach" work.
    [string]$Servers = 'fpm,volucer-attach',
    # The PHP the run measures, stated rather than inherited from the VM's PATH.
    #
    # These two must agree in MAJOR.MINOR: run-http.php refuses the run otherwise.
    # They are one decision made twice because the two servers are different
    # binaries - nginx talks to the packaged `php-fpm<X.Y>`, volucer spawns the
    # CLI interpreter - and nothing on the host keeps them in step. The VM's
    # default `php` was moved to 8.5 on 2026-10-19 while its FPM pools stayed under
    # /etc/php/8.3, so relying on PATH would have published 8.3 FPM numbers beside
    # 8.5 worker numbers under one version stamp.
    [string]$PhpCli = 'php8.5',
    [string]$PhpFpm = 'php-fpm8.5',
    [string]$SshTarget = $(if ($env:BENCH_SSH) { $env:BENCH_SSH } else { 'competition@192.168.9.138' }),
    [string]$RemoteDir = $(if ($env:BENCH_REMOTE_DIR) { $env:BENCH_REMOTE_DIR } else { '~/workspace/azera-competition' })
)

$ErrorActionPreference = 'Stop'
$Root = Split-Path -Parent $PSScriptRoot   # azera-competition repo root
$Sailantis = Split-Path -Parent $Root      # parent with sibling repos

# Normalise the list args: an array passed to a [string] parameter arrives space-joined
# (see the $Servers note in param()), so both "a,b" and "a b" become "a,b" here. Done
# once, for both lists, so no later code has to care which form the caller used.
$Servers = ($Servers -split '[,\s]+' | Where-Object { $_ -ne '' }) -join ','
$Apps    = ($Apps    -split '[,\s]+' | Where-Object { $_ -ne '' }) -join ','

# `ssh` inherits this console's stdin, and when the script is invoked DIRECTLY
# (not from one of the sibling driver scripts) that makes it HANG waiting on the
# console: the sync prints its first line and then sits forever, with nothing in
# the log to say why. Every other driver in this workspace works around it by
# defining its own wrapper function, which is why the problem went unnoticed here
# - the script only hangs when run on its own.
#
# The wrapper closes stdin for the child, so ssh has nothing to block on. Defined
# at this scope so every call below uses it.
$SshExe = Get-Command ssh.exe -ErrorAction SilentlyContinue
if ($SshExe) {
    $SshPath = $SshExe.Source
    function ssh { $null | & $SshPath @args }
}

# A smoke run must never overwrite the canonical dataset, and its numbers must
# never be published: -Quick writes results/smoke-<date>.json and the fetch
# omits --publish. Otherwise a 100x3 sanity check silently becomes the numbers
# that docs/benchmarks/*.md and the framework repo quote.
$OutPrefix = if ($Out -ne '') { $Out } elseif ($Quick) { 'results/smoke-' + (Get-Date -Format 'yyyy-MM-dd') } else { 'results/real-deployments' }
$OutName = Split-Path -Leaf $OutPrefix

# A run that measures only SOME of the canonical experiment must not claim the
# canonical name, for the same reason -Quick must not: the file it writes is a
# fragment, and the fetch's publish path would treat it as the whole story.
#
# FRAGMENT, NOT DIFFERENCE. The test is whether the run is a SUBSET of the
# canonical experiment: all six apps, and both of the servers the published
# and volucer-attach pages read. Extra servers do not make a run partial -- every
# canonical number in it was re-measured by that same run, so the file is a
# superset and the pages it feeds stay true. Requiring the server list to be
# exactly {rr, fpm} refused a full run that merely added Volucer's arms, which is
# a different thing from a fragment and should not be blocked by this guard.
$AppsList = @($Apps -split ',' | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })
$ServerList = @($Servers -split ',' | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })
$MissingServers = @(@('fpm', 'volucer-attach') | Where-Object { $ServerList -notcontains $_ })
$IsPartial = $AppsList.Count -lt 6 -or $MissingServers.Count -gt 0
if ($IsPartial -and -not ($Quick -or $BootOnly -or $MemOnly) -and $OutPrefix -eq 'results/real-deployments') {
    $why = if ($MissingServers.Count -gt 0) { "missing servers: $($MissingServers -join ',')" } else { "only $($AppsList.Count) of 6 apps" }
    throw ("Partial run ($why; apps: $($AppsList -join ',') / servers: $Servers) would overwrite the " +
        'canonical results/real-deployments.json on the VM with a fragment. Pass -Out ' +
        'results/<scratch> and splice it locally with merge-app.php / merge-modes.php. ' +
        '(Adding servers to a full six-app run is NOT partial - only a subset is.)')
}

# Separate args (bsdtar: each --exclude needs to be its own argument).
#
# These are not just size optimisations - shipping build/state caches BREAKS
# the app. `runtime/cache/views/*-map.php` is Spiral's compiled view map and
# records the compiler's absolute paths; synced from Windows it made the VM
# try to open C:/Users/.../app.dark.php, so spiral served 500s and the run
# aborted. The same applies to .phpthunder (~3.6 GB) and every framework's
# compiled config/template cache.
#
# The list deliberately names SPECIFIC state dirs rather than a blanket
# `*/cache`, because some cache-named paths are source: apps/codeigniter/Cache
# holds CI4's real cache handler class, and apps/azera/Views,
# apps/codeigniter/Views, apps/spiral/views and apps/laravel/resources/views
# are templates. Mirrors the same distinction .gitignore draws.
$Excludes = @(
    '--exclude=vendor', '--exclude=data', '--exclude=results', '--exclude=temp',
    '--exclude=.git', '--exclude=docs',
    '--exclude=runtime',                    # spiral kernel cache (holds abs paths)
    '--exclude=writable',                   # laravel logs + compiled twig views
    '--exclude=bootstrap/cache',            # laravel compiled packages/config
    '--exclude=var/cache',                  # symfony compiled container
    '--exclude=storage',                    # laravel storage (sessions/views)
    '--exclude=.phpthunder', '--exclude=.phpunit.cache',
    '--exclude=node_modules', '--exclude=*.log'
)
# A repo tarball is ~1-3 MB; anything above this is an exclude that stopped
# matching (e.g. a new cache dir) rather than a real change.
$MaxTarBytes = 100MB

# A DIRTY TREE ONLY MATTERS IF THE DIRTY FILES ARE SHIPPED.
#
# `+dirty` exists to say "the code that ran contains changes in no commit", so it
# has to be decided from the files that actually travel. `git status --porcelain`
# answers the wrong question: it reports any modified path, and `docs` and
# `results` are excluded from every sync. Rendering the 2026-11-10 report marked a
# build `377d0f6+dirty` when `git diff HEAD -- src/` was EMPTY and the only
# modified files were README.md and the published benchmark docs - none of which
# the VM ever receives, and none of which can reach a timed request. The mark was
# simultaneously true about the checkout and false about the measurement, and it
# is the claim about the MEASUREMENT that a published figure makes.
#
# The excluded paths are derived from $Excludes rather than listed a second time;
# a hand-kept copy is the sort of thing that silently stops matching. Only the
# `--exclude=<path>` form is read, and the ones with a glob or an intermediate
# separator need no handling here: a path matching `*.log` or `bootstrap/cache`
# is matched by the prefix test below closely enough, and over-matching is the
# safe direction for a warning label.
$SyncedExcludedPaths = @(
    $Excludes | Where-Object { $_ -like '--exclude=*' -and $_ -notlike '*[*?]*' } | ForEach-Object {
        $_.Substring('--exclude='.Length).TrimEnd('/')
    }
)

function Test-PathIsSynced([string]$RepoRelativePath) {
    $p = $RepoRelativePath.TrimEnd('/')
    foreach ($ex in $SyncedExcludedPaths) {
        if ($p -eq $ex -or $p.StartsWith($ex + '/')) { return $false }
    }
    return $true
}

function Get-SyncedDirtyEntry([string]$Repo) {
    # Porcelain v1 is `XY <path>`; a rename adds ` -> <new path>`, and the field
    # may be quoted when the name has non-ASCII bytes. The rename target is what
    # ships, so it is the part tested.
    $lines = & git -C $Repo status --porcelain 2>$null
    foreach ($line in @($lines)) {
        if ([string]::IsNullOrWhiteSpace($line)) { continue }
        $path = $line.Substring(2).Trim()
        $arrow = $path.IndexOf(' -> ')
        if ($arrow -ge 0) { $path = $path.Substring($arrow + 4) }
        $path = $path.Trim('"').Replace('\', '/')
        if (Test-PathIsSynced $path) { return $line }
    }
    return $null
}

function Get-RemoteParent([string]$Path) {
    # POSIX parent directory, computed with STRING operations on purpose.
    # Split-Path -Parent is a Windows path API: given
    # '~/workspace/azera-competition' it returns '~\workspace' - a backslash
    # separator AND an unexpanded '~'. ssh hands that to bash, where '~\workspace'
    # is not tilde expansion at all (bash only expands '~/' or a bare '~'), so
    # the sync creates a directory named literally '~workspace', extracts the
    # tarball into it, prints "sync done", and the repo the run actually reads
    # never receives the files. Silent, and it cost a real debugging cycle.
    $p = $Path.TrimEnd('/')
    $i = $p.LastIndexOf('/')
    if ($i -lt 1) { throw "cannot derive the parent directory of '${Path}'" }
    return $p.Substring(0, $i)
}

function Assert-SyncLanded([string]$Marker) {
    # The sync above "succeeding" is not evidence the files arrived where the
    # run will look for them. Check one known file at the real path.
    #
    # The path must NOT be single-quoted on the remote side. bash does not
    # tilde-expand inside quotes, so `test -f '~/workspace/...'` tests a literal
    # directory named '~' and the guard reported MISSING even when the sync had
    # landed perfectly - it blamed $RemoteDir/Get-RemoteParent for a fault that
    # was in this line. $HOME is expanded by bash and needs no quoting here (the
    # path has no spaces). The dollar comes from [char]36 because PowerShell
    # would otherwise interpolate its OWN $HOME into the command string.
    $dollar = [char]36
    $probePath = if ($RemoteDir.StartsWith('~/')) {
        $dollar + 'HOME/' + $RemoteDir.Substring(2)
    }
    else {
        $RemoteDir
    }
    $probe = ssh $SshTarget "test -f $probePath/$Marker && echo OK || echo MISSING"
    if (($probe -join '') -notmatch 'OK') {
        throw "sync did not land: '$RemoteDir/$Marker' is missing on the VM. Check `$RemoteDir/Get-RemoteParent (a literal '~...' directory is the symptom)."
    }
}

function Sync-Source {
    Write-Host "==> Syncing source to ${SshTarget}:${RemoteDir} (tar over scp)..." -ForegroundColor Cyan
    # Windows ships bsdtar, but PowerShell pipes a native command's stdout as
    # TEXT: encoding + newline translation corrupts the binary tar stream, and
    # the remote tar dies with "does not look like a tar archive". So the
    # archive is written to a temp FILE and transferred with scp.
    # Sibling repos are synced into the same parent dir so composer's path
    # repositories resolve.
    $parent = Get-RemoteParent $RemoteDir
    ssh $SshTarget "mkdir -p $parent"
    # Unique name per invocation: a killed run can leave an scp holding the
    # previous archive, which makes Remove-Item fail with "used by another
    # process" and aborts the sync before it starts.
    $tarFile = Join-Path ([System.IO.Path]::GetTempPath()) "azera-sync-$PID-$(Get-Date -Format 'HHmmss').tar"
    # Unique per invocation for the same reason the LOCAL archive is: two runs
    # sharing one remote path is a race, and a corrupt stream makes the remote
    # tar exit non-zero, which reads as "tar extract failed" and explains nothing.
    $remoteTar = "/tmp/azera-sync-$PID-$(Get-Date -Format 'HHmmss').tar"
    # NOTE: volucer-php-sdk is deliberately NOT synced. `sailantis/volucer-worker` is a
    # TAGGED, PUBLISHED package pinned to v0.4.1, so composer fetches it from its own
    # distribution and records the version in composer.lock. Syncing the sibling checkout
    # would install the same code while recording `dev-main` with no ref at all - the
    # dataset would name the volucer BINARY's version and leave the PHP worker half
    # anonymous. Only the two repos that are genuinely unreleased workspace code are
    # shipped as path repositories.
    foreach ($repo in @('azera-competition', 'azera-framework', 'clarity-engine')) {
        $src = Join-Path $Sailantis $repo
        if (-not (Test-Path $src)) { Write-Warning "skip $repo (not found)"; continue }
        tar -C $Sailantis -cf $tarFile @Excludes $repo
        if ($LASTEXITCODE -ne 0) { throw "tar create failed for $repo" }
        $bytes = (Get-Item $tarFile).Length
        if ($bytes -gt $MaxTarBytes) {
            throw ("{0} archive is {1:N1} MB - an exclude stopped matching. " +
                'Check for a new cache directory before transferring this.') -f $repo, ($bytes / 1MB)
        }
        Write-Host "    ${repo}: $([math]::Round($bytes / 1MB, 1)) MB"
        scp -q $tarFile "${SshTarget}:$remoteTar"
        if ($LASTEXITCODE -ne 0) { throw "scp failed for $repo" }
        # Two statements, not one chained pair: the 'and-and' operator is
        # PowerShell 7 syntax, and this script runs under the 5.1 that ships
        # with Windows.
        ssh $SshTarget "tar -xf $remoteTar -C $parent; rm -f $remoteTar"
        if ($LASTEXITCODE -ne 0) { throw "tar extract failed for $repo" }
    }
    if (Test-Path $tarFile) { Remove-Item $tarFile -Force }
    Assert-NoHostPathsLeaked

    # Clear the compiled caches that are EXCLUDED from the sync.
    #
    # Every `--exclude` above is a cache the VM must build itself (they hold
    # absolute host paths). The cost is that the VM's copy NEVER gets refreshed,
    # so adding a route or a service and syncing leaves the old compiled artefact
    # in place and the new endpoint 404s against a source tree that plainly
    # declares it. That happened on 2026-11-22: adding `GET /features/aop-direct`
    # shipped the route in `config/routes.yaml`, but Symfony kept serving its
    # cached `url_matching_routes.php` from 03:37 and returned 404, which the run
    # correctly aborted on.
    #
    # Deleting them after the extract is the only ordering that works: a cache
    # removed BEFORE the extract would simply be absent (fine), but one created by
    # a boot probe during the extract would then be stale again.
    #
    # Boot cost is unaffected - `run-http.php` re-seeds and boots each server once
    # per block and those first requests are not the ones timed.
    ssh $SshTarget ("cd $RemoteDir && rm -rf " +
        'data/cache data/aop ' + `
        'apps/symfony/var/cache writable bootstrap/cache runtime ' + `
        'apps/phalcon/cache storage/framework/views 2>/dev/null; echo cache-cleared')
    if ($LASTEXITCODE -ne 0) { throw 'could not clear the VM compile caches' }

    # Remove any .git that an OLD sync left on the VM.
    #
    # `.git` is (correctly) excluded from every sync, so a checkout that was ever
    # shipped stays there forever, frozen at the commit it was cloned from, while
    # the working tree above it is overwritten each run. azeraFrameworkRef()
    # reads it and stamps that frozen commit as the measured build - which is how
    # a run launched from e55225e published "azera-framework 6f57113" (2026-09-13).
    # Deleting it leaves the question answerable only by the environment variable
    # the launcher now provides, which is the one answer that is true.
    #
    # clarity-engine is in the same list for the same reason, and it was added
    # after the view-engine harness started recording a per-engine REF: that
    # lookup found a stale checkout on the VM and stamped `3be27b5` for a run
    # whose clarity source came from the host. Any repository whose ref is
    # stamped must have its stale checkout removed, or the stamp names a build
    # that did not run.
    ssh $SshTarget "rm -rf $RemoteDir/../azera-framework/.git $RemoteDir/vendor/sailantis/azera-framework/.git $RemoteDir/../clarity-engine/.git $RemoteDir/vendor/sailantis/clarity-engine/.git $RemoteDir/vendor/sailantis/volucer-worker/.git 2>/dev/null; true"

    Assert-SyncLanded 'boot-probe.php'
    # boot-probe.php is required (so it proves the sync mechanism works), but a
    # file the new probe needs and an OLD one would silently omit deserves its
    # own check: mem-only against a VM that never received this change would
    # write zero samples for every app and look like "FPM uses no memory".
    Assert-SyncLanded 'scripts/merge-mem.php'
    # The route-cache warmers are new files that run-http.php now invokes for
    # azera and laravel. An OLD VM tree without them does not fail the run: the
    # deploy step shells out, gets "Could not open input file", and the app then
    # measures a COLD boot while the dataset claims a warm one - the exact
    # asymmetry the warmers were added to remove. Checked explicitly so a stale
    # VM aborts here instead of publishing a wrong number.
    Assert-SyncLanded 'scripts/warm-azera-routes.php'
    Assert-SyncLanded 'scripts/warm-laravel-routes.php'
    # The Volucer SDK is NOT checked here on purpose: it is a pinned, published package
    # that composer fetches itself (see the sync list above). A path-repo sibling would
    # need this guard because a missing path repo is a hard composer error; a pinned
    # package that fails to download is already a hard composer error.
    Write-Host '==> sync done.' -ForegroundColor Green
}

function Assert-NoHostPathsLeaked {
    # The sync used to ship compiled caches containing the COMPILER's absolute
    # paths (Spiral's runtime/cache/views/*-map.php held C:/Users/...). The VM
    # then resolved those paths, served 500s and the benchmark aborted at that
    # app - after re-measuring the apps that came before it. An exclude list is
    # a claim; this is the check. Fails loudly instead of measuring a broken app.
    Write-Host '==> checking for host-specific paths on the VM...' -ForegroundColor Cyan
    # Exclude tests/: this very guard's regression test must contain the literal
    # pattern it searches for ('C:/Users/') to be a real test, so scanning it
    # is a guaranteed false positive. Excluding it is not a hole: tests are
    # never executed by the benchmark, so a path there cannot reach a served
    # response. The leak that motivated this check was a compiled VIEW cache
    # under apps/, which stays covered.
    $leak = ssh $SshTarget "grep -rl --include='*.php' --include='*.json' --include='*.yaml' -e 'C:/Users/' -e 'C:\/Users\' ~/workspace/ 2>/dev/null | grep -v '/tests/' | head -20"
    if ($LASTEXITCODE -ne 0) { throw 'host-path check failed to run' }
    if ($leak) {
        throw ("host-specific absolute paths reached the VM (add the source to " +
            "`$Excludes, then delete it there):`n" + ($leak -join "`n"))
    }
}

# The framework ref that the VM CANNOT know.
#
# `\.git` is excluded from the sync, so on the VM azeraFrameworkRef() either
# finds no checkout at all (correctly null) or - worse - a STALE one left over
# from before the exclude existed, whose HEAD froze the day it was cloned while
# the source kept being overwritten. On 2026-09-20 that produced a published
# page claiming azera-framework `6f57113` (2026-09-13) for a run launched from
# e55225e. The host is the only party that knows which tree it tars, so it
# states the ref here and the harness picks it up from the environment; a
# stale checkout on the VM is removed as well, so there is nothing to misread.
$FrameworkRef = ''
function Get-AzeraFrameworkRef {
    <#
    .SYNOPSIS
    The azera-framework ref to stamp, read from the HOST checkout.

    A function rather than a script-level block because two commands need it and
    they must not be able to disagree: `-Run` states this ref to the harness, and
    `-Fetch` warns about it when rendering. Evaluated inline, `-Fetch` re-read the
    tree hours after the run and warned about a dirty state that had nothing to do
    with the measurement (2026-12-02: the tree was clean at launch, edited
    afterwards, and the fetch printed "+dirty" about a clean run).

    Callers that have a dataset should prefer the ref INSIDE it -- see
    Resolve-FetchedStamp -- and use this only as the fallback.
    #>
    $ref = ''
    $fwRepo = Join-Path $Sailantis 'azera-framework'
    if (Test-Path $fwRepo) {
    # `git describe --tags --exact-match` EXITS NON-ZERO when HEAD is not
    # exactly on a tag, which is the normal case while the framework is being
    # worked on. With $ErrorActionPreference = 'Stop' that non-zero exit was
    # fatal, so the whole launcher died before the first ssh call:
    #
    #   git.exe : fatal: no tag exactly matches 'daeb5a6...'
    #
    # and nothing ran. A lookup that is ALLOWED to fail must not be able to
    # abort the script, so EAP is relaxed for these two calls only.
    #
    # NO `--exact-match`, and that is the whole point. It answers only while HEAD
    # sits ON a tag, so the normal case - a few commits past the release being
    # worked on - fell through to a bare `377d0f6`. A published page then named
    # neither the release nor how far past it the build was, which is the worst of
    # both: `0.4.1` would have been a lie and the sha is unreadable. Plain
    # `describe` prints `v0.4.1-4-g377d0f6`, which says the release AND the
    # distance, and degrades to just `v0.4.2` when HEAD is on the tag.
    #
    # `--always` is the last resort: in a repo with no tags at all, describe still
    # answers with the abbreviated sha rather than failing.
    $previousEap = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $described = (& git -C $fwRepo describe --tags --always --match 'v*' 2>$null | Select-Object -First 1)
    }
    finally {
        $ErrorActionPreference = $previousEap
    }
    if ($described) { $ref = $described.Trim() }

    # A DIRTY TREE MEANS THE REF IS A LIE, and the harness has no way to see it:
    # the sync ships the working tree, so a run launched with uncommitted work
    # would measure code that is not in the commit it names. That is the same
    # class of error as the stale `.git` above, and it is ARRIVING RIGHT NOW -
    # the tree that prompted this check had a modified NativeEngine.php and an
    # untracked StemplerAdapter.php, two of the six engines the run measures.
    #
    # The ref is therefore marked `+dirty`, and the mark is load-bearing: a
    # commit sha is a claim about what ran, and `daeb5a6+dirty` says "daeb5a6
    # plus changes that are in NO commit", which is the truth. Published figures
    # can then be tied to something that at least identifies the state, and a
    # reader can see it was not a tagged or committed build.
    #
    # WARN rather than refuse: the whole point of benchmarking a work-in-progress
    # is to measure it, so a hard stop would remove the ability to check whether
    # an uncommitted change helped. What must not happen is the run claiming a
    # clean ref it never had.
    $dirty = Get-SyncedDirtyEntry $fwRepo
    if ($dirty) {
        $ref = $ref + '+dirty'
    }
    }

    return $ref
}

# The same question for clarity-engine, which the view-engine harness stamps as
# a per-engine ref.
#
# The tag is preferred exactly as it is for the framework above, and for the
# same reason: a tag names a release, a sha names a revision, and only the tag
# lets a published figure say which RELEASE it measured. The old comment here
# claimed clarity "has no git tags" - true when it was written, false since
# 2026-09-28, and it kept the stamp on a bare sha for three releases.
#
# `--match 'v*'` is not decoration. `git describe` breaks a tie between tags on
# ONE commit by NAME, so any non-release tag (a `bench-...` marker, a hand-made
# alias) can win and be stamped as the measured build. The glob restricts the
# answer to version tags, which is the only kind that names a release; the
# framework lookup above carries it for the same reason.
#
# Same no-`--exact-match` rule as the framework, for the same reason: clarity is
# almost never ON a tag when a run is launched, so `--exact-match` reduced a
# `v0.4.2` build to a bare sha. `v0.4.2-2-g83b11ef` states the release and the
# distance; `v0.4.2` alone would claim a tag the code is not at.
$ClarityRef = ''
function Get-ClarityRef {
    <#
    .SYNOPSIS
    The clarity-engine ref to stamp, read from the HOST checkout.

    Same shape and same reasoning as Get-AzeraFrameworkRef; split for the same
    reason (one resolver, so -Run and -Fetch cannot disagree).
    #>
    $ref = ''
    $clRepo = Join-Path $Sailantis 'clarity-engine'
    if (Test-Path $clRepo) {
    $previousEap = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $described = (& git -C $clRepo describe --tags --always --match 'v*' 2>$null | Select-Object -First 1)
    }
    finally {
        $ErrorActionPreference = $previousEap
    }
    if ($described) { $ref = $described.Trim() }

    # The same dirty-tree mark as the framework above, and for the same reason:
    # clarity's Compiler.php is the file the harness puts under the clock, so an
    # uncommitted edit there is precisely what a reader must be told about. Same
    # shipped-path test too, so a docs-only edit cannot mark a clean build.
    $dirty = Get-SyncedDirtyEntry $clRepo
    if ($dirty) {
        $ref = $ref + '+dirty'
    }
    }

    return $ref
}

function Resolve-FetchedStamp([string]$DatasetPath, [string]$Field, [scriptblock]$Fallback) {
    <#
    .SYNOPSIS
    The ref a fetched dataset was actually measured with.

    A run stamps its ref ONCE, at launch, into the dataset's `env` block. That is
    the only value tied to the code that was measured. Re-deriving it at fetch
    time reads whatever the worktree happens to be hours later, which is a
    different tree and a different answer.

    That is not hypothetical: on 2026-12-02 the clarity run launched on a clean
    worktree, the host was edited afterwards, and `-Fetch` warned "+dirty" about a
    run whose own log said `v0.7.0-3-gcd7a45d` with no mark. The warning was
    about the FETCH, not the run, but nothing in the output said so -- and a
    reader (or an operator deciding whether to publish) has no way to tell the
    two apart.

    So prefer the dataset. Read `$Field` from its `env` block via PHP, which is
    already a hard dependency of every script here and parses JSON without the
    PowerShell-version differences that make ConvertFrom-Json awkward to rely on
    for a nested key. Only when the dataset is missing or unreadable does the
    caller's fallback run, and then the warning is genuine.
    #>
    if ($DatasetPath -and (Test-Path $DatasetPath)) {
        $reader = @'
<?php
$d = json_decode((string) file_get_contents($argv[1]), true);
// Dotted path: `frameworks.azera.ref` is nested under `env.frameworks`, while
// the clarity ref lives at `env.azera_dependencies.clarity.ref` in the suite
// dataset and `env.engine_versions.clarity.ref` in the view-engine one. One
// reader for all three, because a second copy of this logic is a second place
// to get the nesting wrong.
$node = $d['env'] ?? [];
foreach (explode('.', $argv[2]) as $seg) {
    if (!is_array($node) || !array_key_exists($seg, $node)) { echo ''; exit(0); }
    $node = $node[$seg];
}
echo is_string($node) ? $node : '';
'@
        $tmp = Join-Path ([System.IO.Path]::GetTempPath()) "stampread-$PID.php"
        [System.IO.File]::WriteAllText($tmp, $reader, (New-Object System.Text.UTF8Encoding $false))
        try {
            $out = & php $tmp $DatasetPath $Field 2>$null
            if ($LASTEXITCODE -eq 0 -and $out) { return ([string]$out).Trim() }
        }
        finally {
            Remove-Item $tmp -Force -ErrorAction SilentlyContinue
        }
    }

    return (& $Fallback)
}

function Install-Prereqs {
    # One-time system packages: nginx + FPM. Run as the non-root user via sudo
    # (the VM user has passwordless sudo). Skipped when already present.
    #
    # The PHP packages are derived from -PhpFpm, not spelled out. This used to install
    # php8.3-fpm unconditionally, so a run that asked for another version checked for a
    # binary it was not going to use: either it found the pre-installed 8.3 and skipped
    # the install the requested 8.5 actually needed, or it installed 8.3 and then
    # measured a binary that was already there. One version, one place.
    $phpSeries = if ($PhpFpm -match 'php-fpm(\d+\.\d+)$') { $Matches[1] } else { '8.3' }
    Write-Host "==> checking VM prerequisites (nginx, php$phpSeries-fpm)..." -ForegroundColor Cyan

    # The payload MUST be LF-only before it reaches bash. On Windows the working
    # tree is CRLF (core.autocrlf=true), so this here-string is literally
    # 'if ...\r\n...fi\r\n' once PowerShell has expanded it. ssh hands that to
    # the remote bash, which sees the token 'fi\r' and refuses to parse it:
    #
    #   bash: -c: line 4: syntax error near unexpected token `fi'
    #   bash: -c: line 4: `fi'
    #
    # That message is a red herring - it points at the remote shell, so the
    # failure looks like a VM problem, and Install-Prereqs runs FIRST on every
    # -Run, so it stops the whole benchmark before a single request is measured.
    # A .gitattributes cannot fix it: the CR is inserted by the CHECKOUT, after
    # the file is already written. Normalising here is the only place that sees
    # the final bytes. This mirrors deploy/*.sh and temp/*.sh, which are
    # likewise required to be LF-only.
    $remoteCmd = @"
if ! command -v nginx >/dev/null || [ ! -x /usr/sbin/php-fpm$phpSeries ]; then
  sudo -n apt-get update -qq
  sudo -n DEBIAN_FRONTEND=noninteractive apt-get install -y -qq nginx php$phpSeries-fpm php$phpSeries-cli php$phpSeries-sqlite3 php$phpSeries-mbstring php$phpSeries-curl
fi
"@
    $remoteCmd = $remoteCmd -replace "`r`n", "`n"
    ssh $SshTarget $remoteCmd
    if ($LASTEXITCODE -ne 0) { throw 'prerequisite install failed' }
}

function Invoke-RemoteRun {
    Install-Prereqs
    # `~/bin` is NOT on PATH for a non-interactive ssh command: bash sources
    # ~/.bashrc for interactive shells only, and ~/.profile only for LOGIN shells,
    # while `ssh host "cmd"` is neither. On the bench VM both composer and rr live
    # there, so the bare names used to fail with "command not found" (composer) and
    # a missing vendor/bin/rr - and because neither step is fatal, the run went on
    # to measure the PREVIOUSLY INSTALLED vendor tree. Prepending the directory once
    # here fixes both, and every later ssh in this script inherits the same shape.
    $homeBin = [char]36 + 'HOME/bin:'
    Write-Host "==> composer install on remote..." -ForegroundColor Cyan
    ssh $SshTarget "export PATH=`"$homeBin`$PATH`"; cd $RemoteDir && composer install --no-interaction 2>&1 | tail -5"
    if ($LASTEXITCODE -ne 0) { throw 'composer install failed' }

    # Verify the INSTALLED code matches the ref we are about to stamp.
    #
    # This is the guard for a real, shipped defect. Both libraries are composer
    # PATH repositories, so what runs is whatever composer.lock pinned at the last
    # `composer update` -- NOT whatever the host checkout is at. On 2026-12-02 the
    # lock still pinned `fa07191` (v0.6.0-4) and `6dbb1df` (v0.6.0-17) while the
    # host checkouts -- and therefore every stamp this launcher wrote -- said
    # v0.7.0. The suite and the view-engine run both measured the older code and
    # published it under the newer release's name.
    #
    # Nothing could catch it. The stamp is `git describe` on the HOST, and the
    # sync excludes `.git`, so the VM has no tags to compare against. The dataset
    # was internally consistent, the parity gate agreed with itself, and every
    # test passed -- the one fact that was wrong was the version string.
    #
    # So compare the lock's recorded ref against installed.json's, and refuse when
    # they differ. `composer install` is supposed to make them equal; if it did
    # not, the install did not do what this run assumes it did.
    #
    # The check is a FILE on the VM rather than an inline `php -r` string. Inline
    # is what broke the first attempt at this guard: the script is wrapped in a
    # double-quoted PowerShell string destined for a double-quoted ssh argument,
    # and `$p`, `$n`, `$have` and every `"` inside the PHP get expanded or eaten
    # by PowerShell before bash ever sees them. A file has no quoting layer.
    $localCheck = Join-Path ([System.IO.Path]::GetTempPath()) "refcheck-$PID.php"
    $remoteCheck = '/tmp/refcheck-' + $PID + '.php'
    [System.IO.File]::WriteAllText($localCheck, @'
<?php
declare(strict_types=1);

/**
 * Refuse to run when the INSTALLED code is not the code composer.lock pins.
 *
 * Both sailantis packages are composer PATH repositories, so what executes is
 * whatever the lock recorded at the last `composer update` -- not the host
 * checkout the launcher reads its version stamp from. Printed as
 * `<VERDICT> <package> lock=<sha> installed=<sha>` and consumed by run-remote.ps1.
 *
 * The lock-vs-installed comparison answers "which COMMIT". It cannot answer
 * "which DIRECTORY", and those are different questions. Both records are written
 * by the same `composer update`, so a glob path repository that resolved to the
 * wrong checkout produces two records that agree with each other perfectly. On
 * 2026-12-03 a stray `../azera-framework-old-v060` beside the synced
 * `../azera-framework` did exactly that: the guard reported OK on both packages
 * and the run measured code that no version string named.
 *
 * So each installed package is also RESOLVED ON DISK and compared against the
 * sibling directory the launcher actually synced.
 */
$root = $argv[1] ?? '.';
$lock = json_decode((string) file_get_contents($root . '/composer.lock'), true);
$inst = json_decode((string) file_get_contents($root . '/vendor/composer/installed.json'), true);
if (!is_array($lock) || !is_array($inst)) {
    fwrite(STDERR, "refcheck: cannot read composer.lock or installed.json\n");
    exit(1);
}
$installed = $inst['packages'] ?? $inst;
$have = [];
foreach ($installed as $p) {
    $have[$p['name']] = $p['dist']['reference'] ?? $p['source']['reference'] ?? '';
}

$bad = 0;
foreach (['sailantis/azera-framework', 'sailantis/clarity-engine'] as $name) {
    $want = '';
    foreach ($lock['packages'] as $p) {
        if ($p['name'] === $name) {
            $want = $p['dist']['reference'] ?? $p['source']['reference'] ?? '';
        }
    }
    $got = (string) ($have[$name] ?? '');
    if ($want === '' || $got === '') {
        echo "MISSING {$name} lock={$want} installed={$got}\n";
        $bad = 1;
        continue;
    }
    if (substr($want, 0, 12) === substr($got, 0, 12)) {
        echo 'OK ' . $name . ' lock=' . substr($want, 0, 12) . ' installed=' . substr($got, 0, 12) . "\n";
    } else {
        echo 'DRIFT ' . $name . ' lock=' . substr($want, 0, 12) . ' installed=' . substr($got, 0, 12) . "\n";
        $bad = 1;
    }

    // WHICH DIRECTORY, not WHICH COMMIT. Both records above come from the same
    // `composer update`, so a glob path repository that resolved to the wrong
    // checkout leaves them agreeing with each other. Only a realpath comparison
    // answers the directory question.
    $short        = substr($name, (int) strpos($name, '/') + 1);
    $expected     = dirname($root) . '/' . $short;
    $installedDir = $root . '/vendor/' . $name;

    // A COPIED install (composer's `"symlink": false`) is a real directory in
    // vendor/, so comparing it against the sibling would report a wrong tree on
    // every run of a legitimate configuration. The directory question only has
    // an answer for a path install, which composer materialises as a symlink.
    // A copy is therefore UNVERIFIED here rather than assumed correct.
    if (!is_link($installedDir)) {
        continue;
    }

    $expectedReal = realpath($expected);
    $actualReal   = realpath($installedDir);
    if ($expectedReal === false || $actualReal === false) {
        $bad = 1;
        echo 'NOWHERE ' . $name . ' expected=' . ($expectedReal === false ? $expected : $expectedReal)
            . ' installed=' . ($actualReal === false ? $installedDir : $actualReal) . "\n";
        continue;
    }
    if ($expectedReal !== $actualReal) {
        $bad = 1;
        echo 'WRONGTREE ' . $name . ' expected=' . $expectedReal . ' installed=' . $actualReal . "\n";
    }
}

exit($bad);
'@, (New-Object System.Text.UTF8Encoding $false))
    scp -q $localCheck "${SshTarget}:$remoteCheck"
    if ($LASTEXITCODE -ne 0) { Remove-Item $localCheck -Force -EA SilentlyContinue; throw 'could not upload the ref check' }
    # The trailing `rm -f` would be the last command in this ssh invocation and
    # therefore become the exit status, so a guard that FAILED would report 0.
    # Capture the verdict first and re-exit with it.
    $refCheck = ssh $SshTarget ("php $remoteCheck $RemoteDir; rc=`$?; rm -f $remoteCheck; exit `$rc")
    $refCheckExit = $LASTEXITCODE
    Remove-Item $localCheck -Force -ErrorAction SilentlyContinue
    $refCheck | ForEach-Object { Write-Host "    $_" }
    # The exit code is the guard's own verdict, and the line scan is a second,
    # independent signal: a guard that printed WRONGTREE but exited 0 must still
    # stop the run, and so must one whose exit code an operator's shell mangled.
    $sawVerdict = $false
    foreach ($line in @($refCheck)) {
        if ($line -match '^(DRIFT|MISSING|NOWHERE|WRONGTREE)') {
            $sawVerdict = $true
        }
    }
    if ($refCheckExit -ne 0 -or $sawVerdict) {
        throw ("the installed sailantis packages do not match composer.lock: {0}`n" -f (($refCheck -join '; ')) +
            "What composer installed is what the benchmark will measure, so the version stamp would be a claim the code cannot back.`n" +
            "Refresh the lock (composer update sailantis/azera-framework sailantis/clarity-engine) and re-run.")
    }

    # The volucer binary lives outside vendor/ on the VM; a run never downloads it.
    # Its absence is reported by the run itself, not guessed at here.

    # The budget is stated, not inherited: the defaults live in run-http.php and
    # a silent default change must not silently change what a run measured.
    # -Quick deliberately overrides both (min(iters,100), min(runs,3)).
    $budgetArgs = if ($Quick) { '--quick' } else { '--iterations-per-run=1000 --runs=10' }
    # Boot-only / mem-only measure probes and nothing else (minutes/seconds,
    # not hours) and write temp/{bootonly,memonly}-*.json - they never write
    # the dataset, so the measured latency numbers stay intact. Both ignore the
    # latency budget entirely, which is why they REPLACE it rather than narrow it.
    #
    # Mem-only also states its probe count explicitly: the per-request peak
    # varies run to run, so the figure is part of what a run measured, not an
    # implementation detail. It is recorded per row, so a dataset measured with
    # a different count cannot be described with this one's.
    if ($BootOnly) { $budgetArgs = '--boot-only' }
    if ($MemOnly) { $budgetArgs = "--mem-only --mem-repeats=$MemRepeats" }
    $log = "$RemoteDir/bench-run.log"

    # Install the JIT drop-in BEFORE the run starts.
    #
    # `opcache.jit` is PHP_INI_SYSTEM, so it cannot be set per FPM pool: the pool
    # accepts `php_admin_value[opcache.jit]` silently and the worker still reports
    # `disable` (verified 2026-11-11 by serving a request through the pool). Every
    # SAPI the benchmark runs - fpm for nginx, cgi for volucer's spawn_cgi arm, cli
    # for the volucer attach workers - therefore needs the setting in its own
    # conf.d, which is what this does. Doing it here rather than by hand means a
    # fresh VM, or a reimaged one, cannot silently measure without JIT while the
    # dataset says otherwise: deploymentJit() probes the live interpreter, so a
    # mismatch would show up as "JIT: off" in the published page rather than as a
    # quietly different number.
    Write-Host "==> installing JIT ini for fpm/cgi/cli..." -ForegroundColor Cyan
    $jitIni = "opcache.jit=tracing`nopcache.jit_buffer_size=64M`n"
    $jitB64 = [Convert]::ToBase64String([Text.Encoding]::ASCII.GetBytes($jitIni))
    $phpSeries = if ($PhpFpm -match 'php-fpm(\d+\.\d+)$') { $Matches[1] } else { '8.3' }
    $installJit = "for s in fpm cgi cli; do sudo -n cp /tmp/bench-99-jit.ini /etc/php/$phpSeries/`$s/conf.d/99-jit.ini; done && sudo -n systemctl restart php$phpSeries-fpm"
    ssh $SshTarget "echo '$jitB64' | base64 -d > /tmp/bench-99-jit.ini && $installJit && echo 'JIT ini installed'"
    if ($LASTEXITCODE -ne 0) { throw 'could not install the JIT ini (opcache.jit is PHP_INI_SYSTEM, so the run would measure with JIT off)' }

    # State the measured build to the harness. The VM has no .git to read (see
    # Sync-Source), so without this the ref is unanswerable there and the dataset
    # would carry no build identity at all. Passed through env rather than as a
    # CLI flag so it cannot be interleaved into run-http.php's argument list -
    # getopt stops at the first positional token, and a stray one silently
    # discards every option after it (including --out).
    if ($FrameworkRef -eq '') {
        Write-Warning 'could not determine the azera-framework ref; the dataset will stamp it as unknown'
    }
    else {
        Write-Host "==> azera-framework ref: $FrameworkRef" -ForegroundColor Cyan
    }

    # Clarity is the SECOND path repository azera renders through, and it ships on
    # its own schedule: two runs can stamp the same framework ref and still have
    # executed different Clarity builds. `env.azera_dependencies.clarity.ref`
    # exists to tell those apart, and it can only do that if the ref is stated
    # here -- the VM has no .git for it either.
    if ($ClarityRef -eq '') {
        Write-Warning 'could not determine the clarity-engine ref; the dataset will stamp it as unknown'
    }
    else {
        Write-Host "==> clarity-engine ref: $ClarityRef" -ForegroundColor Cyan
    }

    Write-Host "==> launching benchmark in tmux (log: bench-run.log, out: ${OutName}.json)..." -ForegroundColor Cyan
    # The tmux session detaches immediately, so a run-http.php that rejects its arguments
    # (an unknown --servers value, a bad option) dies in the background and the launcher
    # still prints "launched". What the operator then reads with -Status is the PREVIOUS
    # invocation's log, which looks like a normal run of the wrong dataset. So the log is
    # checked for a fatal before reporting success.
    # PATH is prefixed for the same reason as composer/rr above: the tmux shell is
    # a fresh non-interactive bash, so ~/bin is not on PATH there either.
    $homeBin = [char]36 + 'HOME/bin:'
    ssh $SshTarget "tmux kill-session -t bench 2>/dev/null; tmux new -d -s bench 'cd $RemoteDir && export PATH=`"$homeBin`$PATH`" && AZERA_FRAMEWORK_REF=$FrameworkRef CLARITY_ENGINE_REF=$ClarityRef php scripts/run-http.php --apps=$Apps --servers=$Servers --php-cli=$PhpCli --php-fpm=$PhpFpm $budgetArgs --out=$OutPrefix > bench-run.log 2>&1'"
    if ($LASTEXITCODE -ne 0) { throw 'tmux launch failed' }

    Start-Sleep -Seconds 3
    $early = ssh $SshTarget "cd $RemoteDir && grep -m1 -E '^\[run-http\]|Fatal error|^PHP Fatal' bench-run.log || true"
    if ($early) {
        throw ("run-http.php refused the run:`n" + ($early -join "`n") +
            "`n`n(Arguments sent: --apps=$Apps --servers=$Servers $budgetArgs --out=$OutPrefix)")
    }
    Write-Host '==> launched. Watch with: .\scripts\run-remote.ps1 -Status' -ForegroundColor Green
}

function Show-Status {
    ssh $SshTarget "tail -n 40 $RemoteDir/bench-run.log 2>/dev/null || echo 'no log yet'; echo; tmux ls 2>&1 | grep -i bench || true"
}

function Get-Results {
    $local = Join-Path $Root 'results'
    New-Item -ItemType Directory -Force -Path $local | Out-Null

    # Boot-only / mem-only fetch the per-block probe files instead of a
    # dataset; they are merged into the EXISTING dataset locally, so the
    # measured latency numbers are neither re-measured nor replaced.
    if ($BootOnly -or $MemOnly) {
        $kind = if ($BootOnly) { 'bootonly' } else { 'memonly' }
        $merge = if ($BootOnly) { 'merge-boot' } else { 'merge-mem' }
        Write-Host "==> fetching $kind probe files..." -ForegroundColor Cyan
        $probeDir = Join-Path $Root "temp/$kind"
        New-Item -ItemType Directory -Force -Path $probeDir | Out-Null
        scp "${SshTarget}:$RemoteDir/temp/$kind-*.json" $probeDir
        if ($LASTEXITCODE -ne 0) { throw "scp of $kind files failed" }
        Write-Host "==> merging into results/real-deployments.json..." -ForegroundColor Cyan
        Push-Location $Root
        $files = Get-ChildItem (Join-Path $probeDir '*.json') | ForEach-Object { $_.FullName }
        php scripts/$merge.php results/real-deployments.json @files
        if ($LASTEXITCODE -ne 0) { Pop-Location; throw "$merge.php failed" }
        php scripts/report.php --dataset=results/real-deployments.json --force-dataset --out=results/real-report
        Pop-Location
        Write-Host "==> $kind merged + report regenerated (results/real-report)." -ForegroundColor Green
        return
    }

    Write-Host "==> fetching $OutPrefix.json ..." -ForegroundColor Cyan
    scp "${SshTarget}:$RemoteDir/$OutPrefix.json" (Join-Path $local "$OutName.json")
    if ($LASTEXITCODE -ne 0) { throw 'scp failed' }

    # The dataset carries the ref the run was LAUNCHED with; say it out loud so
    # the operator is not left weighing a later dirty-tree warning against a stamp
    # they have to go digging for. See Resolve-FetchedStamp for why this is read
    # from the dataset rather than re-derived from the worktree.
    #
    # `frameworks.azera.ref`, not `azera_framework_ref`: the suite dataset nests
    # the version under the app it belongs to, and a wrong field name here fails
    # SILENTLY into the fallback -- which is the same "looks fine, says nothing"
    # shape this whole helper exists to remove. Hence the explicit test below.
    $stamp = Resolve-FetchedStamp (Join-Path $local "$OutName.json") 'frameworks.azera.ref' { $null }
    if ($stamp) { Write-Host "    measured azera-framework: $stamp" -ForegroundColor DarkGray }
    else { Write-Warning "the fetched dataset declares no azera version; it will publish without one" }

    # Printed for the same reason as the framework stamp, and separately because
    # it is a separate build: azera's rendering rows execute Clarity, so a
    # dataset that names the framework but not the engine cannot answer "which
    # code produced this number" for the pages that render.
    $clStamp = Resolve-FetchedStamp (Join-Path $local "$OutName.json") 'azera_dependencies.clarity.ref' { $null }
    if ($clStamp) { Write-Host "    measured clarity-engine:  $clStamp" -ForegroundColor DarkGray }
    else { Write-Warning "the fetched dataset declares no clarity version; azera rendering rows are unattributed" }

    Write-Host '==> regenerating report locally...' -ForegroundColor Cyan
    Push-Location $Root
    if ($Quick) {
        # No --publish (a smoke run is for reading, not for quoting) and a
        # scratch --out: the default output dir is docs/benchmarks, so a smoke
        # render would otherwise overwrite the published views with 100x3 data.
        php scripts/report.php --dataset="results/$OutName.json" --out="results/$OutName-report"
    }
    elseif ($Out -ne '') {
        # A partial re-measure is a FRAGMENT: it holds only the apps it measured,
        # so rendering it as a report would publish a dataset that is missing
        # every other framework. It is fetched to be spliced (merge-app.php /
        # merge-modes.php) and re-rendered from the result, never published
        # as-is. Rendering it into a scratch dir keeps the fetch useful for a
        # look-at-it check without touching docs/benchmarks.
        php scripts/report.php --dataset="results/$OutName.json" --out="results/$OutName-report"
        Write-Host ("    (partial run: fetched only. Splice it into results/real-deployments.json " +
            'with merge-app.php, then re-render. Nothing was published.)') -ForegroundColor Yellow
    }
    else {
        php scripts/report.php --dataset="results/$OutName.json" --publish=framework

        # The homepage section is a SECOND consumer of this same dataset and it
        # was the one that drifted: the framework docs were republished and the
        # product page kept a chart drawn from the previous run, so two pages
        # describing one release disagreed about the same number. Nothing in
        # either repository compares them, which is why it survived.
        #
        # Regenerated only when a homepage checkout is beside this repository --
        # a standalone checkout still publishes the docs. A failure here is an
        # error, not a warning: the figures the docs now state have been written,
        # and leaving the product page on the previous run is exactly the state
        # this call exists to prevent.
        if (Test-Path (Join-Path $Root '../sailantis-homepage')) {
            php scripts/homepage-report.php
            if ($LASTEXITCODE -ne 0) { Pop-Location; throw 'homepage-report.php failed' }
        }
        else {
            Write-Host ('    (no ../sailantis-homepage checkout beside this repository: ' +
                'the product page was NOT regenerated)') -ForegroundColor Yellow
        }
    }
    Pop-Location
    Write-Host '==> fetched + report regenerated.' -ForegroundColor Green
}

# Run the template-engine harness on the VM.
#
# Shape differs from Invoke-RemoteRun in three ways, and all three are the point
# of having a separate path:
#
#  1. NO server. Nothing is installed, no nginx/volucer pool starts - the
#     harness renders in-process, so there is no readiness wait and no deploy
#     stamping to get wrong.
#  2. The PARITY gate runs first. verify.php proves all five engines still
#     render an equivalent page; a wrong page is far easier to notice than a
#     wrong millisecond, so a mismatch must stop the run rather than land in a
#     published chart.
#  3. It is launched under tmux with a log, exactly like the suite run, so a
#     dropped ssh connection cannot kill a measurement halfway through.
#
# The payload is uploaded as an LF-only script rather than inlined: the remote
# command contains $var and &&, both of which a PowerShell double-quoted ssh
# argument expands or parses LOCALLY (this cost real debugging cycles on the
# suite path).
function Invoke-ViewEngineRun {
    # `composer` is not on a non-interactive ssh PATH: it lives in ~/bin, which
    # only a LOGIN shell adds. The suite path below learned this already and
    # prefixes $HOME/bin; this one did not, so the whole mode died at the first
    # command with "composer: command not found" after the payload was uploaded.
    # The tmux line needs it too: tmux starts a fresh shell that inherits this
    # environment, and without it the harness would run a VM tree whose vendor/
    # was never refreshed for the commit that was just synced.
    $homeBin = [char]36 + 'HOME/bin:'

    Write-Host '==> view-engine run: composer install on remote (needed for the adapters)...' -ForegroundColor Cyan
    ssh $SshTarget "export PATH=`"$homeBin`$PATH`"; cd $RemoteDir && composer install --no-interaction 2>&1 | tail -5"
    if ($LASTEXITCODE -ne 0) { throw 'composer install failed' }

    # The dataset name carries the BUDGET as well as the date, because a figure
    # published from this run is captioned with what it measured, and a second
    # run the same day at a different budget must not overwrite the first.
    # $VeTag covers the other collision: same budget, same day, different code.
    $stamp = Get-Date -Format 'yyyy-MM-dd'
    $tagPart = if ($VeTag -ne '') { "-$VeTag" } else { '' }
    $prefix = "results/view-engine-$stamp$tagPart-$($VeIterations)x$($VeRuns)-items$($VeItems)"

    # The ini overrides, as a single shell word so an empty value cannot leave a
    # dangling line continuation in the payload below.
    $veIniArg = if ($VeIni -ne '') {
        if ($VeIni -notmatch '^[A-Za-z0-9_.=,-]+$') {
            throw "VeIni contains characters that would need shell quoting: '$VeIni'"
        }
        "--php-ini=$VeIni"
    }
    else { '' }

    $payload = @"
#!/usr/bin/env bash
set -euo pipefail
cd "`$HOME/workspace/azera-competition"

# `php` itself is on the system PATH, but nothing else this needs is: the
# harness's own composer-adjacent tooling and any future helper in ~/bin would
# not be found from a non-login shell. Stated here rather than inherited, so the
# run does not depend on how tmux was started.
export PATH="`$HOME/bin:`$PATH"

export AZERA_FRAMEWORK_REF="$FrameworkRef"
export CLARITY_ENGINE_REF="$ClarityRef"

echo '=== provenance ==='
echo "azera-framework: `$AZERA_FRAMEWORK_REF"
echo "clarity-engine:  `$CLARITY_ENGINE_REF"

echo '=== parity gate ==='
php -d opcache.enable_cli=1 benchmarks/view-engine/verify.php

echo
echo '=== harness ==='
php -d opcache.enable_cli=1 benchmarks/view-engine/run.php \
  --engines=$VeEngines \
  --iterations-per-run=$VeIterations \
  --runs=$VeRuns \
  --items=$VeItems $veIniArg \
  --out=$prefix

echo
echo '=== done ==='
"@

    # LF-only before it reaches bash: the working tree is CRLF on Windows, and
    # bash treats a trailing CR as part of the token, so `fi\r` / `then\r` fail
    # to parse with a message that blames the remote shell.
    $payload = $payload -replace "`r`n", "`n"
    $local = Join-Path $Root 'temp/ve-run.sh'
    New-Item -ItemType Directory -Force -Path (Join-Path $Root 'temp') | Out-Null
    [System.IO.File]::WriteAllText($local, $payload, (New-Object System.Text.UTF8Encoding($false)))

    # Upload and launch. `cmd` has been seen to fall off PATH mid-session in
    # this workspace, so it is addressed absolutely rather than by name.
    $cmdExe = Join-Path $env:SystemRoot 'System32/cmd.exe'
    $copy = & $cmdExe /c "scp `"$local`" ${SshTarget}:/tmp/ve-run.sh 2>&1"
    if ($LASTEXITCODE -ne 0) { throw "scp of ve-run.sh failed: $copy" }
    $veLog = "ve-run.log"
    Write-Host "==> launching view-engine harness in tmux (log: $veLog, out: $prefix)..." -ForegroundColor Cyan
    # The refs travel in the ENVIRONMENT, for the same reason the suite run does
    # it: the VM's sync excludes .git, so a ref read there would come from a stale
    # checkout. The host that tarred the tree is the only party that knows which
    # tree it shipped, so it states both refs and the harness records them.
    if ($FrameworkRef -eq '') { Write-Warning 'azera-framework ref unknown; the framework will stamp as unknown' }
    if ($ClarityRef -eq '') { Write-Warning 'clarity-engine ref unknown; clarity will stamp as unknown' }
    ssh $SshTarget "rm -f $RemoteDir/$veLog; tmux kill-session -t ve 2>/dev/null; tmux new -d -s ve 'bash /tmp/ve-run.sh > $RemoteDir/$veLog 2>&1'"
    if ($LASTEXITCODE -ne 0) { throw 'tmux launch failed' }

    Write-Host "    prefix on the VM: $prefix" -ForegroundColor Yellow
    Write-Host "    watch with: ssh $SshTarget 'tail -n 30 $RemoteDir/$veLog'" -ForegroundColor Yellow
}

function Get-ViewEngineResults {
    $local = Join-Path $Root 'benchmarks/view-engine'
    New-Item -ItemType Directory -Force -Path $local | Out-Null
    Write-Host '==> view-engine run status...' -ForegroundColor Cyan
    ssh $SshTarget "tail -n 12 $RemoteDir/ve-run.log 2>/dev/null || echo 'no log yet'"

    # The run's OWN log names the dataset it wrote, so read that. The line is
    # `Wrote results to: <abs path>.json and .csv`, printed by the harness at the
    # end; an earlier version of this looked for `out: <prefix>`, which the log
    # never contains, so the lookup always came back empty and the fetch silently
    # fell through to the newest-file guess - the very method it was meant to
    # replace. A guard that cannot fail loudly is worse than no guard.
    #
    # The prefix AND the " and .csv" suffix are stripped IN POWERSHELL. Stripping
    # the suffix remotely with `sed 's/ and .csv\$//'` inside this double-quoted
    # string protects `$/` from PowerShell but hands sed a LITERAL backslash-dollar,
    # which matches a `$` character that never appears - so the expression matched
    # nothing, `$fromLog` kept the trailing " and .csv", failed its `\.json$` test,
    # and the fetch ALWAYS fell through to the newest-file guess. It cost a full
    # 45-minute run on the waiter path (temp/wait-and-fetch-ve.ps1); the same trap
    # lived here. Do not solve PowerShell quoting by adding quoting.
    Write-Host '==> locating the dataset named by the run log...' -ForegroundColor Cyan
    $raw = ssh $SshTarget "grep 'Wrote results to' $RemoteDir/ve-run.log 2>/dev/null | tail -1"
    $fromLog = if ($raw) { ($raw | Select-Object -First 1).Trim() } else { '' }
    $fromLog = $fromLog -replace '^Wrote results to:\s*', '' -replace '\s+and\s+\.csv$', ''
    $fromLog = $fromLog.Trim()

    # DID THE RUN ACTUALLY FINISH? Ask before fetching anything.
    #
    # The harness exits 1 when it could not measure a cell, and the launched
    # script is `set -euo pipefail`, so a failing harness aborts it and the
    # `=== done ===` marker is NEVER printed. That marker is therefore a reliable
    # "the whole run completed" signal, and it is the one this checks.
    #
    # This matters because the next step FETCHES A DATASET AND RENDERS THE PAGE
    # THAT GETS PUBLISHED. On 2026-10-10 the harness wrote a dataset with six
    # engines on the `sample` page instead of seven and exited 0; had it exited
    # non-zero, the log would have said `Wrote results to:` and nothing else, and
    # this fetch would have carried the incomplete table straight to publication.
    # The exit code the harness now sets is only worth having if the step that
    # publishes something reads it, and this is that step.
    #
    # Checked as a POSITIVE marker, not grepped for the failure banner: a truncated
    # or rotated log loses the banner silently, and absence of evidence would then
    # read as success.
    $done = ssh $SshTarget "grep -c '=== done ===' $RemoteDir/ve-run.log 2>/dev/null || echo 0"
    $doneOk = (($done | Select-Object -First 1) -join '').Trim() -match '^[1-9]'
    if (-not $doneOk) {
        Write-Host '--- the run did not report completion; its log tail is: ---' -ForegroundColor Red
        ssh $SshTarget "tail -n 25 $RemoteDir/ve-run.log 2>/dev/null || echo '(no log)'"
        if (-not $AllowIncomplete) {
            throw ("the view-engine run on the VM never printed '=== done ===', so it did not " +
                'finish cleanly and its dataset is INCOMPLETE. Nothing was fetched or rendered. ' +
                'Inspect the log above, or pass -AllowIncomplete to fetch it anyway (for ' +
                'inspection only - it must not be published).')
        }
        Write-Warning ('the run did not report completion, but -AllowIncomplete was given; ' +
            'continuing - the result MUST NOT be published as the figures for a release')
    }

    if ($fromLog -ne '' -and $fromLog -match '\.json$') {
        $remote = $fromLog
        $exists = ssh $SshTarget "test -f '$remote' && echo OK || echo MISSING"
        if (($exists -join '') -notmatch 'OK') {
            throw ("the run log names '$remote', but it does not exist on the VM. " +
                'The run has probably not finished writing its dataset; wait for its closing marker first.')
        }
        Write-Host "    from log: $remote" -ForegroundColor Yellow
    } else {
        Write-Warning 'the run log did not name an output dataset; falling back to the newest, which may be an EARLIER run'
        $remote = ssh $SshTarget "ls -1t $RemoteDir/results/view-engine-*.json 2>/dev/null | head -1"
        if ($LASTEXITCODE -ne 0 -or -not $remote) { throw 'no view-engine dataset found on the VM' }
        $remote = ($remote | Select-Object -First 1).Trim()
        Write-Host "    newest: $remote" -ForegroundColor Yellow
    }

    # Split on '/' rather than Split-Path -Leaf: a remote path separator, and
    # Windows' own path API is not the thing to ask about a POSIX path.
    $name = ($remote -split '/')[-1]

    scp "${SshTarget}:$remote" (Join-Path $local $name)
    if ($LASTEXITCODE -ne 0) { throw 'scp of the dataset failed' }
    $csv = $remote -replace '\.json$', '.csv'
    scp "${SshTarget}:$csv" (Join-Path $local (Split-Path -Leaf $csv))
    if ($LASTEXITCODE -ne 0) { Write-Warning 'csv not fetched (the JSON is the artifact that matters)' }

    # State the refs the run was LAUNCHED with, read back from the dataset rather
    # than re-derived from the worktree -- see Resolve-FetchedStamp. The two are
    # the same tree only if nobody touched it between launch and fetch, and this
    # is exactly the check that made 2026-12-02 confusing: the run launched clean,
    # the host was edited hours later, and the fetch warned about the edit.
    $dsPath = Join-Path $local $name
    $fwStamp = Resolve-FetchedStamp $dsPath 'azera_framework_ref' { $null }
    $clStamp = Resolve-FetchedStamp $dsPath 'engine_versions.clarity.ref' { $null }
    if ($fwStamp) { Write-Host "    measured azera-framework: $fwStamp" -ForegroundColor DarkGray }
    if ($clStamp) { Write-Host "    measured clarity-engine:  $clStamp" -ForegroundColor DarkGray }

    Write-Host '==> rendering the report locally...' -ForegroundColor Cyan
    Push-Location $Root
    # NOT published from here. Publishing is a deliberate second step: the
    # figures are spliced into two other repositories' README/docs, so the
    # operator reads the rendered page first and then decides to publish.
    php scripts/view-engine-report.php --dataset="benchmarks/view-engine/$name"
    if ($LASTEXITCODE -ne 0) { Pop-Location; throw 'view-engine report failed' }
    Pop-Location

    Write-Host "==> fetched + rendered. Dataset: benchmarks/view-engine/$name" -ForegroundColor Green
    Write-Host '    Publish with: php scripts/view-engine-report.php --dataset=... --publish=clarity-docs,framework' -ForegroundColor Yellow
    # The product page is a SECOND consumer of this dataset, and publishing the
    # docs without it is how the two pages came to describe one release with two
    # different numbers. Named here so the pair is not forgotten, and named with
    # the dataset rather than left to the script's own default: a bare run picks
    # the newest full-budget file, which is the JIT-off arm when one exists.
    if (Test-Path (Join-Path $Root '../sailantis-homepage')) {
        Write-Host "    then the homepage: php scripts/clarity-homepage-report.php --dataset=`"benchmarks/view-engine/$name`"" -ForegroundColor Yellow
    }
}

if ($Run -and $ViewEngine) { $FrameworkRef = Get-AzeraFrameworkRef; $ClarityRef = Get-ClarityRef; Sync-Source; Invoke-ViewEngineRun; exit 0 }
if ($Fetch -and $ViewEngine) { Get-ViewEngineResults; exit 0 }

if ($Run) { $FrameworkRef = Get-AzeraFrameworkRef; $ClarityRef = Get-ClarityRef; Sync-Source; Invoke-RemoteRun; exit 0 }
if ($Status) { Show-Status; exit 0 }
if ($Fetch) { Get-Results; exit 0 }

Write-Host 'Nothing to do. Use -Run, -Status or -Fetch. (-Run -Quick for a smoke run.)'
exit 1
