# Restart one LoRa node from the admin website

This feature applies to NODE_1/Gateway and NODE_2 through NODE_10. It requires
the matching web update **and an Arduino firmware upload to the physical boards**.
Publishing the website does not update an ESP32 that is already deployed.

## Operator steps

1. Sign in as an administrator and open **LoRa Mesh**.
2. Expand the specific node. Its **Restart** action appears above its details.
3. Read the confirmation, then choose **Restart node**.
4. Close the queued confirmation with **OK** and watch that node's restart status.

The button is enabled only after the node and gateway advertise the updated
restart protocol in a recent authenticated heartbeat. If it says to upload the
firmware first, the installed board has not advertised this capability. A recent
heartbeat is required even when a node had been seen on an earlier day.

| Display | Meaning |
| --- | --- |
| Queued | The server saved the administrator's command; delivery is pending. |
| Sent | The gateway sent the request; target acceptance is not confirmed. |
| Restarting | The specific node authenticated and accepted the command. |
| Restart confirmed | A signed receipt for that command arrived from a new boot. |
| Expired | No post-boot confirmation arrived within the command window. |
| Failed | The gateway reported that the request could not complete. |

The current firmware normally moves from Queued directly to Restarting, then
Restart confirmed; Sent is an available API phase and is not a required screen
step. Expired is shown when no confirmation arrives in time, even if a device
may have restarted. A later authenticated receipt can still confirm that command.

The command delivery window is five minutes. Repeated requests for the same
active node return the same command, and requests are limited to one per node
every two minutes. The current connection label remains separate: a confirmed
restart does not imply that the radio or internet connection is now healthy.

## What the operator should expect

- Restarting a field node briefly drops its local Wi-Fi and any radio route
  passing through it. People on its portal may need to reconnect.
- Restarting NODE_1 briefly interrupts the whole mesh's server bridge.
- Reports already saved in the node outbox or gateway inbox retain their
  existing message IDs and resume the normal retry process after startup.
- A form that has not yet been accepted and saved by the node can require
  reconnection and re-entry. A remote restart cannot guarantee preservation of
  unsaved browser input or a radio frame currently in flight.
- A powered-off node, exhausted battery, frozen CPU, broken radio, or missing
  gateway internet cannot be repaired by a website command. Restore the physical
  device/network first when the control path is unavailable.

## Firmware upload

Keep the existing private `arduino_secrets.h`, `mesh_secrets.h`, battery calibration,
and node IDs. Use the existing deployment keys; a restart update does not rotate
keys. Never publish private headers or keyed firmware binaries.

From the Laragon repository root, regenerate the matching field sketches:

```powershell
cd C:\laragon\www\TomasOppusRescue-main
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\Arduino\generate_field_node_sketches.ps1
```

Upload these active sketches in Arduino IDE:

- NODE_1: `Arduino/Arduino/GatewayNode1/GatewayNode1.ino`
- NODE_2–NODE_10: each matching sketch under `Arduino/Arduino/FieldNodes/`

All field/relay boards need the new forwarding and heartbeat capability fields.
Preserve ESP32 Preferences/NVS during upload; do not erase flash or reset report
sequences. Normal remote restart uses `ESP.restart()` and keeps the existing
outboxes, gateway inbox, durable radio transmission counters, and calibration.

After uploading, confirm fresh heartbeats on the website before using Restart.
Verify one clearly designated test node first, including a saved pending report,
its returned admin response, and the signed restart confirmation. Software tests
and ESP32 compilation do not establish a successful physical radio restart.

## Automatic recovery and report delivery

The matching firmware adds local recovery to NODE_1 and NODE_2 through NODE_10.
The device's watchdog can recover a stalled application without first receiving
a website Restart command. The website still cannot distinguish a CPU hang from
lost power or an interrupted radio path merely because heartbeats stopped.

Radio recovery responds to local modem initialization/register faults. Existing
RX/CAD/TX timeout handling remains in place. Weak RSSI, absent neighbors, missing
server receipt, and gateway internet/server outages are not reboot triggers.
Repeated automatic recovery is limited so an ordinary connection problem does
not turn into a cycle of restarts. A damaged radio or missing power still needs
physical attention; a restart does not repair an antenna, wiring or battery.

| Recovery setting | Behavior |
| --- | --- |
| Application watchdog | 45-second timeout; fed after a completed main-loop pass, not by a timer or received packet. |
| Modem checks | Three failed stable-register checks before declaring a local radio fault. |
| Radio retry | Three attempts spaced 10 seconds apart, then one attempt per 5 minutes while the fault remains. |
| Planned automatic reboot | At least 120 seconds of uptime and a successfully persisted recovery record are required. |
| Repeated automatic faults | After two consecutive recorded automatic resets, stop requesting further application-controlled resets and keep diagnostics/retries available where the program can run. |
| Budget recovery | Ten minutes of healthy main-loop progress and verified radio operation clears the fault streak. |

