#Requires -Version 5.1
<#
.SYNOPSIS
  Reverses Install-StationKiosk.ps1 using C:\ProgramData\StationKiosk\state.json.

.DESCRIPTION
  Run as SYSTEM or an elevated administrator (MeshCentral terminal or "Run commands").
  -InputOnly   Only give local input back (re-enable devices, remove the device and storage restrictions).
               The kiosk itself stays. Use this to let a technician work on site.
  -RemoveUser  Also delete the kiosk user and its profile.
  -Reboot      Restart 15 seconds after finishing (a restart is needed for PS/2 and policy-blocked devices).
  Without state.json the script falls back to an emergency unlock of local input only.
  Logs to C:\ProgramData\StationKiosk\install.log.
#>
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [switch]$InputOnly,
    [switch]$RemoveUser,
    [switch]$Reboot
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

$script:DryRun = [bool]$WhatIfPreference
$WhatIfPreference = $false

$script:Dir       = Join-Path $env:ProgramData 'StationKiosk'
$script:LogFile   = Join-Path $script:Dir 'install.log'
$script:StateFile = Join-Path $script:Dir 'state.json'
$script:TaskPath  = '\StationKiosk\'
$script:Errors    = 0
$script:KioskMount = $null
$script:KioskMountLoaded = $false
$script:HKLM = [Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine, [Microsoft.Win32.RegistryView]::Registry64)
$script:HKU  = [Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::Users, [Microsoft.Win32.RegistryView]::Default)

function Write-Log {
    param([string]$Message, [ValidateSet('INFO', 'WARN', 'ERROR', 'WHATIF')][string]$Level = 'INFO')
    $line = '{0} [{1}] {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Level, $Message
    Write-Host $line
    if (-not $script:DryRun -and (Test-Path -LiteralPath $script:Dir)) {
        try { [System.IO.File]::AppendAllText($script:LogFile, $line + [Environment]::NewLine) } catch { }
    }
    if ($Level -eq 'ERROR') { $script:Errors++ }
}

function Invoke-Step {
    param([string]$Name, [scriptblock]$Body)
    Write-Log "--- $Name"
    try { & $Body } catch { Write-Log "$Name failed: $($_.Exception.Message)" 'ERROR' }
}

function Invoke-Native {
    param([string]$File, [string]$Arguments)
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $File; $psi.Arguments = $Arguments
    $psi.UseShellExecute = $false; $psi.CreateNoWindow = $true
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true
    $p = [System.Diagnostics.Process]::Start($psi)
    $out = $p.StandardOutput.ReadToEnd(); $err = $p.StandardError.ReadToEnd()
    $p.WaitForExit()
    return [pscustomobject]@{ ExitCode = $p.ExitCode; Output = ($out + $err).Trim() }
}

function Get-Prop {
    # StrictMode-safe property read from a ConvertFrom-Json object.
    param($Object, [string]$Name, $Default = $null)
    if ($null -eq $Object) { return $Default }
    $p = $Object.PSObject.Properties[$Name]
    if ($p) { return $p.Value }
    return $Default
}

function Resolve-Reg {
    param([string]$Hive, [string]$Key)
    switch ($Hive) {
        'HKLM'    { return @{ Root = $script:HKLM; Path = $Key } }
        'DEFAULT' { return @{ Root = $script:HKU; Path = ".DEFAULT\$Key" } }
        'KIOSK'   {
            if (-not $script:KioskMount) { throw "Kiosk user hive is not mounted (needed for $Key)." }
            return @{ Root = $script:HKU; Path = "$($script:KioskMount)\$Key" }
        }
    }
    throw "Unknown hive $Hive"
}

