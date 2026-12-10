<#
.SYNOPSIS
    Build, upload and hand off a release for the HakimeRAD booking host.

.DESCRIPTION
    Runs on a workstation. Produces a clean artifact (no vendor, no .env, no tests, no
    var), uploads it over FTPS, and prints the single command to run in the control
    panel's Terminal. The host has no reachable SSH, so the server-side half of the
    deployment is deploy.sh, which lives in this directory and is uploaded alongside.

    Credentials come from the environment, never from this file:
        $env:DEPLOY_FTP_USER
        $env:DEPLOY_FTP_PASS

.EXAMPLE
    $env:DEPLOY_FTP_USER='hakimevx'; $env:DEPLOY_FTP_PASS='...'
    ./deploy.ps1 -Environment staging
#>
[CmdletBinding()]
param(
    [ValidateSet('staging', 'production')]
    [string]$Environment = 'staging',

    [string]$Id = (Get-Date -Format 'yyyyMMdd-HHmmss'),

    [string]$HostName = 'uk-shared01.dapanel.net',

    # A release built from uncommitted work cannot be traced to anything, and the artifact's `RELEASE`
    # file would name a commit that does not describe what is inside it. That is worse than no stamp,
    # because it looks like provenance. Deliberate builds from a dirty tree pass this switch and are
    # stamped `dirty=1`, which deploy.sh prints at stage 1 for whoever reads the log later.
    [switch]$AllowDirty,

    # Build and verify the artifact, then stop before uploading it.
    #
    # Without this the build and the upload were one command, so the artifact could not be inspected
    # before it was published - PF-2 (`unzip -l`) had to be run against something a credential had
    # already put on the host, and a reviewer without the FTPS password could not produce a build at
    # all. The credential is an upload credential; needing it to compile a zip was an accident of the
    # script's shape. PF-1 and PF-2 are now reachable without it.
    [switch]$BuildOnly
)

$ErrorActionPreference = 'Stop'

# Each environment has its own hostname directory and its own public URL.
$targets = @{
    staging    = @{ Path = '/domains/staging-booking.hakimerad.com'; Url = 'https://staging-booking.hakimerad.com' }
    production = @{ Path = '/domains/booking.hakimerad.com';         Url = 'https://booking.hakimerad.com' }
}
$target = $targets[$Environment]

if (-not $BuildOnly -and (-not $env:DEPLOY_FTP_USER -or -not $env:DEPLOY_FTP_PASS)) {
    throw 'Set DEPLOY_FTP_USER and DEPLOY_FTP_PASS in the environment first, or pass -BuildOnly to build without uploading.'
}

$repo = Split-Path -Parent $PSScriptRoot
$stage = Join-Path ([IO.Path]::GetTempPath()) "booking-release-$Id"
$zip = Join-Path ([IO.Path]::GetTempPath()) "booking-$Environment-$Id.zip"

Write-Host "== 1/5 stage $Id"
if (Test-Path $stage) { Remove-Item $stage -Recurse -Force }
New-Item -ItemType Directory -Path $stage | Out-Null

foreach ($dir in @('bin', 'src', 'templates', 'routes', 'database', 'public')) {
    Copy-Item (Join-Path $repo $dir) -Destination $stage -Recurse -Force
}
foreach ($file in @('composer.json', 'composer.lock')) {
    Copy-Item (Join-Path $repo $file) -Destination $stage -Force
}

# The document-root rules travel with the release.
#
# `deploy/` used to be excluded, on the reasoning that it is tooling rather than application. That was
# wrong in one direction that matters: `deploy.sh` installs `.htaccess` from the artifact (stage 8), so
# an artifact without `deploy/` cannot install the redirect map and falls back to preserving whatever
# the host already has. On 10 December that served 404 on five indexed URLs while the deploy printed
# OK (TD-BLD-03). Only the document-root files are shipped - the two rule sets stage 8 installs, plus
# entrypoint.php so the artifact describes its own document root rather than relying on a sibling file.
# The harness, the scripts and the runner stay out of the release.
$deployStage = Join-Path $stage 'deploy'
New-Item -ItemType Directory -Path $deployStage | Out-Null
foreach ($file in @('htaccess.production', 'htaccess.staging', 'entrypoint.php')) {
    $source = Join-Path $repo "deploy/$file"
    if (-not (Test-Path $source)) { throw "deploy/$file is missing from the repository" }
    Copy-Item $source -Destination $deployStage -Force
}

Write-Host "== 2/5 stamp the artifact"
$commit = 'unknown'
$dirtyFiles = 0
try {
    $commit = (& git -C $repo rev-parse HEAD 2>$null)
    if ($LASTEXITCODE -ne 0 -or -not $commit) {
        $commit = 'unknown'
    } else {
        $commit = $commit.Trim()
        $dirtyFiles = @(& git -C $repo status --porcelain 2>$null).Count
    }
}
catch {
    # git absent from PATH is not a reason to refuse to build; it is a reason to say the commit is unknown.
    $commit = 'unknown'
    $dirtyFiles = 0
}

