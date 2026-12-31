#Requires -Version 5.1
<#
.SYNOPSIS
  Locks a store "station" PC down to one full-screen web page.

.DESCRIPTION
  Run once per PC as SYSTEM or an elevated administrator (MeshCentral terminal or "Run commands").
  Idempotent: safe to run again (for example to change the URL or the volume).
  Logs to C:\ProgramData\StationKiosk\install.log.
  Writes a restore record to C:\ProgramData\StationKiosk\state.json BEFORE any input device is disabled.
  Read README.md first. Test on one pilot PC before a wider rollout.

.EXAMPLE
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File Install-StationKiosk.ps1 -StationUrl "https://dashboard.example.com/en/station/KEY" -ApiBase "https://screens.example.com" -WhatIf

.EXAMPLE
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File Install-StationKiosk.ps1 -StationUrl "https://dashboard.example.com/en/station/KEY" -ApiBase "https://screens.example.com" -Reboot

.EXAMPLE
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File Install-StationKiosk.ps1 -FromSavedState
  (repeats the previous install of this PC with every saved setting; this is what the updater runs)
#>
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    # Required on the first install. Later runs on the same PC can leave it out: the URL saved in
    # state.json is used, so one command line updates every station (MeshCentral group "Run commands").
    [string]$StationUrl,
    [ValidateSet('Edge', 'Chrome')][string]$Browser = 'Edge',
    # Speaker level. The stations stand next to ovens: 100 is the default.
    [ValidateRange(0, 100)][int]$Volume = 100,
    # Microphone level, set every minute like the speaker. -1 (default) leaves it to Windows and the browser.
    [ValidateRange(-1, 100)][int]$MicVolume = -1,
    [ValidatePattern('^[A-Za-z0-9_\-]{1,20}$')][string]$KioskUser = 'station',

    # Windows service name of the MeshAgent. "Mesh Agent" is the default of an unbranded agent.
    [string]$MeshServiceName = 'Mesh Agent',
    # Windows Update active hours (no automatic restart inside this window). Maximum span is 18 hours.
    [ValidateRange(0, 23)][int]$ActiveHoursStart = 6,
    [ValidateRange(0, 23)][int]$ActiveHoursEnd = 0,
    # Shut the PC down every day at this time, in the PC's own clock ("HH:mm", 24-hour). Staff switch
    # it on again with the power button. Empty string: no nightly shutdown (an existing one is removed).
    [ValidatePattern('^$|^([01]?[0-9]|2[0-3]):[0-5][0-9]$')][string]$ShutdownAt = '01:30',

    # Local input is NOT locked by default. Pass -LockInput to also disable the keyboard, mouse,
    # touch and HID devices and block new ones. Do that only after MeshCentral remote keyboard
    # and mouse are proven to work on a locked pilot PC: with input locked, MeshCentral is the
    # only way to operate the machine.
    [switch]$LockInput,
    # Kept so older command lines still run; not locking is the default now.
    [switch]$SkipInputLock,
    # Leave Bluetooth radios alone (only if the station needs a Bluetooth speaker; Bluetooth keyboards stay blocked by class).
    [switch]$KeepBluetooth,
    # Do not deny access to removable storage.
    [switch]$AllowRemovableStorage,
    # Restart the PC 15 seconds after a successful install.
    [switch]$Reboot,

    # ScreensPizza API base, for example https://<screens-api-host> (heartbeat and kit updates). Required the first
    # time this kit version is installed on a PC; later runs reuse the saved value.
    [string]$ApiBase,
    # Take every setting that is not on the command line from the previous install (state.json): browser, volumes,
    # MeshAgent service, active hours, nightly shutdown, input lock, Bluetooth and storage choices. Used by the
    # updater and by the one-time MeshCentral command; refuses to run on a PC without a previous install.
    [switch]$FromSavedState
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

# Kit version (YYYY.MM.DD.N, compared as dotted integers). Raise it for every release (Sign-KioskRelease.ps1 reads it).
$KIT_VERSION = '2026.12.31.2'

$script:DryRun = [bool]$WhatIfPreference
$WhatIfPreference = $false          # every change below is gated by $script:DryRun instead
if (-not $LockInput) { $SkipInputLock = $true }   # the input lock is opt-in

$script:Dir          = Join-Path $env:ProgramData 'StationKiosk'
$script:StatusDir    = Join-Path $script:Dir 'status'
$script:LogFile      = Join-Path $script:Dir 'install.log'
$script:StateFile    = Join-Path $script:Dir 'state.json'
$script:ConfigFile   = Join-Path $script:Dir 'kiosk.json'
$script:WatchdogFile = Join-Path $script:Dir 'Watchdog.ps1'
$script:GuardFile    = Join-Path $script:Dir 'MeshGuard.ps1'
$script:TickExe      = Join-Path $script:Dir 'StationKioskTick.exe'
$script:VolumeStatus = Join-Path $script:StatusDir 'volume.json'
$script:UpdaterFile  = Join-Path $script:Dir 'Updater.ps1'
$script:InstallerCopy = Join-Path $script:Dir 'Install-StationKiosk.ps1'   # the updater keeps it as previous\ before an update
$script:FactsUrl     = 'http://127.0.0.1:47613/'                         # the watchdog's local facts endpoint
$script:WatchdogChanged = $false
$script:TaskPath     = '\StationKiosk\'
$script:Errors       = 0
$script:Warnings     = 0
$script:Summary      = New-Object System.Collections.ArrayList
$script:KioskMount   = $null
$script:KioskMountLoaded = $false
$script:HKLM = [Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine, [Microsoft.Win32.RegistryView]::Registry64)
$script:HKU  = [Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::Users, [Microsoft.Win32.RegistryView]::Default)

# Device setup classes (GUIDs from Microsoft Learn, "System-Defined Device Setup Classes Available to Vendors").
$ClassKeyboard  = '{4d36e96b-e325-11ce-bfc1-08002be10318}'
$ClassMouse     = '{4d36e96f-e325-11ce-bfc1-08002be10318}'
$ClassHID       = '{745a17a0-74d3-11d0-b6fe-00a0c90f57da}'
$ClassBluetooth = '{e0cbf06c-cd8b-4647-bb8a-263b43f0f974}'

# ------------------------------------------------------------------ helpers

function Write-Log {
    param([string]$Message, [ValidateSet('INFO', 'WARN', 'ERROR', 'WHATIF')][string]$Level = 'INFO')
    $line = '{0} [{1}] {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Level, $Message
    Write-Host $line
    if (-not $script:DryRun) {
        try { [System.IO.File]::AppendAllText($script:LogFile, $line + [Environment]::NewLine) } catch { }
    }
    if ($Level -eq 'WARN') { $script:Warnings++ }
    if ($Level -eq 'ERROR') { $script:Errors++ }
}

function Add-Summary { param([string]$Status, [string]$Text) [void]$script:Summary.Add(('[{0}] {1}' -f $Status, $Text)) }

function Invoke-Step {
    param([string]$Name, [scriptblock]$Body)
    Write-Log "--- $Name"
    try { & $Body; Add-Summary 'OK' $Name }
    catch { Write-Log "$Name failed: $($_.Exception.Message)" 'ERROR'; Add-Summary 'FAIL' "$Name : $($_.Exception.Message)" }
}

function Invoke-Native {
    # Runs a console program without PowerShell's stderr handling. Returns ExitCode and Output.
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

function ConvertTo-Hashtable {
    param($Object)
    $h = @{}
    if ($null -ne $Object) { foreach ($p in $Object.PSObject.Properties) { $h[$p.Name] = $p.Value } }
    return $h
}

function Get-MaskedUrl {
    param([Uri]$Uri)
    $segments = $Uri.AbsolutePath.TrimEnd('/').Split('/')
    if ($segments.Length -gt 1) { $segments[$segments.Length - 1] = '***' }
    return $Uri.GetLeftPart([UriPartial]::Authority) + ($segments -join '/')
}

# ------------------------------------------------------------------ state (restore record)

function New-State {
    return @{
        Version = 1; InstalledAt = (Get-Date).ToString('s'); UpdatedAt = $null
        KioskUser = $null; KioskSid = $null; UserCreated = $false
        Browser = $null; Origin = $null; StationUrl = $null; Volume = $null; MicVolume = $null
        MeshServiceName = $null; InputLocked = $false; HibernateWasEnabled = $null
        KitVersion = $null; ApiBase = $null; UrlAcl = $null
        Registry = (New-Object System.Collections.ArrayList)
        KeysCreated = (New-Object System.Collections.ArrayList)
        DisabledDevices = (New-Object System.Collections.ArrayList)
        Tasks = (New-Object System.Collections.ArrayList)
    }
}

function Import-State {
    $state = New-State
    if (Test-Path -LiteralPath $script:StateFile) {
        $raw = Get-Content -LiteralPath $script:StateFile -Raw | ConvertFrom-Json
        foreach ($p in $raw.PSObject.Properties) {
            switch ($p.Name) {
                'Registry'        { foreach ($r in @($p.Value)) { if ($null -ne $r) { [void]$state.Registry.Add((ConvertTo-Hashtable $r)) } } }
                'KeysCreated'     { foreach ($r in @($p.Value)) { if ($null -ne $r) { [void]$state.KeysCreated.Add((ConvertTo-Hashtable $r)) } } }
                'DisabledDevices' { foreach ($r in @($p.Value)) { if ($null -ne $r) { [void]$state.DisabledDevices.Add((ConvertTo-Hashtable $r)) } } }
                'Tasks'           { foreach ($r in @($p.Value)) { if ($null -ne $r) { [void]$state.Tasks.Add([string]$r) } } }
                default           { $state[$p.Name] = $p.Value }
            }
        }
        Write-Log "Loaded existing restore record ($($state.Registry.Count) registry entries, $($state.DisabledDevices.Count) devices)."
    }
    return $state
}

function Save-State {
    if ($script:DryRun) { return }
    $script:State.UpdatedAt = (Get-Date).ToString('s')
    $json = $script:State | ConvertTo-Json -Depth 6
    [System.IO.File]::WriteAllText($script:StateFile, $json, (New-Object System.Text.UTF8Encoding($false)))
    # state.json and the log are for administrators only.
    foreach ($f in @($script:StateFile, $script:LogFile)) {
        if (Test-Path -LiteralPath $f) {
            $acl = New-Object System.Security.AccessControl.FileSecurity
            $acl.SetAccessRuleProtection($true, $false)
            foreach ($sid in 'S-1-5-18', 'S-1-5-32-544') {
                $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule((New-Object System.Security.Principal.SecurityIdentifier($sid)), 'FullControl', 'Allow')))
            }
            [System.IO.File]::SetAccessControl($f, $acl)
        }
    }
}

# ------------------------------------------------------------------ registry with restore record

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

function Test-RegRecord {
    param([string]$Hive, [string]$Key, [string]$Name)
    foreach ($r in $script:State.Registry) {
        if ($r.Hive -eq $Hive -and $r.Key -eq $Key -and $r.Name -eq $Name) { return $true }
    }
    return $false
}

