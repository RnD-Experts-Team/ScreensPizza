#Requires -Version 5.1
<#
.SYNOPSIS
  Read-only health check for a StationKiosk PC. Changes nothing.

.DESCRIPTION
  Run as SYSTEM or an elevated administrator from MeshCentral (terminal or "Run commands") after the
  install and the reboot. Prints PASS / FAIL / WARN per item. Exit code = number of FAIL items.
  The secret part of the station URL is never printed.
#>
[CmdletBinding()]
param(
    [string]$KioskUser,
    [string]$MeshServiceName
)

Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Continue'

$Dir = Join-Path $env:ProgramData 'StationKiosk'
$script:Fail = 0; $script:Warn = 0; $script:Pass = 0
$HKLM = [Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::LocalMachine, [Microsoft.Win32.RegistryView]::Registry64)
$HKU  = [Microsoft.Win32.RegistryKey]::OpenBaseKey([Microsoft.Win32.RegistryHive]::Users, [Microsoft.Win32.RegistryView]::Default)

function Report {
    param([ValidateSet('PASS', 'FAIL', 'WARN', 'INFO')][string]$Status, [string]$Item, [string]$Detail = '')
    switch ($Status) { 'PASS' { $script:Pass++ } 'FAIL' { $script:Fail++ } 'WARN' { $script:Warn++ } }
    $line = '{0,-4}  {1}' -f $Status, $Item
    if ($Detail) { $line += "  ($Detail)" }
    Write-Host $line
}
function Check { param([bool]$Ok, [string]$Item, [string]$Detail = '') if ($Ok) { Report 'PASS' $Item $Detail } else { Report 'FAIL' $Item $Detail } }

function Get-Prop {
    param($Object, [string]$Name, $Default = $null)
    if ($null -eq $Object) { return $Default }
    $p = $Object.PSObject.Properties[$Name]
    if ($p) { return $p.Value }
    return $Default
}

function Get-RegValue {
    param($Root, [string]$Key, [string]$Name)
    $k = $Root.OpenSubKey($Key)
    if (-not $k) { return $null }
    $v = $k.GetValue($Name, $null); $k.Close()
    return $v
}

function Test-RegListContains {
    param($Root, [string]$Key, [string]$Data)
    $k = $Root.OpenSubKey($Key)
    if (-not $k) { return $false }
    $found = $false
    foreach ($n in $k.GetValueNames()) { if ([string]$k.GetValue($n) -ieq $Data) { $found = $true } }
    $k.Close()
    return $found
}

function Test-DeviceDisabled {
    param($Device)
    foreach ($name in 'Problem', 'ConfigManagerErrorCode') {
        $p = $Device.PSObject.Properties[$name]
        if ($p -and ("$($p.Value)" -match '^(22|CM_PROB_DISABLED)$')) { return $true }
    }
    return $false
}

