# Station kiosk lockdown kit

Turns a store "station" PC into a machine that shows one web page, full screen, and nothing else.
Local keyboard, mouse and touch stop working. MeshCentral stays the only way to operate the PC.

**Status: written and syntax-checked only. Nothing in this kit has been run yet.** The scripts were parsed with
the PowerShell parser. The embedded C# has never been compiled. Do the pilot steps below before any rollout.

Placeholders used in this file: `<mesh-server>`, `<hq-admin>`, `<password>`, `<group-id>`, `<device-id>`,
`<user-id>`, `<dashboard-host>`, `<key>`, `<screens-api-host>` (the ScreensPizza server, the one that serves `/api/...`).

## Files

| File | Purpose |
| --- | --- |
| `Install-StationKiosk.ps1` | Run once per PC as SYSTEM or admin. Idempotent. Supports `-WhatIf`. Holds `$KIT_VERSION`. |
| `Uninstall-StationKiosk.ps1` | Reverses the install from `state.json`. `-InputOnly` gives local input back and keeps the kiosk. |
| `Test-StationKiosk.ps1` | Read-only health check. Prints PASS / FAIL / WARN. Exit code is the number of FAIL items. |
| `Sign-KioskRelease.ps1` | HQ only. Publishes the current installer as the signed release the stations update to. |
| `releases/` | Written by `Sign-KioskRelease.ps1`: `Install-StationKiosk.ps1` (the released bytes) and `current.json` (`version`, `sha256`, `signature`). ScreensPizza serves them. Never edit by hand. |

On the station everything lives in `C:\ProgramData\StationKiosk\`:
`install.log`, `state.json` (restore record and saved settings, admins only), `kiosk.json` (URL, browser arguments, kit version, API base),
`Watchdog.ps1`, `StationKioskTick.exe` (compiled on the PC from C# inside the installer), `MeshGuard.ps1`, `Updater.ps1`,
`Install-StationKiosk.ps1` (a copy of the installed kit), `updater-state.json` (admins only), `previous\` and `staging\` (updater), `status\`.

`status\` holds what the kit reports: `volume.json`, `watchdog.log`, `watchdog-restarts.json` (guard restart times for the caps,
the last real monitor size, and `lastRestart`: `at`, `reason` of the last guard restart), `page.json` (last report of the station page:
`managers`, `at`, `inCall`, `cameraLive`, `receivedAt`, and `bad` / `badSince`: `not_in_call` or `camera_off` and the first report of
that run, null when the page is fine or does not say), `heartbeat.json` (last heartbeat sent: `at`, `status`, `result`, and `okAt`, the
last heartbeat ScreensPizza accepted with 2xx), `updater.json` and `updater.log`.

## What the installer does

Parameters: `-StationUrl` (https; required on the first install, optional on later runs: the saved URL is reused),
`-ApiBase` (https address of ScreensPizza, `https://<screens-api-host>`; required the first time this kit version is installed on a PC, reused after that),
`-Browser Edge|Chrome` (default Edge), `-Volume` (speaker, default 100), `-MicVolume` (microphone, default: left alone),
`-KioskUser` (default `station`), `-MeshServiceName` (default `Mesh Agent`), `-ActiveHoursStart` / `-ActiveHoursEnd`
(default 6 and 0), `-ShutdownAt` (default `01:30`, PC clock; `''` for none), `-LockInput`, `-KeepBluetooth`, `-AllowRemovableStorage`, `-Reboot`, `-WhatIf`,
`-FromSavedState` (every setting not on the command line is taken from the previous install in `state.json`: browser, volumes,
MeshAgent service, active hours, nightly shutdown, input lock, Bluetooth and storage choices. The updater and the one-time
MeshCentral command use it. A PC without a previous install refuses it and changes nothing).

The production ScreensPizza address is not written anywhere in this repository, so the kit has no default for `-ApiBase`.

1. **Checks first.** Admin rights, 64-bit PowerShell, https URL, browser installed, MeshAgent service running.
   If MeshAgent is missing or stopped and `-LockInput` was asked for, the script stops before changing anything.
2. **Kiosk user.** Local standard user, 32 random characters as password, never expires. The password is not written to any file or log.
3. **Automatic logon.** The password is stored as the LSA secret `DefaultPassword` with `LsaStorePrivateData`.
   This is the method Microsoft documents and Sysinternals Autologon uses. No plaintext `DefaultPassword` in the registry.
4. **Shell.** The kiosk user gets a custom shell instead of Explorer. No desktop, taskbar or Start menu exists in that session.
5. **Browser.** A watchdog starts the browser in kiosk mode on the station URL and restarts it within about 2 seconds if its window is gone. When its window does not fill the monitor it first puts the window back in place, and restarts the browser only if that does not help, with limits (see "Kiosk shell" below). It gives the keyboard focus back to the browser within about 4 seconds.
6. **Browser policies** for Edge and Chrome (both are written, machine level).
7. **Machine policies.** Power button, sleep button and lid do nothing. No sleep, no display off, no hibernate, no screen saver,
   no lock screen, no fast user switching, no toasts, no first-logon privacy screen, Windows Update active hours.
8. **Scheduled tasks.** `\StationKiosk\Volume` runs every minute in the kiosk session. `\StationKiosk\MeshGuard` runs as SYSTEM every 5 minutes and starts the MeshAgent service if it is stopped. `\StationKiosk\Updater` runs as SYSTEM 2 minutes after startup and then every hour (see "Kit updates"). `\StationKiosk\NightlyShutdown` shuts the PC down every day at `-ShutdownAt` (default `01:30`) in the PC's own clock, with a 60-second warning so the browser closes and leaves the call cleanly. It does not catch up: a PC that was off at that time does not shut down when it is switched on. Staff switch the PC on with the power button (a short press on a PC that is off always starts it). `-ShutdownAt ''` removes the task.
9. **Input lock, last, and only with `-LockInput`.** By default local input is left working. With the switch: only if every earlier step worked and MeshAgent is still running. The restore record is saved to `state.json` before the first device is disabled.
10. **Local facts endpoint.** A URL reservation (`netsh http add urlacl url=http://127.0.0.1:47613/ user=<PC>\<kiosk user>`) so the watchdog, which runs as the limited kiosk user, may serve facts to the station page. The browser policy `LocalNetworkAccessAllowedForUrls` = station origin (Edge and Chrome) so the page reads them without a prompt. Both are in the restore record and removed by the uninstall.
11. **Watchdog restart.** When `Watchdog.ps1` changed and there is no `-Reboot`, the running watchdog is stopped. The kiosk shell starts the new one within a minute; the browser and the call keep running.
12. **Summary.** A reboot is needed after a first install (`-Reboot` does it). A re-run on an installed PC works without one.