function Add-KeyCreatedRecords {
    param([string]$Hive, [string]$Key)
    $r = Resolve-Reg $Hive $Key
    $parts = $Key.Split('\')
    for ($i = 1; $i -le $parts.Length; $i++) {
        $sub = ($parts[0..($i - 1)] -join '\')
        $rr = Resolve-Reg $Hive $sub
        $k = $rr.Root.OpenSubKey($rr.Path, $false)
        if ($k) { $k.Close(); continue }
        $known = $false
        foreach ($c in $script:State.KeysCreated) { if ($c.Hive -eq $Hive -and $c.Key -eq $sub) { $known = $true } }
        if (-not $known) { [void]$script:State.KeysCreated.Add(@{ Hive = $Hive; Key = $sub }) }
    }
}

function Set-Reg {
    param([string]$Hive, [string]$Key, [string]$Name, $Value,
          [ValidateSet('DWord', 'String')][string]$Kind = 'DWord', [string]$Group = 'Machine')
    if ($script:DryRun) { Write-Log "set $Hive\$Key [$Name] = $Value ($Kind)" 'WHATIF'; return }
    $r = Resolve-Reg $Hive $Key
    if (-not (Test-RegRecord $Hive $Key $Name)) {
        $existed = $false; $old = $null; $oldKind = $null
        $k = $r.Root.OpenSubKey($r.Path, $false)
        if ($k) {
            if ($k.GetValueNames() -contains $Name) {
                $existed = $true
                $old = $k.GetValue($Name, $null, [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
                $oldKind = $k.GetValueKind($Name).ToString()
            }
            $k.Close()
        } else { Add-KeyCreatedRecords $Hive $Key }
        [void]$script:State.Registry.Add(@{ Hive = $Hive; Key = $Key; Name = $Name; Existed = $existed; OldValue = $old; OldKind = $oldKind; NewValue = $Value; NewKind = $Kind; Group = $Group })
    }
    $k = $r.Root.CreateSubKey($r.Path)
    try {
        if ($Kind -eq 'DWord') { $k.SetValue($Name, [int]$Value, [Microsoft.Win32.RegistryValueKind]::DWord) }
        else { $k.SetValue($Name, [string]$Value, [Microsoft.Win32.RegistryValueKind]::String) }
    } finally { $k.Close() }
}

function Remove-Reg {
    # Deletes a value. -NoRecordOldValue keeps secrets (a plaintext DefaultPassword) out of state.json.
    param([string]$Hive, [string]$Key, [string]$Name, [string]$Group = 'Machine', [switch]$NoRecordOldValue)
    if ($script:DryRun) { Write-Log "delete $Hive\$Key [$Name]" 'WHATIF'; return }
    $r = Resolve-Reg $Hive $Key
    $k = $r.Root.OpenSubKey($r.Path, $true)
    if (-not $k) { return }
    try {
        if ($k.GetValueNames() -contains $Name) {
            if (-not (Test-RegRecord $Hive $Key $Name)) {
                $old = $null; $oldKind = $null; $existed = $true
                if ($NoRecordOldValue) { $existed = $false }
                else { $old = $k.GetValue($Name, $null, [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames); $oldKind = $k.GetValueKind($Name).ToString() }
                [void]$script:State.Registry.Add(@{ Hive = $Hive; Key = $Key; Name = $Name; Existed = $existed; OldValue = $old; OldKind = $oldKind; NewValue = $null; NewKind = 'Deleted'; Group = $Group })
            }
            $k.DeleteValue($Name, $false)
        }
    } finally { $k.Close() }
}

function Add-RegListValue {
    # Policy "list" keys hold values named 1, 2, 3 ... Adds $Data under the next free number unless it is already listed.
    param([string]$Hive, [string]$Key, [string]$Data, [string]$Group = 'Machine')
    if ($script:DryRun) { Write-Log "list $Hive\$Key += $Data" 'WHATIF'; return }
    $r = Resolve-Reg $Hive $Key
    $k = $r.Root.OpenSubKey($r.Path, $false)
    $used = @()
    if ($k) {
        foreach ($n in $k.GetValueNames()) {
            if ([string]$k.GetValue($n) -eq $Data) { $k.Close(); return }
            $num = 0
            if ([int]::TryParse($n, [ref]$num)) { $used += $num }
        }
        $k.Close()
    }
    $next = 1
    while ($used -contains $next) { $next++ }
    Set-Reg $Hive $Key ([string]$next) $Data 'String' $Group
}

# ------------------------------------------------------------------ native code (compiled in memory; nothing is downloaded)

$NativeSource = @'
using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;

namespace StationKioskNative
{
    // LSA secret "DefaultPassword": the method documented in "Protecting the Automatic Logon Password"
    // (Microsoft Learn) and used by Sysinternals Autologon.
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

        private const uint POLICY_CREATE_SECRET = 0x00000020;

        private static LSA_UNICODE_STRING Make(string s)
        {
            LSA_UNICODE_STRING u = new LSA_UNICODE_STRING();
            u.Buffer = Marshal.StringToHGlobalUni(s);
            u.Length = (ushort)(s.Length * 2);
            u.MaximumLength = (ushort)((s.Length + 1) * 2);
            return u;
        }

        // value == null deletes the secret.
        public static void Store(string keyName, string value)
        {
            LSA_OBJECT_ATTRIBUTES attrs = new LSA_OBJECT_ATTRIBUTES();
            attrs.Length = (uint)Marshal.SizeOf(typeof(LSA_OBJECT_ATTRIBUTES));
            IntPtr handle;
            uint status = LsaOpenPolicy(IntPtr.Zero, ref attrs, POLICY_CREATE_SECRET, out handle);
            if (status != 0) { throw new Win32Exception((int)LsaNtStatusToWinError(status)); }

            LSA_UNICODE_STRING key = Make(keyName);
            LSA_UNICODE_STRING data = new LSA_UNICODE_STRING();
            IntPtr pData = IntPtr.Zero;
            try
            {
                if (value != null)
                {
                    data = Make(value);
                    pData = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(LSA_UNICODE_STRING)));
                    Marshal.StructureToPtr(data, pData, false);
                }
                status = LsaStorePrivateData(handle, ref key, pData);
                if (status != 0) { throw new Win32Exception((int)LsaNtStatusToWinError(status)); }
            }
            finally
            {
                if (data.Buffer != IntPtr.Zero)
                {
                    for (int i = 0; i < data.MaximumLength; i++) { Marshal.WriteByte(data.Buffer, i, 0); }
                    Marshal.FreeHGlobal(data.Buffer);
                }
                if (pData != IntPtr.Zero) { Marshal.FreeHGlobal(pData); }
                Marshal.FreeHGlobal(key.Buffer);
                LsaClose(handle);
            }
        }
    }

    public static class Profile
    {
        [DllImport("userenv.dll", CharSet = CharSet.Unicode)]
        private static extern int CreateProfile(string userSid, string userName, StringBuilder profilePath, uint cchProfilePath);

        // Returns the new profile path, or null when the profile already exists.
        // The buffer is MAX_PATH (260) characters: with a larger one CreateProfile fails with
        // "The stub received bad data" (RPC_X_BAD_STUB_DATA), as seen on Windows 11 build 26200.
        public static string Create(string sid, string userName)
        {
            StringBuilder sb = new StringBuilder(260);
            int hr = CreateProfile(sid, userName, sb, (uint)sb.Capacity);
            if (hr == 0) { return sb.ToString(); }
            if (hr == unchecked((int)0x800700B7)) { return null; }
            throw new Win32Exception(hr);
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct PROFILEINFO
        {
            public int dwSize;
            public int dwFlags;
            public string lpUserName;
            public string lpProfilePath;
            public string lpDefaultPath;
            public string lpServerName;
            public string lpPolicyPath;
            public IntPtr hProfile;
        }

        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool LogonUser(string user, string domain, string password, int logonType, int logonProvider, out IntPtr token);
        [DllImport("userenv.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool LoadUserProfile(IntPtr token, ref PROFILEINFO info);
        [DllImport("userenv.dll", SetLastError = true)]
        private static extern bool UnloadUserProfile(IntPtr token, IntPtr profile);
        [DllImport("kernel32.dll")]
        private static extern bool CloseHandle(IntPtr handle);

        // The other way to get a profile: log the user on once and load their profile, which
        // makes Windows create it exactly as a first sign-in would. Used when CreateProfile fails.
        public static void CreateByLogon(string userName, string password)
        {
            IntPtr token;
            // 2 = LOGON32_LOGON_INTERACTIVE, 0 = LOGON32_PROVIDER_DEFAULT; "." = this computer.
            if (!LogonUser(userName, ".", password, 2, 0, out token)) { throw new Win32Exception(Marshal.GetLastWin32Error()); }
            try
            {
                PROFILEINFO info = new PROFILEINFO();
                info.dwSize = Marshal.SizeOf(typeof(PROFILEINFO));
                info.dwFlags = 1; // PI_NOUI
                info.lpUserName = userName;
                if (!LoadUserProfile(token, ref info)) { throw new Win32Exception(Marshal.GetLastWin32Error()); }
                UnloadUserProfile(token, info.hProfile);
            }
            finally { CloseHandle(token); }
        }
    }
}
'@

# Windowless helper run every minute in the kiosk session: sets the volume, unmutes, writes a status file
# and restarts the watchdog if it is gone. C# 5 syntax only (the compiler shipped with .NET Framework).
$TickSource = @'
using System;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;

namespace StationKioskTick
{
    [ComImport, Guid("BCDE0395-E52F-467C-8E3D-C4579291692E")]
    internal class MMDeviceEnumeratorCom { }

    [Guid("A95664D2-9614-4F35-A746-DE8DB63617E6"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IMMDeviceEnumerator
    {
        [PreserveSig] int EnumAudioEndpoints(int dataFlow, int stateMask, out IntPtr devices);
        [PreserveSig] int GetDefaultAudioEndpoint(int dataFlow, int role, out IMMDevice device);
    }

    [Guid("D666063F-1587-4E43-81F1-B948E807363F"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IMMDevice
    {
        [PreserveSig] int Activate(ref Guid iid, int clsCtx, IntPtr activationParams, [MarshalAs(UnmanagedType.IUnknown)] out object iface);
        [PreserveSig] int OpenPropertyStore(int access, out IntPtr properties);
        [PreserveSig] int GetId([MarshalAs(UnmanagedType.LPWStr)] out string id);
        [PreserveSig] int GetState(out int state);
    }

    [Guid("5CDF2C82-841E-4546-9722-0CF74078229A"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IAudioEndpointVolume
    {
        [PreserveSig] int RegisterControlChangeNotify(IntPtr notify);
        [PreserveSig] int UnregisterControlChangeNotify(IntPtr notify);
        [PreserveSig] int GetChannelCount(out uint count);
        [PreserveSig] int SetMasterVolumeLevel(float levelDb, ref Guid context);
        [PreserveSig] int SetMasterVolumeLevelScalar(float level, ref Guid context);
        [PreserveSig] int GetMasterVolumeLevel(out float levelDb);
        [PreserveSig] int GetMasterVolumeLevelScalar(out float level);
        [PreserveSig] int SetChannelVolumeLevel(uint channel, float levelDb, ref Guid context);
        [PreserveSig] int SetChannelVolumeLevelScalar(uint channel, float level, ref Guid context);
        [PreserveSig] int GetChannelVolumeLevel(uint channel, out float levelDb);
        [PreserveSig] int GetChannelVolumeLevelScalar(uint channel, out float level);
        [PreserveSig] int SetMute([MarshalAs(UnmanagedType.Bool)] bool mute, ref Guid context);
        [PreserveSig] int GetMute([MarshalAs(UnmanagedType.Bool)] out bool mute);
    }

    public class EndpointInfo
    {
        public string Id = "";
        public float Level = -1f;
        public bool Muted = false;
        public string Error = "";
    }

    public static class Audio
    {
        // flow: 0 = render (speaker), 1 = capture (microphone). role: 0 = console, 1 = multimedia, 2 = communications.
        // level < 0 leaves the level alone. Returns the state read back after the change.
        public static EndpointInfo Apply(int flow, int role, float level, bool unmute)
        {
            EndpointInfo info = new EndpointInfo();
            try
            {
                IMMDeviceEnumerator enumerator = (IMMDeviceEnumerator)(new MMDeviceEnumeratorCom());
                IMMDevice device;
                int hr = enumerator.GetDefaultAudioEndpoint(flow, role, out device);
                if (hr != 0 || device == null) { info.Error = "no default endpoint (0x" + hr.ToString("X8") + ")"; return info; }
                string id;
                device.GetId(out id);
                info.Id = id ?? "";
                Guid iid = typeof(IAudioEndpointVolume).GUID;
                object o;
                hr = device.Activate(ref iid, 23 /* CLSCTX_ALL */, IntPtr.Zero, out o);
                if (hr != 0 || o == null) { info.Error = "Activate failed (0x" + hr.ToString("X8") + ")"; return info; }
                IAudioEndpointVolume vol = (IAudioEndpointVolume)o;
                Guid ctx = Guid.Empty;
                if (level >= 0f) { vol.SetMasterVolumeLevelScalar(Math.Min(1f, level), ref ctx); }
                if (unmute) { vol.SetMute(false, ref ctx); }
                float l; bool m;
                vol.GetMasterVolumeLevelScalar(out l);
                vol.GetMute(out m);
                info.Level = l; info.Muted = m;
            }
            catch (Exception ex) { info.Error = ex.GetType().Name + ": " + ex.Message; }
            return info;
        }

        public static EndpointInfo Read(int flow, int role) { return Apply(flow, role, -1f, false); }
    }

    public static class Program
    {
        private static string Esc(string s)
        {
            if (s == null) { return ""; }
            return s.Replace("\\", "\\\\").Replace("\"", "\\\"").Replace("\r", " ").Replace("\n", " ");
        }

        private static string Json(string name, EndpointInfo e)
        {
            return "\"" + name + "\":{\"id\":\"" + Esc(e.Id) + "\",\"level\":" + e.Level.ToString("0.###", CultureInfo.InvariantCulture)
                + ",\"muted\":" + (e.Muted ? "true" : "false") + ",\"error\":\"" + Esc(e.Error) + "\"}";
        }

        // args: <volume 0-100> [status file] [watchdog script] [stay]
        // "stay" is used when this program is the kiosk user's shell: it keeps running and repeats the work
        // every 60 seconds, so the shell process never exits.
        [STAThread]
        public static int Main(string[] args)
        {
            // args[0] is "<speaker>" or "<speaker>:<microphone>"; a missing or negative microphone level is left alone.
            int volume = 100;
            int mic = -1;
            if (args.Length > 0)
            {
                string[] parts = args[0].Split(':');
                int.TryParse(parts[0], out volume);
                if (parts.Length > 1 && !int.TryParse(parts[1], out mic)) { mic = -1; }
            }
            if (volume < 0) { volume = 0; }
            if (volume > 100) { volume = 100; }
            if (mic > 100) { mic = 100; }
            bool stay = (args.Length > 3 && string.Equals(args[3], "stay", StringComparison.OrdinalIgnoreCase));
            Tick(volume, mic, args);
            while (stay)
            {
                Thread.Sleep(60000);
                Tick(volume, mic, args);
            }
            return 0;
        }

        private static void Tick(int volume, int mic, string[] args)
        {
            float level = volume / 100f;

            EndpointInfo render = Audio.Apply(0, 0, level, true);
            EndpointInfo comms = Audio.Apply(0, 2, level, true);
            float micLevel = mic < 0 ? -1f : mic / 100f;
            EndpointInfo capture = Audio.Apply(1, 0, micLevel, true);
            EndpointInfo captureComms = Audio.Apply(1, 2, micLevel, true);

            bool watchdogRunning = true;
            string watchdogNote = "";
            try
            {
                Mutex m = Mutex.OpenExisting("Local\\StationKioskWatchdog");
                m.Close();
            }
            catch (WaitHandleCannotBeOpenedException) { watchdogRunning = false; }
            catch (Exception ex) { watchdogNote = ex.GetType().Name; }

            if (!watchdogRunning && args.Length > 2 && File.Exists(args[2]))
            {
                try
                {
                    ProcessStartInfo psi = new ProcessStartInfo();
                    psi.FileName = Path.Combine(Environment.SystemDirectory, "WindowsPowerShell\\v1.0\\powershell.exe");
                    psi.Arguments = "-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File \"" + args[2] + "\"";
                    psi.UseShellExecute = false;
                    psi.CreateNoWindow = true;
                    Process.Start(psi);
                    watchdogNote = "started";
                }
                catch (Exception ex) { watchdogNote = "start failed: " + ex.Message; }
            }

            if (args.Length > 1)
            {
                try
                {
                    string json = "{\"time\":\"" + DateTime.Now.ToString("s", CultureInfo.InvariantCulture) + "\",\"target\":" + volume.ToString(CultureInfo.InvariantCulture)
                        + ",\"micTarget\":" + mic.ToString(CultureInfo.InvariantCulture)
                        + "," + Json("render", render) + "," + Json("communications", comms) + "," + Json("capture", capture) + "," + Json("captureCommunications", captureComms)
                        + ",\"watchdogRunning\":" + (watchdogRunning ? "true" : "false") + ",\"watchdogNote\":\"" + Esc(watchdogNote) + "\"}";
                    File.WriteAllText(args[1], json, new UTF8Encoding(false));
                }
                catch (Exception) { }
            }
        }
    }
}
'@

# Runs as the kiosk user's shell helper: keeps exactly one browser window on the station URL.
$WatchdogSource = @'
# StationKiosk watchdog. Written by Install-StationKiosk.ps1; do not edit on the station (it is overwritten).
$ErrorActionPreference = 'Continue'
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
$created = $false
$mutex = New-Object System.Threading.Mutex($true, 'Local\StationKioskWatchdog', [ref]$created)
if (-not $created) { exit 0 }

$cfgPath = Join-Path $dir 'kiosk.json'
$logPath = Join-Path $dir 'status\watchdog.log'
function Write-WatchdogLog {
    param([string]$Message)
    try {
        if ((Test-Path -LiteralPath $logPath) -and ((Get-Item -LiteralPath $logPath).Length -gt 1MB)) { Remove-Item -LiteralPath $logPath -Force }
        Add-Content -LiteralPath $logPath -Value ('{0} {1}' -f (Get-Date -Format s), $Message)
    } catch { }
}

# Window geometry, in physical pixels: the process is made DPI aware before it touches any window,
# so window and monitor rectangles are in the same units at any display scaling.
# If this cannot compile, the watchdog still keeps the browser running, only without the guard.
$guardOk = $true
try {
Add-Type -ErrorAction Stop -TypeDefinition @"
using System;
using System.Runtime.InteropServices;
public static class StationKioskWin
{
    [StructLayout(LayoutKind.Sequential)] public struct RECT { public int Left, Top, Right, Bottom; }
    [StructLayout(LayoutKind.Sequential)] public struct MONITORINFO { public int cbSize; public RECT rcMonitor; public RECT rcWork; public int dwFlags; }
    [DllImport("user32.dll")] static extern IntPtr SetProcessDpiAwarenessContext(IntPtr value);
    [DllImport("user32.dll")] static extern bool SetProcessDPIAware();
    [DllImport("user32.dll")] public static extern bool IsWindowVisible(IntPtr hWnd);
    [DllImport("user32.dll")] public static extern bool IsIconic(IntPtr hWnd);
    [DllImport("user32.dll")] static extern bool GetWindowRect(IntPtr hWnd, out RECT rect);
    [DllImport("user32.dll")] static extern IntPtr MonitorFromWindow(IntPtr hWnd, int flags);
    [DllImport("user32.dll")] static extern bool GetMonitorInfo(IntPtr monitor, ref MONITORINFO info);
    [DllImport("user32.dll")] static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint processId);
    [DllImport("user32.dll")] static extern bool AttachThreadInput(uint idAttach, uint idAttachTo, bool attach);
    [DllImport("user32.dll")] static extern bool SetForegroundWindow(IntPtr hWnd);
    [DllImport("user32.dll")] static extern bool BringWindowToTop(IntPtr hWnd);
    [DllImport("user32.dll")] static extern bool ShowWindow(IntPtr hWnd, int cmd);
    [DllImport("user32.dll")] static extern void keybd_event(byte vk, byte scan, uint flags, UIntPtr extra);
    [DllImport("kernel32.dll")] static extern uint GetCurrentThreadId();
    [DllImport("user32.dll")] static extern bool SetWindowPos(IntPtr hWnd, IntPtr insertAfter, int x, int y, int cx, int cy, uint flags);
    [DllImport("user32.dll")] static extern int GetSystemMetrics(int index);
    // Number of display monitors Windows reports now (SM_CMONITORS); 0 when there is none.
    public static int MonitorCount()
    {
        return GetSystemMetrics(80);
    }
    // Left, top, width, height of the monitor the window is on (or nearest to), or null when unknown.
    public static int[] MonitorRect(IntPtr hWnd)
    {
        IntPtr monitor = MonitorFromWindow(hWnd, 2 /* MONITOR_DEFAULTTONEAREST */);
        if (monitor == IntPtr.Zero) { return null; }
        MONITORINFO mi = new MONITORINFO();
        mi.cbSize = Marshal.SizeOf(typeof(MONITORINFO));
        if (!GetMonitorInfo(monitor, ref mi)) { return null; }
        RECT m = mi.rcMonitor;
        return new int[] { m.Left, m.Top, m.Right - m.Left, m.Bottom - m.Top };
    }
    // Puts the window back over its whole monitor without restarting the browser: restore it if it is
    // minimized, then place it at the monitor rectangle, on top, shown, with its frame recalculated.
    public static bool Repair(IntPtr hWnd)
    {
        if (IsIconic(hWnd)) { ShowWindow(hWnd, 9 /* SW_RESTORE */); }
        int[] m = MonitorRect(hWnd);
        if (m == null) { return false; }
        return SetWindowPos(hWnd, IntPtr.Zero /* HWND_TOP */, m[0], m[1], m[2], m[3], 0x0040 /* SWP_SHOWWINDOW */ | 0x0020 /* SWP_FRAMECHANGED */);
    }
    // Process id owning the window that has the keyboard focus now (0 when no window has it).
    public static uint ForegroundProcessId()
    {
        IntPtr fg = GetForegroundWindow();
        if (fg == IntPtr.Zero) { return 0; }
        uint pid;
        GetWindowThreadProcessId(fg, out pid);
        return pid;
    }
    // Gives hWnd the focus. Windows refuses SetForegroundWindow to a background process, so the call is made
    // with this thread's input joined to the current foreground thread, and if that is still refused, right
    // after a synthetic Alt tap (this process then sent the last input, which Windows accepts).
    public static bool Focus(IntPtr hWnd)
    {
        if (IsIconic(hWnd)) { ShowWindow(hWnd, 9 /* SW_RESTORE */); }
        uint ignored;
        uint fgThread = GetWindowThreadProcessId(GetForegroundWindow(), out ignored);
        uint me = GetCurrentThreadId();
        bool attached = fgThread != 0 && fgThread != me && AttachThreadInput(me, fgThread, true);
        try { BringWindowToTop(hWnd); SetForegroundWindow(hWnd); }
        finally { if (attached) { AttachThreadInput(me, fgThread, false); } }
        if (GetForegroundWindow() == hWnd) { return true; }
        keybd_event(0x12, 0, 0, UIntPtr.Zero);
        keybd_event(0x12, 0, 2 /* KEYEVENTF_KEYUP */, UIntPtr.Zero);
        SetForegroundWindow(hWnd);
        return GetForegroundWindow() == hWnd;
    }
    // Presses F11 (full screen in the browser window that has the focus).
    public static void PressF11()
    {
        keybd_event(0x7A, 0, 0, UIntPtr.Zero);
        keybd_event(0x7A, 0, 2 /* KEYEVENTF_KEYUP */, UIntPtr.Zero);
    }
    public static void MakeDpiAware()
    {
        try { if (SetProcessDpiAwarenessContext(new IntPtr(-4)) != IntPtr.Zero) { return; } } catch (EntryPointNotFoundException) { }
        SetProcessDPIAware();
    }
    // "" when the window exactly covers the monitor it is on, otherwise what is wrong with it.
    public static string CoverageProblem(IntPtr hWnd)
    {
        if (IsIconic(hWnd)) { return "minimized"; }
        RECT w;
        if (!GetWindowRect(hWnd, out w)) { return ""; }
        MONITORINFO mi = new MONITORINFO();
        mi.cbSize = Marshal.SizeOf(typeof(MONITORINFO));
        if (!GetMonitorInfo(MonitorFromWindow(hWnd, 2), ref mi)) { return ""; }
        RECT m = mi.rcMonitor;
        if (Math.Abs(w.Left - m.Left) <= 2 && Math.Abs(w.Top - m.Top) <= 2 && Math.Abs(w.Right - m.Right) <= 2 && Math.Abs(w.Bottom - m.Bottom) <= 2) { return ""; }
        return string.Format("window {0},{1} {2}x{3} on monitor {4},{5} {6}x{7}", w.Left, w.Top, w.Right - w.Left, w.Bottom - w.Top, m.Left, m.Top, m.Right - m.Left, m.Bottom - m.Top);
    }
}
"@
[StationKioskWin]::MakeDpiAware()
} catch { $guardOk = $false; Write-WatchdogLog ("full-screen guard off: " + $_.Exception.Message) }

# Monitor choice made by a manager on the dashboard. The station page puts it at the end of its window
# title ("[display=1]", "[display=2]", "[display=both]"); a second window titled "... [station-media]" shows
# only the station's media on the other monitor. Without a choice in the title, nothing here changes anything.
$displayOk = $guardOk
if ($displayOk) {
try {
Add-Type -ErrorAction Stop -TypeDefinition @"
using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;
using System.Text;
public static class StationKioskDisplay
{
    [StructLayout(LayoutKind.Sequential)] public struct RECT { public int Left, Top, Right, Bottom; }
    [StructLayout(LayoutKind.Sequential)] public struct MONITORINFO { public int cbSize; public RECT rcMonitor; public RECT rcWork; public int dwFlags; }
    delegate bool EnumWindowsProc(IntPtr hWnd, IntPtr lParam);
    delegate bool MonitorEnumProc(IntPtr monitor, IntPtr hdc, ref RECT rect, IntPtr data);
    [DllImport("user32.dll")] static extern bool EnumWindows(EnumWindowsProc cb, IntPtr lParam);
    [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr hWnd);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetWindowText(IntPtr hWnd, StringBuilder text, int max);
    [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint processId);
    [DllImport("user32.dll")] static extern IntPtr GetWindow(IntPtr hWnd, uint cmd);
    [DllImport("user32.dll")] static extern bool EnumDisplayMonitors(IntPtr hdc, IntPtr clip, MonitorEnumProc cb, IntPtr data);
    [DllImport("user32.dll")] static extern bool GetMonitorInfo(IntPtr monitor, ref MONITORINFO info);
    [DllImport("user32.dll")] static extern IntPtr MonitorFromWindow(IntPtr hWnd, int flags);
    [DllImport("user32.dll")] static extern bool SetWindowPos(IntPtr hWnd, IntPtr insertAfter, int x, int y, int cx, int cy, uint flags);
    [DllImport("user32.dll")] static extern bool PostMessage(IntPtr hWnd, uint msg, IntPtr wParam, IntPtr lParam);
    [DllImport("user32.dll")] public static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] static extern int SetDisplayConfig(uint numPaths, IntPtr paths, uint numModes, IntPtr modes, uint flags);
    const uint SDC_TOPOLOGY_CLONE = 0x2, SDC_TOPOLOGY_EXTEND = 0x4, SDC_APPLY = 0x80;
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    public struct DISPLAY_DEVICE
    {
        public int cb;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 32)] public string DeviceName;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 128)] public string DeviceString;
        public int StateFlags;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 128)] public string DeviceID;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 128)] public string DeviceKey;
    }
    // DEVMODEW, display variant (dmPosition / dmDisplayOrientation / dmDisplayFixedOutput in the union).
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
    public struct DEVMODE
    {
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 32)] public string dmDeviceName;
        public short dmSpecVersion, dmDriverVersion, dmSize, dmDriverExtra;
        public int dmFields;
        public int dmPositionX, dmPositionY, dmDisplayOrientation, dmDisplayFixedOutput;
        public short dmColor, dmDuplex, dmYResolution, dmTTOption, dmCollate;
        [MarshalAs(UnmanagedType.ByValTStr, SizeConst = 32)] public string dmFormName;
        public short dmLogPixels;
        public int dmBitsPerPel, dmPelsWidth, dmPelsHeight, dmDisplayFlags, dmDisplayFrequency;
        public int dmICMMethod, dmICMIntent, dmMediaType, dmDitherType, dmReserved1, dmReserved2, dmPanningWidth, dmPanningHeight;
    }
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern bool EnumDisplayDevices(string device, uint index, ref DISPLAY_DEVICE dd, uint flags);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern bool EnumDisplaySettings(string device, int mode, ref DEVMODE dm);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int ChangeDisplaySettingsEx(string device, ref DEVMODE dm, IntPtr hwnd, uint flags, IntPtr param);
    const int ENUM_CURRENT_SETTINGS = -1, DISPLAY_DEVICE_ATTACHED_TO_DESKTOP = 0x1;
    const int DM_DISPLAYORIENTATION = 0x80, DM_PELSWIDTH = 0x80000, DM_PELSHEIGHT = 0x100000;
    const uint CDS_UPDATEREGISTRY = 0x1;
    // "device|orientation" (0 = landscape, 1 = 90, 2 = 180, 3 = 270 degrees) of every display attached to the desktop.
    public static string[] Orientations()
    {
        List<string> found = new List<string>();
        for (uint i = 0; i < 16; i++)
        {
            DISPLAY_DEVICE dd = new DISPLAY_DEVICE();
            dd.cb = Marshal.SizeOf(typeof(DISPLAY_DEVICE));
            if (!EnumDisplayDevices(null, i, ref dd, 0)) break;
            if ((dd.StateFlags & DISPLAY_DEVICE_ATTACHED_TO_DESKTOP) == 0) continue;
            DEVMODE dm = new DEVMODE();
            dm.dmSize = (short)Marshal.SizeOf(typeof(DEVMODE));
            if (EnumDisplaySettings(dd.DeviceName, ENUM_CURRENT_SETTINGS, ref dm)) found.Add(dd.DeviceName + "|" + dm.dmDisplayOrientation);
        }
        return found.ToArray();
    }
    // Turns one display to the orientation, saved for the current mode (Windows keeps one set of settings
    // per mode: extend and duplicate each remember their own). 0 = done, or already so.
    public static int SetOrientation(string device, int orientation)
    {
        DEVMODE dm = new DEVMODE();
        dm.dmSize = (short)Marshal.SizeOf(typeof(DEVMODE));
        if (!EnumDisplaySettings(device, ENUM_CURRENT_SETTINGS, ref dm)) return -100;
        if (dm.dmDisplayOrientation == orientation) return 0;
        // A quarter turn swaps width and height.
        if ((dm.dmDisplayOrientation % 2) != (orientation % 2)) { int w = dm.dmPelsWidth; dm.dmPelsWidth = dm.dmPelsHeight; dm.dmPelsHeight = w; }
        dm.dmDisplayOrientation = orientation;
        dm.dmFields = DM_DISPLAYORIENTATION | DM_PELSWIDTH | DM_PELSHEIGHT;
        return ChangeDisplaySettingsEx(device, ref dm, IntPtr.Zero, CDS_UPDATEREGISTRY, IntPtr.Zero);
    }
    // Windows' own call behind Win+P, without its "Project" panel (DisplaySwitch.exe opens that
    // panel on newer Windows 11, and on a kiosk nothing can close it). 0 = done.
    public static int SetTopology(bool clone)
    {
        return SetDisplayConfig(0, IntPtr.Zero, 0, IntPtr.Zero, SDC_APPLY | (clone ? SDC_TOPOLOGY_CLONE : SDC_TOPOLOGY_EXTEND));
    }
    // "handle|title" of every visible, unowned top-level window of the given processes.
    public static string[] Windows(uint[] pids)
    {
        HashSet<uint> ids = new HashSet<uint>(pids);
        List<string> found = new List<string>();
        EnumWindows(delegate (IntPtr h, IntPtr l)
        {
            uint pid;
            GetWindowThreadProcessId(h, out pid);
            if (!ids.Contains(pid) || !IsWindowVisible(h) || GetWindow(h, 4 /* GW_OWNER */) != IntPtr.Zero) { return true; }
            StringBuilder sb = new StringBuilder(512);
            GetWindowText(h, sb, sb.Capacity);
            if (sb.Length > 0) { found.Add(h.ToInt64().ToString() + "|" + sb.ToString()); }
            return true;
        }, IntPtr.Zero);
        return found.ToArray();
    }
    // Left, top, width, height of every monitor: the Windows main display first, then left to right.
    public static int[][] Monitors()
    {
        List<int[]> all = new List<int[]>();
        EnumDisplayMonitors(IntPtr.Zero, IntPtr.Zero, delegate (IntPtr m, IntPtr hdc, ref RECT r, IntPtr d)
        {
            MONITORINFO mi = new MONITORINFO();
            mi.cbSize = Marshal.SizeOf(typeof(MONITORINFO));
            if (GetMonitorInfo(m, ref mi))
            {
                RECT x = mi.rcMonitor;
                all.Add(new int[] { x.Left, x.Top, x.Right - x.Left, x.Bottom - x.Top, (mi.dwFlags & 1) });
            }
            return true;
        }, IntPtr.Zero);
        all.Sort(delegate (int[] a, int[] b)
        {
            if (a[4] != b[4]) { return b[4] - a[4]; }
            if (a[0] != b[0]) { return a[0] - b[0]; }
            return a[1] - b[1];
        });
        return all.ToArray();
    }
    // True when the window is on the monitor with this rectangle (its nearest monitor).
    public static bool IsOn(IntPtr hWnd, int[] rect)
    {
        MONITORINFO mi = new MONITORINFO();
        mi.cbSize = Marshal.SizeOf(typeof(MONITORINFO));
        if (!GetMonitorInfo(MonitorFromWindow(hWnd, 2), ref mi)) { return false; }
        return mi.rcMonitor.Left == rect[0] && mi.rcMonitor.Top == rect[1];
    }
    // Puts the window over the whole monitor with this rectangle.
    public static bool Place(IntPtr hWnd, int[] rect)
    {
        return SetWindowPos(hWnd, IntPtr.Zero, rect[0], rect[1], rect[2], rect[3], 0x0040 /* SWP_SHOWWINDOW */ | 0x0020 /* SWP_FRAMECHANGED */);
    }
    public static void Close(IntPtr hWnd) { PostMessage(hWnd, 0x0010 /* WM_CLOSE */, IntPtr.Zero, IntPtr.Zero); }
}
"@
} catch { $displayOk = $false; Write-WatchdogLog ("monitor choice off: " + $_.Exception.Message) }
}
$mediaMarker = '[station-media]'
$topology = ''                          # what this watchdog last set Windows to: 'clone', 'extend' or ''
$nextTopologyAt = [datetime]::MinValue  # the next monitor-mode change may be tried from then on (Set-DisplayTopology)
$topologyTries = 0                      # changes in a row that did not take
# Each display's orientation as set while Windows extends (status\monitor-orientation.json): duplicate keeps
# its own settings, so it is given the same orientations after the kit switches to it.
$orientationPath = Join-Path $dir 'status\monitor-orientation.json'
$savedOrientation = @{}
try {
    if (Test-Path -LiteralPath $orientationPath) {
        foreach ($p in (Get-Content -LiteralPath $orientationPath -Raw | ConvertFrom-Json).PSObject.Properties) { $savedOrientation[$p.Name] = [int]$p.Value }
    }
} catch { Write-WatchdogLog ("saved monitor orientations unreadable: " + $_.Exception.Message) }
$lastOrientationAt = [datetime]::MinValue  # orientations are put back at most once per 30 s

# USB display hubs (Win USB Display, DisplayLink, InstantView / Silicon Motion, ...) wake their monitor from a
# program in the PC's shared Startup folder or the machine-wide Run list. Windows' normal desktop starts those at
# sign-in; the kiosk shell does not, so the hub's monitor stayed dark. The watchdog starts the display-hub
# programs it finds there - only those, never anything else listed (OneDrive and the like stay off) - and
# starts one again if it stops. Checked at start and every minute.
# Matches a display-hub program by its path or name, e.g. "C:\Program Files\Win USB Display\WinUsbDisplay.exe",
# "...\DisplayLink Manager\DisplayLinkUserInterface.exe", "...\InstantView\InstantView.exe"; not
# "...\OneDrive\OneDrive.exe" or "SecurityHealthSystray.exe". Tester: https://regex101.com/?regex=(%3Fi)(win%5C%20%3Fusb%5C%20%3Fdisplay%7Cdisplaylink%7Cinstantview%7Csilicon%5C%20%3Fmotion%7Cusb%5C%20%3Fdisplay%7Cmct%5C%20%3Fusb)
$hubPattern = '(?i)(win\ ?usb\ ?display|displaylink|instantview|silicon\ ?motion|usb\ ?display|mct\ ?usb)'
$lastHubCheckAt = [datetime]::MinValue

# The display-hub programs set to start at sign-in for every user: @{ Path; Args; Source }.
function Get-DisplayHubPrograms {
    $found = New-Object System.Collections.ArrayList
    $add = {
        param([string]$Path, [string]$ArgList, [string]$Source)
        if ([string]::IsNullOrWhiteSpace($Path)) { return }
        $full = [Environment]::ExpandEnvironmentVariables($Path.Trim().Trim('"'))
        if (-not ($full -match $script:hubPattern -or $Source -match $script:hubPattern)) { return }
        if (-not (Test-Path -LiteralPath $full -PathType Leaf)) { return }
        try { $full = (Get-Item -LiteralPath $full).FullName } catch { }
        if (@($found | Where-Object { $_.Path -eq $full }).Count -eq 0) {
            [void]$found.Add(@{ Path = $full; Args = $ArgList; Source = $Source })
        }
    }
    # Shortcuts and programs in the shared Startup folder (Windows' "Common Startup").
    try {
        $folder = [Environment]::GetFolderPath('CommonStartup')
        $shell = $null
        foreach ($item in @(Get-ChildItem -LiteralPath $folder -File -ErrorAction SilentlyContinue)) {
            if ($item.Extension -eq '.lnk') {
                if ($null -eq $shell) { $shell = New-Object -ComObject WScript.Shell }
                $lnk = $shell.CreateShortcut($item.FullName)
                & $add $lnk.TargetPath $lnk.Arguments $item.Name
            } elseif ($item.Extension -eq '.exe') {
                & $add $item.FullName '' $item.Name
            }
        }
    } catch { Write-WatchdogLog ("display hubs: Startup folder unreadable: " + $_.Exception.Message) }
    # The machine-wide Run lists (64-bit and 32-bit programs).
    foreach ($key in 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Run', 'HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Run') {
        try {
            $values = Get-ItemProperty -LiteralPath $key -ErrorAction Stop
            foreach ($p in $values.PSObject.Properties) {
                if ($p.Name -like 'PS*') { continue }
                $cmd = [string]$p.Value
                # "C:\path with spaces\app.exe" /args, or C:\path\app.exe /args.
                $m = [regex]::Match($cmd, '^\s*"([^"]+)"\s*(.*)$')
                if (-not $m.Success) { $m = [regex]::Match($cmd, '^\s*(\S+?\.exe)\s*(.*)$', 'IgnoreCase') }
                if ($m.Success) { & $add $m.Groups[1].Value $m.Groups[2].Value $p.Name }
            }
        } catch { }
    }
    # The items one by one (none at all when nothing was found), never the list as one item.
    return $found.ToArray()
}