function Restore-RegRecord {
    param($Record)
    $hive = [string](Get-Prop $Record 'Hive'); $key = [string](Get-Prop $Record 'Key'); $name = [string](Get-Prop $Record 'Name')
    $existed = [bool](Get-Prop $Record 'Existed' $false)
    if ($script:DryRun) {
        if ($existed) { Write-Log "restore $hive\$key [$name] to its previous value" 'WHATIF' } else { Write-Log "delete $hive\$key [$name]" 'WHATIF' }
        return
    }
    $r = Resolve-Reg $hive $key
    if ($existed) {
        $kind = [string](Get-Prop $Record 'OldKind' 'String')
        $old = Get-Prop $Record 'OldValue'
        $k = $r.Root.CreateSubKey($r.Path)
        try {
            switch ($kind) {
                'DWord'        { $k.SetValue($name, [int]$old, [Microsoft.Win32.RegistryValueKind]::DWord) }
                'QWord'        { $k.SetValue($name, [long]$old, [Microsoft.Win32.RegistryValueKind]::QWord) }
                'MultiString'  { $k.SetValue($name, [string[]]@($old), [Microsoft.Win32.RegistryValueKind]::MultiString) }
                'Binary'       { $k.SetValue($name, [byte[]]@($old), [Microsoft.Win32.RegistryValueKind]::Binary) }
                'ExpandString' { $k.SetValue($name, [string]$old, [Microsoft.Win32.RegistryValueKind]::ExpandString) }
                default        { $k.SetValue($name, [string]$old, [Microsoft.Win32.RegistryValueKind]::String) }
            }
        } finally { $k.Close() }
    } else {
        $k = $r.Root.OpenSubKey($r.Path, $true)
        if ($k) { try { $k.DeleteValue($name, $false) } finally { $k.Close() } }
    }
}

function Remove-EmptyKey {
    param([string]$Hive, [string]$Key)
    if ($script:DryRun) { return }
    $r = Resolve-Reg $Hive $Key
    $k = $r.Root.OpenSubKey($r.Path, $false)
    if (-not $k) { return }
    $empty = ($k.ValueCount -eq 0 -and $k.SubKeyCount -eq 0)
    $k.Close()
    if ($empty) { $r.Root.DeleteSubKey($r.Path, $false) }
}

function Get-ProfilePath {
    param([string]$Sid)
    $k = $script:HKLM.OpenSubKey("SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList\$Sid")
    if (-not $k) { return $null }
    $p = [string]$k.GetValue('ProfileImagePath'); $k.Close()
    return $p
}

function Mount-KioskHive {
    param([string]$Sid)
    if ($script:DryRun -or -not $Sid) { return $false }
    $k = $script:HKU.OpenSubKey($Sid)
    if ($k) { $k.Close(); $script:KioskMount = $Sid; $script:KioskMountLoaded = $false; return $true }
    $profilePath = Get-ProfilePath $Sid
    if (-not $profilePath -or -not (Test-Path -LiteralPath (Join-Path $profilePath 'NTUSER.DAT'))) { return $false }
    $r = Invoke-Native 'reg.exe' ('load "HKU\StationKioskHive" "{0}"' -f (Join-Path $profilePath 'NTUSER.DAT'))
    if ($r.ExitCode -ne 0) { Write-Log "reg load failed: $($r.Output)" 'WARN'; return $false }
    $script:KioskMount = 'StationKioskHive'; $script:KioskMountLoaded = $true
    return $true
}

function Dismount-KioskHive {
    if (-not $script:KioskMountLoaded) { $script:KioskMount = $null; return }
    for ($i = 0; $i -lt 6; $i++) {
        [GC]::Collect(); [GC]::WaitForPendingFinalizers()
        $r = Invoke-Native 'reg.exe' 'unload "HKU\StationKioskHive"'
        if ($r.ExitCode -eq 0) { $script:KioskMount = $null; $script:KioskMountLoaded = $false; return }
        Start-Sleep -Milliseconds 500
    }
    Write-Log 'Could not unload HKU\StationKioskHive. It is released at the next reboot.' 'WARN'
}

function Enable-OneDevice {
    param([string]$InstanceId)
    if ($script:DryRun) { Write-Log "enable $InstanceId" 'WHATIF'; return $true }
    try { Enable-PnpDevice -InstanceId $InstanceId -Confirm:$false -ErrorAction Stop; return $true }
    catch {
        $r = Invoke-Native 'pnputil.exe' ('/enable-device "{0}"' -f $InstanceId)
        return ($r.ExitCode -eq 0)
    }
}

# LSA secret removal (same code as the installer).
$NativeSource = @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;

namespace StationKioskNativeU
{
    public static class Lsa
    {
        [StructLayout(LayoutKind.Sequential)]
        private struct LSA_UNICODE_STRING { public ushort Length; public ushort MaximumLength; public IntPtr Buffer; }

