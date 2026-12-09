#Requires -Version 5.1
<#
.SYNOPSIS
  Publishes the current Install-StationKiosk.ps1 as the signed kit release that stations update to.

.DESCRIPTION
  Copies kiosk\Install-StationKiosk.ps1 to kiosk\releases\Install-StationKiosk.ps1 byte for byte, computes the
  sha256 of those bytes, signs the UTF-8 string "stationkiosk|<version>|<sha256>" with RSA-SHA256 (PKCS#1 v1.5)
  and writes kiosk\releases\current.json = { version, sha256, signature }. ScreensPizza serves both files
  (GET /api/kiosk/release and /api/kiosk/release/installer); the stations' updater checks both before installing.

  The version is the installer's $KIT_VERSION. Raise it in the installer before signing a new release: a station
  only updates to a version higher than the one it runs.

  The private key never leaves the path you give. It is read, used and dropped; nothing of it is written.

.EXAMPLE
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File kiosk\Sign-KioskRelease.ps1 -PrivateKeyPath 'C:\keys\kit-signing-private.xml'
#>
[CmdletBinding()]
param(
    # RSA private key in .NET XML form (<RSAKeyValue> with <P>, <Q>, <D> ...).
    [Parameter(Mandatory = $true)][string]$PrivateKeyPath,
    # Optional; must equal $KIT_VERSION in the installer (a guard against signing the wrong file).
    [string]$Version
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

# Same key as in Install-StationKiosk.ps1 (Updater.ps1): the signature is checked against it before anything is written.
$PublicKey = '<RSAKeyValue><Modulus>2Pz0ksMmp3aeVvsd7zsJqxLoJM1LAWC2Rj7gY+M9oDGrdeEe+KpBiGAKx82laBan1RS2YSXuu/9h7NcZrYUQM892YgZAZUQSA2lw9gvPtPVE7+0T69GI7aIC2N3aEl5WOu9/5iLP4HgcGpZbddbdAaZnuYmxZRHQ+Gs6X0IO3OtJhJ9pr7YqZJM9SQvyrGzbVhMePXT8/pcC4/WCk4gdWqoAgEDX26jhsaBs96p1Qz8MP1k8kMijrya98+iiAw+m9PUeGKzu3NCWe0e20uc3rBpq6kDf0WmLmUdQWpirYtZwv7rYT4sVY7BMM7pgqqLcNwpSgGDyTk9tQLUq2fXcrL1c2RU3ofoo1RG1qkqbf8nLyKZoZOH5MYEqjxemsis8a+zKTt0kFcJTS60CDsJmwHtDFzZoh8pH99fGW32OHCXnfAXooXzCVjdA/Z+DMWxzpAhfr2mNr35UcQn9mFy1ZS+KWEGpLO/2Vy6OHa12ZoLL6SwpI/wR8E7K2tQALBJd</Modulus><Exponent>AQAB</Exponent></RSAKeyValue>'

$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$installer = Join-Path $here 'Install-StationKiosk.ps1'
$releases = Join-Path $here 'releases'
$target = Join-Path $releases 'Install-StationKiosk.ps1'
$manifest = Join-Path $releases 'current.json'

if (-not (Test-Path -LiteralPath $PrivateKeyPath)) { throw "Private key not found: $PrivateKeyPath" }
$bytes = [System.IO.File]::ReadAllBytes($installer)

# Checks on the installer itself before it goes out to every station.
$tokens = $null; $errors = $null
[void][System.Management.Automation.Language.Parser]::ParseFile($installer, [ref]$tokens, [ref]$errors)
if ($errors.Count -gt 0) { throw ("Install-StationKiosk.ps1 does not parse: {0} (line {1})" -f $errors[0].Message, $errors[0].Extent.StartLineNumber) }
foreach ($b in $bytes) { if ($b -gt 127) { throw 'Install-StationKiosk.ps1 contains non-ASCII bytes: Windows PowerShell 5.1 would read a file without a BOM in the ANSI code page.' } }
$text = [System.Text.Encoding]::ASCII.GetString($bytes)
$m = [regex]::Match($text, "(?m)^\`$KIT_VERSION = '([0-9.]+)'")
if (-not $m.Success) { throw 'No $KIT_VERSION line found in Install-StationKiosk.ps1.' }
$kit = $m.Groups[1].Value
if ($kit -notmatch '^\d{4}\.\d{2}\.\d{2}\.\d+$') { throw "KIT_VERSION '$kit' is not YYYY.MM.DD.N." }
if (-not $Version) { $Version = $kit }
elseif ($Version -ne $kit) { throw "-Version $Version does not match KIT_VERSION $kit in the installer. Change KIT_VERSION in the installer instead." }

if (Test-Path -LiteralPath $manifest) {
    $old = Get-Content -LiteralPath $manifest -Raw | ConvertFrom-Json
    Write-Host ("Previous release: {0}" -f $old.version)
}

$sha = -join ([System.Security.Cryptography.SHA256]::Create().ComputeHash($bytes) | ForEach-Object { $_.ToString('x2') })
$message = [System.Text.Encoding]::UTF8.GetBytes("stationkiosk|$Version|$sha")

$rsa = New-Object System.Security.Cryptography.RSACryptoServiceProvider
try {
    $rsa.PersistKeyInCsp = $false
    $rsa.FromXmlString([System.IO.File]::ReadAllText($PrivateKeyPath))
    if ($rsa.PublicOnly) { throw 'The key file holds a public key only.' }
    $signature = $rsa.SignData($message, 'SHA256')
} finally { $rsa.Clear() }

$pub = New-Object System.Security.Cryptography.RSACryptoServiceProvider
$pub.FromXmlString($PublicKey)
if (-not $pub.VerifyData($message, 'SHA256', $signature)) { throw 'The signature does not verify with the public key built into the kit: wrong private key. Nothing written.' }

if (-not (Test-Path -LiteralPath $releases)) { [void](New-Item -ItemType Directory -Path $releases) }
[System.IO.File]::WriteAllBytes($target, $bytes)
$json = '{{"version":"{0}","sha256":"{1}","signature":"{2}"}}' -f $Version, $sha, [Convert]::ToBase64String($signature)
[System.IO.File]::WriteAllText($manifest, $json + "`n", (New-Object System.Text.UTF8Encoding($false)))

Write-Host ("Release {0}" -f $Version)
Write-Host ("  installer : {0} ({1} bytes)" -f $target, $bytes.Length)
Write-Host ("  sha256    : {0}" -f $sha)
Write-Host ("  manifest  : {0}" -f $manifest)
Write-Host 'Signature verified with the public key built into the kit. Commit kiosk\releases\ and deploy ScreensPizza.'