# Starts each display-hub program that is not running in this session.
function Start-DisplayHubs {
    foreach ($hub in @(Get-DisplayHubPrograms)) {
        if (($null -eq $hub) -or [string]::IsNullOrWhiteSpace([string]$hub.Path)) { continue }
        $exeName = [System.IO.Path]::GetFileNameWithoutExtension($hub.Path)
        $running = @(Get-Process -Name $exeName -ErrorAction SilentlyContinue | Where-Object { $_.SessionId -eq $script:sessionId })
        if ($running.Count -gt 0) { continue }
        try {
            if ([string]::IsNullOrWhiteSpace($hub.Args)) { Start-Process -FilePath $hub.Path | Out-Null }
            else { Start-Process -FilePath $hub.Path -ArgumentList $hub.Args | Out-Null }
            Write-WatchdogLog ("display hub started: {0} (from {1})" -f $hub.Path, $hub.Source)
        } catch { Write-WatchdogLog ("display hub not started: {0}: {1}" -f $hub.Path, $_.Exception.Message) }
    }
}
# A "Project" panel an older kit's DisplaySwitch.exe left open would hold the focus: closed at start.
Get-Process -Name DisplaySwitch -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
$lastDisplayMode = ''
$lastPlaceAt = [datetime]::MinValue     # moving a window at most once per 10 s
$lastMediaLaunchAt = [datetime]::MinValue
$mediaFullscreened = @{}                # media window handles already sent F11