        [StructLayout(LayoutKind.Sequential)]
        private struct LSA_OBJECT_ATTRIBUTES
        {
            public uint Length; public IntPtr RootDirectory; public IntPtr ObjectName;
            public uint Attributes; public IntPtr SecurityDescriptor; public IntPtr SecurityQualityOfService;
        }

        [DllImport("advapi32.dll")]
        private static extern uint LsaOpenPolicy(IntPtr systemName, ref LSA_OBJECT_ATTRIBUTES attributes, uint access, out IntPtr handle);
        [DllImport("advapi32.dll")]
        private static extern uint LsaStorePrivateData(IntPtr handle, ref LSA_UNICODE_STRING keyName, IntPtr privateData);
        [DllImport("advapi32.dll")]
        private static extern uint LsaClose(IntPtr handle);
        [DllImport("advapi32.dll")]
        private static extern uint LsaNtStatusToWinError(uint status);

        // Deletes the secret. Returns the Win32 error code (0 = deleted, 2 = it did not exist).
        public static int Delete(string keyName)
        {
            LSA_OBJECT_ATTRIBUTES attrs = new LSA_OBJECT_ATTRIBUTES();
            attrs.Length = (uint)Marshal.SizeOf(typeof(LSA_OBJECT_ATTRIBUTES));
            IntPtr handle;
            uint status = LsaOpenPolicy(IntPtr.Zero, ref attrs, 0x00000020, out handle);
            if (status != 0) { return (int)LsaNtStatusToWinError(status); }
            LSA_UNICODE_STRING key = new LSA_UNICODE_STRING();
            key.Buffer = Marshal.StringToHGlobalUni(keyName);
            key.Length = (ushort)(keyName.Length * 2);
            key.MaximumLength = (ushort)((keyName.Length + 1) * 2);
            try
            {
                status = LsaStorePrivateData(handle, ref key, IntPtr.Zero);
                return (int)LsaNtStatusToWinError(status);
            }
            finally { Marshal.FreeHGlobal(key.Buffer); LsaClose(handle); }
        }
    }
}
'@

# ================================================================== main

$identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
$principal = New-Object System.Security.Principal.WindowsPrincipal($identity)
if (-not $principal.IsInRole([System.Security.Principal.WindowsBuiltInRole]::Administrator)) { Write-Host 'Must run as SYSTEM or an elevated administrator.'; exit 2 }
if ([Environment]::Is64BitOperatingSystem -and -not [Environment]::Is64BitProcess) { Write-Host 'Run this in 64-bit PowerShell.'; exit 2 }

Write-Log ("=== Uninstall-StationKiosk start (InputOnly={0}, RemoveUser={1}, whatif={2})" -f [bool]$InputOnly, [bool]$RemoveUser, $script:DryRun)

$state = $null
if (Test-Path -LiteralPath $script:StateFile) {
    try { $state = Get-Content -LiteralPath $script:StateFile -Raw | ConvertFrom-Json }
    catch { Write-Log "state.json is unreadable: $($_.Exception.Message)" 'ERROR' }
}

