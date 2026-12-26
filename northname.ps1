# northname for Windows. It takes the same words as ./northname and lets that program run on the server: it sends the project
# there, shows what it does, and brings back what has changed here (addresses, lock files, certificates, a backup). It needs
# only what Windows has: ssh, scp and tar. With WSL you can use ./northname itself, as on Linux.
#
#   .\northname.ps1 install
#   .\northname.ps1 update
#   .\northname.ps1                 without a word: a menu
#   powershell -ExecutionPolicy Bypass -File northname.ps1 install      where Windows doesn't run scripts
#
# The key is the one ssh finds: in Windows' own ssh-agent, in PuTTY's Pageant, or in your .ssh folder. Keep this file ASCII:
# Windows PowerShell reads scripts without a byte order mark as ANSI.

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$infra = Join-Path $root 'infra'
$state = Join-Path $infra 'state'
$hostsFile = if ($env:NORTHNAME_HOSTS_FILE) { $env:NORTHNAME_HOSTS_FILE } else { Join-Path $infra 'hosts.conf' }
$utf8 = New-Object System.Text.UTF8Encoding($false)
$words = @($args | ForEach-Object { [string]$_ })
# The command is the first word that isn't an option; $at is where it stands.
$at = 0
while ($at -lt $words.Count -and $words[$at].StartsWith('--')) { $at += if ($words[$at] -eq '--answers') { 2 } else { 1 } }
$command = if ($at -lt $words.Count) { $words[$at] } else { '' }
$object = if ($at + 1 -lt $words.Count -and -not $words[$at + 1].StartsWith('--')) { $words[$at + 1] } else { '' }

function Stop-Here([string]$Text) { Write-Host $Text -ForegroundColor Red; exit 1 }
foreach ($tool in 'ssh', 'scp', 'tar.exe') { if (-not (Get-Command $tool -ErrorAction SilentlyContinue)) { Stop-Here "$tool is missing. Windows has it: Settings > System > Optional features > OpenSSH Client." } }

function Get-Fact([string]$Key) {
  if (-not (Test-Path -LiteralPath $hostsFile)) { return '' }
  foreach ($line in [IO.File]::ReadAllLines($hostsFile)) { if ($line -match "^\s*$Key\s*=\s*(.*?)\s*$") { return $Matches[1] } }
  return ''
}