The watchdog subscription and recovery record do not remove existing ESP32 SDK,
interrupt or RTC watchdog protections. Those protections and hardware/panic
resets can act independently of the application's planned-reboot limit. Firmware
configuration/security failures remain fail-closed; recovery never bypasses keys
or clears authentication state to make a node appear healthy.

NODE_1 bounds its caller's wait for an HTTP worker result to 15 seconds while
continuing radio service. A late result retains its worker-owned memory until
completion and is not treated as report delivery by the abandoned caller. A
worker that remains stuck for 90 seconds is a local recovery fault, subject to
the same reboot grace and persistent budget. Normal HTTP errors, router
disconnection and server downtime retain reports for retry without requesting
a reboot.

Saved local reports remain in the 16-slot flash-backed outbox with their original
message IDs. Saved gateway inbox records and authentication counters also remain
intact. After boot, the normal delivery process resumes. An unreceived field-node
report is retried at the existing 15–20 second interval when a server route is
available; without a route it stays saved and waits for reconnection. Retries
stop for that delivery once a matching authenticated server **RECEIVED** receipt
arrives. This receipt is separate from an administrator's final response. Lost
receipts can cause retransmission of the same ID, which existing duplicate
protection handles. No unreceived report is overwritten to make room for another.

This preserves reports already accepted into persistent storage. It cannot
promise to preserve an unsaved browser form, a failed flash write, or a frame
that had not yet reached durable storage when power was lost. Retrying is not an
unconditional delivery guarantee: power, a working mesh route, the gateway and
the server must eventually be available.

The admin node details show short **Recovery**, **Last restart**, **Auto restarts**
and **Radio retries** fields. These are reported device readings, not commands
issued by the server. Last restart is a reset reason rather than an invented
wall-clock boot time. A first nonzero counter can be historical; a new restart
badge requires an observed counter increase and a fresh reading. Stale or absent
telemetry is not presented as a successful recovery. Older firmware remains
compatible and shows no claimed recovery support until it reports the new fields.

### Physical acceptance checks

After deploying the website and uploading all matching boards without erasing
NVS, use a designated test incident and confirm:

1. The gateway and target report fresh heartbeats and Recovery information.
2. With the server route unavailable, a valid report is saved locally and shown
   as pending, with no server-success message and no outage-driven reboot.
3. A normal reset retains the same report ID. Restoring the route delivers one
   server incident; its matching RECEIVED receipt stops further SOS retries.
4. A controlled test-build application stall triggers the watchdog. The new
   heartbeat identifies the watchdog reset and saved delivery resumes. Do not
   inject a stall or disconnect wiring on an operational emergency node.
5. A controlled modem startup fault exercises spaced recovery attempts and the
   restart limit while retaining the saved report and usable diagnostics.
6. An administrator can still request and receive signed confirmation of a
   manual restart; automatic recovery does not invent that manual confirmation.

Record actual boot logs, report IDs, server receipt and admin screenshots. Host
simulations, PHP tests and firmware compilation do not replace these board tests.

Host-side regression checks from the Laragon repository root:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_node_recovery.ps1
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_gateway_http_recovery.ps1
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_recovery_heartbeat.ps1
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_field_delivery.ps1
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_gateway_inbox.ps1
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_remote_restart.ps1
```

The recovery harness checks fault budgets, flash failures, timer rollover,
watchdog ownership/configuration and the authenticated heartbeat frame budget.
The delivery harnesses check retained reports, receipt/response handling and
manual signed restart compatibility. They use synthetic keys and flash/clock
services, not an operational node or the live emergency database.

## Control path and replay protection

The administrator's authenticated, CSRF-protected POST queues a targeted command
in Laravel. NODE_1 retrieves it through the existing authenticated gateway API.
Field nodes use a fresh short-lived challenge and target-specific HMAC to
authenticate the commit without relying on a field node wall clock. The gateway
also checks the command's server expiry and expected pre-restart boot ID.
The gateway needs a valid network time from its existing NTP setup; if it cannot
obtain trusted time, it will not dispatch a restart, and the request can expire.

The target saves a command high-water mark and pending receipt in one durable
Preferences record before accepting execution. Repeating the same command cannot
cause another restart. Its acceptance and post-boot receipt have distinct signed
messages. Laravel records restart confirmation only after matching acceptance
and a different boot ID for that same command. A normal heartbeat alone does not
confirm a remotely requested restart.

Retain the restart command table in database backups and preserve monotonic
command IDs. Restoring an older command sequence can cause devices to reject
commands as replays; do not reset device anti-replay state as a routine remedy.
The shared System Log records the requesting admin and authenticated result
phases without creating an incident or changing rescue status.