# ------------------------------------------------------------------ emergency path: no restore record
if ($null -eq $state) {
    Write-Log 'No usable state.json. Emergency unlock of local input only (policies removed, disabled input devices enabled).' 'WARN'
    Invoke-Step 'Remove device installation and removable storage restrictions' {
        if ($script:DryRun) { Write-Log 'delete DenyDeviceClasses policy, Deny_All, TurnOffTouchInput; i8042prt Start 4 -> 3' 'WHATIF'; return }
        $restr = 'SOFTWARE\Policies\Microsoft\Windows\DeviceInstall\Restrictions'
        $k = $script:HKLM.OpenSubKey($restr, $true)
        if ($k) {
            $k.DeleteValue('DenyDeviceClasses', $false); $k.DeleteValue('DenyDeviceClassesRetroactive', $false)
            $k.DeleteSubKeyTree('DenyDeviceClasses', $false); $k.Close()
        }
        $k = $script:HKLM.OpenSubKey('SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices', $true)
        if ($k) { $k.DeleteValue('Deny_All', $false); $k.Close() }
        $k = $script:HKLM.OpenSubKey('SOFTWARE\Policies\Microsoft\TabletPC', $true)
        if ($k) { $k.DeleteValue('TurnOffTouchInput', $false); $k.Close() }
        # 3 (manual start) is the usual value for i8042prt; it is not taken from Microsoft documentation.
        $k = $script:HKLM.OpenSubKey('SYSTEM\CurrentControlSet\Services\i8042prt', $true)
        if ($k) { if ([int]$k.GetValue('Start', 3) -eq 4) { $k.SetValue('Start', 3, [Microsoft.Win32.RegistryValueKind]::DWord) }; $k.Close() }
    }
    Invoke-Step 'Enable disabled keyboards, mice, HID and Bluetooth devices' {
        $devices = @(Get-PnpDevice -PresentOnly -ErrorAction SilentlyContinue | Where-Object { @('Keyboard', 'Mouse', 'HIDClass', 'Bluetooth') -contains $_.Class })
        foreach ($d in $devices) {
            $p = $d.PSObject.Properties['Problem']; $c = $d.PSObject.Properties['ConfigManagerErrorCode']
            $disabled = (($p -and "$($p.Value)" -match '^(22|CM_PROB_DISABLED)$') -or ($c -and "$($c.Value)" -match '^(22|CM_PROB_DISABLED)$'))
            if ($disabled) { $ok = Enable-OneDevice $d.InstanceId; Write-Log "[$($d.Class)] $($d.FriendlyName) $($d.InstanceId) -> enabled=$ok" }
        }
        if (-not $script:DryRun) { [void](Invoke-Native 'pnputil.exe' '/scan-devices') }
    }
    Write-Host 'Emergency unlock finished. Restart the PC. The kiosk user, autologon and other policies were NOT removed (no restore record).'
    if ($Reboot -and -not $script:DryRun) { [void](Invoke-Native 'shutdown.exe' '/r /t 15 /c "StationKiosk uninstall"') }
    if ($script:Errors -gt 0) { exit 1 } else { exit 0 }
}

# ------------------------------------------------------------------ normal path
$kioskUser = [string](Get-Prop $state 'KioskUser')
$kioskSid = [string](Get-Prop $state 'KioskSid')
$records = @(Get-Prop $state 'Registry' @()) | Where-Object { $null -ne $_ }
$keysCreated = @(Get-Prop $state 'KeysCreated' @()) | Where-Object { $null -ne $_ }
$devices = @(Get-Prop $state 'DisabledDevices' @()) | Where-Object { $null -ne $_ }
$records = @($records); $keysCreated = @($keysCreated); $devices = @($devices)

$kioskAvailable = $false
$restored = New-Object System.Collections.ArrayList      # records handled in this run

Invoke-Step 'Restore registry values' {
    $wantKiosk = (-not $InputOnly)
    if ($wantKiosk -and $kioskSid) { $script:kioskOk = Mount-KioskHive $kioskSid } else { $script:kioskOk = $false }
    try {
        for ($i = $records.Count - 1; $i -ge 0; $i--) {
            $rec = $records[$i]
            $hive = [string](Get-Prop $rec 'Hive'); $group = [string](Get-Prop $rec 'Group' 'Machine')
            if ($InputOnly -and $group -ne 'Input') { continue }
            if ($hive -eq 'KIOSK' -and -not $script:kioskOk) { if (-not $script:DryRun) { continue } }
            try { Restore-RegRecord $rec; [void]$restored.Add($rec) }
            catch { Write-Log "Could not restore $hive\$(Get-Prop $rec 'Key') [$(Get-Prop $rec 'Name')]: $($_.Exception.Message)" 'ERROR' }
        }
        # Remove keys the installer created, deepest first, only when they are empty now.
        $sorted = @($keysCreated | Sort-Object @{ Expression = { ([string](Get-Prop $_ 'Key')).Length }; Descending = $true })
        foreach ($kc in $sorted) {
            $hive = [string](Get-Prop $kc 'Hive'); $key = [string](Get-Prop $kc 'Key')
            if ($hive -eq 'KIOSK' -and -not $script:kioskOk) { continue }
            try { Remove-EmptyKey $hive $key } catch { }
        }
    } finally { Dismount-KioskHive }
    Write-Log "Registry entries restored: $($restored.Count) of $($records.Count)"
}