if ($commit -eq 'unknown') {
    Write-Warning 'git could not be read: this artifact will be stamped commit=unknown and cannot be traced to a revision.'
}
elseif ($dirtyFiles -gt 0 -and -not $AllowDirty) {
    throw "the working tree has $dirtyFiles uncommitted path(s). Commit them, or pass -AllowDirty to build anyway (the artifact is then stamped dirty=1)."
}

$built = (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
$stamp = @(
    "release=$Id"
    "environment=$Environment"
    "commit=$commit"
    "dirty=$dirtyFiles"
    "built=$built"
    "builder=$env:USERNAME"
) -join "`n"

# Written UTF-8 without a BOM: deploy.sh prints this file verbatim at stage 1, and a BOM arrives on the
# operator's terminal as three bytes of noise before "release=".
$stampPath = Join-Path $stage 'RELEASE'
[IO.File]::WriteAllText($stampPath, $stamp + "`n", (New-Object System.Text.UTF8Encoding($false)))
Write-Host "  commit $commit$(if ($dirtyFiles -gt 0) { " (+$dirtyFiles uncommitted)" })"

Write-Host "== 3/5 archive"
if (Test-Path $zip) { Remove-Item $zip -Force }

# Compress-Archive writes entry names with backslashes, and `unzip` on the host refuses
# such an archive ("appears to use backslashes as path separators"). Build the entries
# explicitly, normalised to forward slashes, and assert it before uploading.
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$archive = [System.IO.Compression.ZipFile]::Open($zip, [System.IO.Compression.ZipArchiveMode]::Create)
try {
    Get-ChildItem -Path $stage -Recurse -File -Force | ForEach-Object {
        $relative = $_.FullName.Substring($stage.Length + 1).Replace('\', '/')
        [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
            $archive, $_.FullName, $relative, [System.IO.Compression.CompressionLevel]::Optimal)
    }
}
finally {
    $archive.Dispose()
}

$check = [System.IO.Compression.ZipFile]::OpenRead($zip)
try {
    $bad = @($check.Entries | Where-Object { $_.FullName.Contains('\') })
    if ($bad.Count -gt 0) { throw "$($bad.Count) archive entries still use backslashes" }

    # The two entries the host now depends on. Both were missing on 10 December and nobody noticed
    # until the site was serving 404s, so their absence is a build failure rather than a warning.
    foreach ($required in @('RELEASE', 'deploy/htaccess.production', 'deploy/htaccess.staging', 'deploy/entrypoint.php')) {
        if (-not ($check.Entries | Where-Object { $_.FullName -eq $required })) {
            throw "artifact is missing $required"
        }
    }

    Write-Host "  $($check.Entries.Count) entries, all forward-slash, RELEASE and deploy/ present"
}
finally {
    $check.Dispose()
}

$sha = (Get-FileHash $zip -Algorithm SHA256).Hash.ToLower()
$size = [math]::Round((Get-Item $zip).Length / 1MB, 2)
Write-Host "  $zip ($size MB)"
Write-Host "  sha256 $sha"

if ($BuildOnly) {
    Write-Host "== 4/5 upload - skipped (-BuildOnly)"
    Write-Host "  the artifact is built and verified but not published; nothing on any host changed"
    Write-Host ''
    Write-Host 'To publish this exact artifact, with the credential set:'
    Write-Host "  ./deploy/deploy.ps1 -Environment $Environment -Id $Id"
    Write-Host 'It will rebuild and re-upload, so re-check the sha256 above against what the upload prints.'
    Remove-Item $stage -Recurse -Force
    exit 0
}

Write-Host "== 4/5 upload over FTPS"
$cred = "$($env:DEPLOY_FTP_USER):$($env:DEPLOY_FTP_PASS)"
$remote = "ftp://$HostName$($target.Path)/"

foreach ($pair in @(@($zip, "release-$Id.zip"), @((Join-Path $PSScriptRoot 'deploy.sh'), 'deploy.sh'))) {
    & curl.exe -sS --ssl-reqd --max-time 300 -u $cred -T $pair[0] "$remote$($pair[1])"
    if ($LASTEXITCODE -ne 0) { throw "upload failed for $($pair[1])" }
    Write-Host "  uploaded $($pair[1])"
}

Write-Host "== 5/5 next"
Write-Host ''
Write-Host 'Run this in the control panel Terminal (Terminal, then paste):'
Write-Host ''
# The checksum is printed inside the command, not only on the line below it: deploy.sh takes three
# arguments and refuses without the third, so the command it used to print failed with a usage error
# - and the operator's next move was to retype it from the record, which is where a checksum gets
# dropped or truncated.
Write-Host "  cd $($target.Path) && bash deploy.sh $Id release-$Id.zip $sha"
Write-Host ''
Write-Host 'First deploy to an environment with no schema yet? Use --bootstrap first:'
Write-Host "  bash deploy.sh --bootstrap $Id release-$Id.zip $sha"
Write-Host ''
Write-Host "Smoke target: $($target.Url)"
Write-Host "Record: id=$Id sha256=$sha"
Write-Host 'Delete release-*.zip and deploy.sh from the host when the release is settled.'

Remove-Item $stage -Recurse -Force