# Local facts for the station page (http://127.0.0.1:47613/: GET /facts, POST /page) and the heartbeat to
# ScreensPizza every 60 s. All of it runs on background threads inside this process, so nothing here can hold
# up or stop the loop below. If it cannot start (no URL reservation, compile error), the rest works as before.
$factsOk = $false
try {
    $fcfg = Get-Content -LiteralPath $cfgPath -Raw | ConvertFrom-Json
    $stationUri = [Uri][string]$fcfg.StationUrl
    $factsOrigin = $stationUri.GetLeftPart([UriPartial]::Authority)
    $factsKey = @($stationUri.AbsolutePath.TrimEnd('/').Split('/'))[-1]
    $kitVersion = ''
    if ($fcfg.PSObject.Properties['KitVersion']) { $kitVersion = [string]$fcfg.KitVersion }
    $apiBase = ''
    if ($fcfg.PSObject.Properties['ApiBase']) { $apiBase = ([string]$fcfg.ApiBase).TrimEnd('/') }
    $browserName = [System.IO.Path]::GetFileNameWithoutExtension([string]$fcfg.BrowserPath)
Add-Type -ErrorAction Stop -TypeDefinition @"
using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Net;
using System.Runtime.InteropServices;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;

namespace StationKioskFacts
{
    [ComImport, Guid("BCDE0395-E52F-467C-8E3D-C4579291692E")]
    internal class MMDeviceEnumeratorCom { }

    [Guid("A95664D2-9614-4F35-A746-DE8DB63617E6"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IMMDeviceEnumerator
    {
        [PreserveSig] int EnumAudioEndpoints(int dataFlow, int stateMask, out IMMDeviceCollection devices);
        [PreserveSig] int GetDefaultAudioEndpoint(int dataFlow, int role, out IMMDevice device);
    }

    [Guid("0BD7A1BE-7A1A-44DB-8397-CC5392387B5E"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IMMDeviceCollection
    {
        [PreserveSig] int GetCount(out uint count);
        [PreserveSig] int Item(uint index, out IMMDevice device);
    }

    [Guid("D666063F-1587-4E43-81F1-B948E807363F"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IMMDevice
    {
        [PreserveSig] int Activate(ref Guid iid, int clsCtx, IntPtr activationParams, [MarshalAs(UnmanagedType.IUnknown)] out object iface);
        [PreserveSig] int OpenPropertyStore(int access, out IPropertyStore properties);
        [PreserveSig] int GetId([MarshalAs(UnmanagedType.LPWStr)] out string id);
        [PreserveSig] int GetState(out int state);
    }

    [StructLayout(LayoutKind.Sequential)]
    internal struct PROPERTYKEY { public Guid fmtid; public int pid; }

    [StructLayout(LayoutKind.Sequential)]
    internal struct PROPVARIANT { public ushort vt; public ushort r1; public ushort r2; public ushort r3; public IntPtr p1; public IntPtr p2; }

    [Guid("886D8EEB-8CF2-4446-8D02-CDBA1DBDCF99"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IPropertyStore
    {
        [PreserveSig] int GetCount(out uint count);
        [PreserveSig] int GetAt(uint index, out PROPERTYKEY key);
        [PreserveSig] int GetValue(ref PROPERTYKEY key, out PROPVARIANT value);
        [PreserveSig] int SetValue(ref PROPERTYKEY key, ref PROPVARIANT value);
        [PreserveSig] int Commit();
    }

    [Guid("5CDF2C82-841E-4546-9722-0CF74078229A"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IAudioEndpointVolume
    {
        [PreserveSig] int RegisterControlChangeNotify(IntPtr notify);
        [PreserveSig] int UnregisterControlChangeNotify(IntPtr notify);
        [PreserveSig] int GetChannelCount(out uint count);
        [PreserveSig] int SetMasterVolumeLevel(float levelDb, ref Guid context);
        [PreserveSig] int SetMasterVolumeLevelScalar(float level, ref Guid context);
        [PreserveSig] int GetMasterVolumeLevel(out float levelDb);
        [PreserveSig] int GetMasterVolumeLevelScalar(out float level);
        [PreserveSig] int SetChannelVolumeLevel(uint channel, float levelDb, ref Guid context);
        [PreserveSig] int SetChannelVolumeLevelScalar(uint channel, float level, ref Guid context);
        [PreserveSig] int GetChannelVolumeLevel(uint channel, out float levelDb);
        [PreserveSig] int GetChannelVolumeLevelScalar(uint channel, out float level);
        [PreserveSig] int SetMute([MarshalAs(UnmanagedType.Bool)] bool mute, ref Guid context);
        [PreserveSig] int GetMute([MarshalAs(UnmanagedType.Bool)] out bool mute);
    }

    [Guid("C02216F6-8C67-4B5B-9D00-D008E73E0064"), InterfaceType(ComInterfaceType.InterfaceIsIUnknown)]
    internal interface IAudioMeterInformation
    {
        [PreserveSig] int GetPeakValue(out float peak);
        [PreserveSig] int GetMeteringChannelCount(out uint count);
        [PreserveSig] int GetChannelsPeakValues(uint count, IntPtr peaks);
        [PreserveSig] int QueryHardwareSupport(out uint mask);
    }

    internal class Endpoint
    {
        public string Id = "";
        public string Name = "";
        public IMMDevice Device;
        public IAudioEndpointVolume Volume;
        public IAudioMeterInformation Meter;
        public float[] Peaks = new float[64];
        public long[] PeakAt = new long[64];
        public int Next;
        public int Count;
        public float Level = -1f;
        public bool Muted;
        public bool VolumeOk;
        public bool Broken;
        public long ZeroSince = -1;
    }

    // Facts about this station PC for the station page, read from Windows (window manager, Core Audio, power
    // notifications). One background thread samples, one serves http://127.0.0.1:47613/, one sends the heartbeat,
    // one receives display power notifications. Every thread catches its own errors.
    public static class Service
    {
        const string Prefix = "http://127.0.0.1:47613/";
        static readonly object Gate = new object();
        static readonly Queue<string> Logs = new Queue<string>();
        static readonly Stopwatch Clock = Stopwatch.StartNew();
        static readonly Guid ConsoleDisplayState = new Guid("6FE69556-704A-47A0-8F24-C28D936FDA47");
        static bool started;
        static string origin = "", kit = "", apiBase = "", key = "", statusDir = "", browserName = "", mediaMarker = "";
        static volatile string snapshot;
        static volatile int displayState = -1;   // -1 unknown, 0 off, 1 on, 2 dimmed
        static int sessionId = -1;
        static int[] browserPids = new int[0];
        static long browserPidsAt = -100000;
        // Page health: the station page's reports (POST /page) and what the watchdog made of them.
        static string listeningSince;           // UTC ISO time the listener last started; null while it is not listening
        static string badSince, badWhat;        // first report of the current run of "not in call" / "camera off" reports
        static string heartbeatOkAt;            // last heartbeat ScreensPizza answered with 2xx (UTC ISO)
        static volatile string pageFacts;       // facts.page, set by the watchdog loop (SetPage)

        public static void Start(string stationOrigin, string kitVersion, string api, string stationKey, string status, string browserProcess, string marker)
        {
            lock (Gate) { if (started) { return; } started = true; }
            origin = (stationOrigin ?? "").TrimEnd('/');
            kit = kitVersion ?? "";
            apiBase = (api ?? "").TrimEnd('/');
            key = stationKey ?? "";
            statusDir = status ?? "";
            browserName = browserProcess ?? "";
            mediaMarker = marker ?? "";
            try { sessionId = Process.GetCurrentProcess().SessionId; } catch (Exception) { }
            snapshot = Build(new List<Endpoint>(), null, null, Clock.ElapsedMilliseconds);
            Run(SamplerLoop, "facts-sampler");
            Run(DisplayPowerLoop, "facts-display-power");
            Run(ListenerLoop, "facts-http");
            if (apiBase.Length > 0 && key.Length > 0) { Run(HeartbeatLoop, "facts-heartbeat"); }
            else { Log("heartbeat off: no API base or station key in kiosk.json"); }
        }

        public static string Facts() { return snapshot; }

        /// <summary>When the local listener last started (UTC ISO), or null while it is not listening.</summary>
        public static string ListeningSince() { lock (Gate) { return listeningSince; } }

        /// <summary>The page state the heartbeat sends as facts.page (a JSON object), from the watchdog loop.</summary>
        public static void SetPage(string json) { pageFacts = (json != null && json.Length <= 2048) ? json : null; }

        // The facts with "page" and "wifi" added: the heartbeat's copy only, /facts stays as it is.
        static string FactsWithPage()
        {
            string facts = snapshot;
            if (facts == null) { return "null"; }
            facts = WithMember(facts, "page", pageFacts);
            return WithMember(facts, "wifi", WifiJson());
        }

        static string WithMember(string facts, string name, string json)
        {
            if (json == null) { return facts; }
            int end = facts.LastIndexOf('}');
            if (end < 1) { return facts; }
            string head = facts.Substring(0, end).TrimEnd();
            return head + (head.EndsWith("{") ? "" : ",") + "\"" + name + "\":" + json + "}";
        }

        // The Wi-Fi facts from status\wifi.json (written by the SYSTEM guard task every 5 minutes): one small JSON object, or null.
        static string WifiJson()
        {
            try
            {
                string path = Path.Combine(statusDir, "wifi.json");
                if (!File.Exists(path) || new FileInfo(path).Length > 2048) { return null; }
                string text = File.ReadAllText(path).Trim();
                if (text.Length > 0 && text[0] == '\uFEFF') { text = text.Substring(1).Trim(); }
                return (text.StartsWith("{") && text.EndsWith("}")) ? text : null;
            }
            catch (Exception) { return null; }
        }

        public static bool TryTakeLog(out string line)
        {
            lock (Logs) { if (Logs.Count > 0) { line = Logs.Dequeue(); return true; } }
            line = null;
            return false;
        }

        static void Log(string line) { lock (Logs) { if (Logs.Count < 200) { Logs.Enqueue(line); } } }

        static void Run(ThreadStart body, string name)
        {
            Thread t = new Thread(body);
            t.IsBackground = true;
            t.Name = name;
            t.Start();
        }

        static void Release(object o) { try { if (o != null && Marshal.IsComObject(o)) { Marshal.ReleaseComObject(o); } } catch (Exception) { } }

        static string Esc(string s)
        {
            if (s == null) { return ""; }
            StringBuilder b = new StringBuilder(s.Length + 8);
            foreach (char c in s)
            {
                if (c == '\\') { b.Append("\\\\"); }
                else if (c == '"') { b.Append("\\\""); }
                else if (c < ' ') { b.Append("\\u").Append(((int)c).ToString("x4")); }
                else { b.Append(c); }
            }
            return b.ToString();
        }

        static string Str(string s) { return s == null ? "null" : "\"" + Esc(s) + "\""; }

        static string Num(double d) { return d.ToString("0.###", CultureInfo.InvariantCulture); }

        static string UtcNow() { return DateTime.UtcNow.ToString("yyyy-MM-dd'T'HH:mm:ss.fff'Z'", CultureInfo.InvariantCulture); }

        // ---- audio and display sampling (about 11 samples a second; the facts are rebuilt once a second)

        static void SamplerLoop()
        {
            while (true)
            {
                try { Sampler(); }
                catch (Exception ex) { Log("facts sampler error, restarting it in 5 s: " + ex.Message); }
                Thread.Sleep(5000);
            }
        }

        static void Sampler()
        {
            IMMDeviceEnumerator en = (IMMDeviceEnumerator)(new MMDeviceEnumeratorCom());
            Dictionary<string, Endpoint> render = new Dictionary<string, Endpoint>();
            Endpoint mic = null;
            string defaultRender = null;
            long lastEnum = -100000, lastBuild = -100000;
            long due = Clock.ElapsedMilliseconds;
            try
            {
                while (true)
                {
                    long now = Clock.ElapsedMilliseconds;
                    if (now - lastEnum >= 3000) { Enumerate(en, render, ref mic, ref defaultRender); lastEnum = now; }
                    bool broken = false;
                    foreach (Endpoint e in render.Values) { if (!Sample(e, now, false)) { broken = true; } }
                    if (mic != null && !Sample(mic, now, true)) { broken = true; }
                    if (broken) { lastEnum = -100000; }
                    if (now - lastBuild >= 1000)
                    {
                        foreach (Endpoint e in render.Values) { ReadVolume(e); }
                        if (mic != null) { ReadVolume(mic); }
                        List<Endpoint> list = new List<Endpoint>(render.Values);
                        snapshot = Build(list, mic, defaultRender, now);
                        lastBuild = now;
                    }
                    // Deadline based, so the long-run rate stays at one sample per 90 ms whatever the timer resolution.
                    due += 90;
                    long wait = due - Clock.ElapsedMilliseconds;
                    if (wait < -1000) { due = Clock.ElapsedMilliseconds; wait = 0; }
                    if (wait > 0) { Thread.Sleep((int)wait); }
                }
            }
            finally
            {
                foreach (Endpoint e in render.Values) { Drop(e); }
                if (mic != null) { Drop(mic); }
                Release(en);
            }
        }

        static void Enumerate(IMMDeviceEnumerator en, Dictionary<string, Endpoint> render, ref Endpoint mic, ref string defaultRender)
        {
            HashSet<string> seen = new HashSet<string>();
            IMMDeviceCollection col;
            if (en.EnumAudioEndpoints(0 /* eRender */, 1 /* DEVICE_STATE_ACTIVE */, out col) == 0 && col != null)
            {
                try
                {
                    uint n;
                    if (col.GetCount(out n) != 0) { n = 0; }
                    for (uint i = 0; i < n; i++)
                    {
                        IMMDevice d;
                        if (col.Item(i, out d) != 0 || d == null) { continue; }
                        string id;
                        if (d.GetId(out id) != 0 || id == null) { Release(d); continue; }
                        seen.Add(id);
                        Endpoint e;
                        if (render.TryGetValue(id, out e))
                        {
                            if (!e.Broken) { Release(d); continue; }
                            Drop(e);
                            render.Remove(id);
                        }
                        render[id] = Open(d, id);
                    }
                }
                finally { Release(col); }
            }
            List<string> gone = new List<string>();
            foreach (string id in render.Keys) { if (!seen.Contains(id)) { gone.Add(id); } }
            foreach (string id in gone) { Drop(render[id]); render.Remove(id); }

            defaultRender = null;
            IMMDevice dr;
            if (en.GetDefaultAudioEndpoint(0, 0 /* eConsole */, out dr) == 0 && dr != null)
            {
                string id;
                if (dr.GetId(out id) == 0) { defaultRender = id; }
                Release(dr);
            }

            IMMDevice dc;
            if (en.GetDefaultAudioEndpoint(1 /* eCapture */, 0 /* eConsole */, out dc) == 0 && dc != null)
            {
                string id;
                if (dc.GetId(out id) != 0 || id == null) { Release(dc); return; }
                if (mic != null && mic.Id == id && !mic.Broken) { Release(dc); return; }
                if (mic != null) { Drop(mic); }
                mic = Open(dc, id);
            }
            else if (mic != null) { Drop(mic); mic = null; }
        }

        static Endpoint Open(IMMDevice d, string id)
        {
            Endpoint e = new Endpoint();
            e.Id = id;
            e.Device = d;
            IPropertyStore ps;
            if (d.OpenPropertyStore(0 /* STGM_READ */, out ps) == 0 && ps != null)
            {
                try
                {
                    PROPERTYKEY k = new PROPERTYKEY();
                    k.fmtid = new Guid("A45C254E-DF1C-4EFD-8020-67D146A850E0");   // PKEY_Device_FriendlyName
                    k.pid = 14;
                    PROPVARIANT pv;
                    if (ps.GetValue(ref k, out pv) == 0)
                    {
                        if (pv.vt == 31 /* VT_LPWSTR */ && pv.p1 != IntPtr.Zero) { e.Name = Marshal.PtrToStringUni(pv.p1); }
                        PropVariantClear(ref pv);
                    }
                }
                finally { Release(ps); }
            }
            object o;
            Guid iid = typeof(IAudioEndpointVolume).GUID;
            if (d.Activate(ref iid, 23 /* CLSCTX_ALL */, IntPtr.Zero, out o) == 0 && o != null) { e.Volume = (IAudioEndpointVolume)o; }
            iid = typeof(IAudioMeterInformation).GUID;
            if (d.Activate(ref iid, 23, IntPtr.Zero, out o) == 0 && o != null) { e.Meter = (IAudioMeterInformation)o; }
            return e;
        }

        static void Drop(Endpoint e)
        {
            Release(e.Meter); Release(e.Volume); Release(e.Device);
            e.Meter = null; e.Volume = null; e.Device = null;
        }

        [DllImport("ole32.dll")] static extern int PropVariantClear(ref PROPVARIANT pv);

        // False when the endpoint is gone (AUDCLNT_E_DEVICE_INVALIDATED and the like): the list is read again.
        static bool Sample(Endpoint e, long now, bool isMic)
        {
            if (e.Meter == null) { return true; }
            float p;
            int hr = e.Meter.GetPeakValue(out p);
            if (hr != 0) { e.Broken = true; e.ZeroSince = -1; return false; }
            e.Peaks[e.Next] = p;
            e.PeakAt[e.Next] = now;
            e.Next = (e.Next + 1) % e.Peaks.Length;
            if (e.Count < e.Peaks.Length) { e.Count++; }
            if (isMic)
            {
                if (p == 0f) { if (e.ZeroSince < 0) { e.ZeroSince = now; } }
                else { e.ZeroSince = -1; }
            }
            return true;
        }

        static void ReadVolume(Endpoint e)
        {
            e.VolumeOk = false;
            if (e.Volume == null) { return; }
            float l; bool m;
            if (e.Volume.GetMasterVolumeLevelScalar(out l) != 0) { e.Broken = true; return; }
            if (e.Volume.GetMute(out m) != 0) { e.Broken = true; return; }
            e.Level = l; e.Muted = m; e.VolumeOk = true;
        }

        // Highest peak seen in the last 2 s, or -1 when there is no sample.
        static float PeakMax(Endpoint e, long now)
        {
            float max = -1f;
            int n = Math.Min(e.Count, e.Peaks.Length);
            for (int i = 0; i < n; i++)
            {
                if (now - e.PeakAt[i] <= 2000 && e.Peaks[i] > max) { max = e.Peaks[i]; }
            }
            return max;
        }

        static string Build(List<Endpoint> render, Endpoint mic, string defaultRender, long now)
        {
            bool front = false, full = false;
            try { DisplayFacts(out front, out full); } catch (Exception) { }
            int monitors = 0;
            try { monitors = GetSystemMetrics(80 /* SM_CMONITORS */); } catch (Exception) { }
            int ds = displayState;
            StringBuilder b = new StringBuilder(512);
            b.Append("{\"v\":1,\"kit\":").Append(Str(kit)).Append(",\"at\":\"").Append(UtcNow()).Append("\"");
            b.Append(",\"display\":{\"front\":").Append(front ? "true" : "false");
            b.Append(",\"fullscreen\":").Append(full ? "true" : "false");
            b.Append(",\"monitors\":").Append(monitors.ToString(CultureInfo.InvariantCulture));
            b.Append(",\"displayOn\":").Append(ds < 0 ? "null" : (ds == 0 ? "false" : "true")).Append("}");
            b.Append(",\"speakers\":[");
            render.Sort(delegate (Endpoint x, Endpoint y)
            {
                bool dx = x.Id == defaultRender, dy = y.Id == defaultRender;
                if (dx != dy) { return dx ? -1 : 1; }
                return string.Compare(x.Name, y.Name, StringComparison.OrdinalIgnoreCase);
            });
            bool first = true;
            foreach (Endpoint e in render)
            {
                if (!first) { b.Append(","); }
                first = false;
                float pk = PeakMax(e, now);
                b.Append("{\"name\":").Append(Str(e.Name));
                b.Append(",\"default\":").Append(e.Id == defaultRender ? "true" : "false");
                b.Append(",\"muted\":").Append(e.VolumeOk ? (e.Muted ? "true" : "false") : "null");
                b.Append(",\"level\":").Append(e.VolumeOk ? ((int)Math.Round(e.Level * 100f)).ToString(CultureInfo.InvariantCulture) : "null");
                b.Append(",\"peak\":").Append(pk < 0f ? "null" : Num(pk)).Append("}");
            }
            b.Append("]");
            if (mic == null)
            {
                b.Append(",\"mic\":{\"name\":null,\"present\":false,\"muted\":null,\"peak\":null,\"zeroFor\":0}");
            }
            else
            {
                float pk = PeakMax(mic, now);
                long zero = mic.ZeroSince < 0 ? 0 : (now - mic.ZeroSince) / 1000;
                b.Append(",\"mic\":{\"name\":").Append(Str(mic.Name));
                b.Append(",\"present\":true");
                b.Append(",\"muted\":").Append(mic.VolumeOk ? (mic.Muted ? "true" : "false") : "null");
                b.Append(",\"peak\":").Append(pk < 0f ? "null" : Num(pk));
                b.Append(",\"zeroFor\":").Append(zero.ToString(CultureInfo.InvariantCulture)).Append("}");
            }
            b.Append("}");
            return b.ToString();
        }

        // ---- the station window (same rules as the watchdog: a visible, unowned, titled top-level window of the
        // browser in this session whose title does not carry the media marker)

        [StructLayout(LayoutKind.Sequential)] struct RECT { public int Left, Top, Right, Bottom; }
        [StructLayout(LayoutKind.Sequential)] struct MONITORINFO { public int cbSize; public RECT rcMonitor; public RECT rcWork; public int dwFlags; }
        delegate bool EnumWindowsProc(IntPtr hWnd, IntPtr lParam);
        [DllImport("user32.dll")] static extern bool EnumWindows(EnumWindowsProc cb, IntPtr lParam);
        [DllImport("user32.dll")] static extern bool IsWindowVisible(IntPtr hWnd);
        [DllImport("user32.dll")] static extern bool IsIconic(IntPtr hWnd);
        [DllImport("user32.dll", CharSet = CharSet.Unicode)] static extern int GetWindowText(IntPtr hWnd, StringBuilder text, int max);
        [DllImport("user32.dll")] static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint processId);
        [DllImport("user32.dll")] static extern IntPtr GetWindow(IntPtr hWnd, uint cmd);
        [DllImport("user32.dll")] static extern IntPtr GetForegroundWindow();
        [DllImport("user32.dll")] static extern bool GetWindowRect(IntPtr hWnd, out RECT rect);
        [DllImport("user32.dll")] static extern IntPtr MonitorFromWindow(IntPtr hWnd, int flags);
        [DllImport("user32.dll")] static extern bool GetMonitorInfo(IntPtr monitor, ref MONITORINFO info);
        [DllImport("user32.dll")] static extern int GetSystemMetrics(int index);

        static int[] BrowserPids()
        {
            long now = Clock.ElapsedMilliseconds;
            if (now - browserPidsAt < 3000) { return browserPids; }
            browserPidsAt = now;
            List<int> ids = new List<int>();
            if (browserName.Length > 0)
            {
                Process[] all = Process.GetProcessesByName(browserName);
                foreach (Process p in all)
                {
                    try { if (sessionId < 0 || p.SessionId == sessionId) { ids.Add(p.Id); } } catch (Exception) { }
                    p.Dispose();
                }
            }
            browserPids = ids.ToArray();
            return browserPids;
        }

        static IntPtr StationWindow()
        {
            HashSet<uint> ids = new HashSet<uint>();
            foreach (int id in BrowserPids()) { ids.Add((uint)id); }
            if (ids.Count == 0) { return IntPtr.Zero; }
            IntPtr found = IntPtr.Zero;
            StringBuilder sb = new StringBuilder(512);
            EnumWindowsProc cb = delegate (IntPtr h, IntPtr l)
            {
                uint pid;
                GetWindowThreadProcessId(h, out pid);
                if (!ids.Contains(pid) || !IsWindowVisible(h) || GetWindow(h, 4 /* GW_OWNER */) != IntPtr.Zero) { return true; }
                sb.Length = 0;
                GetWindowText(h, sb, sb.Capacity);
                if (sb.Length == 0) { return true; }
                if (mediaMarker.Length > 0 && sb.ToString().Contains(mediaMarker)) { return true; }
                found = h;
                return false;
            };
            EnumWindows(cb, IntPtr.Zero);
            GC.KeepAlive(cb);
            return found;
        }

        // Same test as StationKioskWin.CoverageProblem: "" when the window exactly covers its monitor.
        static string CoverageProblem(IntPtr hWnd)
        {
            if (IsIconic(hWnd)) { return "minimized"; }
            RECT w;
            if (!GetWindowRect(hWnd, out w)) { return ""; }
            MONITORINFO mi = new MONITORINFO();
            mi.cbSize = Marshal.SizeOf(typeof(MONITORINFO));
            if (!GetMonitorInfo(MonitorFromWindow(hWnd, 2), ref mi)) { return ""; }
            RECT m = mi.rcMonitor;
            if (Math.Abs(w.Left - m.Left) <= 2 && Math.Abs(w.Top - m.Top) <= 2 && Math.Abs(w.Right - m.Right) <= 2 && Math.Abs(w.Bottom - m.Bottom) <= 2) { return ""; }
            return "not covering";
        }

        static void DisplayFacts(out bool front, out bool full)
        {
            front = false; full = false;
            IntPtr station = StationWindow();
            if (station == IntPtr.Zero) { return; }
            front = GetForegroundWindow() == station;
            full = CoverageProblem(station).Length == 0;
        }

        // ---- display power: GUID_CONSOLE_DISPLAY_STATE through a message-only window on its own thread

        delegate IntPtr WndProc(IntPtr hWnd, uint msg, IntPtr wParam, IntPtr lParam);
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        struct WNDCLASSEX
        {
            public int cbSize; public int style; public WndProc lpfnWndProc; public int cbClsExtra; public int cbWndExtra;
            public IntPtr hInstance; public IntPtr hIcon; public IntPtr hCursor; public IntPtr hbrBackground;
            public string lpszMenuName; public string lpszClassName; public IntPtr hIconSm;
        }
        [StructLayout(LayoutKind.Sequential)] struct MSG { public IntPtr hwnd; public uint message; public IntPtr wParam; public IntPtr lParam; public uint time; public int x; public int y; }
        [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern ushort RegisterClassEx(ref WNDCLASSEX wc);
        [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern IntPtr CreateWindowEx(int exStyle, string className, string windowName, int style, int x, int y, int w, int h, IntPtr parent, IntPtr menu, IntPtr instance, IntPtr param);
        [DllImport("user32.dll")] static extern IntPtr DefWindowProc(IntPtr hWnd, uint msg, IntPtr wParam, IntPtr lParam);
        [DllImport("user32.dll", SetLastError = true)] static extern IntPtr RegisterPowerSettingNotification(IntPtr recipient, ref Guid setting, int flags);
        [DllImport("user32.dll")] static extern int GetMessage(out MSG msg, IntPtr hWnd, uint min, uint max);
        [DllImport("user32.dll")] static extern bool TranslateMessage(ref MSG msg);
        [DllImport("user32.dll")] static extern IntPtr DispatchMessage(ref MSG msg);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode)] static extern IntPtr GetModuleHandle(string name);
        static WndProc powerProc;

        static void DisplayPowerLoop()
        {
            try
            {
                powerProc = new WndProc(PowerWndProc);
                WNDCLASSEX wc = new WNDCLASSEX();
                wc.cbSize = Marshal.SizeOf(typeof(WNDCLASSEX));
                wc.lpfnWndProc = powerProc;
                wc.hInstance = GetModuleHandle(null);
                wc.lpszClassName = "StationKioskFactsPower";
                if (RegisterClassEx(ref wc) == 0) { throw new Win32Exception(Marshal.GetLastWin32Error()); }
                IntPtr hwnd = CreateWindowEx(0, wc.lpszClassName, "", 0, 0, 0, 0, 0, new IntPtr(-3) /* HWND_MESSAGE */, IntPtr.Zero, wc.hInstance, IntPtr.Zero);
                if (hwnd == IntPtr.Zero) { throw new Win32Exception(Marshal.GetLastWin32Error()); }
                Guid g = ConsoleDisplayState;
                if (RegisterPowerSettingNotification(hwnd, ref g, 0 /* DEVICE_NOTIFY_WINDOW_HANDLE */) == IntPtr.Zero) { throw new Win32Exception(Marshal.GetLastWin32Error()); }
                MSG m;
                while (GetMessage(out m, IntPtr.Zero, 0, 0) > 0) { TranslateMessage(ref m); DispatchMessage(ref m); }
            }
            catch (Exception ex) { Log("display power state unknown (displayOn stays null): " + ex.Message); }
        }

        static IntPtr PowerWndProc(IntPtr h, uint msg, IntPtr w, IntPtr l)
        {
            if (msg == 0x0218 /* WM_POWERBROADCAST */ && w.ToInt64() == 0x8013 /* PBT_POWERSETTINGCHANGE */ && l != IntPtr.Zero)
            {
                try
                {
                    byte[] gb = new byte[16];
                    Marshal.Copy(l, gb, 0, 16);
                    if (new Guid(gb) == ConsoleDisplayState && Marshal.ReadInt32(l, 16) >= 4)
                    {
                        int s = Marshal.ReadInt32(l, 20);
                        if (s != displayState) { displayState = s; Log("display power: " + (s == 0 ? "off" : (s == 2 ? "dimmed" : "on"))); }
                    }
                }
                catch (Exception) { }
                return new IntPtr(1);
            }
            return DefWindowProc(h, msg, w, l);
        }

        // ---- http://127.0.0.1:47613/

        static void ListenerLoop()
        {
            string lastError = null;
            while (true)
            {
                HttpListener listener = null;
                try
                {
                    listener = new HttpListener();
                    listener.Prefixes.Add(Prefix);
                    listener.Start();
                    lock (Gate) { listeningSince = UtcNow(); }
                    try { listener.TimeoutManager.EntityBody = TimeSpan.FromSeconds(5); } catch (Exception) { }
                    Log("facts endpoint listening on " + Prefix + " for " + origin);
                    lastError = null;
                    while (true)
                    {
                        HttpListenerContext c = listener.GetContext();
                        try { Handle(c); }
                        catch (Exception ex) { try { c.Response.StatusCode = 500; } catch (Exception) { } Log("facts request failed: " + ex.Message); }
                        finally { try { c.Response.Close(); } catch (Exception) { } }
                    }
                }
                catch (Exception ex)
                {
                    if (ex.Message != lastError) { Log("facts endpoint not available, retrying every minute: " + ex.Message); lastError = ex.Message; }
                }
                finally
                {
                    lock (Gate) { listeningSince = null; }
                    if (listener != null) { try { listener.Close(); } catch (Exception) { } }
                }
                Thread.Sleep(60000);
            }
        }

        static void Handle(HttpListenerContext c)
        {
            HttpListenerRequest q = c.Request;
            HttpListenerResponse r = c.Response;
            r.AddHeader("Access-Control-Allow-Origin", origin);
            r.AddHeader("Access-Control-Allow-Private-Network", "true");
            r.AddHeader("Access-Control-Allow-Methods", "GET, POST, OPTIONS");
            r.AddHeader("Access-Control-Allow-Headers", "content-type");
            r.AddHeader("Cache-Control", "no-store");
            string from = q.Headers["Origin"];
            bool fromStation = from != null && string.Equals(from.TrimEnd('/'), origin, StringComparison.OrdinalIgnoreCase);
            if (from != null && !fromStation) { r.StatusCode = 403; return; }
            string method = q.HttpMethod ?? "";
            string path = q.Url.AbsolutePath;
            if (method == "OPTIONS") { r.StatusCode = 204; return; }
            if (method == "GET" && path == "/facts")
            {
                byte[] body = new UTF8Encoding(false).GetBytes(snapshot ?? "{}");
                r.StatusCode = 200;
                r.ContentType = "application/json; charset=utf-8";
                r.ContentLength64 = body.Length;
                r.OutputStream.Write(body, 0, body.Length);
                return;
            }
            if (method == "POST" && path == "/page")
            {
                // Only the station page itself may report (a request without an Origin is not a browser page).
                if (!fromStation) { r.StatusCode = 403; return; }
                byte[] buf = new byte[4096];
                int total = 0, n;
                Stream s = q.InputStream;
                while (total < buf.Length && (n = s.Read(buf, total, buf.Length - total)) > 0) { total += n; }
                string text = Encoding.UTF8.GetString(buf, 0, total);
                Match m = Regex.Match(text, "\"managers\"\\s*:\\s*(\\d{1,6})");
                if (!m.Success) { r.StatusCode = 400; return; }
                Match at = Regex.Match(text, "\"at\"\\s*:\\s*\"([0-9A-Za-z:.+\\-]{1,40})\"");
                // Page health (kit 2026.12.16.1): true / false, missing or anything else = null (an older page: unknown).
                string inCall = Flag(text, "inCall");
                string cameraLive = Flag(text, "cameraLive");
                string now = UtcNow();
                // "camera off" only counts in a call: out of the call the page has no camera to publish.
                string what = inCall == "false" ? "not_in_call" : (inCall == "true" && cameraLive == "false" ? "camera_off" : null);
                string since, bad;
                lock (Gate)
                {
                    if (what == null) { badSince = null; }
                    else if (badSince == null) { badSince = now; }
                    badWhat = what;
                    since = badSince;
                    bad = badWhat;
                }
                string json = "{\"managers\":" + m.Groups[1].Value + ",\"at\":" + (at.Success ? "\"" + at.Groups[1].Value + "\"" : "null")
                    + ",\"inCall\":" + inCall + ",\"cameraLive\":" + cameraLive
                    + ",\"receivedAt\":\"" + now + "\",\"bad\":" + Str(bad) + ",\"badSince\":" + Str(since) + "}";
                WriteStatus("page.json", json);
                r.StatusCode = 204;
                return;
            }
            r.StatusCode = 404;
        }

        static string Flag(string text, string name)
        {
            Match f = Regex.Match(text, "\"" + name + "\"\\s*:\\s*(true|false)\\b");
            return f.Success ? f.Groups[1].Value : "null";
        }

        static string lastWriteError;
        static void WriteStatus(string name, string json)
        {
            try
            {
                string target = Path.Combine(statusDir, name);
                string tmp = target + ".tmp";
                File.WriteAllText(tmp, json, new UTF8Encoding(false));
                if (File.Exists(target)) { File.Replace(tmp, target, null); } else { File.Move(tmp, target); }
            }
            catch (Exception ex)
            {
                if (ex.Message != lastWriteError) { Log("status\\" + name + " not written: " + ex.Message); lastWriteError = ex.Message; }
            }
        }

        // ---- heartbeat to ScreensPizza every 60 s

        static void HeartbeatLoop()
        {
            Random rng = new Random(Guid.NewGuid().GetHashCode());
            Thread.Sleep(rng.Next(5000, 60000));   // spread: stations that start together do not all call at once
            string lastResult = null;
            while (true)
            {
                string result;
                int status = 0;
                try
                {
                    string body = "{\"key\":" + Str(key) + ",\"kit\":" + Str(kit) + ",\"facts\":" + FactsWithPage() + ",\"updater\":" + UpdaterJson() + "}";
                    string answer;
                    status = Post(apiBase + "/api/kiosk/heartbeat", body, out answer);
                    result = "HTTP " + status.ToString(CultureInfo.InvariantCulture);
                    // What ScreensPizza asks of this station (wifi_harden), for the SYSTEM guard task.
                    if (status >= 200 && status < 300 && answer != null && answer.StartsWith("{") && answer.Length <= 2048) { WriteStatus("server.json", answer); }
                }
                catch (Exception ex) { result = "failed: " + ex.Message; }
                string sentAt = UtcNow();
                // okAt: the last heartbeat ScreensPizza accepted (2xx). The page-health guard reads it as "this PC's internet works".
                if (status >= 200 && status < 300) { heartbeatOkAt = sentAt; }
                WriteStatus("heartbeat.json", "{\"kit\":" + Str(kit) + ",\"at\":\"" + sentAt + "\",\"status\":" + status.ToString(CultureInfo.InvariantCulture) + ",\"result\":" + Str(result) + ",\"okAt\":" + Str(heartbeatOkAt) + "}");
                if (result != lastResult) { Log("heartbeat: " + result); lastResult = result; }
                Thread.Sleep(60000);
            }
        }

        static int Post(string url, string body, out string answer)
        {
            answer = null;
            ServicePointManager.SecurityProtocol = ServicePointManager.SecurityProtocol | (SecurityProtocolType)3072;   // TLS 1.2
            HttpWebRequest req = (HttpWebRequest)WebRequest.Create(url);
            req.Method = "POST";
            req.ContentType = "application/json";
            req.Accept = "application/json";
            req.UserAgent = "StationKiosk/" + kit;
            req.Timeout = 15000;
            req.ReadWriteTimeout = 15000;
            byte[] b = new UTF8Encoding(false).GetBytes(body);
            req.ContentLength = b.Length;
            try
            {
                using (Stream s = req.GetRequestStream()) { s.Write(b, 0, b.Length); }
                using (HttpWebResponse resp = (HttpWebResponse)req.GetResponse())
                {
                    try
                    {
                        using (StreamReader r = new StreamReader(resp.GetResponseStream(), Encoding.UTF8))
                        {
                            char[] buf = new char[4096];
                            int n = r.Read(buf, 0, buf.Length);
                            answer = n > 0 ? new string(buf, 0, n).Trim() : null;
                        }
                    }
                    catch (Exception) { answer = null; }
                    return (int)resp.StatusCode;
                }
            }
            catch (WebException ex)
            {
                HttpWebResponse er = ex.Response as HttpWebResponse;
                if (er != null) { int code = (int)er.StatusCode; er.Close(); return code; }
                throw;
            }
        }

        // The updater's last state from status\updater.json (written by the SYSTEM updater task).
        static string UpdaterJson()
        {
            string state = "ok", note = "\"updater has not reported yet\"";
            try
            {
                string path = Path.Combine(statusDir, "updater.json");
                if (File.Exists(path) && new FileInfo(path).Length < 65536)
                {
                    string text = File.ReadAllText(path);
                    Match m = Regex.Match(text, "\"state\"\\s*:\\s*\"(ok|applying|rolled_back|verify_failed|error)\"");
                    state = m.Success ? m.Groups[1].Value : "error";
                    Match n = Regex.Match(text, "\"note\"\\s*:\\s*(\"(?:[^\"\\\\]|\\\\.)*\")");
                    note = n.Success ? n.Groups[1].Value : "\"\"";
                }
            }
            catch (Exception ex) { state = "error"; note = Str("updater status unreadable: " + ex.Message); }
            return "{\"state\":\"" + state + "\",\"note\":" + note + "}";
        }
    }
}
"@
    [StationKioskFacts.Service]::Start($factsOrigin, $kitVersion, $apiBase, $factsKey, (Join-Path $dir 'status'), $browserName, $mediaMarker)
    $factsOk = $true
    Write-WatchdogLog ("facts and heartbeat started (kit {0})" -f $kitVersion)
} catch { Write-WatchdogLog ("facts endpoint and heartbeat off: " + $_.Exception.Message) }

# Switches Windows between showing the same picture on every monitor ('clone') and one desktop across
# them ('extend'). Once per change of choice, and never more than once per 2 minutes.
function Set-DisplayTopology {
    param([string]$Kind)
    # What Windows shows now decides, not what this watchdog set last: someone may have changed it by
    # hand (Win+P), or a call may not have taken. Duplicate shows as one monitor, extend as several.
    $count = [StationKioskWin]::MonitorCount()
    $done = if ($Kind -eq 'clone') { $count -le 1 } else { $count -gt 1 }
    if ($done) { $script:topology = $Kind; return }
    $now = Get-Date
    if ($now -lt $script:nextTopologyAt) { return }
    # A "Project" panel an older kit left open (DisplaySwitch.exe) holds the focus: the page then counts
    # itself covered. Nothing on the kiosk can close it, so it is ended here.
    Get-Process -Name DisplaySwitch -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
    $rc = -1
    try { $rc = [StationKioskDisplay]::SetTopology($Kind -eq 'clone') } catch { Write-WatchdogLog ("monitors: SetDisplayConfig failed: " + $_.Exception.Message) }
    Start-Sleep -Seconds 3
    $after = [StationKioskWin]::MonitorCount()
    $ok = if ($Kind -eq 'clone') { $after -le 1 } else { $after -gt 1 }
    # Tried again in 30 s while it has not taken; after that every 10 minutes (one monitor plugged in,
    # or a display that cannot duplicate), so the log stays readable.
    $script:topologyTries = if ($ok) { 0 } else { $script:topologyTries + 1 }
    $script:nextTopologyAt = if ($ok -or $script:topologyTries -lt 3) { $now.AddSeconds(30) } else { $now.AddMinutes(10) }
    $script:topology = $Kind
    $script:graceUntil = (Get-Date).AddSeconds(10)
    Write-WatchdogLog ("monitors: Windows set to {0} (code {1}; {2} monitor(s) before, {3} now{4})" -f $Kind, $rc, $count, $after, $(if ($ok) { '' } else { '; not taken' }))
}

$sessionId = (Get-Process -Id $PID).SessionId
$startedAt = Get-Date
$inv = [System.Globalization.CultureInfo]::InvariantCulture
$graceUntil = [datetime]::MinValue
$badSince = $null            # when the browser window was first seen not covering its whole monitor
$lastRepairTry = [datetime]::MinValue   # last attempt to fix the window in place (at most one per 30 s)
$firstRepairAt = $null       # first in-place repair of the current "not full screen" episode
$restartDueAt = $null        # a restart for "not full screen" waits for its random spread delay until then
$monitorOkSince = $null      # since when a real monitor has been seen without a break
$noMonitorReason = ''        # why the window's monitor looks like no monitor at all ('' = a real monitor)
$capLogged = $false
$launchTimes = New-Object System.Collections.ArrayList   # browser launches by this watchdog, last 15 minutes
$launchHeldLogged = $false
$launchedOnce = $false
$unfocusedSince = $null      # when the keyboard focus was first seen outside the browser
$lastFocusTry = [datetime]::MinValue
# Seeded per process from a GUID: System.Random's default seed is the tick count, the same on PCs that start together.
$rng = New-Object System.Random -ArgumentList ([Guid]::NewGuid().GetHashCode())
$lastPageCheck = [datetime]::MinValue  # the page-health guard runs every 10 s
$pageRestartDueAt = $null    # a page-health restart waits for its random spread delay until then
$pageCapLogged = $false
$lastRestart = $null         # the last graceful restart by a guard: at (UTC), reason (kept in watchdog-restarts.json)

# Restarts for "not full screen" are capped per station (2 an hour, 6 a calendar day). Their times, and the
# size of the last real monitor the window covered, are kept on disk so a watchdog restart or a reboot
# does not reset them.
$statePath = Join-Path $dir 'status\watchdog-restarts.json'
$restartLog = New-Object System.Collections.ArrayList
$goodW = 0; $goodH = 0
try {
    if (Test-Path -LiteralPath $statePath) {
        $saved = Get-Content -LiteralPath $statePath -Raw | ConvertFrom-Json
        foreach ($s in @($saved.restarts)) {
            $t = [datetime]::MinValue
            if ([datetime]::TryParseExact([string]$s, 's', $inv, [System.Globalization.DateTimeStyles]::None, [ref]$t)) { [void]$restartLog.Add($t) }
        }
        if ([string]$saved.lastGoodMonitor -match '^(\d+)x(\d+)$') { $goodW = [int]$Matches[1]; $goodH = [int]$Matches[2] }
        if (($null -ne $saved.lastRestart) -and $saved.lastRestart.at) { $lastRestart = [ordered]@{ at = [string]$saved.lastRestart.at; reason = [string]$saved.lastRestart.reason } }
    }
} catch { Write-WatchdogLog ("restart record unreadable, starting a new one: " + $_.Exception.Message) }

function Save-WatchdogState {
    $cutoff = (Get-Date).AddDays(-2)
    $keep = @($script:restartLog | Where-Object { $_ -gt $cutoff })
    $script:restartLog = New-Object System.Collections.ArrayList
    foreach ($t in $keep) { [void]$script:restartLog.Add($t) }
    $data = [ordered]@{
        restarts = [string[]]@($keep | ForEach-Object { $_.ToString('s', $script:inv) })
        lastGoodMonitor = ('{0}x{1}' -f $script:goodW, $script:goodH)
        lastRestart = $script:lastRestart
    }
    try {
        $tmp = $script:statePath + '.tmp'
        [System.IO.File]::WriteAllText($tmp, (ConvertTo-Json -InputObject $data), (New-Object System.Text.UTF8Encoding($false)))
        if (Test-Path -LiteralPath $script:statePath) { [System.IO.File]::Replace($tmp, $script:statePath, [NullString]::Value) }
        else { [System.IO.File]::Move($tmp, $script:statePath) }
    } catch { Write-WatchdogLog ("restart record not saved: " + $_.Exception.Message) }
}

# '' when a guard restart ("not full screen" or page health; they share the caps) is allowed now, otherwise why not.
function Get-RestartCapBlock {
    $now = Get-Date
    $hour = @($script:restartLog | Where-Object { ($now - $_).TotalMinutes -lt 60 }).Count
    $day = @($script:restartLog | Where-Object { $_.Date -eq $now.Date }).Count
    if (($hour -ge 2) -or ($day -ge 6)) { return "cap reached (2/hour, 6/day): $hour in the last hour, $day today" }
    return ''
}

# Records a guard restart: counted for the caps, and kept as the last restart (sent with the heartbeat).
function Add-GuardRestart {
    param([string]$Reason)
    $now = Get-Date
    [void]$script:restartLog.Add($now)
    if ($Reason.Length -gt 200) { $Reason = $Reason.Substring(0, 200) }
    $script:lastRestart = [ordered]@{ at = $now.ToUniversalTime().ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", $script:inv); reason = $Reason }
    Save-WatchdogState
}

# >>> page-health decision (pure: no clock, no files; exercised by a test script with sample page.json / heartbeat.json)
function ConvertTo-UtcTime {
    param($Value)
    if ($null -eq $Value) { return $null }
    if ($Value -is [datetime]) { return $Value.ToUniversalTime() }
    $t = [datetime]::MinValue
    $styles = [System.Globalization.DateTimeStyles]::AdjustToUniversal -bor [System.Globalization.DateTimeStyles]::AssumeUniversal
    if ([datetime]::TryParse([string]$Value, [System.Globalization.CultureInfo]::InvariantCulture, $styles, [ref]$t)) { return $t }
    return $null
}

function Get-JsonProp {
    param($Object, [string]$Name)
    if ($null -eq $Object) { return $null }
    $p = $Object.PSObject.Properties[$Name]
    if ($null -eq $p) { return $null }
    return $p.Value
}

function Get-LatestTime {
    $latest = $null
    foreach ($t in $args) { if (($null -ne $t) -and (($null -eq $latest) -or ($t -gt $latest))) { $latest = $t } }
    return $latest
}

# What the page-health guard makes of the station page's last report (status\page.json), the last heartbeat
# (status\heartbeat.json), when the browser was launched and since when the local listener is up (all UTC).
#   State   ok | not_in_call | camera_off | silent | unknown (no report yet, or an older page that does not say)
#   Since   when that state started (null for ok / unknown)
#   Action  none | restart | held (a restart is wanted but the caps say no: CapBlock)
# Restart when, and only when, the browser was launched 5 minutes ago or more and either
#   silent: no report for 3 minutes (since the last report, the launch or the listener start, whichever is latest), or
#   stuck:  every report for 5 minutes said "not in call" or "camera off" (unknown never counts) and a heartbeat
#           was accepted by ScreensPizza in the last 2 minutes (the PC's internet works, so a restart can help).
function Get-PageHealthDecision {
    param($Page, $Heartbeat, [datetime]$NowUtc, $LaunchedAtUtc, $ListeningSinceUtc, [string]$CapBlock)
    $r = [ordered]@{ Action = 'none'; Reason = ''; State = 'unknown'; Since = $null }
    $received = ConvertTo-UtcTime (Get-JsonProp $Page 'receivedAt')
    if ($null -eq $received) { $r.Reason = 'the station page has never reported on this PC'; return $r }
    $inCall = Get-JsonProp $Page 'inCall'
    $camera = Get-JsonProp $Page 'cameraLive'
    $bad = [string](Get-JsonProp $Page 'bad')
    $badSince = ConvertTo-UtcTime (Get-JsonProp $Page 'badSince')
    $isBad = (($bad -eq 'not_in_call') -or ($bad -eq 'camera_off')) -and ($null -ne $badSince)
    if (($NowUtc - $received).TotalSeconds -ge 180) { $r.State = 'silent'; $r.Since = $received }
    elseif ($isBad) { $r.State = $bad; $r.Since = $badSince }
    elseif (($null -eq $inCall) -and ($null -eq $camera)) { $r.State = 'unknown' }
    else { $r.State = 'ok' }

    $launched = ConvertTo-UtcTime $LaunchedAtUtc
    $listening = ConvertTo-UtcTime $ListeningSinceUtc
    if ($null -eq $listening) { $r.Reason = 'the local listener is not running: the page cannot report'; return $r }
    if (($null -eq $launched) -or (($NowUtc - $launched).TotalMinutes -lt 5)) { $r.Reason = 'browser launched less than 5 minutes ago'; return $r }
    $want = ''
    $quiet = $NowUtc - (Get-LatestTime $received $launched $listening)
    if ($quiet.TotalMinutes -ge 3) {
        $want = 'page silent for {0} minutes (last report {1:s}Z)' -f [int][Math]::Floor(($NowUtc - $received).TotalMinutes), $received
    } elseif ($isBad -and ($r.State -ne 'silent')) {
        $stuckFor = $NowUtc - (Get-LatestTime $badSince $launched)
        if ($stuckFor.TotalMinutes -ge 5) {
            $what = if ($bad -eq 'not_in_call') { 'not in the call' } else { 'camera off' }
            $okAt = ConvertTo-UtcTime (Get-JsonProp $Heartbeat 'okAt')
            if (($null -ne $okAt) -and (($NowUtc - $okAt).TotalMinutes -le 2)) {
                $want = 'page {0} for {1} minutes' -f $what, [int][Math]::Floor($stuckFor.TotalMinutes)
            } else {
                $r.Reason = 'page {0}, but no heartbeat accepted in the last 2 minutes (internet down?): no restart' -f $what
            }
        }
    }
    if (-not $want) { return $r }
    if ($CapBlock) { $r.Action = 'held'; $r.Reason = '{0}; wanted: {1}' -f $CapBlock, $want }
    else { $r.Action = 'restart'; $r.Reason = $want }
    return $r
}
# <<< page-health decision

# facts.page for the heartbeat (compact JSON, well under 1 KB).
function ConvertTo-PageFacts {
    param($Page, $Decision, $LastRestart)
    $since = $null
    if ($null -ne $Decision.Since) { $since = $Decision.Since.ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", $script:inv) }
    $managers = Get-JsonProp $Page 'managers'
    $o = [ordered]@{
        state = $Decision.State
        since = $since
        at = Get-JsonProp $Page 'at'
        receivedAt = Get-JsonProp $Page 'receivedAt'
        managers = if ($null -ne $managers) { [int]$managers } else { $null }
        inCall = Get-JsonProp $Page 'inCall'
        cameraLive = Get-JsonProp $Page 'cameraLive'
        lastRestart = $null
    }
    if ($null -ne $LastRestart) { $o.lastRestart = [ordered]@{ at = [string]$LastRestart.at; reason = [string]$LastRestart.reason } }
    return (ConvertTo-Json -InputObject $o -Compress -Depth 3)
}

function Read-StatusJson {
    param([string]$Name)
    $path = Join-Path $script:dir "status\$Name"
    if (-not (Test-Path -LiteralPath $path)) { return $null }
    return (Get-Content -LiteralPath $path -Raw -ErrorAction Stop | ConvertFrom-Json -ErrorAction Stop)
}

# When the station browser was started (UTC): this watchdog's last launch, else the oldest browser process of the session.
function Get-BrowserLaunchedAt {
    param($Procs)
    if ($script:launchTimes.Count -gt 0) { return $script:launchTimes[$script:launchTimes.Count - 1].ToUniversalTime() }
    $first = $null
    foreach ($p in @($Procs)) { try { $t = $p.StartTime; if (($null -eq $first) -or ($t -lt $first)) { $first = $t } } catch { } }
    if ($null -ne $first) { return $first.ToUniversalTime() }
    return $script:startedAt.ToUniversalTime()
}

# Uptime, read once. A cold boot launches the browser at once; a watchdog that starts on a PC that has been
# up for a while (all watchdogs restarted together) waits 0-60 s first, so the stations do not all rejoin at once.
$uptimeMin = 0
try { $uptimeMin = ($startedAt - (Get-CimInstance -ClassName Win32_OperatingSystem -ErrorAction Stop).LastBootUpTime).TotalMinutes }
catch { $tick = [long][Environment]::TickCount; if ($tick -lt 0) { $tick += 4294967296 }; $uptimeMin = $tick / 60000 }
$firstLaunchDelay = 0
if ($uptimeMin -gt 10) { $firstLaunchDelay = $rng.Next(0, 61) }
$firstLaunchNotBefore = $startedAt.AddSeconds($firstLaunchDelay)
Write-WatchdogLog ("watchdog started in session {0} (PC up {1} minutes)" -f $sessionId, [int]$uptimeMin)

function Get-BrowserProcesses {
    param([string]$Name)
    @(Get-Process -Name $Name -ErrorAction SilentlyContinue | Where-Object { $_.SessionId -eq $script:sessionId })
}

# -Graceful (restarts of a running browser): ask every browser window to close, so the page can leave its
# call cleanly, wait up to 6 s for all browser processes of this session to exit, and only then kill the rest.
function Start-StationBrowser {
    param($Cfg, $Procs, [string]$Why, [switch]$Graceful)
    $name = [System.IO.Path]::GetFileNameWithoutExtension($Cfg.BrowserPath)
    $Procs = @($Procs)
    if ($Graceful) {
        $asked = 0
        foreach ($p in $Procs) { try { if (($p.MainWindowHandle -ne [IntPtr]::Zero) -and $p.CloseMainWindow()) { $asked++ } } catch { } }
        $left = $Procs
        if ($asked -gt 0) {
            $until = (Get-Date).AddSeconds(6)
            do { Start-Sleep -Milliseconds 300; $left = @(Get-BrowserProcesses $name) } while (($left.Count -gt 0) -and ((Get-Date) -lt $until))
        }
        $Procs = @(Get-BrowserProcesses $name)
        Write-WatchdogLog ("browser asked to close ({0} windows); {1} processes still running after the wait, killed" -f $asked, $Procs.Count)
    }
    foreach ($p in $Procs) { try { $p.Kill() } catch { } }
    if ($Procs.Count -gt 0) { Start-Sleep -Milliseconds 800 }
    Start-Process -FilePath $Cfg.BrowserPath -ArgumentList @($Cfg.BrowserArgs) | Out-Null
    $now = Get-Date
    $script:graceUntil = $now.AddSeconds(20)
    $script:badSince = $null
    $script:firstRepairAt = $null
    $script:restartDueAt = $null
    $script:pageRestartDueAt = $null
    $script:launchedOnce = $true
    $keep = @($script:launchTimes | Where-Object { ($now - $_).TotalMinutes -lt 15 })
    $script:launchTimes = New-Object System.Collections.ArrayList
    foreach ($t in $keep) { [void]$script:launchTimes.Add($t) }
    [void]$script:launchTimes.Add($now)
    Write-WatchdogLog "browser launched ($Why)"
}

while ($true) {
    if ($factsOk) {
        try { $factsLine = $null; while ([StationKioskFacts.Service]::TryTakeLog([ref]$factsLine)) { Write-WatchdogLog $factsLine } } catch { }
    }
    try {
        $cfg = Get-Content -LiteralPath $cfgPath -Raw | ConvertFrom-Json
        $name = [System.IO.Path]::GetFileNameWithoutExtension($cfg.BrowserPath)
        $procs = @(Get-BrowserProcesses $name)
        $windows = @($procs | Where-Object { $_.MainWindowHandle -ne [IntPtr]::Zero })
        $now = Get-Date
        if (($now - $lastHubCheckAt).TotalSeconds -ge 60) {
            $lastHubCheckAt = $now
            try { Start-DisplayHubs } catch { Write-WatchdogLog ("display hubs: " + $_.Exception.Message) }
        }
        if (($windows.Count -eq 0) -and ($now -gt $graceUntil)) {
            # Crash relaunch: fast, but bounded. More than 4 launches in 10 minutes and the next one
            # waits until 5 minutes after the last.
            $hold = ''
            if ((-not $launchedOnce) -and ($now -lt $firstLaunchNotBefore)) {
                $hold = "first browser launch delayed $firstLaunchDelay s (spread; PC up more than 10 minutes)"
            } else {
                $recentLaunches = @($launchTimes | Where-Object { ($now - $_).TotalMinutes -lt 10 })
                if ($recentLaunches.Count -gt 4) {
                    $lastLaunch = $launchTimes[$launchTimes.Count - 1]
                    if (($now - $lastLaunch).TotalMinutes -lt 5) {
                        $hold = "browser relaunch held: {0} launches in the last 10 minutes, next one not before {1}" -f $recentLaunches.Count, $lastLaunch.AddMinutes(5).ToString('HH:mm:ss')
                    }
                }
            }
            if ($hold) { if (-not $launchHeldLogged) { Write-WatchdogLog $hold; $launchHeldLogged = $true } }
            else { $launchHeldLogged = $false; Start-StationBrowser $cfg $procs "$name, no window" }
        } elseif ($guardOk -and ($windows.Count -gt 0) -and ($now -gt $graceUntil)) {
            # Full-screen guard. The page counts itself hidden when its window does not fill the
            # monitor: after a resolution change, a monitor that woke up late, or someone pressing
            # F11 or minimizing. After ten seconds of that the window is put back over its monitor in
            # place. Only if it is still wrong 15 s after that, a real monitor has been there for 60 s,
            # and the restart caps allow it, is the browser closed and started again, after a random
            # 0-180 s so that stations do not all rejoin the call at the same moment.
            $visible = @($windows | Where-Object { [StationKioskWin]::IsWindowVisible($_.MainWindowHandle) })
            $problem = 'no visible window'
            $target = $windows[0].MainWindowHandle
            foreach ($w in $visible) { $target = $w.MainWindowHandle; $problem = [StationKioskWin]::CoverageProblem($target); if (-not $problem) { break } }

            # With a media window open, "the browser's main window" may be that one: look the station
            # window up by its title instead, and judge and focus that one.
            $stationHandle = [IntPtr]::Zero
            $mediaHandles = @()
            $displayMode = ''
            if ($displayOk) {
                $pids = [uint32[]]@($procs | ForEach-Object { [uint32]$_.Id })
                foreach ($entry in @([StationKioskDisplay]::Windows($pids))) {
                    $parts = $entry.Split([char]'|', 2)
                    $h = [IntPtr][long]$parts[0]
                    if ($parts[1].Contains($mediaMarker)) { $mediaHandles += $h }
                    elseif ($stationHandle -eq [IntPtr]::Zero) {
                        $stationHandle = $h
                        if ($parts[1] -match '\[display=(1|2|both)\]$') { $displayMode = $Matches[1] }
                    }
                }
                if ($stationHandle -ne [IntPtr]::Zero) {
                    $target = $stationHandle
                    $problem = [StationKioskWin]::CoverageProblem($target)
                } elseif ($mediaHandles.Count -gt 0) {
                    # Only the media window is left: close it, so the next round starts the station again.
                    foreach ($h in $mediaHandles) { [StationKioskDisplay]::Close($h) }
                    Write-WatchdogLog 'station window gone, media window closed'
                }
            }

            if ($displayMode -and ($displayMode -ne $lastDisplayMode)) {
                Write-WatchdogLog ("monitor choice: {0}" -f $displayMode)
                $lastDisplayMode = $displayMode
            }
            if ($displayMode -eq 'both') {
                Set-DisplayTopology 'clone'
                foreach ($h in $mediaHandles) { [StationKioskDisplay]::Close($h) }
                # Duplicate remembers its own orientation (landscape by default): give each display the one it
                # has when extended. Saved by Windows for duplicate, so this is needed once per PC.
                if (([StationKioskWin]::MonitorCount() -le 1) -and ($savedOrientation.Count -gt 0) -and (($now - $lastOrientationAt).TotalSeconds -ge 30)) {
                    foreach ($entry in @([StationKioskDisplay]::Orientations())) {
                        $parts = $entry.Split('|')
                        if ($savedOrientation.ContainsKey($parts[0]) -and ([int]$parts[1] -ne $savedOrientation[$parts[0]])) {
                            $lastOrientationAt = $now
                            $code = [StationKioskDisplay]::SetOrientation($parts[0], $savedOrientation[$parts[0]])
                            $graceUntil = $now.AddSeconds(10)
                            Write-WatchdogLog ("monitors: {0} turned to orientation {1} for duplicate (was {2}; code {3})" -f $parts[0], $savedOrientation[$parts[0]], $parts[1], $code)
                        }
                    }
                }
            } elseif ($displayMode -and ($stationHandle -ne [IntPtr]::Zero)) {
                Set-DisplayTopology 'extend'
                # Note each display's orientation while extended (what the PC was set up with), for duplicate.
                if ([StationKioskWin]::MonitorCount() -gt 1) {
                    $now2 = @{}
                    foreach ($entry in @([StationKioskDisplay]::Orientations())) { $parts = $entry.Split('|'); $now2[$parts[0]] = [int]$parts[1] }
                    $changed = ($now2.Count -ne $savedOrientation.Count) -or @($now2.Keys | Where-Object { $savedOrientation[$_] -ne $now2[$_] }).Count -gt 0
                    if ($changed -and ($now2.Count -gt 0)) {
                        $savedOrientation = $now2
                        try { $now2 | ConvertTo-Json -Compress | Set-Content -LiteralPath $orientationPath -Encoding UTF8 } catch { }
                        Write-WatchdogLog ("monitors: orientations noted while extended: " + (($now2.GetEnumerator() | ForEach-Object { '{0}={1}' -f $_.Key, $_.Value }) -join ', '))
                    }
                }
                $mons = @([StationKioskDisplay]::Monitors())
                if ($mons.Count -gt 0) {
                    $idx = [Math]::Min([int]$displayMode - 1, $mons.Count - 1)
                    $want = $mons[$idx]
                    if ((-not [StationKioskDisplay]::IsOn($stationHandle, $want)) -and (($now - $lastPlaceAt).TotalSeconds -ge 10)) {
                        $lastPlaceAt = $now
                        $ok = [StationKioskDisplay]::Place($stationHandle, $want)
                        $graceUntil = $now.AddSeconds(5)
                        Write-WatchdogLog ("station window moved to monitor {0} ({1}x{2}): {3}" -f ($idx + 1), $want[2], $want[3], $ok)
                    }
                    $other = @($mons | Where-Object { -not (($_[0] -eq $want[0]) -and ($_[1] -eq $want[1])) }) | Select-Object -First 1
                    if ($null -eq $other) {
                        foreach ($h in $mediaHandles) { [StationKioskDisplay]::Close($h) }
                    } elseif ($mediaHandles.Count -eq 0) {
                        if ([string]::Join(' ', @($cfg.BrowserArgs)) -match '--kiosk') {
                            # Chrome kiosk mode has one window only.
                        } elseif (($now - $lastMediaLaunchAt).TotalSeconds -ge 60) {
                            $lastMediaLaunchAt = $now
                            $sep = if ([string]$cfg.StationUrl -match '\?') { '&' } else { '?' }
                            $mediaUrl = '{0}{1}display=media' -f $cfg.StationUrl, $sep
                            Start-Process -FilePath $cfg.BrowserPath -ArgumentList @("--app=$mediaUrl", '--new-window') | Out-Null
                            Write-WatchdogLog 'media window opened for the other monitor'
                        }
                    } else {
                        $m = $mediaHandles[0]
                        foreach ($h in @($mediaHandles | Select-Object -Skip 1)) { [StationKioskDisplay]::Close($h) }
                        if (-not [StationKioskDisplay]::IsOn($m, $other)) {
                            if (($now - $lastPlaceAt).TotalSeconds -ge 10) {
                                $lastPlaceAt = $now
                                [void][StationKioskDisplay]::Place($m, $other)
                                $mediaFullscreened.Remove([long]$m)
                            }
                        } elseif (-not $mediaFullscreened.ContainsKey([long]$m)) {
                            # The media window opens as a plain app window: F11 makes it full screen on its
                            # monitor. Then the focus goes straight back to the station window.
                            $mediaFullscreened[[long]$m] = $true
                            [void][StationKioskWin]::Focus($m)
                            Start-Sleep -Milliseconds 300
                            [StationKioskWin]::PressF11()
                            Start-Sleep -Milliseconds 500
                            [void][StationKioskWin]::Focus($stationHandle)
                            Write-WatchdogLog 'media window made full screen'
                        }
                    }
                }
            }
            # Focus guard. The page also counts itself hidden ("Screen covered") when it does not have the
            # keyboard focus. A browser started from this background script is often not given the focus
            # by Windows, and nothing on the station can click it. Four seconds of that and the focus is
            # handed back to the browser (what a click on the page through remote desktop does by hand).
            $fgPid = [StationKioskWin]::ForegroundProcessId()
            $ids = @($procs | ForEach-Object { [uint32]$_.Id })
            $hasFocus = $ids -contains $fgPid
            if ($stationHandle -ne [IntPtr]::Zero) { $hasFocus = [StationKioskDisplay]::GetForegroundWindow() -eq $stationHandle }
            if ($hasFocus) {
                if ($null -ne $unfocusedSince) { Write-WatchdogLog 'browser has the focus again' }
                $unfocusedSince = $null
            } elseif ($null -eq $unfocusedSince) {
                $unfocusedSince = $now
            } elseif ((($now - $unfocusedSince).TotalSeconds -ge 4) -and (($now - $lastFocusTry).TotalSeconds -ge 10) -and ($visible.Count -gt 0)) {
                $lastFocusTry = $now
                $fgName = 'none'
                if ($fgPid -ne 0) { try { $fgName = (Get-Process -Id $fgPid -ErrorAction Stop).ProcessName } catch { $fgName = "pid $fgPid" } }
                $focusTo = if ($stationHandle -ne [IntPtr]::Zero) { $stationHandle } else { $visible[0].MainWindowHandle }
                $ok = [StationKioskWin]::Focus($focusTo)
                Write-WatchdogLog ("browser did not have the focus (it was on: {0}); focus given back: {1}" -f $fgName, $ok)
            }

            # Is there a real monitor? A monitor switched off or unplugged shows as no monitor, or as a
            # small fallback one. A restart cannot fix that, so none is done until a real monitor is back.
            $mon = [StationKioskWin]::MonitorRect($target)
            $why = ''
            if ([StationKioskWin]::MonitorCount() -eq 0) { $why = 'Windows reports no monitor' }
            elseif ($null -eq $mon) { $why = 'the monitor of the window is unknown' }
            elseif ((($goodW * $goodH) -gt (1024 * 768)) -and ($mon[2] -le 1024) -and ($mon[3] -le 768)) {
                $why = 'monitor {0}x{1} looks like a fallback (last real monitor {2}x{3})' -f $mon[2], $mon[3], $goodW, $goodH
            }
            if ($why -ne $noMonitorReason) {
                if ($why) { Write-WatchdogLog "restart skipped: no monitor ($why); waiting for a real monitor" }
                else { Write-WatchdogLog ('monitor back: {0}x{1}' -f $mon[2], $mon[3]) }
                $noMonitorReason = $why
            }
            if ($why) { $monitorOkSince = $null } elseif ($null -eq $monitorOkSince) { $monitorOkSince = $now }

            if (-not $problem) {
                if ($null -ne $badSince) { Write-WatchdogLog 'full screen again' }
                if ($null -ne $restartDueAt) { Write-WatchdogLog 'restart cancelled: the window is full screen again' }
                $badSince = $null; $firstRepairAt = $null; $restartDueAt = $null
                if ((-not $why) -and ($null -ne $mon) -and (($mon[2] -ne $goodW) -or ($mon[3] -ne $goodH))) {
                    $goodW = $mon[2]; $goodH = $mon[3]; Save-WatchdogState
                }
            }
            else {
                if ($null -eq $badSince) { $badSince = $now; Write-WatchdogLog "not full screen: $problem" }
                # Repair in place first, at most once per 30 s (not for a minimized window with no monitor to put it on).
                $iconic = [StationKioskWin]::IsIconic($target)
                if ((($now - $badSince).TotalSeconds -ge 10) -and (($now - $lastRepairTry).TotalSeconds -ge 30) -and -not ($why -and $iconic)) {
                    $lastRepairTry = $now
                    if ($null -eq $firstRepairAt) { $firstRepairAt = $now }
                    $moved = [StationKioskWin]::Repair($target)
                    Start-Sleep -Milliseconds 500
                    $after = [StationKioskWin]::CoverageProblem($target)
                    if (-not $after) { Write-WatchdogLog "window repaired in place (was: $problem)" }
                    else { Write-WatchdogLog ("repair in place did not help (SetWindowPos returned {0}): {1}" -f $moved, $after) }
                }
                if ($why) {
                    if ($null -ne $restartDueAt) { Write-WatchdogLog 'restart cancelled: no monitor'; $restartDueAt = $null }
                }
                elseif (($null -ne $firstRepairAt) -and (($now - $firstRepairAt).TotalSeconds -ge 15) -and (($now - $monitorOkSince).TotalSeconds -ge 60)) {
                    $cap = Get-RestartCapBlock
                    if ($cap) {
                        if (-not $capLogged) { Write-WatchdogLog "restart skipped: $cap"; $capLogged = $true }
                        $restartDueAt = $null
                    } else {
                        if ($capLogged) { Write-WatchdogLog 'restart cap allows a restart again'; $capLogged = $false }
                        if ($null -eq $restartDueAt) {
                            $spread = $rng.Next(0, 181)
                            $restartDueAt = $now.AddSeconds($spread)
                            Write-WatchdogLog "restart delayed $spread s (spread)"
                        } elseif ($now -ge $restartDueAt) {
                            # Still wrong after the delay (this branch re-checks it every loop): restart.
                            Add-GuardRestart "not full screen: $problem"
                            Start-StationBrowser $cfg $procs "$name, was not full screen: $problem" -Graceful
                        }
                    }
                }
            }
        }
        # Page-health guard, every 10 s. The station page reports to the facts endpoint every 10 s (POST /page:
        # managers, in the call, camera live). A page that stopped reporting (frozen, hung, crashed tab) or that
        # has been out of its call or without a live camera for 5 minutes while this PC's internet works is what
        # a manager fixes by closing the browser remotely: do that, with the same caps, spread and graceful close
        # as the full-screen guard. The state also travels with the heartbeat (facts.page).
        if ($factsOk -and (($now - $lastPageCheck).TotalSeconds -ge 10)) {
            $lastPageCheck = $now
            $pageRead = $true
            try { $page = Read-StatusJson 'page.json'; $hb = Read-StatusJson 'heartbeat.json' } catch { $pageRead = $false }   # mid-write: next round
            if ($pageRead) {
                $d = Get-PageHealthDecision -Page $page -Heartbeat $hb -NowUtc $now.ToUniversalTime() -LaunchedAtUtc (Get-BrowserLaunchedAt $procs) `
                    -ListeningSinceUtc ([StationKioskFacts.Service]::ListeningSince()) -CapBlock (Get-RestartCapBlock)
                [StationKioskFacts.Service]::SetPage((ConvertTo-PageFacts $page $d $lastRestart))
                $canAct = ($windows.Count -gt 0) -and ($now -gt $graceUntil)
                if ($canAct -and ($d.Action -eq 'restart')) {
                    if ($pageCapLogged) { Write-WatchdogLog 'page health: restart cap allows a restart again'; $pageCapLogged = $false }
                    if ($null -eq $pageRestartDueAt) {
                        $spread = $rng.Next(0, 61)
                        $pageRestartDueAt = $now.AddSeconds($spread)
                        Write-WatchdogLog ("page health: {0}; restart in {1} s (spread)" -f $d.Reason, $spread)
                    } elseif ($now -ge $pageRestartDueAt) {
                        # Still wanted after the delay (re-decided every round): restart.
                        Add-GuardRestart "page health: $($d.Reason)"
                        Start-StationBrowser $cfg $procs "$name, page health: $($d.Reason)" -Graceful
                    }
                } else {
                    if ($null -ne $pageRestartDueAt) {
                        Write-WatchdogLog ("page health: restart cancelled (now {0}{1})" -f $d.State, $(if ($d.Reason) { ': ' + $d.Reason } else { '' }))
                        $pageRestartDueAt = $null
                    }
                    if ($canAct -and ($d.Action -eq 'held') -and (-not $pageCapLogged)) { Write-WatchdogLog "page health: restart skipped: $($d.Reason)"; $pageCapLogged = $true }
                }
            }
        }
    } catch { Write-WatchdogLog ("error: " + $_.Exception.Message) }
    Start-Sleep -Seconds 2
}
'@

$GuardSource = @'
# StationKiosk guard. Runs as SYSTEM every 5 minutes. Starts the MeshAgent service if it is stopped, keeps
# the PC clock in sync, and looks after the Wi-Fi (facts for the heartbeat; adapter hardening where
# ScreensPizza asks for it).
param([string]$ServiceName = 'Mesh Agent')
$log = Join-Path (Split-Path -Parent $MyInvocation.MyCommand.Path) 'meshguard.log'
try {
    $s = Get-Service -Name $ServiceName -ErrorAction Stop
    if ($s.Status -ne 'Running') {
        Start-Service -Name $ServiceName -ErrorAction Stop
        Add-Content -LiteralPath $log -Value ('{0} service "{1}" was {2}; started it' -f (Get-Date -Format s), $ServiceName, $s.Status)
    }
} catch {
    Add-Content -LiteralPath $log -Value ('{0} error: {1}' -f (Get-Date -Format s), $_.Exception.Message)
}

# ---- Clock (kit 2026.12.31.2). On a PC that is in no domain, Windows starts its time service only now and
# then (a weekly task), and these PCs are shut down every night, so their clocks drift: 30 to 60 s behind at
# Store 17 and Store 20, 17 minutes at Store 43 (measured 2026-12-31, service stopped or disabled). Every row
# the station reports carries that clock, so a manager's face and the station's "video received" did not line
# up and the time was not counted. The guard keeps the service on automatic start and running, gives it a
# time server when it has none, and asks for a resync once an hour (status\clock.json holds the last time).
try {
    $clockMark = Join-Path (Join-Path (Split-Path -Parent $MyInvocation.MyCommand.Path) 'status') 'clock.json'
    $timeSvc = Get-CimInstance -ClassName Win32_Service -Filter "Name='w32time'" -ErrorAction Stop
    if ($null -ne $timeSvc) {
        $started = $false
        if ([string]$timeSvc.StartMode -ne 'Auto') {
            Set-Service -Name 'w32time' -StartupType Automatic -ErrorAction Stop
            Add-Content -LiteralPath $log -Value ('{0} clock: time service start mode was {1}; set to automatic' -f (Get-Date -Format s), $timeSvc.StartMode)
        }
        if ([string]$timeSvc.State -ne 'Running') {
            Start-Service -Name 'w32time' -ErrorAction Stop
            $started = $true
            Add-Content -LiteralPath $log -Value ('{0} clock: time service was {1}; started it' -f (Get-Date -Format s), $timeSvc.State)
        }
        $params = Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\W32Time\Parameters' -ErrorAction SilentlyContinue
        if (($null -eq $params) -or ([string]$params.Type -eq 'NoSync') -or ([string]::IsNullOrWhiteSpace([string]$params.NtpServer))) {
            & w32tm.exe /config '/manualpeerlist:time.windows.com,0x9' /syncfromflags:manual /update | Out-Null
            Add-Content -LiteralPath $log -Value ('{0} clock: the time service had no time server; set time.windows.com' -f (Get-Date -Format s))
            $started = $true
        }
        $due = $true
        if (Test-Path -LiteralPath $clockMark) {
            $age = ((Get-Date).ToUniversalTime() - (Get-Item -LiteralPath $clockMark).LastWriteTimeUtc).TotalMinutes
            # A clock that was just stepped can make the file look newer than now: then it is due again.
            if (($age -ge 0) -and ($age -lt 55)) { $due = $false }
        }
        if ($started -or $due) {
            if ($started) { Start-Sleep -Seconds 3 }
            $answer = ((& w32tm.exe /resync /force 2>&1 | Out-String) -replace '\s+', ' ').Trim()
            $mark = '{"at":"' + (Get-Date).ToUniversalTime().ToString('o') + '","started":' + $started.ToString().ToLower() + '}'
            [System.IO.File]::WriteAllText($clockMark, $mark, (New-Object System.Text.UTF8Encoding($false)))
            if ($started) { Add-Content -LiteralPath $log -Value ('{0} clock: resync asked: {1}' -f (Get-Date -Format s), $answer) }
        }
    }
} catch {
    Add-Content -LiteralPath $log -Value ('{0} clock: {1}' -f (Get-Date -Format s), $_.Exception.Message)
}

# ---- Wi-Fi (kit 2026.12.31.1). Stations on Wi-Fi drop their link for seconds at a time (Store 20, Store 27),
# and each drop takes the station out of its call. Every run this task writes what the Wi-Fi looks like to
# status\wifi.json (sent with the heartbeat as facts.wifi), and, ONLY for a station ScreensPizza names
# (status\server.json: wifi_harden), changes three adapter settings that cause such drops:
#   - Windows may no longer switch the adapter off to save power;
#   - roaming aggressiveness goes to its lowest setting;
#   - a preferred band goes to "no preference".
# The values found are kept in wifi-hardening.json and put back when ScreensPizza stops naming the station.
# Each change restarts the adapter for a few seconds, so nothing is changed while a manager is connected.
# >>> wifi facts and hardening (exercised by a test script with a sample netsh output)
function ConvertFrom-NetshWlan {
    param([string[]]$Lines)
    $out = @{ ssid = $null; signal = $null; channel = $null; rate = $null; band = $null; connected = $false }
    foreach ($line in $Lines) {
        if ($line -notmatch '^\s*([^:]+?)\s*:\s*(.*?)\s*$') { continue }
        $name = $Matches[1]; $value = $Matches[2]
        if ($name -eq 'State') { $out.connected = ($value -eq 'connected') }
        elseif ($name -eq 'SSID') { $out.ssid = $value }
        elseif ($name -eq 'Signal') { if ($value -match '(\d+)') { $out.signal = [int]$Matches[1] } }
        elseif ($name -eq 'Channel') { if ($value -match '^(\d+)') { $out.channel = [int]$Matches[1] } }
        elseif ($name -like 'Receive rate*') { if ($value -match '([\d.]+)') { $out.rate = [double]::Parse($Matches[1], [System.Globalization.CultureInfo]::InvariantCulture) } }
        elseif ($name -eq 'Band') { if ($value -match '([\d.]+)') { $out.band = $Matches[1] } }
    }
    if (($null -eq $out.band) -and ($null -ne $out.channel)) { $out.band = $(if ($out.channel -le 14) { '2.4' } else { '5' }) }
    return $out
}

# The setting a hardened adapter should have for one advanced property, or $null to leave it alone.
function Get-WifiHardenedValue {
    param([string]$DisplayName, [string[]]$ValidValues)
    $pick = { param([string]$Pattern) @($ValidValues | Where-Object { $_ -match $Pattern }) | Select-Object -First 1 }
    if ($DisplayName -match 'Roam') {
        $v = & $pick 'Lowest'
        if (-not $v) { $v = & $pick '^\s*(\d+\.\s*)?Disabled?\s*$' }
        return $v
    }
    if ($DisplayName -match 'Preferred Band|Band Preference') { return (& $pick 'No Prefer|Auto') }
    return $null
}
# <<< wifi facts and hardening

try {
    $kitDir = Split-Path -Parent $MyInvocation.MyCommand.Path
    $statusDir = Join-Path $kitDir 'status'
    $wifiLog = Join-Path $kitDir 'wifi.log'
    $statePath = Join-Path $kitDir 'wifi-hardening.json'
    $utf8 = New-Object System.Text.UTF8Encoding($false)
    function Write-WifiLog { param([string]$Text) Add-Content -LiteralPath $wifiLog -Value ('{0} {1}' -f (Get-Date -Format s), $Text) }
    function Read-Json { param([string]$Path) if (Test-Path -LiteralPath $Path) { try { return (Get-Content -LiteralPath $Path -Raw | ConvertFrom-Json) } catch { } }; return $null }

    $up = @(Get-NetAdapter -Physical -ErrorAction Stop | Where-Object { $_.Status -eq 'Up' })
    $wifi = @($up | Where-Object { ([string]$_.PhysicalMediaType -match '802\.11') -or ([string]$_.MediaType -match '802\.11') }) | Select-Object -First 1
    $wired = (@($up | Where-Object { [string]$_.MediaType -eq '802.3' }).Count -gt 0)

    $server = Read-Json (Join-Path $statusDir 'server.json')
    $asked = ($null -ne $server) -and ($server.PSObject.Properties.Name -contains 'wifi_harden') -and ($server.wifi_harden -eq $true)
    $state = Read-Json $statePath
    $page = Read-Json (Join-Path $statusDir 'page.json')
    $managers = 0
    if (($null -ne $page) -and ($page.PSObject.Properties.Name -contains 'managers')) { try { $managers = [int]$page.managers } catch { $managers = 0 } }

    if ($wifi) {
        if ($asked -and ($null -eq $state) -and ($managers -eq 0)) {
            $found = [ordered]@{ at = (Get-Date).ToUniversalTime().ToString('o'); adapter = [string]$wifi.Name; powerSave = $null; props = @() }
            try {
                $pm = Get-NetAdapterPowerManagement -Name $wifi.Name -ErrorAction Stop
                $found.powerSave = [string]$pm.AllowComputerToTurnOffDevice
                if ($found.powerSave -eq 'Enabled') {
                    $pm.AllowComputerToTurnOffDevice = 'Disabled'
                    $pm | Set-NetAdapterPowerManagement -ErrorAction Stop
                    Write-WifiLog 'hardening: Windows may no longer switch the adapter off to save power'
                }
            } catch { Write-WifiLog ('hardening: power saving not changed: ' + $_.Exception.Message) }
            foreach ($prop in @(Get-NetAdapterAdvancedProperty -Name $wifi.Name -ErrorAction SilentlyContinue)) {
                $want = Get-WifiHardenedValue -DisplayName ([string]$prop.DisplayName) -ValidValues @($prop.ValidDisplayValues)
                if ($want -and ([string]$prop.DisplayValue -ne [string]$want)) {
                    try {
                        Set-NetAdapterAdvancedProperty -Name $wifi.Name -DisplayName $prop.DisplayName -DisplayValue $want -ErrorAction Stop
                        $found.props += @{ name = [string]$prop.DisplayName; value = [string]$prop.DisplayValue }
                        Write-WifiLog ('hardening: {0}: "{1}" -> "{2}"' -f $prop.DisplayName, $prop.DisplayValue, $want)
                    } catch { Write-WifiLog ('hardening: {0} not changed: {1}' -f $prop.DisplayName, $_.Exception.Message) }
                }
            }
            [System.IO.File]::WriteAllText($statePath, ($found | ConvertTo-Json -Depth 4 -Compress), $utf8)
            $state = Read-Json $statePath
        } elseif ((-not $asked) -and ($null -ne $state) -and ($null -ne $server) -and ($managers -eq 0)) {
            # ScreensPizza answered and no longer names this station: the settings found are put back.
            foreach ($prop in @($state.props)) {
                try {
                    Set-NetAdapterAdvancedProperty -Name $wifi.Name -DisplayName $prop.name -DisplayValue $prop.value -ErrorAction Stop
                    Write-WifiLog ('hardening undone: {0} back to "{1}"' -f $prop.name, $prop.value)
                } catch { Write-WifiLog ('hardening undone: {0} not put back: {1}' -f $prop.name, $_.Exception.Message) }
            }
            if ([string]$state.powerSave -eq 'Enabled') {
                try {
                    $pm = Get-NetAdapterPowerManagement -Name $wifi.Name -ErrorAction Stop
                    $pm.AllowComputerToTurnOffDevice = 'Enabled'
                    $pm | Set-NetAdapterPowerManagement -ErrorAction Stop
                    Write-WifiLog 'hardening undone: power saving back on'
                } catch { Write-WifiLog ('hardening undone: power saving not put back: ' + $_.Exception.Message) }
            }
            Remove-Item -LiteralPath $statePath -Force -ErrorAction SilentlyContinue
            $state = $null
        }
    }

    $facts = [ordered]@{ at = (Get-Date).ToUniversalTime().ToString('o'); wifi = [bool]$wifi; wired = $wired; asked = $asked; hardened = ($null -ne $state) }
    if ($wifi) {
        $link = ConvertFrom-NetshWlan -Lines @(& netsh.exe wlan show interfaces 2>$null)
        $facts.adapter = [string]$wifi.InterfaceDescription
        $facts.driver = [string]$wifi.DriverVersionString
        $facts.ssid = $link.ssid
        $facts.signal = $link.signal
        $facts.band = $link.band
        $facts.channel = $link.channel
        $facts.rate = $link.rate
        $powerSave = $null
        try { $powerSave = ([string](Get-NetAdapterPowerManagement -Name $wifi.Name -ErrorAction Stop).AllowComputerToTurnOffDevice -eq 'Enabled') } catch { }
        $facts.powerSave = $powerSave
        # Drops: the driver or the network ended the link (8003), or a security handshake had to start over
        # (started 11010 without a success 11005), as Store 20 showed on 2026-12-25.
        $since = (Get-Date).AddHours(-24)
        $events = @(Get-WinEvent -FilterHashtable @{ LogName = 'Microsoft-Windows-WLAN-AutoConfig/Operational'; Id = 8003, 11010, 11005; StartTime = $since } -ErrorAction SilentlyContinue)
        $count = {
            param($From)
            $in = @($events | Where-Object { $_.TimeCreated -ge $From })
            $lost = @($in | Where-Object { $_.Id -eq 8003 }).Count
            $retries = [Math]::Max(0, @($in | Where-Object { $_.Id -eq 11010 }).Count - @($in | Where-Object { $_.Id -eq 11005 }).Count)
            return ($lost + $retries)
        }
        $facts.drops1h = (& $count (Get-Date).AddHours(-1))
        $facts.drops24h = (& $count $since)
    }
    $target = Join-Path $statusDir 'wifi.json'
    [System.IO.File]::WriteAllText("$target.tmp", ($facts | ConvertTo-Json -Depth 3 -Compress), $utf8)
    Move-Item -LiteralPath "$target.tmp" -Destination $target -Force
} catch {
    Add-Content -LiteralPath $log -Value ('{0} wifi: {1}' -f (Get-Date -Format s), $_.Exception.Message)
}
'@

# Kit self-update. Runs as SYSTEM from the task \StationKiosk\Updater (2 minutes after startup, then every hour).
$UpdaterSource = @'
# StationKiosk updater. Written by Install-StationKiosk.ps1; do not edit on the station (it is overwritten).
# Fetches <ApiBase>/api/kiosk/release, and when it names a newer kit whose installer matches its sha256 and
# signature, installs it while no manager is connected (or in the first 10 minutes after boot), with the
# settings saved in state.json. If the new watchdog does not send a heartbeat within 10 minutes, the
# previous installer is run again and that version is not tried for 24 hours.
Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
$statusDir = Join-Path $dir 'status'
$logPath = Join-Path $statusDir 'updater.log'
$controlPath = Join-Path $dir 'updater-state.json'   # SYSTEM and administrators only (the kiosk user can only read it)
$publicPath = Join-Path $statusDir 'updater.json'     # sent with the watchdog's heartbeat
$currentInstaller = Join-Path $dir 'Install-StationKiosk.ps1'
$previousInstaller = Join-Path $dir 'previous\Install-StationKiosk.ps1'
$stagedInstaller = Join-Path $dir 'staging\Install-StationKiosk.ps1'
$PublicKey = '<RSAKeyValue><Modulus>2Pz0ksMmp3aeVvsd7zsJqxLoJM1LAWC2Rj7gY+M9oDGrdeEe+KpBiGAKx82laBan1RS2YSXuu/9h7NcZrYUQM892YgZAZUQSA2lw9gvPtPVE7+0T69GI7aIC2N3aEl5WOu9/5iLP4HgcGpZbddbdAaZnuYmxZRHQ+Gs6X0IO3OtJhJ9pr7YqZJM9SQvyrGzbVhMePXT8/pcC4/WCk4gdWqoAgEDX26jhsaBs96p1Qz8MP1k8kMijrya98+iiAw+m9PUeGKzu3NCWe0e20uc3rBpq6kDf0WmLmUdQWpirYtZwv7rYT4sVY7BMM7pgqqLcNwpSgGDyTk9tQLUq2fXcrL1c2RU3ofoo1RG1qkqbf8nLyKZoZOH5MYEqjxemsis8a+zKTt0kFcJTS60CDsJmwHtDFzZoh8pH99fGW32OHCXnfAXooXzCVjdA/Z+DMWxzpAhfr2mNr35UcQn9mFy1ZS+KWEGpLO/2Vy6OHa12ZoLL6SwpI/wR8E7K2tQALBJd</Modulus><Exponent>AQAB</Exponent></RSAKeyValue>'
$inv = [System.Globalization.CultureInfo]::InvariantCulture
$utf8 = New-Object System.Text.UTF8Encoding($false)

function Write-UpdaterLog {
    param([string]$Message)
    try {
        if ((Test-Path -LiteralPath $logPath) -and ((Get-Item -LiteralPath $logPath).Length -gt 1MB)) {
            Move-Item -LiteralPath $logPath -Destination ($logPath + '.1') -Force
        }
        [System.IO.File]::AppendAllText($logPath, ('{0} {1}' -f (Get-Date -Format 's'), $Message) + [Environment]::NewLine)
    } catch { }
}

function Get-Prop {
    param($Object, [string]$Name, $Default = $null)
    if ($null -eq $Object) { return $Default }
    $p = $Object.PSObject.Properties[$Name]
    if ($p -and ($null -ne $p.Value)) { return $p.Value }
    return $Default
}

function Read-JsonFile {
    param([string]$Path)
    if (-not (Test-Path -LiteralPath $Path)) { return $null }
    try { return (Get-Content -LiteralPath $Path -Raw | ConvertFrom-Json) } catch { Write-UpdaterLog "unreadable: $Path ($($_.Exception.Message))"; return $null }
}

function Write-JsonFile {
    param([string]$Path, $Data)
    $tmp = $Path + '.tmp'
    [System.IO.File]::WriteAllText($tmp, (ConvertTo-Json -InputObject $Data -Depth 4 -Compress), $utf8)
    if (Test-Path -LiteralPath $Path) { [System.IO.File]::Replace($tmp, $Path, [NullString]::Value) } else { [System.IO.File]::Move($tmp, $Path) }
}

function Set-UpdaterStatus {
    param([ValidateSet('ok', 'applying', 'rolled_back', 'verify_failed', 'error')][string]$State, [string]$Note)
    try { Write-JsonFile $publicPath ([ordered]@{ state = $State; note = $Note; at = (Get-Date).ToUniversalTime().ToString('o', $inv) }) } catch { Write-UpdaterLog "status not written: $($_.Exception.Message)" }
}

function Save-Control { param($Control) Write-JsonFile $controlPath $Control }

function Get-UtcTime {
    param([string]$Text)
    $t = [datetime]::MinValue
    if ($Text -and [datetime]::TryParse($Text, $inv, [System.Globalization.DateTimeStyles]::AdjustToUniversal -bor [System.Globalization.DateTimeStyles]::AssumeUniversal, [ref]$t)) { return $t }
    return $null
}

# -1, 0 or 1: KIT_VERSION strings compared as dotted integers.
function Compare-KitVersion {
    param([string]$A, [string]$B)
    $pa = @(([string]$A).Split('.') | ForEach-Object { [long]$_ })
    $pb = @(([string]$B).Split('.') | ForEach-Object { [long]$_ })
    for ($i = 0; $i -lt [Math]::Max($pa.Count, $pb.Count); $i++) {
        $x = 0; $y = 0
        if ($i -lt $pa.Count) { $x = $pa[$i] }
        if ($i -lt $pb.Count) { $y = $pb[$i] }
        if ($x -lt $y) { return -1 }
        if ($x -gt $y) { return 1 }
    }
    return 0
}

function Get-UptimeMinutes {
    try { return ((Get-Date) - (Get-CimInstance -ClassName Win32_OperatingSystem -ErrorAction Stop).LastBootUpTime).TotalMinutes }
    catch { $tick = [long][Environment]::TickCount; if ($tick -lt 0) { $tick += 4294967296 }; return $tick / 60000 }
}

# Idle = the station page reported 0 managers in the last 30 s, or has not reported for 5 minutes (status\page.json,
# written by the watchdog from POST /page).
function Test-Idle {
    $page = Read-JsonFile (Join-Path $statusDir 'page.json')
    $at = Get-UtcTime ([string](Get-Prop $page 'receivedAt' ''))
    if ($null -eq $at) { return 'idle: the station page has never reported' }
    $age = ((Get-Date).ToUniversalTime() - $at).TotalSeconds
    if ($age -gt 300) { return ('idle: no report from the station page for {0} minutes' -f [int]($age / 60)) }
    $managers = [int](Get-Prop $page 'managers' 1)
    if (($managers -eq 0) -and ($age -le 30)) { return 'idle: no manager connected' }
    return ''
}

function Invoke-Installer {
    param([string]$Path, [string]$Why)
    $out = Join-Path $statusDir 'updater-install.out'
    $err = Join-Path $statusDir 'updater-install.err'
    $ps = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    Write-UpdaterLog "running $Path -FromSavedState ($Why)"
    $p = Start-Process -FilePath $ps -ArgumentList @('-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', ('"{0}"' -f $Path), '-FromSavedState') -WindowStyle Hidden -PassThru -RedirectStandardOutput $out -RedirectStandardError $err
    $null = $p.Handle   # keeps the process handle, without it ExitCode reads empty after the exit
    if (-not $p.WaitForExit(20 * 60 * 1000)) { try { $p.Kill() } catch { }; Write-UpdaterLog 'installer still running after 20 minutes: stopped'; return -1 }
    foreach ($f in $out, $err) {
        if (Test-Path -LiteralPath $f) {
            foreach ($line in @(Get-Content -LiteralPath $f -Tail 15 -ErrorAction SilentlyContinue)) { if ("$line".Trim()) { Write-UpdaterLog ("  | " + $line) } }
        }
    }
    Write-UpdaterLog "installer exit code $($p.ExitCode)"
    return $p.ExitCode
}

# The kiosk shell (StationKioskTick.exe) and the Volume task start the new watchdog within a minute. The browser keeps running.
function Restart-Watchdog {
    $n = 0
    foreach ($p in @(Get-CimInstance -ClassName Win32_Process -Filter "Name='powershell.exe'" -ErrorAction SilentlyContinue)) {
        if ($p.CommandLine -and ($p.CommandLine -match 'StationKiosk\\Watchdog\.ps1')) { try { Stop-Process -Id $p.ProcessId -Force -ErrorAction Stop; $n++ } catch { } }
    }
    Write-UpdaterLog "watchdog stopped ($n process(es)); the kiosk shell starts the new one within a minute"
}

# True when status\heartbeat.json shows a heartbeat sent by a watchdog of this kit version after $Since.
function Wait-Heartbeat {
    param([string]$Version, [datetime]$Since, [datetime]$Deadline)
    while ($true) {
        $hb = Read-JsonFile (Join-Path $statusDir 'heartbeat.json')
        $at = Get-UtcTime ([string](Get-Prop $hb 'at' ''))
        if (($null -ne $hb) -and ([string](Get-Prop $hb 'kit' '') -eq $Version) -and ($null -ne $at) -and ($at -gt $Since)) {
            Write-UpdaterLog ("heartbeat from kit {0} at {1:o} ({2})" -f $Version, $at, [string](Get-Prop $hb 'result' ''))
            return $true
        }
        if ((Get-Date).ToUniversalTime() -ge $Deadline) { return $false }
        Start-Sleep -Seconds 15
    }
}

function Complete-Pending {
    param($Control, $State)
    $pending = Get-Prop $Control 'pending'
    $version = [string](Get-Prop $pending 'version' '')
    $from = [string](Get-Prop $pending 'from' '')
    $since = Get-UtcTime ([string](Get-Prop $pending 'appliedAt' ''))
    if ($null -eq $since) { $since = (Get-Date).ToUniversalTime().AddMinutes(-10) }
    $deadline = $since.AddMinutes(10)
    $now = (Get-Date).ToUniversalTime()
    if (($now -ge $deadline) -and ((Get-UptimeMinutes) -lt 15)) { $deadline = $now.AddMinutes(10) }   # rebooted during the wait
    Write-UpdaterLog ("waiting for a heartbeat from kit {0} until {1:o}" -f $version, $deadline)
    if (Wait-Heartbeat $version $since $deadline) {
        $Control.pending = $null
        Save-Control $Control
        Write-UpdaterLog "kit $version confirmed"
        Set-UpdaterStatus 'ok' ("kit {0} running (updated from {1})" -f $version, $from)
        return
    }
    Write-UpdaterLog "no heartbeat from kit $version within 10 minutes: rolling back to the previous installer"
    $note = "kit $version gave no heartbeat within 10 minutes; rolled back"
    if (Test-Path -LiteralPath $previousInstaller) {
        $code = Invoke-Installer $previousInstaller 'rollback'
        Restart-Watchdog
        $note += " (previous installer exit code $code)"
    } else {
        Write-UpdaterLog 'no previous installer kept: nothing to roll back to'
        $note += ' (no previous installer kept)'
    }
    $Control.pending = $null
    $Control.skip = [ordered]@{ version = $version; until = (Get-Date).ToUniversalTime().AddHours(24).ToString('o', $inv) }
    Save-Control $Control
    Set-UpdaterStatus 'rolled_back' ($note + '; not retried for 24 hours')
}

# ---------------------------------------------------------------- main
$created = $false
$mutex = New-Object System.Threading.Mutex($true, 'Global\StationKioskUpdater', [ref]$created)
if (-not $created) { exit 0 }
try {
    $state = Read-JsonFile (Join-Path $dir 'state.json')
    $installed = [string](Get-Prop $state 'KitVersion' '0')
    $apiBase = ([string](Get-Prop $state 'ApiBase' '')).TrimEnd('/')
    $control = Read-JsonFile $controlPath
    if ($null -eq $control) { $control = [pscustomobject]@{ pending = $null; skip = $null } }
    foreach ($n in 'pending', 'skip') { if (-not $control.PSObject.Properties[$n]) { $control | Add-Member -NotePropertyName $n -NotePropertyValue $null } }

    if ($null -ne $control.pending) { Complete-Pending $control $state; exit 0 }
    if (-not $apiBase) { Write-UpdaterLog 'no ApiBase in state.json: nothing to do'; Set-UpdaterStatus 'error' 'no ApiBase saved; run the installer with -ApiBase'; exit 0 }

    [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
    $release = $null
    try { $release = Invoke-RestMethod -Uri "$apiBase/api/kiosk/release" -Method Get -TimeoutSec 30 -UseBasicParsing -Headers @{ Accept = 'application/json' } }
    catch {
        $code = 0
        try { $code = [int]$_.Exception.Response.StatusCode } catch { }
        if ($code -eq 404) { Write-UpdaterLog 'no kit release published (404)'; Set-UpdaterStatus 'ok' "kit $installed; no release published"; exit 0 }
        throw "release check failed: $($_.Exception.Message)"
    }
    $version = [string](Get-Prop $release 'version' '')
    $sha = ([string](Get-Prop $release 'sha256' '')).ToLowerInvariant()
    $signature = [string](Get-Prop $release 'signature' '')
    if (($version -notmatch '^\d+(\.\d+){0,5}$') -or ($sha -notmatch '^[0-9a-f]{64}$') -or -not $signature) {
        Write-UpdaterLog "release answer is malformed (version '$version')"; Set-UpdaterStatus 'verify_failed' 'release answer is malformed'; exit 0
    }
    if ((Compare-KitVersion $version $installed) -le 0) {
        Write-UpdaterLog "kit $installed is current (release $version)"; Set-UpdaterStatus 'ok' "kit $installed is current"; exit 0
    }
    $skip = $control.skip
    if (($null -ne $skip) -and ([string](Get-Prop $skip 'version' '') -eq $version)) {
        $until = Get-UtcTime ([string](Get-Prop $skip 'until' ''))
        if (($null -ne $until) -and ((Get-Date).ToUniversalTime() -lt $until)) {
            Write-UpdaterLog ("kit {0} was rolled back; not retried before {1:o}" -f $version, $until)
            Set-UpdaterStatus 'rolled_back' ("kit {0} was rolled back; kit {1} stays until {2:o}" -f $version, $installed, $until)
            exit 0
        }
    }

    # Download and verify: sha256 of the bytes, then the signature over "stationkiosk|<version>|<sha256>".
    $url = "$apiBase/api/kiosk/release/installer"
    $named = [string](Get-Prop $release 'url' '')
    if ($named -and $named.StartsWith($apiBase + '/', [StringComparison]::OrdinalIgnoreCase)) { $url = $named }
    Write-UpdaterLog "kit $version available (installed $installed): downloading $url"
    $wc = New-Object System.Net.WebClient
    $bytes = $wc.DownloadData($url)
    $sha256 = [System.Security.Cryptography.SHA256]::Create()
    $actual = -join ($sha256.ComputeHash($bytes) | ForEach-Object { $_.ToString('x2') })
    if ($actual -ne $sha) {
        Write-UpdaterLog "sha256 mismatch for kit ${version}: release says $sha, download is $actual. Nothing changed."
        Set-UpdaterStatus 'verify_failed' "kit $version download does not match its sha256"; exit 0
    }
    $rsa = New-Object System.Security.Cryptography.RSACryptoServiceProvider
    $rsa.FromXmlString($PublicKey)
    $signed = $false
    try { $signed = $rsa.VerifyData([System.Text.Encoding]::UTF8.GetBytes("stationkiosk|$version|$sha"), 'SHA256', [Convert]::FromBase64String($signature)) } catch { $signed = $false }
    if (-not $signed) {
        Write-UpdaterLog "signature check failed for kit $version. Nothing changed."
        Set-UpdaterStatus 'verify_failed' "kit $version signature is not valid"; exit 0
    }
    Write-UpdaterLog "kit $version verified (sha256 and signature)"

    # Apply only while idle, or in the first 10 minutes after boot. Wait up to 25 minutes in this run.
    $waitUntil = (Get-Date).AddMinutes(25)
    $why = ''
    $logged = $false
    while ($true) {
        if ((Get-UptimeMinutes) -lt 10) { $why = 'within 10 minutes after boot'; break }
        $why = Test-Idle
        if ($why) { break }
        if ((Get-Date) -ge $waitUntil) { break }
        if (-not $logged) { Write-UpdaterLog 'a manager is connected: waiting for the station to be idle'; $logged = $true }
        Start-Sleep -Seconds 30
    }
    if (-not $why) {
        Write-UpdaterLog "station not idle for 25 minutes: kit $version left for the next run"
        Set-UpdaterStatus 'ok' "kit $installed; kit $version waits for no manager connected"
        exit 0
    }
    Write-UpdaterLog "applying kit $version ($why)"

    foreach ($d in (Split-Path -Parent $previousInstaller), (Split-Path -Parent $stagedInstaller)) {
        if (-not (Test-Path -LiteralPath $d)) { [void](New-Item -ItemType Directory -Path $d -Force) }
    }
    [System.IO.File]::WriteAllBytes($stagedInstaller, $bytes)
    if (Test-Path -LiteralPath $currentInstaller) { Copy-Item -LiteralPath $currentInstaller -Destination $previousInstaller -Force; Write-UpdaterLog "kept kit $installed as previous\Install-StationKiosk.ps1" }
    else { Write-UpdaterLog 'no current installer copy found: a rollback will not be possible' }
    $appliedAt = (Get-Date).ToUniversalTime()
    $control.pending = [ordered]@{ version = $version; from = $installed; appliedAt = $appliedAt.ToString('o', $inv) }
    Save-Control $control
    Set-UpdaterStatus 'applying' "installing kit $version (from $installed)"
    [void](Invoke-Installer $stagedInstaller "update to $version")
    Restart-Watchdog
    $control = Read-JsonFile $controlPath
    Complete-Pending $control $state
} catch {
    Write-UpdaterLog ("error: " + $_.Exception.Message)
    Set-UpdaterStatus 'error' $_.Exception.Message
} finally {
    try { $mutex.ReleaseMutex() } catch { }
}
'@

# ------------------------------------------------------------------ building blocks

function Get-MeshService {
    $svc = Get-CimInstance -ClassName Win32_Service -Filter ("Name='{0}'" -f $MeshServiceName.Replace("'", "''")) -ErrorAction SilentlyContinue
    if (-not $svc) {
        $svc = Get-CimInstance -ClassName Win32_Service -ErrorAction SilentlyContinue |
            Where-Object { $_.PathName -match 'MeshAgent' -or $_.Name -like 'Mesh Agent*' } | Select-Object -First 1
    }
    return $svc
}

function Find-BrowserPath {
    param([string]$Which)
    if ($Which -eq 'Edge') {
        $exe = 'msedge.exe'
        $candidates = @("${env:ProgramFiles(x86)}\Microsoft\Edge\Application\msedge.exe", "$env:ProgramFiles\Microsoft\Edge\Application\msedge.exe")
    } else {
        $exe = 'chrome.exe'
        $candidates = @("$env:ProgramFiles\Google\Chrome\Application\chrome.exe", "${env:ProgramFiles(x86)}\Google\Chrome\Application\chrome.exe")
    }
    $k = $script:HKLM.OpenSubKey("SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\$exe")
    if ($k) { $p = [string]$k.GetValue(''); $k.Close(); if ($p) { $candidates = @($p.Trim('"')) + $candidates } }
    foreach ($c in $candidates) { if ($c -and (Test-Path -LiteralPath $c)) { return $c } }
    return $null
}

function New-RandomPassword {
    param([int]$Length = 32)
    $sets = @('ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!#%+-=?@_')
    $all = ($sets -join '').ToCharArray()
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $buf = New-Object byte[] 4
    $chars = New-Object System.Collections.ArrayList
    foreach ($s in $sets) { $rng.GetBytes($buf); [void]$chars.Add($s[[int]([BitConverter]::ToUInt32($buf, 0) % $s.Length)]) }
    while ($chars.Count -lt $Length) { $rng.GetBytes($buf); [void]$chars.Add($all[[int]([BitConverter]::ToUInt32($buf, 0) % $all.Length)]) }
    for ($i = $chars.Count - 1; $i -gt 0; $i--) {
        $rng.GetBytes($buf); $j = [int]([BitConverter]::ToUInt32($buf, 0) % ($i + 1))
        $t = $chars[$i]; $chars[$i] = $chars[$j]; $chars[$j] = $t
    }
    return (-join $chars)
}

function Get-ProfilePath {
    param([string]$Sid)
    $k = $script:HKLM.OpenSubKey("SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList\$Sid")
    if (-not $k) { return $null }
    $p = [string]$k.GetValue('ProfileImagePath'); $k.Close()
    return $p
}

function Mount-KioskHive {
    if ($script:DryRun) { return }
    $sid = $script:State.KioskSid
    $k = $script:HKU.OpenSubKey($sid)
    if ($k) { $k.Close(); $script:KioskMount = $sid; $script:KioskMountLoaded = $false; return }   # user is logged on
    $profilePath = Get-ProfilePath $sid
    if (-not $profilePath -or -not (Test-Path -LiteralPath (Join-Path $profilePath 'NTUSER.DAT'))) {
        try {
            $created = [StationKioskNative.Profile]::Create($sid, $script:State.KioskUser)
            Write-Log "Created user profile: $created"
        } catch {
            # CreateProfile is refused on some builds. Sign the user in once instead: Windows
            # then creates the profile itself, as at a first logon.
            Write-Log "CreateProfile failed ($($_.Exception.InnerException.Message)); creating the profile by signing the user in once." 'WARN'
            if (-not $script:Password) { throw 'No kiosk password in this run to sign the user in with; run the installer again from the start.' }
            [StationKioskNative.Profile]::CreateByLogon($script:State.KioskUser, $script:Password)
            Write-Log 'Created user profile by a first sign-in.'
        }
        $profilePath = Get-ProfilePath $sid
        # The registry hive is released a moment after the profile is unloaded.
        for ($i = 0; $i -lt 10 -and $profilePath -and -not (Test-Path -LiteralPath (Join-Path $profilePath 'NTUSER.DAT')); $i++) { Start-Sleep -Milliseconds 500 }
    }
    if (-not $profilePath) { throw "No profile path for $sid." }
    $r = Invoke-Native 'reg.exe' ('load "HKU\StationKioskHive" "{0}"' -f (Join-Path $profilePath 'NTUSER.DAT'))
    if ($r.ExitCode -ne 0) { throw "reg load failed: $($r.Output)" }
    $script:KioskMount = 'StationKioskHive'; $script:KioskMountLoaded = $true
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

function Set-DirectoryAcl {
    param([string]$Path, [string]$KioskSid, [string]$KioskRights)
    $acl = New-Object System.Security.AccessControl.DirectorySecurity
    $acl.SetAccessRuleProtection($true, $false)
    $inherit = [System.Security.AccessControl.InheritanceFlags]'ContainerInherit, ObjectInherit'
    $none = [System.Security.AccessControl.PropagationFlags]::None
    foreach ($sid in 'S-1-5-18', 'S-1-5-32-544') {
        $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule((New-Object System.Security.Principal.SecurityIdentifier($sid)), 'FullControl', $inherit, $none, 'Allow')))
    }
    if ($KioskSid) {
        $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule((New-Object System.Security.Principal.SecurityIdentifier($KioskSid)), $KioskRights, $inherit, $none, 'Allow')))
    }
    [System.IO.Directory]::SetAccessControl($Path, $acl)
}

function Get-InputDevices {
    # Present keyboards, mice and HID devices on real buses. Software devices (ROOT, RDP's TERMINPUT_BUS) are left alone.
    $classes = @('Keyboard', 'Mouse', 'HIDClass')
    if (-not $KeepBluetooth) { $classes += 'Bluetooth' }
    $order = @{ Keyboard = 0; Mouse = 1; HIDClass = 2; Bluetooth = 3 }
    return @(Get-PnpDevice -PresentOnly -ErrorAction SilentlyContinue |
        Where-Object { ($classes -contains $_.Class) -and ($_.InstanceId -notmatch '^(ROOT|TERMINPUT_BUS|SWD)\\') } |
        Sort-Object @{ Expression = { $order[[string]$_.Class] } }, InstanceId)
}

function Test-DeviceDisabled {
    param($Device)
    foreach ($name in 'Problem', 'ConfigManagerErrorCode') {
        $p = $Device.PSObject.Properties[$name]
        if ($p -and ("$($p.Value)" -match '^(22|CM_PROB_DISABLED)$')) { return $true }
    }
    return $false
}

# ================================================================== main

if (-not $script:DryRun) {
    if (-not (Test-Path -LiteralPath $script:Dir)) { [void](New-Item -ItemType Directory -Path $script:Dir -Force) }
    if (-not (Test-Path -LiteralPath $script:StatusDir)) { [void](New-Item -ItemType Directory -Path $script:StatusDir -Force) }
}
Write-Log ("=== Install-StationKiosk start (user={0}, browser={1}, volume={2}, mic={3}, whatif={4})" -f $KioskUser, $Browser, $Volume, $MicVolume, $script:DryRun)

# ---- preconditions (nothing is changed before these pass)
$identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
$principal = New-Object System.Security.Principal.WindowsPrincipal($identity)
if (-not $principal.IsInRole([System.Security.Principal.WindowsBuiltInRole]::Administrator)) { Write-Log 'Must run as SYSTEM or an elevated administrator.' 'ERROR'; exit 2 }
if ([Environment]::Is64BitOperatingSystem -and -not [Environment]::Is64BitProcess) { Write-Log 'Run this in 64-bit PowerShell (not the x86 one).' 'ERROR'; exit 2 }
if ($KioskUser -ieq $env:USERNAME) { Write-Log 'The kiosk user must not be the account running this script.' 'ERROR'; exit 2 }

$savedState = $null
if (Test-Path -LiteralPath $script:StateFile) { try { $savedState = Get-Content -LiteralPath $script:StateFile -Raw | ConvertFrom-Json } catch { } }
if (-not $StationUrl -and $savedState -and $savedState.PSObject.Properties['StationUrl'] -and $savedState.StationUrl) {
    $StationUrl = [string]$savedState.StationUrl
    Write-Log 'No -StationUrl given: using the station URL saved by the previous install.'
}
if (-not $PSBoundParameters.ContainsKey('KioskUser') -and $savedState -and $savedState.PSObject.Properties['KioskUser'] -and $savedState.KioskUser) {
    $KioskUser = [string]$savedState.KioskUser
}
if (-not $ApiBase -and $savedState -and $savedState.PSObject.Properties['ApiBase'] -and $savedState.ApiBase) {
    $ApiBase = [string]$savedState.ApiBase
    Write-Log 'No -ApiBase given: using the API base saved by the previous install.'
}
if ($FromSavedState) {
    if (-not $savedState) { Write-Log '-FromSavedState: no previous install on this PC (state.json missing or unreadable). Nothing changed.' 'ERROR'; exit 2 }
    # parameter -> state.json property. Only parameters not given on the command line are taken.
    $fromState = [ordered]@{
        Browser = 'Browser'; Volume = 'Volume'; MicVolume = 'MicVolume'; MeshServiceName = 'MeshServiceName'
        ActiveHoursStart = 'ActiveHoursStart'; ActiveHoursEnd = 'ActiveHoursEnd'; ShutdownAt = 'ShutdownAt'
        LockInput = 'InputLocked'; KeepBluetooth = 'KeepBluetooth'; AllowRemovableStorage = 'AllowRemovableStorage'
    }
    $taken = New-Object System.Collections.ArrayList
    foreach ($param in $fromState.Keys) {
        if ($PSBoundParameters.ContainsKey($param)) { continue }
        $p = $savedState.PSObject.Properties[$fromState[$param]]
        if (-not $p -or $null -eq $p.Value) { continue }
        try {
            if (@('LockInput', 'KeepBluetooth', 'AllowRemovableStorage') -contains $param) { Set-Variable -Name $param -Value ([switch][bool]$p.Value) }
            else { Set-Variable -Name $param -Value $p.Value }
            [void]$taken.Add(('{0}={1}' -f $param, $p.Value))
        } catch { Write-Log "Saved $param value '$($p.Value)' not usable, default kept: $($_.Exception.Message)" 'WARN' }
    }
    if ($LockInput -and -not $PSBoundParameters.ContainsKey('SkipInputLock')) { $SkipInputLock = $false }
    Write-Log ('Settings from the previous install: {0}' -f ($taken -join ', '))
}
if ($KioskUser -ieq $env:USERNAME) { Write-Log 'The kiosk user must not be the account running this script.' 'ERROR'; exit 2 }
if (-not $StationUrl) { Write-Log '-StationUrl is required on the first install of this PC (no previous install found).' 'ERROR'; exit 2 }
$uri = $null
if (-not [Uri]::TryCreate($StationUrl, [UriKind]::Absolute, [ref]$uri) -or $uri.Scheme -ne 'https' -or $StationUrl -match '[\s"''`]') {
    Write-Log 'StationUrl must be an absolute https:// URL without spaces or quotes (camera and microphone need a secure origin).' 'ERROR'; exit 2
}
$origin = $uri.GetLeftPart([UriPartial]::Authority)
$maskedUrl = Get-MaskedUrl $uri
Write-Log "Station origin: $origin   URL: $maskedUrl"
if (-not $ApiBase) { Write-Log '-ApiBase (the ScreensPizza address, https://...) is required the first time this kit version is installed on a PC. Nothing changed.' 'ERROR'; exit 2 }
$apiUri = $null
if (-not [Uri]::TryCreate($ApiBase, [UriKind]::Absolute, [ref]$apiUri) -or $apiUri.Scheme -ne 'https' -or $apiUri.Query -or $ApiBase -match '[\s"''`]') {
    Write-Log 'ApiBase must be an absolute https:// URL without query, spaces or quotes. Nothing changed.' 'ERROR'; exit 2
}
$ApiBase = $apiUri.GetLeftPart([UriPartial]::Path).TrimEnd('/')
Write-Log "Kit version: $KIT_VERSION   API base: $ApiBase"

$os = Get-CimInstance -ClassName Win32_OperatingSystem
Write-Log "OS: $($os.Caption) build $($os.BuildNumber)"
if ($os.Caption -match 'Home') { Write-Log 'Windows Home detected. This kit was designed for Pro. Policy behaviour on Home is not verified.' 'WARN' }

$browserPath = Find-BrowserPath $Browser
if (-not $browserPath) { Write-Log "$Browser is not installed machine-wide on this PC." 'ERROR'; exit 2 }
Write-Log "Browser: $browserPath"

$mesh = Get-MeshService
$meshOk = ($mesh -and $mesh.State -eq 'Running')
if ($mesh) {
    Write-Log "MeshAgent service: '$($mesh.Name)' state=$($mesh.State) startmode=$($mesh.StartMode)"
    if ($mesh.StartMode -ne 'Auto') { Write-Log "MeshAgent start mode is $($mesh.StartMode), not Auto. Fix that before locking input." 'WARN' }
} else { Write-Log "MeshAgent service not found (looked for '$MeshServiceName' and for a service running MeshAgent.exe)." 'WARN' }
if (-not $meshOk -and -not $SkipInputLock) {
    Write-Log 'MeshAgent is missing or not running. Refusing to continue: locking input would make this PC unreachable. Fix the agent, or run without -LockInput to apply everything except the input lock.' 'ERROR'
    exit 3
}
$meshName = $MeshServiceName
if ($mesh) { $meshName = $mesh.Name }

$script:State = Import-State
$script:State.KioskUser = $KioskUser
$script:State.Browser = $Browser
$script:State.Origin = $origin
$script:State.StationUrl = $StationUrl
$script:State.Volume = $Volume
$script:State.MicVolume = $MicVolume
$script:State.MeshServiceName = $meshName
$script:State.KitVersion = $KIT_VERSION
$script:State.ApiBase = $ApiBase
# Kept so -FromSavedState (updater, one-time MeshCentral command) can repeat this install exactly.
$script:State.ActiveHoursStart = $ActiveHoursStart
$script:State.ActiveHoursEnd = $ActiveHoursEnd
$script:State.KeepBluetooth = [bool]$KeepBluetooth
$script:State.AllowRemovableStorage = [bool]$AllowRemovableStorage

if ($Browser -eq 'Edge') {
    # NOT Edge's own kiosk mode (--kiosk --edge-kiosk-type=...): that runs InPrivate, and the
    # station page must keep its device secret (localStorage) across restarts, or the link,
    # bound to that secret, refuses this very PC ("registered to another device"). A full-screen
    # app window on the kiosk user's normal, persistent profile instead. Nothing can exit it:
    # there is no local input. Chromium switches (--app, --start-fullscreen); test on the pilot.
    # --start-maximized: the window under full screen is maximized too, so leaving full screen
    # never uncovers a small window from an old saved size.
    $browserArgs = @("--app=$StationUrl", '--start-maximized', '--start-fullscreen', '--no-first-run', '--no-default-browser-check', '--hide-crash-restore-bubble')
} else {
    # Switch names taken from chrome/common/chrome_switches.h in the Chromium source.
    $browserArgs = @('--kiosk', '--no-first-run', '--no-default-browser-check', '--hide-crash-restore-bubble', $StationUrl)
}

# ---- 1. files
Invoke-Step "Kit files (kit ${KIT_VERSION}: watchdog, updater, volume helper, config)" {
    if ($script:DryRun) {
        Write-Log "write $script:WatchdogFile, $script:GuardFile, $script:UpdaterFile, $script:ConfigFile (kit $KIT_VERSION), copy this installer to $script:InstallerCopy, compile $script:TickExe" 'WHATIF'
        return
    }
    $utf8 = New-Object System.Text.UTF8Encoding($true)
    $oldWatchdog = ''
    if (Test-Path -LiteralPath $script:WatchdogFile) { try { $oldWatchdog = [System.IO.File]::ReadAllText($script:WatchdogFile) } catch { } }
    $script:WatchdogChanged = ($oldWatchdog -cne $WatchdogSource)
    [System.IO.File]::WriteAllText($script:WatchdogFile, $WatchdogSource, $utf8)
    [System.IO.File]::WriteAllText($script:GuardFile, $GuardSource, $utf8)
    [System.IO.File]::WriteAllText($script:UpdaterFile, $UpdaterSource, $utf8)
    $cfg = [ordered]@{ StationUrl = $StationUrl; BrowserPath = $browserPath; BrowserArgs = $browserArgs; Volume = $Volume; MicVolume = $MicVolume; KitVersion = $KIT_VERSION; ApiBase = $ApiBase }
    [System.IO.File]::WriteAllText($script:ConfigFile, ($cfg | ConvertTo-Json), (New-Object System.Text.UTF8Encoding($false)))
    # A copy of this installer: the updater keeps it as previous\Install-StationKiosk.ps1 to roll back to.
    if ($PSCommandPath -and (Test-Path -LiteralPath $PSCommandPath)) {
        $self = [System.IO.Path]::GetFullPath($PSCommandPath)
        if ($self -ne [System.IO.Path]::GetFullPath($script:InstallerCopy)) { Copy-Item -LiteralPath $self -Destination $script:InstallerCopy -Force }
    } else { Write-Log 'This installer was not started from a file: no copy kept for a later rollback.' 'WARN' }

    $tmp = Join-Path $script:Dir ('tick-{0}.exe' -f ([Guid]::NewGuid().ToString('N')))
    Add-Type -TypeDefinition $TickSource -OutputAssembly $tmp -OutputType WindowsApplication -ErrorAction Stop
    # The old helper may be running (it is the kiosk user's shell). A running exe cannot be overwritten but can be renamed.
    Get-ChildItem -LiteralPath $script:Dir -Filter 'StationKioskTick.old-*.exe' -ErrorAction SilentlyContinue | Remove-Item -Force -ErrorAction SilentlyContinue
    $moved = $false
    for ($i = 0; $i -lt 4 -and -not $moved; $i++) {
        try { Move-Item -LiteralPath $tmp -Destination $script:TickExe -Force -ErrorAction Stop; $moved = $true }
        catch {
            try { Rename-Item -LiteralPath $script:TickExe -NewName ('StationKioskTick.old-{0}.exe' -f ([Guid]::NewGuid().ToString('N'))) -ErrorAction Stop } catch { Start-Sleep -Milliseconds 700 }
        }
    }
    if (-not $moved) { throw "Could not replace $script:TickExe (in use)." }
    Write-Log "Compiled $script:TickExe"
}

# ---- 2. kiosk user
$script:Password = $null
Invoke-Step "Local standard user '$KioskUser' with a random password" {
    if ($script:DryRun) { Write-Log "create or reset local user $KioskUser (random 32 character password, never expires), member of Users only" 'WHATIF'; return }
    $script:Password = New-RandomPassword 32
    $secure = ConvertTo-SecureString -String $script:Password -AsPlainText -Force
    $user = Get-LocalUser -Name $KioskUser -ErrorAction SilentlyContinue
    if (-not $user) {
        $user = New-LocalUser -Name $KioskUser -Password $secure -FullName 'Station kiosk' -Description 'StationKiosk auto-logon account' -PasswordNeverExpires -UserMayNotChangePassword -AccountNeverExpires
        if (-not $script:State.KioskSid) { $script:State.UserCreated = $true }
        Write-Log "Created user $KioskUser"
    } else {
        Set-LocalUser -Name $KioskUser -Password $secure -PasswordNeverExpires $true -UserMayChangePassword $false
        Enable-LocalUser -Name $KioskUser
        Write-Log "User $KioskUser already exists: password reset"
    }
    $sid = $user.SID.Value
    $script:State.KioskSid = $sid
    $users = @(Get-LocalGroupMember -SID 'S-1-5-32-545' -ErrorAction SilentlyContinue | Where-Object { $_.SID.Value -eq $sid })
    if ($users.Count -eq 0) {
        try { Add-LocalGroupMember -SID 'S-1-5-32-545' -Member $sid -ErrorAction Stop }
        catch { if ("$($_.FullyQualifiedErrorId)" -notmatch 'MemberExists') { throw } }
    }
    $admins = @(Get-LocalGroupMember -SID 'S-1-5-32-544' -ErrorAction SilentlyContinue | Where-Object { $_.SID.Value -eq $sid })
    if ($admins.Count -gt 0) { Remove-LocalGroupMember -SID 'S-1-5-32-544' -Member $sid; Write-Log "Removed $KioskUser from Administrators" 'WARN' }
    Set-DirectoryAcl -Path $script:Dir -KioskSid $sid -KioskRights 'ReadAndExecute'
    Set-DirectoryAcl -Path $script:StatusDir -KioskSid $sid -KioskRights 'Modify'
    Save-State
}

# ---- 3. automatic logon (password in an LSA secret, not in the registry)
Invoke-Step 'Automatic logon (LSA secret, no plaintext DefaultPassword)' {
    $wl = 'SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon'
    if ($script:DryRun) { Write-Log 'store LSA secret DefaultPassword' 'WHATIF' }
    else {
        if (-not $script:Password) { throw 'No password available (user step failed).' }
        Add-Type -TypeDefinition $NativeSource -ErrorAction Stop
        [StationKioskNative.Lsa]::Store('DefaultPassword', $script:Password)
    }
    Set-Reg HKLM $wl 'AutoAdminLogon' '1' 'String' 'Autologon'
    Set-Reg HKLM $wl 'DefaultUserName' $KioskUser 'String' 'Autologon'
    Set-Reg HKLM $wl 'DefaultDomainName' $env:COMPUTERNAME 'String' 'Autologon'
    Remove-Reg HKLM $wl 'DefaultPassword' 'Autologon' -NoRecordOldValue
    Remove-Reg HKLM $wl 'AutoLogonCount' 'Autologon'
    # The password is kept in memory for the next step (it may have to sign the user in once
    # to create the profile) and dropped right after it.
}

# ---- 4. kiosk user's own settings (custom shell, Ctrl+Alt+Del options, notifications)
$levels = '{0}:{1}' -f $Volume, $MicVolume
$shellCommand = '{0} {1} {2} {3} stay' -f $script:TickExe, $levels, $script:VolumeStatus, $script:WatchdogFile
if ($script:TickExe -match '\s') { $shellCommand = '"{0}" {1} "{2}" "{3}" stay' -f $script:TickExe, $levels, $script:VolumeStatus, $script:WatchdogFile }
if (-not $script:DryRun -and -not (Test-Path -LiteralPath $script:TickExe)) {
    # Helper did not compile (already logged as an error): start the watchdog directly so the page still comes up.
    $shellCommand = 'powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File "{0}"' -f $script:WatchdogFile
}
Invoke-Step 'Kiosk user settings (custom shell instead of Explorer, no Task Manager, no lock, no toasts)' {
    if (-not $script:DryRun) { Add-Type -TypeDefinition $NativeSource -ErrorAction SilentlyContinue }
    Mount-KioskHive
    try {
        $sys = 'Software\Microsoft\Windows\CurrentVersion\Policies\System'
        $exp = 'Software\Microsoft\Windows\CurrentVersion\Policies\Explorer'
        Set-Reg KIOSK $sys 'Shell' $shellCommand 'String' 'Kiosk'                 # policy "Custom User Interface" (WinLogon.admx)
        Set-Reg KIOSK $sys 'DisableTaskMgr' 1 'DWord' 'Kiosk'                     # CtrlAltDel.admx
        Set-Reg KIOSK $sys 'DisableLockWorkstation' 1 'DWord' 'Kiosk'
        Set-Reg KIOSK $sys 'DisableChangePassword' 1 'DWord' 'Kiosk'
        Set-Reg KIOSK $exp 'NoLogoff' 1 'DWord' 'Kiosk'
        Set-Reg KIOSK $exp 'NoClose' 1 'DWord' 'Kiosk'                            # StartMenu.admx
        Set-Reg KIOSK $exp 'NoWinKeys' 1 'DWord' 'Kiosk'                          # WindowsExplorer.admx
        Set-Reg KIOSK 'Software\Policies\Microsoft\Windows\Control Panel\Desktop' 'ScreenSaveActive' '0' 'String' 'Kiosk'
        Set-Reg KIOSK 'Control Panel\Desktop' 'ScreenSaveActive' '0' 'String' 'Kiosk'
        Set-Reg KIOSK 'Software\Policies\Microsoft\Windows\Explorer' 'DisableNotificationCenter' 1 'DWord' 'Kiosk'
        # Sound control panel, Communications tab: "Do nothing". The Windows default turns every other sound
        # down by 80 % while a call has the microphone open, and the browser's call audio is one of them.
        Set-Reg KIOSK 'Software\Microsoft\Multimedia\Audio' 'UserDuckingPreference' 3 'DWord' 'Kiosk'
        Set-Reg KIOSK 'Software\Policies\Microsoft\Windows\CurrentVersion\PushNotifications' 'NoToastApplicationNotification' 1 'DWord' 'Kiosk'
        $cc = 'Software\Policies\Microsoft\Windows\CloudContent'
        Set-Reg KIOSK $cc 'DisableWindowsSpotlightFeatures' 1 'DWord' 'Kiosk'
        Set-Reg KIOSK $cc 'DisableWindowsSpotlightWindowsWelcomeExperience' 1 'DWord' 'Kiosk'
        Set-Reg KIOSK $cc 'DisableTailoredExperiencesWithDiagnosticData' 1 'DWord' 'Kiosk'
        # Not an official policy (see README "Not verified"): the "finish setting up your device" switch in Settings.
        Set-Reg KIOSK 'Software\Microsoft\Windows\CurrentVersion\UserProfileEngagement' 'ScoobeSystemSettingEnabled' 0 'DWord' 'Kiosk'
        # Accessibility keyboard shortcuts off (values not documented by Microsoft, see README "Not verified").
        Set-Reg KIOSK 'Control Panel\Accessibility\StickyKeys' 'Flags' '506' 'String' 'Kiosk'
        Set-Reg KIOSK 'Control Panel\Accessibility\Keyboard Response' 'Flags' '122' 'String' 'Kiosk'
        Set-Reg KIOSK 'Control Panel\Accessibility\ToggleKeys' 'Flags' '58' 'String' 'Kiosk'
    } finally { Dismount-KioskHive }
    # Same accessibility shortcuts for the logon screen (HKEY_USERS\.DEFAULT).
    Set-Reg DEFAULT 'Control Panel\Accessibility\StickyKeys' 'Flags' '506' 'String' 'Machine'
    Set-Reg DEFAULT 'Control Panel\Accessibility\Keyboard Response' 'Flags' '122' 'String' 'Machine'
    Set-Reg DEFAULT 'Control Panel\Accessibility\ToggleKeys' 'Flags' '58' 'String' 'Machine'
}
$script:Password = $null

# ---- 5. browser policies (both browsers; names verified against Microsoft Learn and the Chromium policy definitions)
Invoke-Step 'Browser policies (Edge and Chrome, machine level)' {
    $common = [ordered]@{
        AutoplayAllowed = 1; TranslateEnabled = 0; PasswordManagerEnabled = 0; DefaultNotificationsSetting = 2
        DeveloperToolsAvailability = 2; PrintingEnabled = 0; DownloadRestrictions = 3; BrowserSignin = 0
        SyncDisabled = 1; DefaultBrowserSettingEnabled = 0; BackgroundModeEnabled = 0; BrowserGuestModeEnabled = 0
        DefaultGeolocationSetting = 2
    }
    $edgeOnly = [ordered]@{
        HideFirstRunExperience = 1; HideRestoreDialogEnabled = 1; StartupBoostEnabled = 0; BrowserAddProfileEnabled = 0
        ShowRecommendationsEnabled = 0; UserFeedbackAllowed = 0; EdgeShoppingAssistantEnabled = 0; HubsSidebarEnabled = 0
        PersonalizationReportingEnabled = 0
    }
    $chromeOnly = [ordered]@{ BrowserAddPersonEnabled = 0; PromotionsEnabled = 0; MetricsReportingEnabled = 0 }
    $targets = @(
        @{ Root = 'SOFTWARE\Policies\Microsoft\Edge'; Extra = $edgeOnly },
        @{ Root = 'SOFTWARE\Policies\Google\Chrome'; Extra = $chromeOnly }
    )
    foreach ($t in $targets) {
        foreach ($name in $common.Keys) { Set-Reg HKLM $t.Root $name $common[$name] 'DWord' 'Browser' }
        foreach ($name in $t.Extra.Keys) { Set-Reg HKLM $t.Root $name $t.Extra[$name] 'DWord' 'Browser' }
        # WindowManagementAllowedForUrls: lets the station page read the attached monitors
        # (getScreenDetails) without a prompt, so it can report an unplugged or swapped monitor.
        # LocalNetworkAccessAllowedForUrls: the station page reads the watchdog's facts on http://127.0.0.1:47613/
        # without a local network access prompt.
        foreach ($list in 'VideoCaptureAllowedUrls', 'AudioCaptureAllowedUrls', 'AutoplayAllowlist', 'WindowManagementAllowedForUrls', 'LocalNetworkAccessAllowedForUrls') {
            Add-RegListValue HKLM ("{0}\{1}" -f $t.Root, $list) $origin 'Browser'
        }
    }
}

# ---- 5b. URL reservation so the watchdog (kiosk user, not an administrator) may serve http://127.0.0.1:47613/
Invoke-Step "Local facts endpoint: URL reservation $($script:FactsUrl) for the kiosk user" {
    $account = "$env:COMPUTERNAME\$KioskUser"
    if ($script:DryRun) { Write-Log "netsh http add urlacl url=$($script:FactsUrl) user=$account" 'WHATIF'; return }
    $show = Invoke-Native 'netsh.exe' ('http show urlacl url={0}' -f $script:FactsUrl)
    $exists = $show.Output -match [regex]::Escape($script:FactsUrl)
    if ($exists -and ($show.Output -match ('\\' + [regex]::Escape($KioskUser) + '(\s|$)'))) {
        Write-Log "URL reservation already there for $account"
    } else {
        if ($exists) {
            Write-Log "URL reservation $($script:FactsUrl) exists for another account: replaced" 'WARN'
            [void](Invoke-Native 'netsh.exe' ('http delete urlacl url={0}' -f $script:FactsUrl))
        }
        $r = Invoke-Native 'netsh.exe' ('http add urlacl url={0} user="{1}"' -f $script:FactsUrl, $account)
        if ($r.ExitCode -ne 0) { throw "netsh http add urlacl failed ($($r.ExitCode)): $($r.Output)" }
        Write-Log "URL reservation added for $account"
    }
    # Restore record: the uninstaller deletes the reservation.
    $script:State.UrlAcl = $script:FactsUrl
    Save-State
}

# ---- 6. machine policies: power, lock screen, first-logon prompts, Windows Update
Invoke-Step 'Machine policies (power buttons, never sleep, no lock screen, update active hours)' {
    $ps = 'SOFTWARE\Policies\Microsoft\Power\PowerSettings'
    $powerSettings = @(
        '7648EFA3-DD9C-4E3E-B566-50F929386280',   # power button action: 0 = take no action
        '96996BC0-AD50-47EC-923B-6F41874DD9EB',   # sleep button action
        '5CA83367-6E45-459F-A27B-476B1D01C936',   # lid close action
        '29F6C1DB-86DA-48C5-9FDB-F2B67B1F44DA',   # sleep timeout: 0 = never
        '9D7815A6-7EE4-497E-8888-515A05F02364',   # hibernate timeout
        '3C0BC021-C8A8-4E07-A973-6B14CBCB2B7E',   # display off timeout
        '0e796bdb-100d-47d6-a2d5-f7d2daa51f51'    # require a password on wake: 0 = no
    )
    foreach ($g in $powerSettings) {
        Set-Reg HKLM "$ps\$g" 'ACSettingIndex' 0
        Set-Reg HKLM "$ps\$g" 'DCSettingIndex' 0
    }
    $pol = 'SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System'
    Set-Reg HKLM $pol 'HideFastUserSwitching' 1
    Set-Reg HKLM $pol 'EnableFirstLogonAnimation' 0
    Set-Reg HKLM 'SOFTWARE\Policies\Microsoft\Windows\Personalization' 'NoLockScreen' 1
    Set-Reg HKLM 'SOFTWARE\Policies\Microsoft\Windows\System' 'DisableLockScreenAppNotifications' 1
    Set-Reg HKLM 'SOFTWARE\Policies\Microsoft\Windows\OOBE' 'DisablePrivacyExperience' 1
    Set-Reg HKLM 'SOFTWARE\Policies\Microsoft\Windows\CloudContent' 'DisableWindowsConsumerFeatures' 1
    Set-Reg HKLM 'SOFTWARE\Policies\Microsoft\Windows\CloudContent' 'DisableSoftLanding' 1
    $wu = 'SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate'
    Set-Reg HKLM $wu 'SetActiveHours' 1
    Set-Reg HKLM $wu 'ActiveHoursStart' $ActiveHoursStart
    Set-Reg HKLM $wu 'ActiveHoursEnd' $ActiveHoursEnd

    if ($script:DryRun) { Write-Log 'powercfg /change (monitor, standby, hibernate timeouts = 0) and powercfg /hibernate off' 'WHATIF' }
    else {
        if ($null -eq $script:State.HibernateWasEnabled) {
            $k = $script:HKLM.OpenSubKey('SYSTEM\CurrentControlSet\Control\Power')
            if ($k) { $script:State.HibernateWasEnabled = ([int]$k.GetValue('HibernateEnabled', 0) -eq 1); $k.Close() }
        }
        foreach ($a in 'monitor-timeout-ac', 'monitor-timeout-dc', 'standby-timeout-ac', 'standby-timeout-dc', 'hibernate-timeout-ac', 'hibernate-timeout-dc') {
            $r = Invoke-Native 'powercfg.exe' "/change $a 0"
            if ($r.ExitCode -ne 0) { Write-Log "powercfg /change $a 0 -> $($r.Output)" 'WARN' }
        }
        $r = Invoke-Native 'powercfg.exe' '/hibernate off'
        if ($r.ExitCode -ne 0) { Write-Log "powercfg /hibernate off -> $($r.Output)" 'WARN' }
    }
}

# ---- 7. scheduled tasks
Invoke-Step 'Scheduled tasks (volume every minute in the kiosk session, MeshAgent guard and kit updater as SYSTEM, nightly shutdown)' {
    if ($script:DryRun) { Write-Log "register tasks $($script:TaskPath)Volume, $($script:TaskPath)MeshGuard, $($script:TaskPath)Updater and $($script:TaskPath)NightlyShutdown ($ShutdownAt)" 'WHATIF'; return }
    if (-not (Test-Path -LiteralPath $script:TickExe)) { throw 'Volume helper was not compiled.' }
    $account = "$env:COMPUTERNAME\$KioskUser"
    $everyMinute = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 1)
    $atLogon = New-ScheduledTaskTrigger -AtLogOn -User $account
    $action = New-ScheduledTaskAction -Execute $script:TickExe -Argument ('{0} "{1}" "{2}"' -f $levels, $script:VolumeStatus, $script:WatchdogFile)
    $prin = New-ScheduledTaskPrincipal -UserId $account -LogonType Interactive -RunLevel Limited
    $set = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 2)
    $task = New-ScheduledTask -Action $action -Trigger @($atLogon, $everyMinute) -Principal $prin -Settings $set -Description 'StationKiosk: set volume, unmute, keep the watchdog alive'
    [void](Register-ScheduledTask -TaskName 'Volume' -TaskPath $script:TaskPath -InputObject $task -Force)

    $every5 = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 5)
    $atBoot = New-ScheduledTaskTrigger -AtStartup
    $gAction = New-ScheduledTaskAction -Execute (Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe') -Argument ('-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "{0}" -ServiceName "{1}"' -f $script:GuardFile, $meshName)
    $gPrin = New-ScheduledTaskPrincipal -UserId 'S-1-5-18' -LogonType ServiceAccount -RunLevel Highest
    $gTask = New-ScheduledTask -Action $gAction -Trigger @($atBoot, $every5) -Principal $gPrin -Settings $set -Description 'StationKiosk: start the MeshAgent service if it is stopped'
    [void](Register-ScheduledTask -TaskName 'MeshGuard' -TaskPath $script:TaskPath -InputObject $gTask -Force)

    # Nightly shutdown at $ShutdownAt in this PC's clock (a daily trigger follows the local time zone
    # and daylight saving). Deliberately NOT StartWhenAvailable: a PC that was off at that time must
    # not shut down right after staff switch it on. The 60 s warning lets the browser close and leave
    # the video call cleanly before Windows forces what is left.
    $names = @('Volume', 'MeshGuard', 'Updater')

    # Kit updater: 2 minutes after startup, then every hour at a minute picked at random per PC (spreads the
    # release checks). When the updater itself started this install, its task is running: it is left as it is.
    $existingUpdater = Get-ScheduledTask -TaskName 'Updater' -TaskPath $script:TaskPath -ErrorAction SilentlyContinue
    if ($existingUpdater -and ($existingUpdater.State -eq 'Running')) {
        Write-Log 'Updater task is running (it started this install): its registration is left as it is.'
    } else {
        $uBoot = New-ScheduledTaskTrigger -AtStartup
        $uBoot.Delay = 'PT2M'
        $uHourly = New-ScheduledTaskTrigger -Once -At (Get-Date).Date.AddMinutes((Get-Random -Minimum 0 -Maximum 60)) -RepetitionInterval (New-TimeSpan -Hours 1)
        $uAction = New-ScheduledTaskAction -Execute (Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe') -Argument ('-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "{0}"' -f $script:UpdaterFile)
        $uSet = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 55)
        $uTask = New-ScheduledTask -Action $uAction -Trigger @($uBoot, $uHourly) -Principal $gPrin -Settings $uSet -Description 'StationKiosk: install a newer signed kit release while the station is idle; roll back if it does not report'
        [void](Register-ScheduledTask -TaskName 'Updater' -TaskPath $script:TaskPath -InputObject $uTask -Force)
    }

    if ($ShutdownAt) {
        $at = [datetime]::ParseExact($ShutdownAt.PadLeft(5, '0'), 'HH:mm', [Globalization.CultureInfo]::InvariantCulture)
        $nightly = New-ScheduledTaskTrigger -Daily -At $at
        # New-ScheduledTaskTrigger stores the time in UTC ("...Z"), which Task Scheduler keeps fixed in
        # UTC and so moves by an hour at daylight saving. Without a zone it is the PC's local clock.
        $nightly.StartBoundary = $at.ToString('yyyy-MM-ddTHH:mm:ss', [Globalization.CultureInfo]::InvariantCulture)
        $sAction = New-ScheduledTaskAction -Execute (Join-Path $env:SystemRoot 'System32\shutdown.exe') -Argument '/s /t 60 /d p:0:0 /c "StationKiosk: nightly shutdown"'
        $sSet = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
        $sTask = New-ScheduledTask -Action $sAction -Trigger $nightly -Principal $gPrin -Settings $sSet -Description "StationKiosk: shut the PC down every day at $ShutdownAt (PC clock)"
        [void](Register-ScheduledTask -TaskName 'NightlyShutdown' -TaskPath $script:TaskPath -InputObject $sTask -Force)
        $names += 'NightlyShutdown'
        Write-Log "Nightly shutdown at $ShutdownAt, PC clock ($([TimeZoneInfo]::Local.Id))"
    } else {
        Unregister-ScheduledTask -TaskName 'NightlyShutdown' -TaskPath $script:TaskPath -Confirm:$false -ErrorAction SilentlyContinue
        Write-Log 'No nightly shutdown (-ShutdownAt empty)'
    }
    $script:State.ShutdownAt = $ShutdownAt

    foreach ($t in $names) { if ($script:State.Tasks -notcontains $t) { [void]$script:State.Tasks.Add($t) } }
    Save-State
}

# ---- 8. input lock (last, and only if everything above worked and MeshAgent is running)
if ($SkipInputLock) {
    Write-Log 'Input lock not applied (it is opt-in: pass -LockInput).'; Add-Summary 'SKIP' 'Input lock (not requested; pass -LockInput to apply it)'
} elseif ($script:Errors -gt 0) {
    Write-Log 'Input lock skipped because earlier steps failed. Fix the errors and run again.' 'WARN'; Add-Summary 'SKIP' 'Input lock (earlier errors)'
} else {
    Invoke-Step 'Input lock (device installation restrictions, disable keyboards, mice, HID, Bluetooth, PS/2)' {
        $again = Get-MeshService
        if (-not $again -or $again.State -ne 'Running') { throw 'MeshAgent is not running any more. Input lock refused.' }

        if (-not $script:DryRun) {
            try { Checkpoint-Computer -Description 'Before StationKiosk input lock' -RestorePointType MODIFY_SETTINGS -ErrorAction Stop; Write-Log 'System restore point created.' }
            catch { Write-Log "No restore point created (System Restore may be off): $($_.Exception.Message)" 'WARN' }
        }

        # Policy "Prevent installation of devices using drivers that match these device setup classes"
        # with "also apply to matching devices that are already installed" (DeviceInstallation.admx).
        $restr = 'SOFTWARE\Policies\Microsoft\Windows\DeviceInstall\Restrictions'
        Set-Reg HKLM $restr 'DenyDeviceClasses' 1 'DWord' 'Input'
        Set-Reg HKLM $restr 'DenyDeviceClassesRetroactive' 1 'DWord' 'Input'
        $deny = @($ClassKeyboard, $ClassMouse, $ClassHID)
        if (-not $KeepBluetooth) { $deny += $ClassBluetooth }
        foreach ($g in $deny) { Add-RegListValue HKLM "$restr\DenyDeviceClasses" $g 'Input' }
        Set-Reg HKLM 'SOFTWARE\Policies\Microsoft\TabletPC' 'TurnOffTouchInput' 1 'DWord' 'Input'    # TouchInput.admx
        if (-not $AllowRemovableStorage) {
            Set-Reg HKLM 'SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices' 'Deny_All' 1 'DWord' 'Input'   # RemovableStorage.admx
        }
        # PS/2 port driver off at next boot (4 = disabled). Not from Microsoft documentation, see README "Not verified".
        $i8042 = $script:HKLM.OpenSubKey('SYSTEM\CurrentControlSet\Services\i8042prt')
        if ($i8042) { $i8042.Close(); Set-Reg HKLM 'SYSTEM\CurrentControlSet\Services\i8042prt' 'Start' 4 'DWord' 'Input' }

        $devices = Get-InputDevices
        $todo = New-Object System.Collections.ArrayList
        foreach ($d in $devices) {
            if (Test-DeviceDisabled $d) { continue }     # already disabled before us: not ours to re-enable later
            $known = $false
            foreach ($r in $script:State.DisabledDevices) { if ($r.InstanceId -eq $d.InstanceId) { $known = $true } }
            if (-not $known) {
                [void]$script:State.DisabledDevices.Add(@{ InstanceId = [string]$d.InstanceId; Class = [string]$d.Class; FriendlyName = [string]$d.FriendlyName; StatusBefore = [string]$d.Status; Result = 'pending' })
            }
            [void]$todo.Add($d)
        }
        if ($script:DryRun) {
            foreach ($d in $todo) { Write-Log "disable [$($d.Class)] $($d.FriendlyName)  $($d.InstanceId)" 'WHATIF' }
            return
        }
        # Requirement: the restore record is on disk before the first device is disabled.
        $script:State.InputLocked = $true
        Save-State
        Write-Log "Restore record saved. Disabling $($todo.Count) device(s)."

        foreach ($d in $todo) {
            $result = 'disabled'
            try { Disable-PnpDevice -InstanceId $d.InstanceId -Confirm:$false -ErrorAction Stop }
            catch {
                $r = Invoke-Native 'pnputil.exe' ('/disable-device "{0}"' -f $d.InstanceId)
                if ($r.ExitCode -eq 0) { $result = 'disabled (pnputil)' }
                else { $result = 'not disabled now: ' + $_.Exception.Message; Write-Log "[$($d.Class)] $($d.InstanceId): $result (the class policy and the reboot still apply)" 'WARN' }
            }
            foreach ($r in $script:State.DisabledDevices) { if ($r.InstanceId -eq $d.InstanceId) { $r.Result = $result } }
            Write-Log "[$($d.Class)] $($d.FriendlyName) -> $result"
        }
        Save-State
    }
}

Save-State

# ---- a running watchdog keeps its old code: stop it when Watchdog.ps1 changed. The kiosk shell starts the new
# one within a minute; the browser and the call keep running.
if ((-not $script:DryRun) -and $script:WatchdogChanged -and (-not $Reboot)) {
    $stopped = 0
    foreach ($p in @(Get-CimInstance -ClassName Win32_Process -Filter "Name='powershell.exe'" -ErrorAction SilentlyContinue)) {
        if ($p.CommandLine -and ($p.CommandLine -match 'StationKiosk\\Watchdog\.ps1')) { try { Stop-Process -Id $p.ProcessId -Force -ErrorAction Stop; $stopped++ } catch { } }
    }
    if ($stopped -gt 0) { Write-Log "Watchdog.ps1 changed: running watchdog stopped ($stopped); the kiosk shell starts the new one within a minute." }
}

# ---- summary
Write-Host ''
Write-Host '================ StationKiosk summary ================'
foreach ($s in $script:Summary) { Write-Host $s }
Write-Host ("Kit version    : {0}   API base: {1}" -f $KIT_VERSION, $ApiBase)
Write-Host ("Kiosk user     : {0}" -f $KioskUser)
Write-Host ("Browser        : {0}" -f $browserPath)
Write-Host ("Station URL    : {0}" -f $maskedUrl)
Write-Host ("Volume         : {0}   microphone: {1}" -f $Volume, $(if ($MicVolume -lt 0) { 'left alone' } else { $MicVolume }))
Write-Host ("MeshAgent      : {0}" -f $(if ($meshOk) { "running ('$meshName')" } else { 'NOT RUNNING' }))
Write-Host ("Restore record : {0}" -f $script:StateFile)
Write-Host ("Log            : {0}" -f $script:LogFile)
Write-Host ("Errors: {0}   Warnings: {1}" -f $script:Errors, $script:Warnings)
if ($script:DryRun) { Write-Host 'WHATIF run: nothing was changed.' }
elseif ($script:Errors -eq 0) { Write-Host 'A reboot is required. After it the PC logs on as the kiosk user and shows the station page. Then run Test-StationKiosk.ps1.' }
else { Write-Host 'Finished WITH ERRORS. Read the log, fix, and run again. To undo: Uninstall-StationKiosk.ps1.' }
Write-Host '======================================================'

if ($Reboot -and -not $script:DryRun -and $script:Errors -eq 0) {
    Write-Log 'Restarting in 15 seconds (-Reboot).'
    [void](Invoke-Native 'shutdown.exe' '/r /t 15 /c "StationKiosk install"')
}
if ($script:Errors -gt 0) { exit 1 }
exit 0