Invoke-Step 'Re-enable input devices' {
    foreach ($pass in 1, 2) {         # second pass: children that only reappear after their parent is enabled
        foreach ($d in $devices) {
            $id = [string](Get-Prop $d 'InstanceId')
            if (-not $id) { continue }
            $ok = Enable-OneDevice $id
            if ($pass -eq 2) { Write-Log ("[{0}] {1}  {2} -> enabled={3}" -f (Get-Prop $d 'Class'), (Get-Prop $d 'FriendlyName'), $id, $ok) }
        }
        if ($script:DryRun) { break }
        [void](Invoke-Native 'pnputil.exe' '/scan-devices')
        Start-Sleep -Seconds 3
    }
}

if ($InputOnly) {
    Invoke-Step 'Update restore record' {
        if ($script:DryRun) { return }
        $keep = @($records | Where-Object { [string](Get-Prop $_ 'Group' 'Machine') -ne 'Input' })
        $state.Registry = $keep
        $state.DisabledDevices = @()
        $state.InputLocked = $false
        [System.IO.File]::WriteAllText($script:StateFile, ($state | ConvertTo-Json -Depth 6), (New-Object System.Text.UTF8Encoding($false)))
    }
    Write-Host ''
    Write-Host 'Local input is unlocked. The kiosk (user, autologon, browser, policies) is still in place.'
    Write-Host 'Restart the PC so PS/2 and policy-blocked devices come back. Run Install-StationKiosk.ps1 again to lock input again.'
    if ($Reboot -and -not $script:DryRun) { [void](Invoke-Native 'shutdown.exe' '/r /t 15 /c "StationKiosk input unlock"') }
    if ($script:Errors -gt 0) { exit 1 } else { exit 0 }
}

