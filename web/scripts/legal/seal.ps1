# Seals the legal texts (P50): writes the version and the hash of each text in all its languages to
# resources\legal\versions.json. Customers accept a version (order_agreements), so a text that changes needs a new one:
# raise "version" in the head of the English, Finnish and Swedish file, then run this. CI fails until both match.
#
#   powershell -ExecutionPolicy Bypass -File web\scripts\legal\seal.ps1
#
# -SameVersion seals a changed text under the version it has: only while nobody has accepted that version, such as
# before it goes live. Keep this file ASCII (PowerShell 5.1 reads it as ANSI).
param([switch]$SameVersion)
$ErrorActionPreference = 'Stop'

$legal = Join-Path $PSScriptRoot '..\..\resources\legal'
$file = Join-Path $legal 'versions.json'
$utf8 = New-Object Text.UTF8Encoding $false
$sealed = if (Test-Path -LiteralPath $file) { [IO.File]::ReadAllText($file) | ConvertFrom-Json } else { $null }
$lines = @()

foreach ($name in 'terms', 'refunds', 'privacy', 'cookies', 'abuse-policy') {
    $bytes = New-Object 'System.Collections.Generic.List[byte]'
    $versions = @()

    foreach ($locale in 'en', 'fi', 'sv') {
        $path = Join-Path $legal "$locale\$name.md"
        $bytes.AddRange([IO.File]::ReadAllBytes($path))
        $versions += [regex]::Match([IO.File]::ReadAllText($path), '(?m)^version: (\S+)').Groups[1].Value
    }

    if (@($versions | Select-Object -Unique).Count -ne 1) { throw "$name has different versions: $($versions -join ', ')" }

    $hash = -join ([Security.Cryptography.SHA256]::Create().ComputeHash($bytes.ToArray()) | ForEach-Object { $_.ToString('x2') })
    $old = if ($sealed) { $sealed.$name } else { $null }

    if ($old -and $old.sha256 -ne $hash -and $old.version -eq $versions[0] -and -not $SameVersion) {
        throw "$name has changed since version $($versions[0]) was sealed. Give it a new version in all three languages first."
    }

    $state = if (-not $old) { 'new' } elseif ($old.sha256 -eq $hash) { 'unchanged' } else { 'sealed again' }
    Write-Host ("{0,-13} {1}  {2}" -f $name, $versions[0], $state)
    $lines += "    ""$name"": {`n        ""version"": ""$($versions[0])"",`n        ""sha256"": ""$hash""`n    }"
}

[IO.File]::WriteAllText($file, "{`n" + ($lines -join ",`n") + "`n}`n", $utf8)