# Pageant speaks ssh's language through a pipe, whose name changes each time it starts.
if (-not $env:SSH_AUTH_SOCK) {
  $agent = Get-Service ssh-agent -ErrorAction SilentlyContinue
  if (-not $agent -or $agent.Status -ne 'Running') {
    $pipe = [IO.Directory]::GetFiles('\\.\pipe\') | Where-Object { $_ -match '\\pageant\.' } | Select-Object -First 1
    if ($pipe) { $env:SSH_AUTH_SOCK = $pipe }
  }
}

# Which server: the shop's, or for a new one the address you give.
$last = Join-Path $state 'windows'
$server = Get-Fact 'SERVER_V4'
if ($command -in 'install', 'restore' -and -not $env:NORTHNAME_HOSTS_FILE) {
  Write-Host 'The installer runs on the new server itself.'
  $server = (Read-Host 'Its IPv4 address').Trim()
}
if ($server -notmatch '^\d+\.\d+\.\d+\.\d+$') { Stop-Here 'Which server? infra\hosts.conf has no SERVER_V4 yet: .\northname.ps1 install makes a shop.' }

# ssh keeps the hosts this project knows in infra\known_hosts, and asks about a new one. A relative path, because ssh's options
# don't take one with a space in it.
Set-Location -LiteralPath $infra
$options = @('-o', 'UserKnownHostsFile=known_hosts ~/.ssh/known_hosts', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=8')
if ($env:NORTHNAME_KNOWN_HOSTS) { $options[1] = "UserKnownHostsFile=$($env:NORTHNAME_KNOWN_HOSTS.Replace('\', '/')) known_hosts ~/.ssh/known_hosts" }
$jump = Get-Fact 'JUMP'
# A rehearsal's hosts are behind the real server.
if ($jump) { $options += @('-o', "ProxyCommand=ssh.exe -o UserKnownHostsFile=known_hosts -W %h:%p $jump") }
$interactive = -not [Console]::IsInputRedirected

function Send-File([string]$Local, [string]$Remote, [string]$To = $server) { & scp @options -q $Local "root@${To}:$Remote"; if ($LASTEXITCODE -ne 0) { Stop-Here "Nothing was sent: $To can't be reached with your key. ssh root@$To shows why." } }
function Get-Archive([string]$Remote, [string]$Into, [string]$From = $server) {
  $file = Join-Path $env:TEMP "northname-back-$PID.tgz"
  & scp @options -q "root@${From}:$Remote" $file
  if ($LASTEXITCODE -ne 0) { Stop-Here "$Remote on $From could not be fetched." }
  New-Item -ItemType Directory -Force -Path $Into | Out-Null
  & tar.exe -xzf $file -C $Into
  $good = $LASTEXITCODE -eq 0
  Remove-Item -LiteralPath $file -Force
  if (-not $good) { Stop-Here "What came from $From could not be unpacked." }
}
# Everything that was made or changed there since the project was sent. The state of an unfinished run is replaced as a whole,
# so that what is finished there isn't still open here.
function Receive-Changes([string]$From) {
  & ssh @options "root@$From" 'bash /opt/northname/infra/remote.sh back'
  if ($LASTEXITCODE -ne 0) { return $false }
  if (Test-Path -LiteralPath $state) { Get-ChildItem -LiteralPath $state -File | Where-Object { $_.Name -ne 'windows' } | Remove-Item -Force }
  Get-Archive '/root/northname-back.tgz' $root $From
  $rehearsal = Join-Path $state 'rehearsal.conf'
  if (Test-Path -LiteralPath $rehearsal) { if ($env:NORTHNAME_HOSTS_FILE) { Copy-Item -LiteralPath $rehearsal -Destination $env:NORTHNAME_HOSTS_FILE -Force }; Remove-Item -LiteralPath $rehearsal -Force }
  return $true
}

# The last run was cut off before it could be brought back: what it did there comes first.
New-Item -ItemType Directory -Force -Path $state | Out-Null
if (Test-Path -LiteralPath $last) {
  $before = [IO.File]::ReadAllText($last).Trim()
  Write-Host "The last run on $before was cut off; fetching how far it got." -ForegroundColor Yellow
  if (Receive-Changes $before) { Remove-Item -LiteralPath $last -Force } else { Stop-Here "That didn't work. When $before is gone for good, delete infra\state\windows and try again." }
}

# Words that name files on this PC.
$answers = [Array]::IndexOf($words, '--answers')
if ($answers -ge 0) { Copy-Item -LiteralPath $words[$answers + 1] -Destination (Join-Path $state 'answers') -Force; $words[$answers + 1] = 'infra/state/answers' }
$backup = ''
if ($command -eq 'backup') {
  $drive = if (Test-Path 'D:\') { 'D:\Northname-backup' } else { Join-Path ([Environment]::GetFolderPath('MyDocuments')) 'Northname-backup' }
  $backup = if ($object) { $ExecutionContext.SessionState.Path.GetUnresolvedProviderPathFromPSPath($object) } else { Join-Path $drive (Get-Date -Format 'yyyy-MM-dd') }
  if (Test-Path -LiteralPath $backup) { $backup = "$backup-$(Get-Date -Format 'HHmm')" }
  $words = @('backup', '/root/northname-handover')
}
if ($command -eq 'restore' -and $object) {
  $folder = (Resolve-Path -LiteralPath $object).Path
  Write-Host "sending the backup in $folder"
  $file = Join-Path $env:TEMP "northname-restore-$PID.tgz"
  $parts = @('databases', 'dns', 'storage', 'secrets', 'source-history.bundle', 'releases.txt' | Where-Object { Test-Path -LiteralPath (Join-Path $folder $_) })
  & tar.exe -czf $file -C $folder @parts
  if ($LASTEXITCODE -ne 0) { Stop-Here 'The backup could not be packed.' }
  Send-File $file '/root/northname-restore.tgz'
  Remove-Item -LiteralPath $file -Force
  $words[$at + 1] = '/root/northname-restore'
}

# The project, without what is made there or belongs to this PC only. From a list of files, not with tar's --exclude, which
# takes "./vendor" for any folder of that name anywhere and leaves out half the project without a word.
$archive = Join-Path $env:TEMP "northname-$PID.tgz"
$list = "$archive.txt"
$leave = 'vendor', 'node_modules', 'storage', '.env', '.phpunit.cache', '.phpunit.result.cache', '.git', '.idea', '.vscode', '.claude'
$leave = @($leave; $leave | ForEach-Object { "web\$_"; "epp-worker\$_" }; 'web\public\build', 'infra\logs', 'infra\state\windows') | ForEach-Object { Join-Path $root $_ }
function Get-Files([string]$Folder) {
  foreach ($item in Get-ChildItem -LiteralPath $Folder -Force) {
    if ($leave -contains $item.FullName) { continue }
    if ($item.PSIsContainer) { Get-Files $item.FullName } else { $item.FullName.Substring($root.Length + 1).Replace('\', '/') }
  }
}
[IO.File]::WriteAllLines($list, [string[]]@(Get-Files $root), $utf8)
# The owner is named because tar otherwise complains about every file: Windows has no groups it understands.
& tar.exe --uname root --gname root -czf $archive -C $root -T $list
if ($LASTEXITCODE -ne 0) { Stop-Here 'The project could not be packed.' }
Send-File $archive '/root/northname-upload.tgz'
Remove-Item -LiteralPath $archive, $list -Force
Send-File (Join-Path $infra 'remote.sh') '/root/northname-remote.sh'
if ($env:NORTHNAME_HOSTS_FILE) { Send-File $hostsFile '/root/northname-hosts.conf'; if ($env:NORTHNAME_KNOWN_HOSTS) { Send-File $env:NORTHNAME_KNOWN_HOSTS '/root/northname-known-hosts' } }
[IO.File]::WriteAllText($last, $server, $utf8)

# The other servers are reached from there with your key, which stays here: ssh only passes the questions on, while this runs.
$lend = @()
if ($command -in '', 'install', 'restore', 'add', 'move', 'retire', 'update', 'check', 'run' -or ($command -eq 'push' -and $object -eq 'epp-worker')) { $lend = @('-A') }
$encoded = [Convert]::ToBase64String($utf8.GetBytes(($words -join "`n")))
if (-not $encoded) { $encoded = '-' }
$terminal = if ($interactive) { @('-t') } else { @() }
$ErrorActionPreference = 'Continue'
& ssh @options @lend @terminal "root@$server" "bash /root/northname-remote.sh run $encoded"
$code = $LASTEXITCODE
$ErrorActionPreference = 'Stop'

if (Receive-Changes $server) { Remove-Item -LiteralPath $last -Force } else { Write-Host 'What has changed there is not here yet; the next run fetches it.' -ForegroundColor Yellow }
# The record of a rehearsal is kept by the server in use, which the rehearsal itself can't reach.
$drill = Join-Path $state 'drill'
if ($jump -and (Test-Path -LiteralPath $drill)) { & scp -o UserKnownHostsFile=known_hosts -q $drill "${jump}:/root/northname-drill.sh"; & ssh -o UserKnownHostsFile=known_hosts $jump 'bash /root/northname-drill.sh; rm -f /root/northname-drill.sh'; Remove-Item -LiteralPath $drill -Force }
if ($backup -and $code -eq 0) {
  & ssh @options "root@$server" 'bash /opt/northname/infra/remote.sh handover'
  if ($LASTEXITCODE -ne 0) { Stop-Here 'The backup could not be packed there.' }
  Get-Archive '/root/northname-handover.tgz' $backup
  & ssh @options "root@$server" 'rm -f /root/northname-handover.tgz'
  Write-Host "Done: $backup" -ForegroundColor Green
  Write-Host 'secrets\ holds real credentials: keep this folder off any drive that syncs to a cloud.' -ForegroundColor Yellow
}
exit $code