Write-Host ("StationKiosk health check  {0}  {1}" -f $env:COMPUTERNAME, (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'))
Write-Host '--------------------------------------------------------------'

# ---- restore record and configuration
$state = $null
$stateFile = Join-Path $Dir 'state.json'
if (Test-Path -LiteralPath $stateFile) { try { $state = Get-Content -LiteralPath $stateFile -Raw | ConvertFrom-Json } catch { } }
Check ($null -ne $state) 'Restore record state.json present and readable' $stateFile

if (-not $KioskUser) { $KioskUser = [string](Get-Prop $state 'KioskUser' 'station') }
if (-not $MeshServiceName) { $MeshServiceName = [string](Get-Prop $state 'MeshServiceName' 'Mesh Agent') }
$browser = [string](Get-Prop $state 'Browser' 'Edge')
$origin = [string](Get-Prop $state 'Origin' '')
$stationUrl = [string](Get-Prop $state 'StationUrl' '')
$targetVolume = [int](Get-Prop $state 'Volume' 100)
$targetMic = Get-Prop $state 'MicVolume' -1
if ($null -eq $targetMic) { $targetMic = -1 }
$targetMic = [int]$targetMic
$inputLocked = [bool](Get-Prop $state 'InputLocked' $false)

# ---- MeshAgent
$mesh = Get-CimInstance -ClassName Win32_Service -Filter ("Name='{0}'" -f $MeshServiceName.Replace("'", "''")) -ErrorAction SilentlyContinue
if (-not $mesh) { $mesh = Get-CimInstance -ClassName Win32_Service -ErrorAction SilentlyContinue | Where-Object { $_.PathName -match 'MeshAgent' } | Select-Object -First 1 }
Check ($mesh -and $mesh.State -eq 'Running') 'MeshAgent service running' $(if ($mesh) { "'$($mesh.Name)' $($mesh.State), start mode $($mesh.StartMode)" } else { 'service not found' })
if ($mesh -and $mesh.StartMode -ne 'Auto') { Report 'WARN' 'MeshAgent start mode is not Auto' $mesh.StartMode }
$guard = Get-ScheduledTask -TaskPath '\StationKiosk\' -TaskName 'MeshGuard' -ErrorAction SilentlyContinue
Check ($null -ne $guard) 'Scheduled task \StationKiosk\MeshGuard exists'
$shutdownAt = [string](Get-Prop $state 'ShutdownAt' '')
$nightly = Get-ScheduledTask -TaskPath '\StationKiosk\' -TaskName 'NightlyShutdown' -ErrorAction SilentlyContinue
if ($shutdownAt) {
    Check ($null -ne $nightly) "Nightly shutdown task at $shutdownAt (PC clock, $([TimeZoneInfo]::Local.Id))" 'scheduled task \StationKiosk\NightlyShutdown'
    if ($nightly) {
        $info = Get-ScheduledTaskInfo -InputObject $nightly -ErrorAction SilentlyContinue
        if ($info) { Report 'INFO' 'Nightly shutdown' ("last run {0}, result {1}, next run {2}" -f $info.LastRunTime, $info.LastTaskResult, $info.NextRunTime) }
    }
} elseif ($nightly) { Report 'WARN' 'A nightly shutdown task exists but the install did not ask for one' }
else { Report 'INFO' 'No nightly shutdown configured' }

# ---- kit version, updater, local facts endpoint, heartbeat
$kit = [string](Get-Prop $state 'KitVersion' '')
$kioskCfg = $null
$cfgFile = Join-Path $Dir 'kiosk.json'
if (Test-Path -LiteralPath $cfgFile) { try { $kioskCfg = Get-Content -LiteralPath $cfgFile -Raw | ConvertFrom-Json } catch { } }
$cfgKit = [string](Get-Prop $kioskCfg 'KitVersion' '')
Check (($kit -ne '') -and ($kit -eq $cfgKit)) 'Kit version recorded (state.json and kiosk.json agree)' $(if ($kit) { "state $kit, kiosk.json $cfgKit" } else { 'no KitVersion: installed with a kit older than the self-updating one' })
$apiBase = [string](Get-Prop $state 'ApiBase' '')
Check ($apiBase -ne '') 'ScreensPizza API base saved (heartbeat and updates)' $apiBase
Check (Test-Path -LiteralPath (Join-Path $Dir 'Install-StationKiosk.ps1')) 'Copy of the installed kit kept (used for a rollback)'
$updTask = Get-ScheduledTask -TaskPath '\StationKiosk\' -TaskName 'Updater' -ErrorAction SilentlyContinue
Check ($null -ne $updTask) 'Scheduled task \StationKiosk\Updater exists' $(if ($updTask) { "state $($updTask.State)" } else { '' })
if ($updTask) {
    $info = Get-ScheduledTaskInfo -InputObject $updTask -ErrorAction SilentlyContinue
    if ($info) { Report 'INFO' 'Updater task' ("last run {0}, result {1}, next run {2}" -f $info.LastRunTime, $info.LastTaskResult, $info.NextRunTime) }
}
$upd = $null
$updFile = Join-Path $Dir 'status\updater.json'
if (Test-Path -LiteralPath $updFile) { try { $upd = Get-Content -LiteralPath $updFile -Raw | ConvertFrom-Json } catch { } }
if ($null -eq $upd) { Report 'WARN' 'Updater has not reported yet' 'status\updater.json missing (it runs 2 minutes after startup, then every hour)' }
else {
    $us = [string](Get-Prop $upd 'state' '')
    $line = "{0}: {1} ({2})" -f $us, [string](Get-Prop $upd 'note' ''), [string](Get-Prop $upd 'at' '')
    if (@('verify_failed', 'error', 'rolled_back') -contains $us) { Report 'WARN' 'Updater state' $line } else { Report 'PASS' 'Updater state' $line }
}
$updLog = Join-Path $Dir 'status\updater.log'
if (Test-Path -LiteralPath $updLog) { foreach ($l in @(Get-Content -LiteralPath $updLog -Tail 3 -ErrorAction SilentlyContinue)) { Write-Host "        $l" } }

$acl = ''
try { $psi = New-Object System.Diagnostics.ProcessStartInfo('netsh.exe', 'http show urlacl url=http://127.0.0.1:47613/'); $psi.UseShellExecute = $false; $psi.RedirectStandardOutput = $true; $psi.CreateNoWindow = $true; $pr = [System.Diagnostics.Process]::Start($psi); $acl = $pr.StandardOutput.ReadToEnd(); $pr.WaitForExit() } catch { }
Check (($acl -match '127\.0\.0\.1:47613') -and ($acl -match ('\\' + [regex]::Escape($KioskUser) + '(\s|$)'))) 'URL reservation http://127.0.0.1:47613/ for the kiosk user'

$factsJson = $null
try {
    $req = [System.Net.HttpWebRequest]::Create('http://127.0.0.1:47613/facts')
    $req.Timeout = 5000
    $resp = $req.GetResponse()
    $factsJson = (New-Object System.IO.StreamReader($resp.GetResponseStream())).ReadToEnd()
    $pna = $resp.Headers['Access-Control-Allow-Private-Network']
    $acao = $resp.Headers['Access-Control-Allow-Origin']
    $resp.Close()
    Check (($pna -eq 'true') -and ($acao -eq $origin)) 'Local facts endpoint answers with the station origin and the private network header' "Allow-Origin $acao"
} catch { Report 'FAIL' 'Local facts endpoint http://127.0.0.1:47613/facts answers' ("{0} (see status\watchdog.log: 'facts endpoint')" -f $_.Exception.Message) }
if ($factsJson) {
    try {
        $facts = $factsJson | ConvertFrom-Json
        Check ([string](Get-Prop $facts 'kit' '') -eq $kit) 'Watchdog runs the installed kit version' ("facts say {0}, installed {1}" -f (Get-Prop $facts 'kit' ''), $kit)
        $d = Get-Prop $facts 'display'
        Report 'INFO' 'Facts: display' ("front {0}, full screen {1}, monitors {2}, display on {3}" -f (Get-Prop $d 'front'), (Get-Prop $d 'fullscreen'), (Get-Prop $d 'monitors'), (Get-Prop $d 'displayOn' 'unknown'))
        foreach ($s in @(Get-Prop $facts 'speakers' @())) { Report 'INFO' 'Facts: speaker' ("{0}{1}, level {2}, muted {3}, peak {4}" -f (Get-Prop $s 'name'), $(if (Get-Prop $s 'default' $false) { ' (default)' } else { '' }), (Get-Prop $s 'level'), (Get-Prop $s 'muted'), (Get-Prop $s 'peak')) }
        $m = Get-Prop $facts 'mic'
        Report 'INFO' 'Facts: microphone' ("{0}, present {1}, muted {2}, peak {3}, exactly 0 for {4} s" -f (Get-Prop $m 'name'), (Get-Prop $m 'present'), (Get-Prop $m 'muted'), (Get-Prop $m 'peak'), (Get-Prop $m 'zeroFor'))
    } catch { Report 'FAIL' 'Local facts endpoint returns JSON' $_.Exception.Message }
}

$hb = $null
$hbFile = Join-Path $Dir 'status\heartbeat.json'
if (Test-Path -LiteralPath $hbFile) { try { $hb = Get-Content -LiteralPath $hbFile -Raw | ConvertFrom-Json } catch { } }
if ($null -eq $hb) { Report 'FAIL' 'Heartbeat to ScreensPizza' 'status\heartbeat.json missing: the watchdog has not sent one' }
else {
    $hbAge = ((Get-Date) - (Get-Item -LiteralPath $hbFile).LastWriteTime).TotalMinutes
    $hbStatus = [int](Get-Prop $hb 'status' 0)
    Check (($hbAge -lt 3) -and ($hbStatus -ge 200) -and ($hbStatus -lt 300)) 'Heartbeat sent and accepted within the last 3 minutes' ("{0:N1} minutes ago, {1}, kit {2}" -f $hbAge, [string](Get-Prop $hb 'result' ''), [string](Get-Prop $hb 'kit' ''))
}
$page = $null
$pageFile = Join-Path $Dir 'status\page.json'
if (Test-Path -LiteralPath $pageFile) { try { $page = Get-Content -LiteralPath $pageFile -Raw | ConvertFrom-Json } catch { } }
if ($null -eq $page) { Report 'WARN' 'Station page has not reported to the watchdog (POST /page)' 'status\page.json missing: the updater treats the station as idle' }
else { Report 'INFO' 'Station page report' ("{0} manager(s) connected, in call {1}, camera live {2}, received {3}{4}" -f (Get-Prop $page 'managers'), (Get-Prop $page 'inCall' 'unknown'), (Get-Prop $page 'cameraLive' 'unknown'), (Get-Prop $page 'receivedAt'), $(if (Get-Prop $page 'bad' $null) { '; {0} since {1}' -f (Get-Prop $page 'bad'), (Get-Prop $page 'badSince') } else { '' })) }

# ---- kiosk user and autologon
$user = Get-LocalUser -Name $KioskUser -ErrorAction SilentlyContinue
Check ($user -and $user.Enabled) "Kiosk user '$KioskUser' exists and is enabled"
$sid = $null
if ($user) {
    $sid = $user.SID.Value
    $isAdmin = @(Get-LocalGroupMember -SID 'S-1-5-32-544' -ErrorAction SilentlyContinue | Where-Object { $_.SID.Value -eq $sid }).Count -gt 0
    Check (-not $isAdmin) 'Kiosk user is not an administrator'
}
$wl = 'SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon'
Check (([string](Get-RegValue $HKLM $wl 'AutoAdminLogon') -eq '1') -and ([string](Get-RegValue $HKLM $wl 'DefaultUserName') -ieq $KioskUser)) 'Automatic logon configured for the kiosk user'
Check ($null -eq (Get-RegValue $HKLM $wl 'DefaultPassword')) 'No plaintext DefaultPassword in the registry'
$banner = [string](Get-RegValue $HKLM 'SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System' 'legalnoticecaption') + [string](Get-RegValue $HKLM 'SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System' 'legalnoticetext')
if ($banner.Trim()) { Report 'WARN' 'A logon banner is configured: Microsoft documents that automatic logon does not work with it' }

# ---- session: kiosk user logged on, browser on the station URL, no Explorer
$procs = @(Get-CimInstance -ClassName Win32_Process -ErrorAction SilentlyContinue)
$sessionProcs = @()
try { $sessionProcs = @(Get-Process -IncludeUserName -ErrorAction Stop | Where-Object { $_.UserName -and ($_.UserName -ieq "$env:COMPUTERNAME\$KioskUser") }) }
catch { Report 'WARN' 'Could not read process owners (not elevated?)' $_.Exception.Message }
Check ($sessionProcs.Count -gt 0) 'Kiosk user is logged on' ("{0} processes" -f $sessionProcs.Count)
$kioskPids = @($sessionProcs | ForEach-Object { $_.Id })

$exeName = 'msedge.exe'; if ($browser -eq 'Chrome') { $exeName = 'chrome.exe' }
$browserProcs = @($procs | Where-Object { $_.Name -ieq $exeName -and ($kioskPids -contains [int]$_.ProcessId) })
Check ($browserProcs.Count -gt 0) "Browser ($exeName) running as the kiosk user" ("{0} processes" -f $browserProcs.Count)
if ($stationUrl) {
    $withUrl = @($browserProcs | Where-Object { $_.CommandLine -and $_.CommandLine.Contains($stationUrl) -and $_.CommandLine -match '--kiosk|--app=' })
    Check ($withUrl.Count -gt 0) 'Browser was started full screen on the station URL' $origin
} else { Report 'WARN' 'Station URL unknown (no state.json): cannot check the browser command line' }
$explorer = @($procs | Where-Object { $_.Name -ieq 'explorer.exe' -and ($kioskPids -contains [int]$_.ProcessId) })
Check ($explorer.Count -eq 0) 'No Explorer (desktop, taskbar, Start) in the kiosk session'
$watchdog = @($procs | Where-Object { $_.Name -ieq 'powershell.exe' -and $_.CommandLine -and $_.CommandLine -match 'Watchdog\.ps1' -and ($kioskPids -contains [int]$_.ProcessId) })
Check ($watchdog.Count -ge 1) 'Browser watchdog running in the kiosk session'

if ($sid) {
    $shell = Get-RegValue $HKU "$sid\Software\Microsoft\Windows\CurrentVersion\Policies\System" 'Shell'
    if ($null -eq $HKU.OpenSubKey($sid)) { Report 'WARN' 'Kiosk user hive not loaded (user not logged on): custom shell not checked' }
    else {
        Check ($shell -and ([string]$shell -match 'StationKiosk')) 'Custom shell policy set for the kiosk user'
        Check ([int](Get-RegValue $HKU "$sid\Software\Microsoft\Windows\CurrentVersion\Policies\System" 'DisableTaskMgr') -eq 1) 'Task Manager disabled for the kiosk user'
        # 3 = "Do nothing": Windows must not turn the call's sound down while the microphone is open.
        $duck = Get-RegValue $HKU "$sid\Software\Microsoft\Multimedia\Audio" 'UserDuckingPreference'
        Check (($null -ne $duck) -and ([int]$duck -eq 3)) 'Windows does not lower other sounds during a call (ducking off)' $(if ($null -eq $duck) { 'not set: Windows default lowers them by 80 %' } else { "value $duck" })
    }
}

# ---- browser policies
$polRoot = 'SOFTWARE\Policies\Microsoft\Edge'; if ($browser -eq 'Chrome') { $polRoot = 'SOFTWARE\Policies\Google\Chrome' }
if ($origin) {
    Check (Test-RegListContains $HKLM "$polRoot\VideoCaptureAllowedUrls" $origin) 'Policy: camera allowed for the station origin without a prompt' 'VideoCaptureAllowedUrls'
    Check (Test-RegListContains $HKLM "$polRoot\AudioCaptureAllowedUrls" $origin) 'Policy: microphone allowed for the station origin without a prompt' 'AudioCaptureAllowedUrls'
    Check (Test-RegListContains $HKLM "$polRoot\AutoplayAllowlist" $origin) 'Policy: autoplay with sound allowed for the station origin' 'AutoplayAllowlist'
    Check (Test-RegListContains $HKLM "$polRoot\LocalNetworkAccessAllowedForUrls" $origin) 'Policy: the station origin may read the local facts endpoint without a prompt' 'LocalNetworkAccessAllowedForUrls'
}
$expected = [ordered]@{ AutoplayAllowed = 1; DeveloperToolsAvailability = 2; PrintingEnabled = 0; DownloadRestrictions = 3; DefaultNotificationsSetting = 2; PasswordManagerEnabled = 0; TranslateEnabled = 0 }
if ($browser -eq 'Edge') { $expected['HideFirstRunExperience'] = 1; $expected['HideRestoreDialogEnabled'] = 1 }
$bad = @()
foreach ($n in $expected.Keys) { $v = Get-RegValue $HKLM $polRoot $n; if ($null -eq $v -or [int]$v -ne $expected[$n]) { $bad += $n } }
Check ($bad.Count -eq 0) "Policy: $browser lockdown values present" $(if ($bad.Count) { 'wrong or missing: ' + ($bad -join ', ') } else { "$($expected.Count) values" })

# ---- Windows camera / microphone privacy switches (a "Deny" here blocks the browser whatever its policy says)
foreach ($cap in 'webcam', 'microphone') {
    $v = [string](Get-RegValue $HKLM "SOFTWARE\Microsoft\Windows\CurrentVersion\CapabilityAccessManager\ConsentStore\$cap" 'Value')
    if ($v -ieq 'Deny') { Report 'FAIL' "Windows privacy setting blocks the $cap for this device" 'ConsentStore Value=Deny' }
    else { Report 'PASS' "Windows privacy setting does not block the $cap" $(if ($v) { "Value=$v" } else { 'not set' }) }
}

# ---- input lock
$restr = 'SOFTWARE\Policies\Microsoft\Windows\DeviceInstall\Restrictions'
$classes = [ordered]@{ Keyboard = '{4d36e96b-e325-11ce-bfc1-08002be10318}'; Mouse = '{4d36e96f-e325-11ce-bfc1-08002be10318}'; HIDClass = '{745a17a0-74d3-11d0-b6fe-00a0c90f57da}' }
if (-not $inputLocked) { Report 'WARN' 'Input lock is not applied (it is opt-in: install with -LockInput). Local keyboard and mouse work; input checks skipped.' }
else {
Check ([int](Get-RegValue $HKLM $restr 'DenyDeviceClasses') -eq 1 -and [int](Get-RegValue $HKLM $restr 'DenyDeviceClassesRetroactive') -eq 1) 'Policy: device class installation restriction on, also for installed devices'
foreach ($c in $classes.Keys) { Check (Test-RegListContains $HKLM "$restr\DenyDeviceClasses" $classes[$c]) "Policy: new $c devices are blocked" $classes[$c] }
if (Test-RegListContains $HKLM "$restr\DenyDeviceClasses" '{e0cbf06c-cd8b-4647-bb8a-263b43f0f974}') { Report 'PASS' 'Policy: new Bluetooth devices are blocked' }
else { Report 'WARN' 'Bluetooth class is not blocked (installed with -KeepBluetooth?)' }
if ([int](Get-RegValue $HKLM 'SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices' 'Deny_All') -eq 1) { Report 'PASS' 'Policy: removable storage access denied' }
else { Report 'WARN' 'Removable storage is not denied (installed with -AllowRemovableStorage?)' }
$i8042 = Get-RegValue $HKLM 'SYSTEM\CurrentControlSet\Services\i8042prt' 'Start'
if ($null -ne $i8042) { Check ([int]$i8042 -eq 4) 'PS/2 port driver (i8042prt) disabled' "Start=$i8042" }

$live = @(Get-PnpDevice -PresentOnly -ErrorAction SilentlyContinue |
    Where-Object { (@('Keyboard', 'Mouse', 'HIDClass') -contains $_.Class) -and ($_.InstanceId -notmatch '^(ROOT|TERMINPUT_BUS|SWD)\\') -and ($_.Status -eq 'OK') -and -not (Test-DeviceDisabled $_) })
Check ($live.Count -eq 0) 'No working physical keyboard, mouse, touch or HID device' ("{0} still working" -f $live.Count)
foreach ($d in $live) { Write-Host ("        still working: [{0}] {1}  {2}" -f $d.Class, $d.FriendlyName, $d.InstanceId) }
}

# ---- power, lock screen, update
$ps = 'SOFTWARE\Policies\Microsoft\Power\PowerSettings'
$powerOk = $true
foreach ($g in '7648EFA3-DD9C-4E3E-B566-50F929386280', '96996BC0-AD50-47EC-923B-6F41874DD9EB', '5CA83367-6E45-459F-A27B-476B1D01C936', '29F6C1DB-86DA-48C5-9FDB-F2B67B1F44DA', '3C0BC021-C8A8-4E07-A973-6B14CBCB2B7E') {
    $v = Get-RegValue $HKLM "$ps\$g" 'ACSettingIndex'
    if ($null -eq $v -or [int]$v -ne 0) { $powerOk = $false }
}
Check $powerOk 'Policy: power button, sleep button and lid do nothing; never sleep; display never off'
Check ([int](Get-RegValue $HKLM 'SOFTWARE\Policies\Microsoft\Windows\Personalization' 'NoLockScreen') -eq 1) 'Policy: no lock screen'
Check ([int](Get-RegValue $HKLM 'SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System' 'HideFastUserSwitching') -eq 1) 'Policy: fast user switching hidden'
Check ([int](Get-RegValue $HKLM 'SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate' 'SetActiveHours') -eq 1) 'Policy: Windows Update active hours set' ("{0}:00 to {1}:00" -f (Get-RegValue $HKLM 'SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate' 'ActiveHoursStart'), (Get-RegValue $HKLM 'SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate' 'ActiveHoursEnd'))

# ---- audio: volume task, status written from inside the kiosk session, and a direct read
$volTask = Get-ScheduledTask -TaskPath '\StationKiosk\' -TaskName 'Volume' -ErrorAction SilentlyContinue
Check ($null -ne $volTask) 'Scheduled task \StationKiosk\Volume exists'
$statusFile = Join-Path $Dir 'status\volume.json'
$status = $null
if (Test-Path -LiteralPath $statusFile) { try { $status = Get-Content -LiteralPath $statusFile -Raw | ConvertFrom-Json } catch { } }
if ($null -eq $status) { Report 'FAIL' 'Volume status from the kiosk session' 'status\volume.json missing: the volume task has not run' }
else {
    $age = ((Get-Date) - (Get-Item -LiteralPath $statusFile).LastWriteTime).TotalMinutes
    Check ($age -lt 3) 'Volume task ran in the kiosk session within the last 3 minutes' ('{0:N1} minutes ago' -f $age)
    $render = Get-Prop $status 'render'
    $rErr = [string](Get-Prop $render 'error' '')
    if ($rErr) { Report 'FAIL' 'Default playback device' $rErr }
    else {
        $pct = [int][math]::Round(100 * [double](Get-Prop $render 'level' -1))
        Check ([math]::Abs($pct - $targetVolume) -le 2) 'Playback volume at the target level' "$pct % (target $targetVolume %)"
        Check (-not [bool](Get-Prop $render 'muted' $true)) 'Playback is not muted'
    }
    $capture = Get-Prop $status 'capture'
    $cErr = [string](Get-Prop $capture 'error' '')
    if ($cErr) { Report 'FAIL' 'Default recording device (microphone)' $cErr }
    else {
        $micPct = [int][math]::Round(100 * [double](Get-Prop $capture 'level' 0))
        Check (-not [bool](Get-Prop $capture 'muted' $true)) 'Microphone is not muted' "level $micPct %"
        if ($targetMic -ge 0) { Check ([math]::Abs($micPct - $targetMic) -le 2) 'Microphone at the target level' "$micPct % (target $targetMic %)" }
        else { Report 'INFO' 'Microphone level is left to Windows and the browser' "$micPct % (set one with -MicVolume)" }
    }
    Check ([bool](Get-Prop $status 'watchdogRunning' $false)) 'Watchdog seen by the volume task' ([string](Get-Prop $status 'watchdogNote' ''))
}

# ---- watchdog log: what happened to the browser window in the last 24 hours
$wdLog = Join-Path $Dir 'status\watchdog.log'
if (-not (Test-Path -LiteralPath $wdLog)) { Report 'WARN' 'Watchdog log' 'status\watchdog.log not found' }
else {
    $since = (Get-Date).AddHours(-24)
    $recent = @(Get-Content -LiteralPath $wdLog -Tail 2000 -ErrorAction SilentlyContinue | Where-Object {
        $stamp = [datetime]::MinValue
        ($_.Length -ge 19) -and [datetime]::TryParse($_.Substring(0, 19), [ref]$stamp) -and ($stamp -ge $since)
    })
    $launches = @($recent | Where-Object { $_ -match 'browser launched' }).Count
    $notFull = @($recent | Where-Object { $_ -match 'not full screen' }).Count
    $noFocus = @($recent | Where-Object { $_ -match 'did not have the focus' }).Count
    $guardOff = @($recent | Where-Object { $_ -match 'full-screen guard off' }).Count
    $repaired = @($recent | Where-Object { $_ -match 'window repaired in place' }).Count
    $repairFailed = @($recent | Where-Object { $_ -match 'repair in place did not help' }).Count
    $skipNoMonitor = @($recent | Where-Object { $_ -match 'restart skipped: no monitor' }).Count
    $skipCap = @($recent | Where-Object { $_ -match 'restart skipped: cap reached' }).Count
    $held = @($recent | Where-Object { $_ -match 'browser relaunch held' }).Count
    $pageRestarts = @($recent | Where-Object { $_ -match 'browser launched \(.*page health' }).Count
    Report 'INFO' 'Watchdog, last 24 hours' "browser started $launches times, not full screen $notFull times, focus given back $noFocus times"
    Report 'INFO' 'Watchdog repairs, last 24 hours' "repaired in place $repaired times, repair did not help $repairFailed times, restart skipped for no monitor $skipNoMonitor times, for the restart cap $skipCap times, crash relaunch held $held times, restarted for page health $pageRestarts times"
    # Restarts for "not full screen" as recorded by the watchdog for its caps (2 an hour, 6 a day).
    $rsFile = Join-Path $Dir 'status\watchdog-restarts.json'
    if (Test-Path -LiteralPath $rsFile) {
        try {
            $rs = Get-Content -LiteralPath $rsFile -Raw | ConvertFrom-Json
            $rsCount = 0
            foreach ($s in @(Get-Prop $rs 'restarts' @())) {
                $t = [datetime]::MinValue
                if ([datetime]::TryParseExact([string]$s, 's', [System.Globalization.CultureInfo]::InvariantCulture, [System.Globalization.DateTimeStyles]::None, [ref]$t) -and ($t -ge $since)) { $rsCount++ }
            }
            Report 'INFO' 'Restarts for "not full screen", last 24 hours' ("{0}; cap 2 an hour, 6 a day; last real monitor {1}" -f $rsCount, [string](Get-Prop $rs 'lastGoodMonitor' 'unknown'))
        } catch { Report 'WARN' 'Watchdog restart record' ('status\watchdog-restarts.json unreadable: ' + $_.Exception.Message) }
    } else { Report 'INFO' 'Restarts for "not full screen", last 24 hours' '0; status\watchdog-restarts.json not written yet' }
    if ($guardOff -gt 0) { Report 'FAIL' 'Full-screen and focus guard' 'could not start: see status\watchdog.log' }
    if ($launches -gt 20) { Report 'WARN' 'The browser is restarted very often' "$launches starts in 24 hours" }
    $last = @($recent | Select-Object -Last 5)
    foreach ($line in $last) { Write-Host "        $line" }
}

# Friendly names of the default endpoints (ids come from the status file; names from the AudioEndpoint device list).
$endpoints = @(Get-PnpDevice -Class AudioEndpoint -PresentOnly -ErrorAction SilentlyContinue)
foreach ($pair in @(@('render', 'Default playback device'), @('capture', 'Default recording device'))) {
    $id = [string](Get-Prop (Get-Prop $status $pair[0]) 'id' '')
    if (-not $id) { continue }
    $match = $endpoints | Where-Object { $_.InstanceId -ieq ('SWD\MMDEVAPI\' + $id) } | Select-Object -First 1
    if ($match) { Report 'INFO' $pair[1] $match.FriendlyName } else { Report 'INFO' $pair[1] $id }
}

# Direct read from this (SYSTEM, session 0) process. Informational: it can differ from what the kiosk session sees.
$AudioSource = @'
using System;
using System.Runtime.InteropServices;
namespace StationKioskTest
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
    public static class Audio
    {
        // Read only. Returns "level|muted" or "ERR:reason". flow: 0 = playback, 1 = recording.
        public static string Read(int flow)
        {
            try
            {
                IMMDeviceEnumerator e = (IMMDeviceEnumerator)(new MMDeviceEnumeratorCom());
                IMMDevice d;
                int hr = e.GetDefaultAudioEndpoint(flow, 0, out d);
                if (hr != 0 || d == null) { return "ERR:no default endpoint (0x" + hr.ToString("X8") + ")"; }
                Guid iid = typeof(IAudioEndpointVolume).GUID;
                object o;
                hr = d.Activate(ref iid, 23, IntPtr.Zero, out o);
                if (hr != 0 || o == null) { return "ERR:Activate failed (0x" + hr.ToString("X8") + ")"; }
                IAudioEndpointVolume v = (IAudioEndpointVolume)o;
                float l; bool m;
                v.GetMasterVolumeLevelScalar(out l);
                v.GetMute(out m);
                return ((int)Math.Round(l * 100)).ToString() + "|" + (m ? "muted" : "not muted");
            }
            catch (Exception ex) { return "ERR:" + ex.GetType().Name + ": " + ex.Message; }
        }
    }
}
'@
try {
    Add-Type -TypeDefinition $AudioSource -ErrorAction Stop
    foreach ($pair in @(@(0, 'Direct read, playback'), @(1, 'Direct read, recording'))) {
        $r = [StationKioskTest.Audio]::Read($pair[0])
        if ($r -like 'ERR:*') { Report 'WARN' $pair[1] $r.Substring(4) } else { Report 'INFO' $pair[1] ($r.Replace('|', ' %, ')) }
    }
} catch { Report 'WARN' 'Direct audio read not available' $_.Exception.Message }

# ---- camera
$cams = @(Get-PnpDevice -PresentOnly -ErrorAction SilentlyContinue | Where-Object { (@('Camera', 'Image') -contains $_.Class) -and $_.Status -eq 'OK' })
Check ($cams.Count -gt 0) 'Camera present and working' $(if ($cams.Count) { ($cams | ForEach-Object { $_.FriendlyName }) -join '; ' } else { 'no device in class Camera or Image with status OK' })
# The id pattern ({0.0.0.} = playback, {0.0.1.} = recording) is an observed convention, not documented: WARN, not FAIL.
$mics = @($endpoints | Where-Object { $_.InstanceId -match '\{0\.0\.1\.' -and $_.Status -eq 'OK' })
if ($mics.Count -gt 0) { Report 'PASS' 'Recording endpoint (microphone) present' (($mics | ForEach-Object { $_.FriendlyName }) -join '; ') }
else { Report 'WARN' 'No recording endpoint found in the AudioEndpoint device list' }
$spk = @($endpoints | Where-Object { $_.InstanceId -match '\{0\.0\.0\.' -and $_.Status -eq 'OK' })
if ($spk.Count -gt 0) { Report 'PASS' 'Playback endpoint (speaker) present' (($spk | ForEach-Object { $_.FriendlyName }) -join '; ') }
else { Report 'WARN' 'No playback endpoint found in the AudioEndpoint device list' }

Write-Host '--------------------------------------------------------------'
Write-Host ("PASS {0}   FAIL {1}   WARN {2}" -f $script:Pass, $script:Fail, $script:Warn)
exit $script:Fail
