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
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File Install-StationKiosk.ps1 -StationUrl "https://dashboard.example.com/en/station/KEY" -WhatIf

.EXAMPLE
  powershell.exe -NoProfile -ExecutionPolicy Bypass -File Install-StationKiosk.ps1 -StationUrl "https://dashboard.example.com/en/station/KEY" -Reboot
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
    [switch]$Reboot
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'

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
$lastTopologyAt = [datetime]::MinValue  # DisplaySwitch at most once per 2 minutes
$lastDisplayMode = ''
$lastPlaceAt = [datetime]::MinValue     # moving a window at most once per 10 s
$lastMediaLaunchAt = [datetime]::MinValue
$mediaFullscreened = @{}                # media window handles already sent F11

# Switches Windows between showing the same picture on every monitor ('clone') and one desktop across
# them ('extend'). Once per change of choice, and never more than once per 2 minutes.
function Set-DisplayTopology {
    param([string]$Kind)
    if ($script:topology -eq $Kind) { return }
    $now = Get-Date
    if (($now - $script:lastTopologyAt).TotalSeconds -lt 120) { return }
    $script:lastTopologyAt = $now
    $exe = Join-Path $env:SystemRoot 'System32\DisplaySwitch.exe'
    $before = [StationKioskWin]::MonitorCount()
    try { Start-Process -FilePath $exe -ArgumentList "/$Kind" -WindowStyle Hidden -Wait -ErrorAction Stop } catch { Write-WatchdogLog ("DisplaySwitch /{0} failed: {1}" -f $Kind, $_.Exception.Message) }
    Start-Sleep -Seconds 3
    $after = [StationKioskWin]::MonitorCount()
    # Newer Windows builds take numbers instead (2 = duplicate, 3 = extend).
    if ((($Kind -eq 'clone') -and ($after -gt 1)) -or (($Kind -eq 'extend') -and ($after -eq 1) -and ($before -eq 1))) {
        $num = if ($Kind -eq 'clone') { '2' } else { '3' }
        try { Start-Process -FilePath $exe -ArgumentList $num -WindowStyle Hidden -Wait -ErrorAction Stop } catch { }
        Start-Sleep -Seconds 3
        $after = [StationKioskWin]::MonitorCount()
    }
    $script:topology = $Kind
    $script:graceUntil = (Get-Date).AddSeconds(10)
    Write-WatchdogLog ("monitors: Windows set to {0} ({1} monitor(s) before, {2} now)" -f $Kind, $before, $after)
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
    }
    try {
        $tmp = $script:statePath + '.tmp'
        [System.IO.File]::WriteAllText($tmp, (ConvertTo-Json -InputObject $data), (New-Object System.Text.UTF8Encoding($false)))
        if (Test-Path -LiteralPath $script:statePath) { [System.IO.File]::Replace($tmp, $script:statePath, [NullString]::Value) }
        else { [System.IO.File]::Move($tmp, $script:statePath) }
    } catch { Write-WatchdogLog ("restart record not saved: " + $_.Exception.Message) }
}

# '' when a restart for "not full screen" is allowed now, otherwise why not.
function Get-RestartCapBlock {
    $now = Get-Date
    $hour = @($script:restartLog | Where-Object { ($now - $_).TotalMinutes -lt 60 }).Count
    $day = @($script:restartLog | Where-Object { $_.Date -eq $now.Date }).Count
    if (($hour -ge 2) -or ($day -ge 6)) { return "cap reached (2/hour, 6/day): $hour in the last hour, $day today" }
    return ''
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
    $script:launchedOnce = $true
    $keep = @($script:launchTimes | Where-Object { ($now - $_).TotalMinutes -lt 15 })
    $script:launchTimes = New-Object System.Collections.ArrayList
    foreach ($t in $keep) { [void]$script:launchTimes.Add($t) }
    [void]$script:launchTimes.Add($now)
    Write-WatchdogLog "browser launched ($Why)"
}

while ($true) {
    try {
        $cfg = Get-Content -LiteralPath $cfgPath -Raw | ConvertFrom-Json
        $name = [System.IO.Path]::GetFileNameWithoutExtension($cfg.BrowserPath)
        $procs = @(Get-BrowserProcesses $name)
        $windows = @($procs | Where-Object { $_.MainWindowHandle -ne [IntPtr]::Zero })
        $now = Get-Date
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
            } elseif ($displayMode -and ($stationHandle -ne [IntPtr]::Zero)) {
                Set-DisplayTopology 'extend'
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
                            [void]$restartLog.Add($now)
                            Save-WatchdogState
                            Start-StationBrowser $cfg $procs "$name, was not full screen: $problem" -Graceful
                        }
                    }
                }
            }
        }
    } catch { Write-WatchdogLog ("error: " + $_.Exception.Message) }
    Start-Sleep -Seconds 2
}
'@

$GuardSource = @'
# StationKiosk MeshAgent guard. Runs as SYSTEM every 5 minutes. Starts the MeshAgent service if it is stopped.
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
if ($KioskUser -ieq $env:USERNAME) { Write-Log 'The kiosk user must not be the account running this script.' 'ERROR'; exit 2 }
if (-not $StationUrl) { Write-Log '-StationUrl is required on the first install of this PC (no previous install found).' 'ERROR'; exit 2 }
$uri = $null
if (-not [Uri]::TryCreate($StationUrl, [UriKind]::Absolute, [ref]$uri) -or $uri.Scheme -ne 'https' -or $StationUrl -match '[\s"''`]') {
    Write-Log 'StationUrl must be an absolute https:// URL without spaces or quotes (camera and microphone need a secure origin).' 'ERROR'; exit 2
}
$origin = $uri.GetLeftPart([UriPartial]::Authority)
$maskedUrl = Get-MaskedUrl $uri
Write-Log "Station origin: $origin   URL: $maskedUrl"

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
Invoke-Step 'Kit files (watchdog, volume helper, config)' {
    if ($script:DryRun) { Write-Log "write $script:WatchdogFile, $script:GuardFile, $script:ConfigFile, compile $script:TickExe" 'WHATIF'; return }
    $utf8 = New-Object System.Text.UTF8Encoding($true)
    [System.IO.File]::WriteAllText($script:WatchdogFile, $WatchdogSource, $utf8)
    [System.IO.File]::WriteAllText($script:GuardFile, $GuardSource, $utf8)
    $cfg = [ordered]@{ StationUrl = $StationUrl; BrowserPath = $browserPath; BrowserArgs = $browserArgs; Volume = $Volume; MicVolume = $MicVolume }
    [System.IO.File]::WriteAllText($script:ConfigFile, ($cfg | ConvertTo-Json), (New-Object System.Text.UTF8Encoding($false)))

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
        foreach ($list in 'VideoCaptureAllowedUrls', 'AudioCaptureAllowedUrls', 'AutoplayAllowlist', 'WindowManagementAllowedForUrls') {
            Add-RegListValue HKLM ("{0}\{1}" -f $t.Root, $list) $origin 'Browser'
        }
    }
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
Invoke-Step 'Scheduled tasks (volume every minute in the kiosk session, MeshAgent guard as SYSTEM, nightly shutdown)' {
    if ($script:DryRun) { Write-Log "register tasks $($script:TaskPath)Volume, $($script:TaskPath)MeshGuard and $($script:TaskPath)NightlyShutdown ($ShutdownAt)" 'WHATIF'; return }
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
    $names = @('Volume', 'MeshGuard')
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

# ---- summary
Write-Host ''
Write-Host '================ StationKiosk summary ================'
foreach ($s in $script:Summary) { Write-Host $s }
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