Invoke-Step 'Remove scheduled tasks' {
    foreach ($t in @(Get-Prop $state 'Tasks' @())) {
        if (-not $t) { continue }
        if ($script:DryRun) { Write-Log "unregister task $($script:TaskPath)$t" 'WHATIF'; continue }
        Unregister-ScheduledTask -TaskName ([string]$t) -TaskPath $script:TaskPath -Confirm:$false -ErrorAction SilentlyContinue
    }
    if (-not $script:DryRun) {
        # Remove the now empty task folder (Task Scheduler COM API).
        try { $svc = New-Object -ComObject 'Schedule.Service'; $svc.Connect(); $svc.GetFolder('\').DeleteFolder('StationKiosk', 0) } catch { }
    }
}

Invoke-Step 'Remove the automatic logon password (LSA secret)' {
    if ($script:DryRun) { Write-Log 'delete LSA secret DefaultPassword' 'WHATIF'; return }
    Add-Type -TypeDefinition $NativeSource -ErrorAction Stop
    $rc = [StationKioskNativeU.Lsa]::Delete('DefaultPassword')
    if ($rc -ne 0 -and $rc -ne 2) { Write-Log "LSA secret removal returned Win32 error $rc" 'WARN' }
    # Note: if another account had automatic logon before the kiosk was installed, its password secret was
    # overwritten at install time and cannot be restored. Set it up again by hand if needed.
}

Invoke-Step 'Kiosk user' {
    if (-not $kioskUser) { return }
    $user = Get-LocalUser -Name $kioskUser -ErrorAction SilentlyContinue
    if (-not $user) { Write-Log "User $kioskUser does not exist."; return }
    if (-not $RemoveUser) {
        Write-Log "User $kioskUser kept (its shell and policies were restored if the profile could be loaded). Use -RemoveUser to delete it."
        return
    }
    if ($script:DryRun) { Write-Log "log off, delete user $kioskUser and its profile" 'WHATIF'; return }
    # End the kiosk session first so the profile is not in use.
    $sessions = @(Get-Process -IncludeUserName -ErrorAction SilentlyContinue | Where-Object { $_.UserName -and ($_.UserName -ieq "$env:COMPUTERNAME\$kioskUser") } | Select-Object -ExpandProperty SessionId -Unique)
    foreach ($s in $sessions) { if ($s -gt 0) { [void](Invoke-Native 'logoff.exe' "$s"); Write-Log "Logged off session $s" } }
    if ($sessions.Count -gt 0) { Start-Sleep -Seconds 8 }
    if ($kioskSid) {
        $prof = Get-CimInstance -ClassName Win32_UserProfile -Filter ("SID='{0}'" -f $kioskSid) -ErrorAction SilentlyContinue
        if ($prof) {
            try { Remove-CimInstance -InputObject $prof -ErrorAction Stop; Write-Log 'Profile deleted.' }
            catch { Write-Log "Profile not deleted (still in use?): $($_.Exception.Message). Delete it after the reboot." 'WARN' }
        }
    }
    Remove-LocalUser -Name $kioskUser -ErrorAction Stop
    Write-Log "User $kioskUser deleted."
}

Invoke-Step 'Power: hibernate setting' {
    if ([bool](Get-Prop $state 'HibernateWasEnabled' $false)) {
        if ($script:DryRun) { Write-Log 'powercfg /hibernate on' 'WHATIF'; return }
        [void](Invoke-Native 'powercfg.exe' '/hibernate on')
    }
    Write-Log 'Sleep and display timeouts set by powercfg /change stay at "never". Change them in Settings if this PC gets another use.'
}

Invoke-Step 'Remove the URL reservation of the local facts endpoint' {
    $url = [string](Get-Prop $state 'UrlAcl' '')
    if (-not $url) { Write-Log 'No URL reservation recorded.'; return }
    if ($script:DryRun) { Write-Log "netsh http delete urlacl url=$url" 'WHATIF'; return }
    $r = Invoke-Native 'netsh.exe' ('http delete urlacl url={0}' -f $url)
    if ($r.ExitCode -eq 0) { Write-Log "URL reservation $url removed." }
    elseif ($r.Output -match [regex]::Escape($url) -or $r.ExitCode -eq 2) { Write-Log "URL reservation $url was not there." }
    else { Write-Log "netsh http delete urlacl url=$url -> $($r.ExitCode) $($r.Output)" 'WARN' }
}

Invoke-Step 'Remove kit files' {
    if ($script:DryRun) { Write-Log "delete kit files in $script:Dir (the log is kept)" 'WHATIF'; return }
    foreach ($f in 'Watchdog.ps1', 'MeshGuard.ps1', 'Updater.ps1', 'Install-StationKiosk.ps1', 'updater-state.json', 'StationKioskTick.exe', 'kiosk.json', 'meshguard.log') {
        $p = Join-Path $script:Dir $f
        if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p -Force -ErrorAction SilentlyContinue }
    }
    Get-ChildItem -LiteralPath $script:Dir -Filter '*.exe' -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue
    foreach ($d in 'status', 'previous', 'staging') {
        $p = Join-Path $script:Dir $d
        if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p -Recurse -Force -ErrorAction SilentlyContinue }
    }
    if ($script:Errors -eq 0) {
        Move-Item -LiteralPath $script:StateFile -Destination (Join-Path $script:Dir ('state.removed-{0}.json' -f (Get-Date -Format 'yyyyMMdd-HHmmss'))) -Force
    } else {
        Write-Log 'state.json kept because there were errors. Fix them and run the uninstall again.' 'WARN'
    }
}

Write-Host ''
Write-Host '================ StationKiosk uninstall summary ================'
Write-Host ("Registry entries restored : {0} of {1}" -f $restored.Count, $records.Count)
Write-Host ("Devices re-enabled        : {0} listed in the restore record" -f $devices.Count)
Write-Host ("Kiosk user                : {0}" -f $(if ($RemoveUser) { 'removed' } else { 'kept' }))
Write-Host ("Errors                    : {0}" -f $script:Errors)
if ($script:DryRun) { Write-Host 'WHATIF run: nothing was changed.' }
else { Write-Host 'Restart the PC now. Then check that the keyboard and mouse work and that the PC is online in MeshCentral.' }
Write-Host '================================================================='

if ($Reboot -and -not $script:DryRun) { [void](Invoke-Native 'shutdown.exe' '/r /t 15 /c "StationKiosk uninstall"') }
if ($script:Errors -gt 0) { exit 1 }
exit 0