## Mechanism choices

### Kiosk shell: per-user custom shell (chosen)

| Option | Works on Pro | Why not / why |
| --- | --- | --- |
| Shell Launcher | No. Microsoft lists Enterprise, Education and IoT Enterprise only. | Not available. |
| Assigned Access single-app kiosk with Edge | Yes | Windows restarts Edge by itself and blocks more hotkeys. But it only supports Edge, its configuration from a SYSTEM script goes through the MDM bridge, and we could not test how the volume task and the camera policies behave inside it. With all local input dead its extra hotkey blocking adds little. |
| **Per-user custom shell** (policy "Custom User Interface", value `Shell` under `HKCU\Software\Microsoft\Windows\CurrentVersion\Policies\System`) | Yes | Same mechanism for Edge and Chrome. Plain registry, easy to inspect and undo from MeshCentral. Admin accounts keep the normal desktop. We must restart the browser ourselves, so the kit has a watchdog and a second task that restarts the watchdog. |

The shell is `StationKioskTick.exe ... stay`. It is a windowless program, so no console window ever shows on the screen.
It sets the volume, starts `Watchdog.ps1` hidden, and repeats every 60 seconds. The watchdog checks every 2 seconds
that a browser window exists in the session. If not, it kills leftover browser processes and starts the browser again
(each launch is given 20 seconds to show its window). After more than 4 launches in 10 minutes, launches are at least
5 minutes apart. A watchdog that starts on a PC that has been up for more than 10 minutes waits a random 0 to 60 seconds
before its first launch, so watchdogs restarted together do not all rejoin the call at once; after a cold boot it launches at once.
Two guards run in the same loop, because the station page reports "Screen covered" in both cases (a third, page health, is below):

- **Full screen.** If the browser window does not exactly cover its monitor for 10 seconds (minimized, out of full screen, an old window size, a resolution change), the watchdog first fixes it in place: it restores the window and moves it over the whole monitor, at most once every 30 seconds. The browser is restarted only if the window is still wrong 15 seconds after such a repair, and only when all of these hold:
  - a real monitor has been there for 60 seconds. Windows reporting no monitor, or a monitor of 1024x768 or smaller when the last monitor the window covered was larger, counts as no monitor (switched off, unplugged): no restart, one log line when that starts and one when the monitor is back;
  - the station has had fewer than 2 such restarts in the last hour and fewer than 6 today. The times are kept in `status\watchdog-restarts.json`, so a watchdog restart or a reboot does not reset the caps;
  - the window is still wrong after a random wait of 0 to 180 seconds, so stations that went wrong together (monitors switched on at opening) do not all rejoin the call at the same moment.

  A restart first asks the browser windows to close and waits up to 6 seconds, so the page can leave the call cleanly; whatever is still running after that is killed.
- **Focus.** A browser started from a background script is often not given the keyboard focus. After 4 seconds without it, the watchdog hands the focus to the browser window.
- **Page health** (kit 2026.12.16.1). A page that is still on screen but frozen, out of its call or without a live camera is what a
  manager used to fix by closing the browser remotely. Every 10 seconds the watchdog reads `status\page.json` (the page's reports,
  below) and restarts the browser when one of these holds:
  - **silent:** no report for 3 minutes, counted from the last report, the browser launch or the start of the local listener, whichever
    is latest (a page that never reported since the launch counts). Only when the facts listener is up and some page has reported on
    this PC before (no `page.json` at all: nothing is done, so a PC where the page cannot reach 127.0.0.1 is not restarted for that);
  - **stuck:** every report for 5 minutes said not in the call, or in the call without a live camera, and a heartbeat was accepted by
    ScreensPizza in the last 2 minutes (the PC's internet works, so a restart can help; without it nothing is done). A page that does
    not say (an older page, `null`) never counts; nor does a camera the manager switched off, a station whose link is invalid or
    registered to another device, or a PC with no camera at all (the page sends `null` for those).

  Never within 5 minutes after any browser launch, and only while a browser window exists. The restart shares the full-screen
  guard's caps and record (2 an hour, 6 a calendar day, `status\watchdog-restarts.json`), waits a random 0 to 60 seconds and is
  re-decided after the wait (cancelled if the page recovered), and uses the same graceful close. One log line gives the reason
  (`page health: ...`), one says when a cap held it (`page health: restart skipped: cap reached ...`).

Every event is written to `status\watchdog.log`; the test script summarises the last 24 hours.
After a reboot the automatic logon brings everything back. Sleep is disabled, so there is no resume case.

### Browser flags

- Edge: `--app=<url> --start-fullscreen --no-first-run --no-default-browser-check --hide-crash-restore-bubble`. Edge's own kiosk mode (`--kiosk --edge-kiosk-type=fullscreen`) is deliberately not used: it is an InPrivate session, which forgets the station page's device secret on every restart, and the link then refuses this PC as "another device". The app window runs on the kiosk user's normal profile, so the secret persists. These are Chromium switches, not from the Edge kiosk documentation: confirm on the pilot that the window opens full screen, and that after a reboot the station connects without "registered to another device".
- Never clear the kiosk user's browser data or delete its profile. If that happens, use "Allow a new device" for that station in the dashboard.
- Chrome: `--kiosk --no-first-run --no-default-browser-check --hide-crash-restore-bubble <url>`. Names taken from `chrome/common/chrome_switches.h` in the Chromium source. Google has no official page for them that we could find.

### Browser policies (HKLM, `SOFTWARE\Policies\Microsoft\Edge` and `SOFTWARE\Policies\Google\Chrome`)

The origin (`https://<dashboard-host>`) is derived from `-StationUrl`.

| Need | Policy |
| --- | --- |
| Camera without a prompt | `VideoCaptureAllowedUrls` = origin |
| Microphone without a prompt | `AudioCaptureAllowedUrls` = origin |
| Autoplay with sound | `AutoplayAllowlist` = origin, `AutoplayAllowed` = 1 |
| No first run | Edge `HideFirstRunExperience` = 1, plus `--no-first-run` |
| No restore bubble | Edge `HideRestoreDialogEnabled` = 1; Chrome `--hide-crash-restore-bubble` |
| No translate, no password manager | `TranslateEnabled` = 0, `PasswordManagerEnabled` = 0 |
| No notifications, no location | `DefaultNotificationsSetting` = 2, `DefaultGeolocationSetting` = 2 |
| No DevTools | `DeveloperToolsAvailability` = 2 |
| No printing, no downloads | `PrintingEnabled` = 0, `DownloadRestrictions` = 3 |
| No sign-in, sync, default-browser prompt, guest, extra profiles | `BrowserSignin` = 0, `SyncDisabled` = 1, `DefaultBrowserSettingEnabled` = 0, `BrowserGuestModeEnabled` = 0, Edge `BrowserAddProfileEnabled` = 0, Chrome `BrowserAddPersonEnabled` = 0 |
| No background processes | `BackgroundModeEnabled` = 0, Edge `StartupBoostEnabled` = 0 (Microsoft says to turn both off for kiosk mode) |
| Less Edge chrome | `ShowRecommendationsEnabled`, `UserFeedbackAllowed`, `EdgeShoppingAssistantEnabled`, `HubsSidebarEnabled`, `PersonalizationReportingEnabled` = 0 |
| Chrome promotions and metrics | `PromotionsEnabled` = 0, `MetricsReportingEnabled` = 0 |

Browser updates are left on. No relaunch notification policy is set, so the browsers do not force a restart prompt.
A new browser version takes effect at the next browser start. Reboot stations from MeshCentral now and then.

Edge policy names and values were checked on the per-policy pages of Microsoft Learn. Chrome policy names were checked
in the Chromium policy definitions (`components/policy/resources/templates/policy_definitions`).

### Automatic logon

Chosen: LSA secret through P/Invoke of `LsaOpenPolicy` and `LsaStorePrivateData` (Microsoft Learn, "Protecting the
Automatic Logon Password"). It is about 60 lines of inline C#, no download. Winlogon values set: `AutoAdminLogon` = 1,
`DefaultUserName`, `DefaultDomainName` (the computer name). `DefaultPassword` and `AutoLogonCount` are deleted if present.

Trade-off: an LSA secret can still be read by someone with administrator rights on that PC. It is not readable by standard users.
Microsoft notes two cases where automatic logon does not work: a logon banner policy, and Exchange ActiveSync password restrictions.

### Input lock

Three layers:

1. **Device installation restriction** (policy "Prevent installation of devices using drivers that match these device setup classes",
   with "also apply to matching devices that are already installed"). Registry: `HKLM\SOFTWARE\Policies\Microsoft\Windows\DeviceInstall\Restrictions`,
   values `DenyDeviceClasses` = 1, `DenyDeviceClassesRetroactive` = 1, and the list key `DenyDeviceClasses`. Supported on Pro.
   Blocked classes:
   - Keyboard `{4d36e96b-e325-11ce-bfc1-08002be10318}`
   - Mouse `{4d36e96f-e325-11ce-bfc1-08002be10318}` (includes touchpads)
   - HIDClass `{745a17a0-74d3-11d0-b6fe-00a0c90f57da}` (touchscreens, pens, game pads, media keys, the HID half of every USB or Bluetooth keyboard and mouse)
   - Bluetooth `{e0cbf06c-cd8b-4647-bb8a-263b43f0f974}` unless `-KeepBluetooth`
2. **Disable what is present now** with `Disable-PnpDevice` (fallback `pnputil /disable-device`). Devices on the `ROOT`, `SWD` and
   `TERMINPUT_BUS` (Remote Desktop) enumerators are skipped. Every instance ID is written to `state.json` first.
3. **PS/2**: service `i8042prt` start type 4 (disabled). Takes effect at the next boot.

Also: `TurnOffTouchInput` policy, and removable storage `Deny_All` (unless `-AllowRemovableStorage`).

**Why HIDClass is blocked, and what it costs.** A USB keyboard is two devices: a "USB Input Device" in class HIDClass and a child in class Keyboard.
Blocking only Keyboard and Mouse would leave touchscreens, pens and other HID input alive. So HIDClass is blocked too.
USB speakerphones and some webcams are composite devices. Their audio function (class MEDIA), camera function (class Camera or Image)
and the USB composite parent (class USB) are separate device nodes in classes we do not block. Network adapters (class Net) are not touched.
What stops working is the HID function of those devices: the volume, mute and call buttons on a speakerphone no longer reach Windows.
That is wanted here. Two limits: a mute button that works inside the device's own hardware still works, and a device that needs its
HID function for audio itself would break. Check the real hardware on the pilot PC.

**MeshCentral remote input.** The MeshAgent KVM code injects keyboard and mouse with the Win32 `SendInput` call
(`meshcore/KVM/Windows/input.c` in the MeshAgent repository) and Ctrl+Alt+Del with `SendSAS` (`kvm.c`, which also sets
`SoftwareSASGeneration`). `SendInput` puts events into the session input stream. It does not use a keyboard or mouse device.
Confidence that remote input keeps working with all physical input devices disabled: high for the mechanism, but untested here.
It is item 1 of the pilot checklist. One known side effect, not from documentation: Windows may hide the mouse pointer when no
mouse device exists. Remote clicks still work.

### Audio

`StationKioskTick.exe` uses the Core Audio COM interfaces (`IMMDeviceEnumerator`, `IAudioEndpointVolume`).
It sets the default playback device (console and communications roles) to `-Volume`, unmutes it, and unmutes the default microphone.
With `-MicVolume` it also holds the microphone at that level.
The kiosk user's `UserDuckingPreference` is set to 3 ("Do nothing"): by default Windows lowers every other sound by 80 % while a call has the microphone open, which made the manager's voice quiet in the store.
It runs at logon, every 60 seconds as the shell, and every minute from the `\StationKiosk\Volume` task.
It writes `status\volume.json`, which the test script reads.

### Windows Update

Active hours policy is set (default 06:00 to 00:00, the 18 hour maximum). Windows will only restart for updates outside that window.
After a restart the PC logs on by itself and shows the page again.
"No auto-restart with logged on users" is **not** set. Reason: Microsoft's policy text says it only applies to scheduled
installations, and that active hours have no effect when it is enabled. With a user always logged on, updates would never finish.

### Not neutralised by a dedicated setting

- **On-screen keyboard and Ease of Access button on the logon screen.** There is no supported policy to remove them. The common trick
  (an Image File Execution Options debugger for `osk.exe` / `utilman.exe`) looks like a known attack and may be flagged by antivirus, so it is not used.
  They can only be reached with a working input device, and the PC never stops at the logon screen.
- **Ctrl+Alt+Del screen.** Task Manager, lock, change password and sign out are removed for the kiosk user. The screen itself cannot be removed. It needs a keyboard.

### USB display hubs (kit 2026.12.24.2 and later; 2026.12.24.1 logged an error each minute and started none)

Some stations drive a monitor through a USB display hub (Win USB Display, DisplayLink, InstantView / Silicon Motion, ...). Those
wake their monitor from a program in the PC's shared Startup folder or the machine-wide Run list, which Windows' normal desktop
starts at sign-in and the kiosk shell does not: the hub's monitor stayed dark, and Windows used its one-monitor layout (with its
own orientation). The watchdog starts the display-hub programs it finds there, matched by name or path
(`win usb display`, `displaylink`, `instantview`, `silicon motion`, `usb display`, `mct usb`), at start and every minute, and
again if one stops; one already running in the session is left alone. Nothing else listed there is started.

### Monitor choice (one monitor, the other, or both)

A manager picks **Monitor** in a station's sliders panel on the Screens page: *Monitor 1*, *Monitor 2* or *Both (same picture)*.
The station page saves the choice and puts it at the end of its window title (`[display=1]`, `[display=2]`, `[display=both]`).
The watchdog reads it every 2 s. No server is involved.

- **Both:** Windows *Duplicate*, and any media window is closed.
- **1 or 2:**
  - Windows *Extend*.
  - The station window is moved over the chosen monitor. Monitor 1 is the Windows main display; the others are numbered left to right.
  - A second, muted app window, `<station url>?display=media` titled `Station media [station-media]`, is opened on the other monitor and made full screen with F11. It shows only the station's media library item, or the background logo when there is none.
  - The media window gets its media from the station page inside the same browser (BroadcastChannel and the media cache). It never joins the call and never uses the link.
- **No choice made:** nothing changes (the behaviour before this feature).
- **How the mode is set (kit 2026.12.16.2 and later):** with Windows' own `SetDisplayConfig` call (what Win+P does), silently.
  `DisplaySwitch.exe`, used before, opens Windows' **Project** panel on newer Windows 11 builds; on a kiosk nothing can close it,
  and while it holds the focus the station page counts itself covered (not present). The watchdog closes such a panel left open
  by an older kit, at start and before each change.
- **Orientation in duplicate (kit 2026.12.16.3 and later):** Windows keeps separate display settings for extend and for duplicate,
  so monitors turned to portrait while extended came back landscape in duplicate. While extended, the watchdog notes each display's
  orientation (`status\monitor-orientation.json`); after switching to duplicate it turns each display to that orientation, saved by
  Windows for duplicate (at most once per 30 s; needed once per PC).
- **What Windows shows decides:** duplicate shows as one monitor, extend as several. The watchdog compares that with the choice
  every 2 s, so a mode changed by hand (Win+P) is put back to the manager's choice.
- **Limits:**
  - A mode change is tried at most every 30 seconds, and only while Windows does not show the chosen mode; after 3 tries in a
    row that did not take (one monitor plugged in, or a display that cannot duplicate), every 10 minutes.
  - A window is moved at most once per 10 s.
  - The media window is opened at most once per minute.
- **Station window, not just the browser:** with two windows open, the watchdog finds the station window by its title. It judges full screen and gives focus to that window only. If only the media window is left, it closes it, so the station window is started again.
- **Chrome `--kiosk` installs** have one window only: no media window there.

Not verified on two-monitor station hardware yet: test on one pilot PC with two monitors first.

### Facts for the station page (http://127.0.0.1:47613/)

The watchdog serves measured facts about the PC to the station page, on this PC only (`127.0.0.1`). It runs on its own threads
inside the watchdog: if it cannot start (for example the URL reservation is missing) it writes one line to `status\watchdog.log`
and everything else keeps working.

- `GET /facts` returns, refreshed once a second:
  - `kit`: the kit version.
  - `display.front`: the station window (not the `[station-media]` window) has the focus.
  - `display.fullscreen`: that window exactly covers its monitor (the same test as the full-screen guard).
  - `display.monitors`: the number of monitors Windows reports.
  - `display.displayOn`: Windows' console display state (off, on, dimmed counts as on). `null` until Windows has said.
  - `speakers`: every active playback device, with its name (the same name the browser shows), whether it is the Windows default, mute, volume level 0 to 100, and `peak`, the loudest level the device played in the last 2 seconds (sampled about 11 times a second).
  - `mic`: the default recording device, with name, mute, `peak` (raw, before the browser's processing) and `zeroFor`, how many seconds its level has been exactly zero without a break (a dead microphone).
- `POST /page` with `{ "managers": <n>, "at": "<time>", "inCall": <bool|null>, "cameraLive": <bool|null> }`: the station page says how many managers are connected (every 10 s and on change), whether it is in its station's LiveKit room (connected), and whether its own published camera track is live (`readyState` live, not muted, enabled; `null` out of the call or when not expected). Missing values are read as `null` (an older page). The watchdog writes it to `status\page.json`. The updater reads it to know whether the station is idle; the page-health guard reads it too.
- Every answer carries `Access-Control-Allow-Origin: <station origin>` and `Access-Control-Allow-Private-Network: true`. A request from any other web origin gets 403. `POST /page` needs the station origin; `GET /facts` also answers local programs without an origin (the test script uses that).

### Heartbeat

Every 60 seconds (the first one 5 to 60 seconds after the watchdog starts, at random) the watchdog sends
`POST https://<screens-api-host>/api/kiosk/heartbeat` with the station key (the last part of the station URL), the kit version,
the facts above and the updater's state. The facts sent also carry `page` (kit 2026.12.16.1), the page-health guard's view:
`{ "state": "ok|not_in_call|camera_off|silent|unknown", "since", "at", "receivedAt", "managers", "inCall", "cameraLive",
"lastRestart": { "at", "reason" } | null }` (about 300 bytes; `GET /facts` does not include it). No extra request.
The result goes to `status\heartbeat.json`; a change of result goes to `status\watchdog.log`.
ScreensPizza shows it in the **Stations kit** list (below).

### Clock (kit 2026.12.31.2 and later)

A station PC is in no domain, so Windows starts its time service only now and then, and the PCs are shut down every
night. Measured on 2026-12-31: the service stopped (or disabled) on 7 of 12 stations, clocks 30 s to 17 minutes behind.
Every row a station reports carries its clock, so a manager's face and the station's "video received" did not line up
and that time was not counted.

The guard task (every 5 minutes, SYSTEM) sets the `w32time` service to automatic start, starts it when it is stopped,
gives it `time.windows.com` when it has no time server, and asks for a resync once an hour (`status\clock.json` holds the
last time; what it did is in `meshguard.log`, lines starting `clock:`). The server also corrects a clock the page measured
as 5 s or more off (before: only above 60 s).

### Wi-Fi (kit 2026.12.31.1 and later)

Stations on Wi-Fi lose their link for seconds at a time (Store 20 on 2026-12-25: 25 drops "by the driver" in a
day with 91 % signal and a single access point; Store 27 on 2026-12-29), and each drop takes the station out of
its call. The SYSTEM guard task (`\StationKiosk\MeshGuard`, every 5 minutes) now also looks after the Wi-Fi.

**Facts.** It writes `status\wifi.json`, which the watchdog sends with the heartbeat as `facts.wifi`:

| Field | Meaning |
|---|---|
| `wifi`, `wired` | A wireless / a wired adapter is up. |
| `adapter`, `driver` | The wireless adapter and its driver version. |
| `ssid`, `signal`, `band`, `channel`, `rate` | From `netsh wlan show interfaces` (signal in percent, rate in Mbps). Null where Windows refuses it. |
| `powerSave` | Windows may switch the adapter off to save power. |
| `drops1h`, `drops24h` | Times the link was lost: WLAN-AutoConfig event 8003, plus security handshakes that had to start over (11010 without an 11005). |
| `asked`, `hardened` | ScreensPizza names this station for hardening; the settings below were changed. |

**Hardening.** Only for a station ScreensPizza names: the heartbeat's answer carries `wifi_harden`
(`config/kiosk.php` `wifi_harden_stores`, env `KIOSK_WIFI_HARDEN_STORES`: store numbers, comma separated, `*` for
all; by default Store 20 and Store 27). The watchdog keeps the answer in `status\server.json`. On a named
station, once, and never while a manager is connected (each change restarts the adapter for a few seconds):

- Windows may no longer switch the adapter off to save power;
- every "Roam..." advanced property goes to its lowest setting (or Disabled where there is no "Lowest");
- "Preferred Band" goes to "No Preference" where the driver has that value.

The values found are kept in `wifi-hardening.json` (kit folder) and every change is written to `wifi.log`. A
station that is no longer named puts its settings back at the next run. Nothing here can fix a weak signal
or a bad access point: the facts show those, a cable fixes them.

## Kit updates

Stations update themselves. Nobody has to touch a station for a new kit version after the one-time command below.

### How an update reaches a station

1. HQ signs a new release (next section) and deploys ScreensPizza. ScreensPizza then serves `GET /api/kiosk/release`
   (version, sha256 and signature) and `GET /api/kiosk/release/installer` (the installer).
2. On each station the `\StationKiosk\Updater` task (SYSTEM) asks for the release 2 minutes after startup and then every hour.
3. It does nothing when the release is not newer than the installed kit.
4. It downloads the installer and checks two things: the sha256 of the bytes, and the signature over
   `stationkiosk|<version>|<sha256>` with the public key built into the kit. If either fails it logs it, reports
   `verify_failed` and changes nothing. Only someone with the private key can make a release a station accepts.
5. It installs only when the station is idle: the station page reported 0 managers connected in the last 30 seconds, or the page has not
   reported for 5 minutes, or the PC started less than 10 minutes ago. Otherwise it waits up to 25 minutes and tries again the next hour.
6. Install: the current kit is kept as `previous\Install-StationKiosk.ps1`, the new installer runs with `-FromSavedState`
   (same URL, same settings, no reboot), and the watchdog is restarted. The browser keeps running.
7. If no heartbeat from a watchdog of the new version is seen within 10 minutes, the updater runs the previous installer again
   (rollback), reports `rolled_back` and does not try that version again for 24 hours.

Everything is logged in `C:\ProgramData\StationKiosk\status\updater.log`. The state (`ok`, `applying`, `rolled_back`,
`verify_failed`, `error`) and a note travel with every heartbeat.

### Releasing a new kit version

1. Change the kit. Raise `$KIT_VERSION` at the top of `Install-StationKiosk.ps1` (`YYYY.MM.DD.N`, higher than the last release:
   stations only take a higher version).
2. On the HQ PC that holds the private key, from the repository root:
   ```
   powershell.exe -NoProfile -ExecutionPolicy Bypass -File kiosk\Sign-KioskRelease.ps1 -PrivateKeyPath "<path to kit-signing-private.xml>"
   ```
   It refuses an installer that does not parse or is not plain ASCII, and a key that does not match the public key in the kit.
   It writes `kiosk\releases\Install-StationKiosk.ps1` and `kiosk\releases\current.json`. The private key is only read; never copy it into a repository.
3. Commit `kiosk\releases\` with the change and deploy ScreensPizza. Within about an hour every idle station installs it.
4. Watch the **Stations kit** list: the kit version column fills in, and the updater column shows any `rolled_back` or `verify_failed`.

The current release is **2026.12.31.2**, sha256 `4fe204c33cc4f2bff8ded3d63701ba97ce592d9a376ed53530dc1687d1da266e`.

### One-time MeshCentral command (stations that have an older kit)

Stations installed before the self-updating kit have no updater yet. Run this once on the whole station device group:
**My Devices**, select the stations, **Group Action**, **Run commands**, **Windows Command Prompt**, **Run as agent**, and paste
(one line; replace `<screens-api-host>` with the ScreensPizza host):

```
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$ErrorActionPreference='Stop'; [Net.ServicePointManager]::SecurityProtocol=[Net.SecurityProtocolType]::Tls12; $a='https://<screens-api-host>'; $f=Join-Path $env:ProgramData 'StationKiosk\Install-StationKiosk.download.ps1'; (New-Object Net.WebClient).DownloadFile($a+'/api/kiosk/release/installer',$f); if((Get-FileHash -LiteralPath $f -Algorithm SHA256).Hash -ne '4fe204c33cc4f2bff8ded3d63701ba97ce592d9a376ed53530dc1687d1da266e'){Remove-Item -LiteralPath $f -Force; Write-Output 'StationKiosk: installer sha256 mismatch, nothing changed'; exit 9}; & $f -ApiBase $a -FromSavedState; $c=$LASTEXITCODE; Remove-Item -LiteralPath $f -Force; exit $c"
```

What it does: downloads the released installer, checks it against the sha256 written in the command (the release above),
and runs it with the station's saved settings (`state.json`: URL, browser, volumes, input lock ...) plus the API base.
No file upload, no reboot: the new watchdog starts within a minute and the first heartbeat follows.

- Choose **Windows Command Prompt**, not PowerShell: in a PowerShell box the `$` signs would be read too early.
- Exit code 9: the server serves a different installer than the pinned one (a newer release went out). Put the sha256 from
  `kiosk\releases\current.json` into the command and run it again.
- Exit code 2: the PC has no previous install (no `state.json`) or the API base is not https. Nothing was changed.
- Running it again on a station that already has the new kit is harmless.

### Stations kit list

In the dashboard, Screen Project monitoring, HQ only. One row per station, problems first: not linked, old kit, not reporting
(no heartbeat for 3 minutes), outdated, fine. Columns: store, station, linked, kit version, last seen, screen (front, full screen,
monitors), page (OK, not in call since, camera off since, page silent since, unknown for older kits, and the last page or
full-screen restart), speaker (name, level, muted), microphone, updater state. A station that never ran the one-time command shows no kit version.

## Edition notes

- Designed for Windows 10/11 **Pro**. Nothing in the kit needs Enterprise or Education.
- Shell Launcher (not used) needs Enterprise, Education or IoT Enterprise.
- `NoLockScreen` is written, but we could not confirm it is honoured on Pro. It only matters if the session locks, and locking is disabled separately.
- `DisableWindowsConsumerFeatures` may be ignored on Pro. It is harmless.
- Windows Home is not supported (the script warns).

## Rollout

Copy the three scripts to a folder on the station, for example `C:\StationKit`. All commands run as SYSTEM through MeshCentral.

### One pilot PC

Use the device's **Terminal** tab in MeshCentral (admin shell), or `meshctrl shell --id '<device-id>' --powershell`.

1. Upload the three scripts with the device's **Files** tab to `C:\StationKit`.
2. Dry run. Nothing changes:
   ```
   powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\StationKit\Install-StationKiosk.ps1 -StationUrl "https://<dashboard-host>/en/station/<key>" -ApiBase "https://<screens-api-host>" -WhatIf
   ```
3. Install (local input stays working: the lock is opt-in), then reboot:
   ```
   powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\StationKit\Install-StationKiosk.ps1 -StationUrl "https://<dashboard-host>/en/station/<key>" -ApiBase "https://<screens-api-host>" -Reboot
   ```
4. After the reboot, watch through MeshCentral remote desktop. The page must be full screen, camera and microphone live, sound playing, no prompt.
5. Run the test. The input lock shows as a WARN (not applied), everything else should PASS:
   ```
   powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\StationKit\Test-StationKiosk.ps1
   ```
6. Optional, later: to also kill local input, have someone on site, run the install again with `-LockInput -Reboot`, and confirm at once that MeshCentral remote keyboard and mouse still work. Until then a keyboard on site can still close or cover the page (Alt+F4, a new browser window); the watchdog reopens the browser within seconds and the station page reports itself hidden, so it shows in the report, but it is not prevented.
7. After the reboot run the test again. Everything should PASS. Then go through "Pilot checklist" below.

### Updating PCs that already have the kit

Stations with the self-updating kit update themselves (see "Kit updates"). Stations with an older kit need the one-time
MeshCentral command in "Kit updates" once; after that, nothing.

The manual way still works: upload the new `Install-StationKiosk.ps1` to `C:\StationKit` and run
`powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\StationKit\Install-StationKiosk.ps1 -FromSavedState -ApiBase https://<screens-api-host>`
(`-ApiBase` only the first time). The station URL, the kiosk user, the settings and the device binding are kept. A PC that never had the kit refuses the command and changes nothing.

### All PCs (first install)

Each station has its own URL, so the install command differs per PC. Use `meshctrl` with a list. `meshctrl.js` ships with the server
(`node_modules/meshcentral/meshctrl.js`). Device IDs come from `ListDevices`.

```powershell
# stations.csv has two columns: deviceid,url   (keep this file private: it holds every station key)
$login = @('--url', 'wss://<mesh-server>', '--loginuser', '<hq-admin>', '--loginpass', '<password>')
Import-Csv .\stations.csv | ForEach-Object {
    node meshctrl.js runcommand --id $_.deviceid --run 'cmd /c if not exist C:\StationKit mkdir C:\StationKit' --reply @login
    foreach ($f in 'Install-StationKiosk.ps1', 'Uninstall-StationKiosk.ps1', 'Test-StationKiosk.ps1') {
        node meshctrl.js upload --id $_.deviceid --file ".\$f" --target 'C:\StationKit' @login
    }
    node meshctrl.js runcommand --id $_.deviceid --reply @login --run "powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\StationKit\Install-StationKiosk.ps1 -StationUrl $($_.url) -ApiBase https://<screens-api-host> -Reboot"
}
```

Add `--token <code>` to `$login` if the admin account uses 2FA. `--reply` returns the script output.
Commands and their options used here (`ListDevices`, `Upload --id --file --target`, `RunCommand --id --run --powershell --reply`, `Shell`) were checked in `meshctrl.js`.
Not checked: whether `upload` creates a missing target folder (hence the `mkdir` line), and how long `--reply` waits.

Commands that are the same for every PC (the test, the uninstall) can be pushed to a whole device group from the web UI:

1. **My Devices**. Tick the checkboxes of the devices (or select all in the group).
2. **Group Action** button, then **Upload files** to push the scripts to `C:\StationKit`.
3. **Group Action**, then **Run commands**. Choose **Windows Command Prompt**, **Run as agent**, and paste the command line.

The group "Run commands" dialog does not show the output. Use `meshctrl runcommand --reply` or read `C:\ProgramData\StationKiosk\install.log` when you need it.

The run-command text can end up in the MeshCentral event log. Treat that log as containing station URLs.

After the rollout, **issue new station keys**. Staff already know the old URLs. The kiosk cannot stop a known URL from being opened on a phone.
That has to be solved in the dashboard (rotate keys, bind a key to one device, alert on a second concurrent session).

## Pilot checklist (risks to test before all stores)

1. MeshCentral remote desktop: keyboard and mouse still work after the input lock and a reboot. Ctrl+Alt+Del from MeshCentral too.
2. The PC is online in MeshCentral after two reboots in a row, and after a power cut (pull the plug).
3. `StationKioskTick.exe` compiles on the PC (`install.log` says "Compiled"). This C# has never been compiled before the pilot.
4. Automatic logon works on a cold boot. No privacy or "finish setting up" screens on the first logon of the new user.
5. Camera, microphone and sound work in kiosk mode without any prompt. Then reboot twice and confirm the station reconnects by itself each time (its device secret must survive a restart).
6. The exact webcam and speakerphone still work after the HIDClass block and a reboot. Unplug and replug them, and move them to another USB port.
7. Plug in a USB keyboard, a USB mouse, a wireless dongle, a Bluetooth keyboard if the PC has Bluetooth, and a USB stick. Nothing must work. Try the PS/2 ports if present.
8. Press the power button briefly, press the sleep key, close the lid on a laptop. Nothing must happen.
9. Kill the browser from the MeshCentral terminal (`taskkill /im msedge.exe /f`). The page must be back within seconds. Kill `powershell.exe` of the kiosk user: the watchdog must be back within about a minute.
10. Mute the speaker or change the volume through MeshCentral remote desktop tools or the device's own buttons. It must return to the target within a minute.
11. Leave it running for 24 hours. No sleep, no blank display, no toast, no update prompt on screen.
12. `Uninstall-StationKiosk.ps1 -InputOnly -Reboot` gives input back. A second install locks it again. A full uninstall with `-RemoveUser` leaves a normal PC.
13. If antivirus or AppLocker / WDAC is in use: the in-memory C# compile (`Add-Type`) and the hidden PowerShell watchdog must be allowed.
14. Facts and updates: `Test-StationKiosk.ps1` shows PASS for the URL reservation, the facts endpoint, the kit version and a heartbeat in the last 3 minutes. Open `edge://policy` (or `chrome://policy`) and check `LocalNetworkAccessAllowedForUrls`. Play sound in a call and confirm the speaker `peak` rises in the facts; switch the monitor off and see whether `displayOn` turns false. Publish a test release with a higher version and watch `status\updater.log` install it while no manager is connected.

## Recovery

- **PC reachable in MeshCentral.** Run `Uninstall-StationKiosk.ps1 -InputOnly -Reboot` to give input back, or the full uninstall
  (add `-RemoveUser` to delete the kiosk account). Both work as SYSTEM from the terminal or "Run commands".
- **`state.json` lost.** The uninstall script falls back to an emergency unlock: it removes the device restrictions and enables all disabled input devices. It does not remove the user or other policies.
- **PC not reachable in MeshCentral.** Check power and network on site first. The `MeshGuard` task restarts a stopped agent service every 5 minutes, but it cannot fix a network problem.
  If it stays offline, someone must go on site:
  - The input lock is a Windows setting. Keyboards work in the BIOS/UEFI and in the Windows Recovery Environment.
  - Boot the recovery environment (Windows starts it after repeated failed boots, or boot from installation media) and use **System Restore**.
    The installer tries to create a restore point before the input lock. This only exists if System Restore was enabled on the PC; the log says so.
  - If there is no restore point: reset or reinstall Windows, reinstall the MeshAgent, run the kit again.
- Keep one known-good USB installation stick and the BIOS password at HQ, not in the store.

## What a determined person on site can still do

| Action | Stopped by the kit | Seen by the station page or backend |
| --- | --- | --- |
| Cut power, pull the plug, hold the power button for several seconds (hardware forced off) | No | Yes. The station goes offline. |
| Unplug or block the network | No | Yes. The station goes offline. |
| Unplug the speaker, turn its own volume knob down, press a hardware mute | No | Yes, if the page's "is my sound audible in the room" check hears nothing. |
| Unplug or cover the camera, unplug the microphone | No | Camera or microphone loss is visible to the page; the sound check also fails without a microphone. |
| Turn the monitor off, switch its input, unplug the video cable, cover the screen | No | Partly. Windows usually cannot tell, so the page still believes it is shown. Only a camera view of the screen would catch it. |
| Plug in a keyboard, mouse, touch device or USB stick | Yes | Not applicable |
| Boot from a USB stick, enter the BIOS, change the boot order | No, unless the BIOS has a password and USB boot is off | The station goes offline while it is booted elsewhere. |
| Reset or reinstall Windows from the recovery environment | No | The station and the MeshAgent go offline for good. |
| Open the secret URL on another device | No | Only if the dashboard detects a second session for the key. |

Also outside this kit:

- Lock the BIOS/UEFI with a password, disable USB and network boot, set "restore power after AC loss" to on.
- If store managers know a local Windows administrator password, change it. The kit does not touch other accounts, Remote Desktop, file sharing or WinRM.
- Physical measures (locked enclosure, covered ports) are the only answer to cables and buttons.

## MeshCentral: remove store managers' access

Do this as a full server administrator. Menu and button names below were read from the MeshCentral web UI source
(`views/default.handlebars`, master branch). They can differ in older versions.

`meshctrl` general form (all options checked in `meshctrl.js`):

```
node node_modules/meshcentral/meshctrl.js <Command> --url wss://<mesh-server> --loginuser <hq-admin> --loginpass <password> [--token <2fa-code>]
```

### 1. List who has rights on the station device groups

Web UI: **My Devices**, click the name of the device group. The group page has a table **User Authorizations**. It lists every user and user group with rights on the group.

```
meshctrl ListDeviceGroups --json
meshctrl ListUsersOfDeviceGroup --id '<group-id>'
meshctrl ListUserGroups --json
meshctrl ListUsers --json
```

### 2. Remove users and user groups from the device groups

Web UI: in **User Authorizations**, use the remove control at the end of the row of each store manager and each user group that should not be there, and confirm.
(The exact look of that control was not verified.) Use **Add Users** on the same page if an HQ admin is missing.

```
meshctrl RemoveUserFromDeviceGroup --id '<group-id>' --userid <user-id>
meshctrl RemoveUserFromDevice --id '<device-id>' --userid <user-id>
meshctrl RemoveFromUserGroup --groupid 'ugrp//<group>' --id 'user//<name>'
```

- `RemoveUserFromDeviceGroup` also accepts `--group <groupname>` instead of `--id`. A user group is removed the same way: pass its `ugrp//...` identifier as `--userid` (the UI sends the same request for users and user groups; this was read from the source, not tested).
- `RemoveUserFromDevice` removes rights given on one single device. Check this too: per-device rights do not show in the group table.
- `RemoveFromUserGroup` takes a store manager out of a user group that has rights. `RemoveUserGroup --groupid 'ugrp//<group>'` deletes the whole user group.

### 3. Keep only HQ admins

Run `ListUsersOfDeviceGroup` again for every station group. Only HQ accounts may remain. Then check server-level rights:

- Web UI: **My Users**, click each store manager. **Server Rights** should be empty. Lock or delete accounts that are no longer needed (**Group Action** offers "Lock account" and "Delete account").
- `meshctrl EditUser --userid <user-id> --rights none` removes server rights. `--rights locked` locks the account. `meshctrl RemoveUser --userid <user-id>` deletes it.
- To give an HQ admin full rights on a group: `meshctrl AddUserToDeviceGroup --id '<group-id>' --userid <hq-admin> --fullrights`.

### 4. Lock down account features (optional)

In the server's `config.json`, inside the domain section (`"domains": { "": { ... } }`). Key names checked in `meshcentral-config-schema.json`:

```json
"newAccounts": false,
"passwordRequirements": { "force2factor": true },
"guestDeviceSharing": false,
"userSessionIdleTimeout": 30
```

- `newAccounts: false`: nobody can create an account from the login page.
- `force2factor: true`: every account must set up 2FA before it can reach devices.
- `guestDeviceSharing: false`: no guest sharing links for devices.
- Restart the MeshCentral server after editing. `meshctrl ListUsers --filter NO2FA` lists accounts without 2FA.

### 5. Audit recent remote sessions

Web UI: **My Events** shows the server event log (logins, remote desktop, terminal and file sessions, permission changes).
A device's own page shows the events of that device. **Generate Report...** offers "Remote Sessions", "User Traffic Usage" and "User Logins".
(Where exactly the report button sits was not verified.)

```
meshctrl ListEvents --limit 500
meshctrl ListEvents --id '<device-id>' --limit 200
meshctrl ListEvents --userid <user-id> --limit 200
meshctrl Report --type sessions --devicegroup '<group-id>' --groupby device --start 2026-01-01T00:00:00
meshctrl Report --type logins --groupby day
```

Look for sessions by accounts that are not HQ, before and after the cleanup. The schema also has a `sessionRecording` section if recorded sessions are wanted.

## Not verified against official documentation

Stated plainly so nobody takes these as facts:

1. **Not run end to end on a station.** The three scripts and the embedded watchdog pass the PowerShell parser, and the inline C# (LSA, profile creation, Core Audio, the tick program, the window guard) compiles on Windows 11 Pro. The full-screen and focus guards and the ducking setting have not been observed on a kiosk session yet. In particular not observed: whether moving Edge's full-screen app window with `SetWindowPos` makes the page count itself visible again (or Edge moves it back); whether a switched-off monitor on the station hardware shows as no monitor or as a 1024x768 fallback (or keeps its real size, in which case it is not detected and the restart caps are the only limit); and whether `CloseMainWindow` lets the page leave the call before the 6 second wait ends.
2. `i8042prt` `Start` = 4 to disable PS/2 input is common practice. No Microsoft page documents it. The emergency unlock sets it back to 3, also an assumption.
3. Accessibility registry values (`StickyKeys\Flags` = 506, `Keyboard Response\Flags` = 122, `ToggleKeys\Flags` = 58) are the values Windows writes when the shortcuts are switched off. Not documented by Microsoft.
4. `ScoobeSystemSettingEnabled` = 0 (no "finish setting up your device") is the value the Settings app writes. Not a documented policy.
5. `NoLockScreen` on Pro: not confirmed.
6. Whether Winlogon accepts a `Shell` policy value with arguments exactly as written, and how it reacts if the shell process dies. The shell program is built to stay alive for this reason.
7. Device installation restrictions: Microsoft's examples show the retroactive block taking effect after a restart. How each specific webcam and speakerphone behaves with its HID function blocked is hardware-specific.
8. Windows hiding the mouse pointer without a mouse device, and the `EnableCursorSuppression` registry value sometimes used against it: not from documentation, not used by the kit.
9. Chrome command-line switches: verified in the Chromium source only. Chrome and Edge may ignore some policies on PCs that are not domain or MDM managed; the ones used here are not known to be on that list, but this was not confirmed. Check `edge://policy` or `chrome://policy` through remote desktop before the input lock.
10. Core Audio: reading the volume from a SYSTEM process in session 0 may not work, so the test script relies on `status\volume.json` and reports the direct read as information only. The audio endpoint ID pattern used to name devices is an observed convention.
11. System Restore as the recovery path: the restore point is best effort and its effect on the input lock was not tested.
12. MeshCentral UI: labels come from the source file, not from a running server. The remove control in "User Authorizations", the location of "Generate Report..." and the per-device events view were not verified. Removing a user group from a device group with `RemoveUserFromDeviceGroup` was read from the source, not tested.
13. Loading the new user's registry hive after `CreateProfile` (documented API) and writing the shell policy before the first logon is a standard technique, untested here.
14. **Facts, heartbeat, updater (kit 2026.12.09.1).** Checked on a Windows 11 Pro development PC, not on a station: every script parses;
    all inline C# compiles; the facts code ran there and gave real values (speaker and microphone names, levels, mute, `displayOn` from the
    message-only window, monitor count); the endpoint answered on 127.0.0.1:47613 with the CORS and private network headers, 403 for
    another origin, 204 for `POST /page`; a heartbeat POST reached a local test receiver; the updater ran end to end against a local test
    server with a test key (no release, current, sha256 mismatch, bad signature, wait for idle, install and confirm, rollback, 24 h skip);
    the one-time command ran through `cmd.exe` (download, pin check, exit codes). Not observed: the endpoint as the limited kiosk user
    behind the URL reservation, the Edge and Chrome `LocalNetworkAccessAllowedForUrls` policy taking effect, `peak` above 0 while sound
    plays (nothing was played on the test PC), `displayOn` going false when a station monitor sleeps or is switched off (some monitors
    do not tell Windows), the Updater task as SYSTEM, a real update and rollback on a station, and re-registering tasks while the
    updater runs. Try all of these on the pilot PC first.
15. **Page health (kit 2026.12.16.1).** The decision was checked with a test script on sample `page.json` / `heartbeat.json` and
    times; every script parses and all inline C# compiles with the .NET Framework compiler (C# 5). Not observed on a station: a real
    frozen page, the restart rejoining the call, and how often stores hit the caps. Watch `page health:` lines in `status\watchdog.log`
    and the page column of the Stations kit list on the pilot PCs first.
16. Rollback counts a heartbeat as soon as the new watchdog has sent one (whatever ScreensPizza answered), so a ScreensPizza outage
    during an update does not cause a rollback. A new kit that runs but cannot reach ScreensPizza is therefore not rolled back.
