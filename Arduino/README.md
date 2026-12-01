# Arduino LoRa Hardware Integration

**Multiple phones per node:** [WIFI_CLIENTS.md](WIFI_CLIENTS.md) covers the
`wifi-multiclient-20261201` eight-device Wi-Fi configuration, Android connection
steps, diagnostics, required board uploads and physical acceptance tests.

**Remote node restart:** [REMOTE_RESTART.md](REMOTE_RESTART.md) explains the
admin LoRa Mesh Restart action, capability checks, signed targeted commands,
post-boot confirmation, retained pending reports, and the required physical
firmware uploads for NODE_1 through NODE_10.

**Automatic recovery:** the same guide covers the application watchdog, bounded
radio recovery, saved-report retries and the admin Recovery indicator. Upload
the matching firmware to every active board; a website deployment cannot install
the watchdog on an ESP32. Missing heartbeat or weak signal alone does not trigger
a restart.

**Current report protection:** see [MESH_SECURITY.md](MESH_SECURITY.md) for
confirmation, required accident landmark, sender/admin anti-spam indicators,
separate report verification, private key provisioning and protocol-v2 upload
instructions. Only Road Accident is enabled. All boards need matching v2
firmware and keys; updating the website alone does not activate radio security.

The active mesh uses `GatewayNode1/GatewayNode1.ino` for NODE_1 and the configurable `FieldNode/FieldNode.ino` sketch for NODE_2 through NODE_10. `GatewayNode1` is the only gateway sketch to use for the active mesh. The older `Sender_GPS`, `Reciever`, and `sketch_may21a` sketches are legacy prototypes and do not use the active mesh protocol.

## Active Mesh Flow

### Reporter name on the local dashboard (2026-11-24)

The local report form now asks for **Name** and includes it in the confirmation
preview. The server stores it in the existing `reporter_name` field and shows it
in Admin LoRa reports. This is a self-declared name, not verified identity or
proof of a prank. Older reports retain their node-name fallback.

To keep the working older gateway and relays compatible, new reports encode
`@N1:<UTF-8 name byte length>:<name><description>` inside the existing signed SOS
message field. No fields, origin tags, mesh keys, radio settings, CAD handling,
routes, receipts or ACKs change. The outbox retains the complete signed packet
through restart/retry. The server extracts the name before description analysis.

Name is required on upgraded forms and limited to 24 UTF-8 bytes. The complete
encoded message retains its existing 70-byte limit; a 24-byte name leaves 39
description bytes. The form shows remaining space, and the firmware still
checks the worst full-route frame budget without truncating input. The landmark
retains its separate 32-byte limit.

Deploy the matching Laravel decoder before uploading the regenerated sketches
to whichever field nodes need the Name input. The old gateway can forward these
reports without being reflashed. Upload NODE_1 only if its own local dashboard
also needs the new input. A Git push cannot update firmware already on an ESP32.
Do not erase NVS or regenerate existing mesh keys for this addition.

### CAD transmission fix (2026-11-13)

The live NODE_6 could authenticate incoming NODE_1/NODE_4 traffic but completed
zero transmissions. Its CAD timeout count kept increasing and the radio stayed
in mode `0x87` without CAD_DONE. The driver now explicitly enters standby before
starting CAD, following the [Semtech CAD flow, Fig. 11](https://cdn.sparkfun.com/assets/7/7/3/2/2/SX1276_Datasheet.pdf).
It still preserves RX_DONE, waits for a clear CAD result, and confirms sends only
after TX_DONE. The safe 1 MHz startup and authenticated v2 framing are retained.

With this fix uploaded to NODE_6, a real USB/radio observation recorded completed
transmissions increasing from 15 to 21 with zero CAD timeouts, TX failures or
queue expiry. The unchanged older gateway received NODE_6 HELLO/heartbeats, and
the online server's authenticated network summary included NODE_6. This verifies
that link and heartbeat ingestion; it is not an emergency-report/ACK or range test.

The shared fix is generated into all active sketches. NODE_7 through NODE_10 need
their own matching physical upload; a website deployment cannot update them.
The already working older NODE_1 through NODE_5 need not be reflashed merely for
this migration. Field serial output now includes numeric `[RADIO STATE]` counters
every 15 seconds, without adding emergency descriptions or keys to that line.
The revision is `mesh-cad-standby-20261113`.

### Radio startup crash fix (2026-11-11)

The NODE_10 crash with ELF SHA256 prefix `5041ac70c` was decoded against its
matching local ELF: `LoRaClass::setLdoFlag()` -> `setSpreadingFactor()` ->
`AksyResRadio::configure()`. LoRa 0.8.0 divides by a value derived from SPI
register readings; an invalid reading can produce an integer divide-by-zero.
This identifies the crash location, not the physical cause of the bad reading.

All active sketches now write the fixed SF7/SF9 modem registers without that
division, verify the chip/mode/profile twice, and stop radio startup safely if
verification fails. `[RADIO STARTUP]` prints raw version/mode/config values.
Both library and direct-register SPI use 1 MHz instead of 8 MHz to give jumper
wiring more margin. Frequency, bandwidth, TX power and deployed packet framing
remain the same. This does not repair an unpowered or damaged radio.

Run `powershell.exe -NoProfile -ExecutionPolicy Bypass -File
.\Arduino\test_radio_startup.ps1` for both profile and register fault tests.
Upload the matching updated sketch to each physical board to apply this fix;
no website deployment can install it on an ESP32. Hardware reception, report
delivery and admin acknowledgment still require a real mesh test.

### Whole-mesh fast discovery and radio scheduling

See [CONNECTION_STABILITY.md](CONNECTION_STABILITY.md) for the matching gateway
and NODE_2–NODE_10 update: fast discovery after startup/peer loss, coalesced
priority queues, nonblocking CAD/backoff/TX, spaced ACKs and stale gateway-beacon
handling. **Every board needs its matching Arduino upload.** Default SF7/433 MHz
and power remain unchanged; physical range must still be measured.

For a link that drops near a displayed -98 dBm, see [RANGE_TEST.md](RANGE_TEST.md).
It includes the proposed node positions, antenna-height checks, local SNR/age
diagnostics, and an optional **isolated SF9 pair test**. The deployed SF7 profile,
TX power and peer/LED timeouts remain unchanged; no range improvement is claimed
without physical testing. Uploading the website cannot update the ESP32 firmware.

### Report delivery and radio service (2026-10-29)

NODE_1 performs HTTPS on a dedicated FreeRTOS worker. While a request is in
progress, the main task continues receiving/authenticating LoRa, updating peers
and LEDs, and broadcasting due gateway beacons. Router reconnection also uses
timed states instead of a blocking 20-second wait. Only the main task touches
LoRa, mesh replay state, peer arrays, or report NVS.

Incoming SOS is stored in a separate durable inbox slot for each origin before
submission. Failed requests remain queued; one failing origin cannot overwrite
or starve another. Heartbeats are coalesced per node and sent as one authenticated
`POST /api/v1/lora/heartbeats` batch about every 10 seconds. Captured packet age
is retained, and stale snapshots are discarded instead of making offline nodes
look fresh. Deploy the new API before flashing the Gateway. Old servers fall
back to individual heartbeat requests, which do not offer ten-node throughput.
New heartbeat packets also carry gateway distance after the existing guard
fields. Relays forward only to a smaller confirmed distance, avoiding an
all-peer flood for every routine heartbeat. Unknown-route heartbeats still
advertise directly; gateway beacons build the relay path. SOS retains its
bounded flood/retry behavior so an emergency can use alternate paths.

Every valid authenticated radio frame refreshes its actual transmitter as a
direct peer. Relayed origin IDs are not mistaken for direct neighbors. Both
Gateway and field-node peer leases expire after 40 seconds without reception.

Radio transmission success now displays **Sent by radio - waiting for server
receipt**. Only after Laravel accepts a report does NODE_1 send a signed
`ACK ... RECEIVED` receipt; this changes the origin's status to **Received by
server - under admin review**. The receipt never clears the pending report or
red LED. Only the existing matching final responder ACK/rejection clears them.
Receipts and final ACKs have distinct relay deduplication keys, even in the same
second. The current firmware has no 60-second new-report cooldown. Each node
saves up to 16 outstanding local reports with separate IDs and flash-backed
slots. A server receipt immediately releases the delivery lane for the next
saved report; admin acknowledgment is not a prerequisite for a new submission.
Unreceived reports retry at the existing transport retry interval. Receipt and
ACK state survive reboot, and each admin ACK clears only its matching tracked report.
Server-confirmed slots can be reused immediately for new incidents, so capacity
also does not depend on admin review. Those reports remain in Laravel history.
The red LED covers reports still tracked locally, not the full server backlog.
Queue capacity and radio failures are shown explicitly; full storage never
silently replaces a saved incident. Shared radio airtime and connectivity can
still affect delivery time. Timing probes and ACK polling are unchanged.

Upload the regenerated NODE_1 and NODE_2?NODE_10 firmware to apply this change.
A website deployment alone cannot update firmware already running on a board.

Diagnostics: `[QUEUE] Saved SOS`, `[SOS] Laravel accepted`, and `[RECEIPT] Server
received` identify the three stages. `[API validation]` reports a rejected API
payload. A successful heartbeat alone does not confirm SOS delivery.

Run `powershell.exe -NoProfile -ExecutionPolicy Bypass -File
.\Arduino\test_gateway_inbox.ps1` from the repo root for simulated HTTP-delay,
concurrent-origin, retry, persistence, coalescing, and flash-failure checks.
These simulations and ESP32 builds do not replace a real radio/hardware test.

### NODE_1 acknowledgment and scheduling fixes (2026-11-07)

NODE_1 rotates API work between received SOS, its local report outbox, responder
ACK polling, delivery confirmations and telemetry. A continuously replenished
SOS inbox cannot monopolize forwarding. Health checks and overdue gateway
heartbeats retain priority; radio reception, gateway beacons and LEDs continue
to be serviced during HTTPS. Existing per-origin SOS ordering, authentication,
receipts and final responder ACK handling remain in place.

Failed delivery confirmations retry at five-second intervals without monopolizing
the scheduler. A server `404` (report deleted) or `409` (no ACK queued) retires
that obsolete confirmation. Connection errors, authentication failures and server
errors retain it for retry. This retry interval is **not** a submission cooldown:
new incidents still enter the existing durable outbox immediately.

The NODE_1 local dashboard also keeps a separate flash-backed cache of the latest
16 responder messages, keyed by report ID. An older report's response remains
visible even after another report is submitted. Each response is saved before
its matching outbox item is cleared and before Laravel receives confirmation.
Responses and later revisions have separate popup dismissal state. The cache is
bounded; the server retains the complete report history. This portal is shared
by phones connected to the node's AP, as before; it is not an account inbox.

LED pins, color meanings and blink rules are unchanged: green GPIO25 indicates
a fresh direct peer, yellow GPIO32 indicates the existing server-route/activity
state, and red GPIO33 covers locally tracked reports awaiting a final ACK.
The response display cache does not drive the red LED.

Only the updated **GatewayNode1** firmware needs uploading for these fixes;
matching v2 field-node firmware and Laravel ACK endpoints remain compatible.
Pushing website code cannot update an ESP32 that is already running.

Additional regression checks from the repo root:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_gateway_scheduling.ps1 -Compiler 'C:\path\to\zig.exe'
node --test Arduino/tests/gateway_responses.test.cjs
```

The first test compiles the actual gateway scheduler/ACK functions against fake
HTTP, clock and flash services, including sustained traffic, HTTP failures,
millis rollover, earlier report responses, reboot recovery and failed writes.

### Field-node response recovery (2026-11-07)

NODE_2 through NODE_10 now save authenticated final responses independently by
report ID before removing their matching delivery slots. A response for an older
report is retained even when another incident has already been submitted. The
latest 16 responses survive reboot and appear in the local dashboard; changed
response content or verification results can notify again for the same report.
An unchanged response does not repeatedly write flash or reopen its popup.
Delayed server receipts and older response timestamps cannot downgrade a saved
final reply. Interrupted outbox removals are retried every five seconds and
reconciled from the saved response after reboot.

After the server receipt releases the normal SOS lane, the node can recover a
missing admin reply with an origin-authenticated `ACKREQ` packet. Requests rotate
between received reports still tracked locally and the recent response cache
(to recover missed later updates). They use a separate approximately 30–36 second
interval, only with a confirmed server route. This is not a new-report cooldown;
unreceived SOS packets retain their existing FIFO and retry behavior. Recovery
can take several rotations under load; it is not an instant delivery guarantee.
Locally tracked storage and the response cache remain bounded. The complete
incident history stays on the server.

Relays preserve the request's origin signature, suppress duplicate request
nonces and honor route/TTL limits. NODE_1 verifies ownership, rotates request
work between field nodes, and fetches that existing report's current reply with
`GET /api/v1/lora/acks/pending?gatewayId=NODE_1&senderId=NODE_2&msgId=NODE_2-42`.
Only the authenticated gateway can use this lookup; it does not create a second
incident, change the report status, or relax SOS anti-replay sequence checks.
The response returns through the existing signed ACK transport. A gateway
transmission still is not proof of field-node reception; recovery handles a
missed downlink after connectivity returns.

Deploy the updated Laravel backend first, then upload the matching NODE_1 and
all field nodes used as origins or relays. Existing normal ACK lookups remain
compatible. Website deployment cannot flash the boards. This change preserves
radio settings, direct-peer/route timeouts, LED pins, polarity and color rules.

Additional tests (from the repo root, with the existing local Zig compiler or
an explicit `-Compiler` path):

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_field_delivery.ps1
powershell.exe -NoProfile -ExecutionPolicy Bypass -File Arduino/test_gateway_ack_recovery.ps1
node --test Arduino/tests/report_responses.test.cjs
```

1. A phone joins the selected node's local Wi-Fi AP and is redirected to that ESP32's captive-portal dashboard. The user submits the emergency from the dashboard. This works without mobile data or internet.
2. NODE_2 through NODE_10 assign a persistent message ID and creation time, then keep the SOS packet queued on the originating node.
3. Nodes discover direct radio peers, relay heartbeats and SOS packets with route/TTL data, and suppress duplicate relays.
4. NODE_1 advertises a server route only after the configured Laravel API responds successfully. If the route disappears, field nodes retain pending SOS packets and retry when the route returns.
5. NODE_1 maps SOS and heartbeat packets to the official authenticated Laravel API. Laravel deduplicates reports, records node heartbeat/route state, and uses the static node registry for report coordinates.
6. When a responder moves a LoRa report from `received` to another response state, Laravel queues a manual ACK. NODE_1 polls it and broadcasts it through the mesh; the originating field node clears its saved SOS only after receiving that ACK.

### Finding and acknowledging a field report

Live Monitoring shows only the newest three reports. Older reports stay saved
in the database. The dedicated `https://dualpath.bsit4bdevs.tech/lora-reports`
page lists all received LoRa reports with All/Active/Closed tabs, node and search
filters, a page-size selector, Previous/Next links, and a page selector. Each
row opens the full description, submission metadata, and acknowledgment form
in the shared accessible report modal. Notification links also open that modal.

Open `https://dualpath.bsit4bdevs.tech/monitoring/lora-mesh` as an admin. Each
node card now links its latest emergency report and offers **Acknowledge** while
that report is still `received`. **View LoRa reports** opens the complete report
list; searching the radio message ID (for example `NODE_2-1`) also finds it.
Viewing a report does not acknowledge it. Click **Acknowledge** to send the manual
review notification. Use Respond, Set Done, or Cancel with a response message
for subsequent decisions.

The phone must remain connected to the originating node's Wi-Fi and its local
dashboard to see the returned message/popup. A gateway broadcast is not proof
that the field node received the ACK. The updated firmware can explicitly
request an existing report's latest reply without submitting a second incident.
Later status or response-message changes also queue a fresh notification, and
recent responses can be recovered if that broadcast was missed. Apply the
coordinated backend and board updates described above to enable this recovery.
This does not add a phone push notification while disconnected from the node.
Fixed map coordinates still require actual installation coordinates in
`web_system/config/lora_nodes.php`.

The deployed design intentionally has no physical SOS button or switch. Emergency submission is always performed from the local dashboard after the user connects to the selected ESP32 node's Wi-Fi. If the captive portal does not open automatically, the user can browse to `http://192.168.4.1` while remaining connected to the node Wi-Fi. A locally saved report is not yet proof of server receipt: the dashboard distinguishes queued, transmitted/waiting for receipt, and server-received/under-review states. When the admin or responder reviews it, the originating node displays a persistent review-completed popup with the result, response message, and review time.

Field nodes schedule heartbeats about every 10–11 seconds, without requiring a user to open the local dashboard. Discovery attempts accelerate during the first 20 seconds without a peer and after peer loss, then settle to about 15 seconds. Field nodes learn peers without echoing field-to-field acknowledgments; NODE_1 acknowledges a field's HELLO. The shared queue prioritizes SOS/ACK and discovery, coalesces telemetry and defers transmissions on detected channel activity.

GPS is not required. Battery voltage sensing is enabled by default on NODE_1 through NODE_10; valid measurements require the divider described below. Coordinates are fixed per sender in `web_system/config/lora_nodes.php`. Configure `node_name`, `location_label`, `latitude`, and `longitude` for NODE_1 through NODE_10. `S01` remains as a legacy entry. Laravel ignores coordinates and satellite values carried in a received radio packet.

### Receiver starvation recovery (2026-11-05)

The `mesh-rx-recovery-20261105` firmware fixes an unbounded receive-busy guard
shared by NODE_1 and all field nodes. The previous guard treated a modem
synchronization bit as proof that a packet was still being received. This could
leave queued reports with many channel deferrals and zero completed transmissions.
The guard now protects RX_DONE and actual RX-ongoing, bounds the latter by the
maximum 255-byte frame airtime plus 150 ms, restarts a stuck receiver, and then
runs CAD before transmitting. A busy CAD result still defers the transmission.
The diagnostics expose receiver recoveries and the guard interval. This does not
change the radio profile, mesh keys, packet format, or erase pending reports.
The register and airtime interpretation follows the
[Semtech SX1276/77/78/79 Rev. 7 datasheet](https://cdn.sparkfun.com/assets/7/7/3/2/2/SX1276_Datasheet.pdf).

Upload the updated gateway and matching field sketches to apply this shared fix.
For a pending report, verify that completed transmissions increases, then look
for a server receipt/under-review state and the matching message ID in the admin
reports. A successful compile or local queue entry does not establish end-to-end
delivery. If transmissions remain zero, capture the diagnostics including the
new revision, receiver recoveries, and CAD counters.

## Uploading the Field Nodes

Ready-to-upload sketches are generated in `Arduino/Arduino/FieldNodes/` for NODE_2 through NODE_10. Open the sketch whose folder and filename match the physical board, verify its `NODE_NUMBER`, and upload it. The shared source template remains `Arduino/Arduino/FieldNode/FieldNode.ino`.

NODE_2 through NODE_10 expose open Wi-Fi access points: users connect without
entering a password. No field-node secrets header or password setup is needed.
The shared `local_wifi.h` helper keeps the field-node passphrase unset and
explicitly allows eight clients; see [WIFI_CLIENTS.md](WIFI_CLIENTS.md).

If the shared field-node template changes, regenerate all nine sketches from the repository root:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\Arduino\generate_field_node_sketches.ps1
```

Each node exposes a local AP named `Node 2 Emergency` through `Node 10 Emergency`.
Join the matching open network, stay connected if the phone reports no internet,
and open `http://192.168.4.1` to submit an emergency. The field nodes now
advertise their own DNS address and redirect common phone connectivity probes
to that dashboard. Android may show a captive-portal or "Action needed" prompt;
the exact notification and Wi-Fi settings button are controlled by the phone,
so they cannot be guaranteed by ESP32 firmware. Use the dashboard's **Open
Browser** link or type `http://192.168.4.1` in a browser if no prompt appears.
Do not use HTTPS for this local address. The Serial Monitor confirms
`Wi-Fi access: OPEN (no password required)` and `[PORTAL] field-portal-20261105`
after startup. If the LoRa radio fails to initialize, the dashboard remains
available for diagnosis but blocks new submissions until the hardware is fixed
and the node is restarted.

The field dashboard shows **Active Nodes (Nearby)** as this node plus its fresh,
authenticated direct peers while no recent NODE_1/server summary is available.
For example, NODE_9 hearing NODE_1 and NODE_2 shows `3 / 10`. This is a local
estimate, not a claim about every remote node. When a recent network summary
arrives, the dashboard switches to **Active Nodes (Gateway/Server)** and also
shows how many nodes are visible nearby. The field-node `GET /status` response
includes `active_nodes_scope`, `active_nodes`, and `nearby_nodes` for this reason.
Upload each matching regenerated sketch to its physical board to apply this
change. If a phone retains an old saved password, forget that network and join it
again after the firmware upload.

Open the matching `.ino` file in Arduino IDE; the `.h` tabs are configuration
and supporting files. Keep the complete firmware in the `.ino` tab.
The generator removes the retired `field_node_secrets.h` and
`field_node_secrets.example.h` files from the template and generated field-node
folders. It still validates include guards, local include cycles, and accidental
`setup()`/`loop()` code in the remaining headers. Close and reopen the sketch
after regeneration; discard an old unsaved header buffer rather than saving it
over the current files. NODE_1/Gateway keeps its existing protected local Wi-Fi,
router credentials, gateway token, and HTTPS configuration in its own headers.

## NODE_1 Gateway Setup

### Official HTTPS website

The official gateway destination is `https://dualpath.bsit4bdevs.tech`.
The local ignored `GatewayNode1/arduino_secrets.h` is configured for this origin,
with the existing Wi-Fi credentials and gateway token preserved. The authenticated
health, network-summary, and pending-ACK endpoints returned HTTP 200 on
2026-10-15 using that gateway token; the home and login pages also returned 200.
These checks do not confirm a physical ESP32 upload or a report round trip.

`server_root_ca.h` contains the public ISRG Root X1 certificate, verified against
the domain's trusted certificate chain. Use
`const char* SERVER_ROOT_CA_CERT = DUALPATH_ROOT_CA;` in `arduino_secrets.h`.
NODE_1 waits for internet time from NTP before making a verified HTTPS request.
If the hosting certificate chain changes to a different root authority, update
the public CA header from that authority's official source and upload again.

Open `Arduino/Arduino/GatewayNode1/GatewayNode1.ino` in Arduino IDE and upload
the sketch to NODE_1. Keep `arduino_secrets.h` and `server_root_ca.h` in that same
folder; the IDE compiles them with the sketch. Do not upload the headers as
separate sketches. Monitor at 115200 baud for:

```text
Laravel server: https://dualpath.bsit4bdevs.tech
[API GET] /health -> 200
[API POST] /heartbeat -> 200
```

Then log in to `https://dualpath.bsit4bdevs.tech/monitoring/lora-mesh` as an
admin/responder and check that NODE_1 becomes ACTIVE. NODE_2 through NODE_10
still communicate through LoRa to NODE_1; they need no domain or Wi-Fi changes
for this migration. Power them on and confirm their relayed heartbeats appear
online. To validate the complete report path, submit a clearly identified test
report from a node's local dashboard, review it on the hosted website, and
confirm the originating node displays the responder acknowledgment.

NODE_1's configured Wi-Fi must have internet access. The existing laptop mobile
hotspot can share the laptop's internet, but the local Laravel server and inbound
TCP 8000 firewall rule are no longer needed for this hosted destination. Changing
to an unrelated hotspot still requires its SSID/password in `arduino_secrets.h`.
The laptop must keep Mobile Hotspot switched on; being connected to the phone's
hotspot does not automatically enable the laptop's own hotspot. Disable
"When no devices are connected, automatically turn off mobile hotspot" in
Windows Mobile Hotspot settings if the gateway needs to reconnect later.
`Wi-Fi status code: 6` with `Router unavailable` means the Wi-Fi connection has
not succeeded, before any HTTPS/API request is made. Check that the configured
hotspot is on and its name/password still match before changing the certificate.

After uploading, the gateway's `/status` endpoint includes `server_base_url`,
`gateway_status`, `wifi_connected`, and `wifi_ip` for diagnosing the running
firmware. Verify `server_base_url` is `https://dualpath.bsit4bdevs.tech`.
If the laptop's local dashboard shows NODE_1 active while the hosted dashboard
does not, check whether the board is still running firmware with the old local
server URL; saving a new header on the laptop does not update a running ESP32.

If requests return 401/403, match the gateway token to the hosted
`LORA_INGEST_TOKEN`; never publish that value. A 429 means the API rate limit was
reached, while a negative status means no successful HTTP response was received.

### Configuration for another installation

Copy `Arduino/Arduino/GatewayNode1/arduino_secrets.example.h` to `arduino_secrets.h` in the same folder. Set the installation-specific values in the copied file before upload:

```cpp
const char* ROUTER_WIFI_SSID = "YOUR_WIFI_NAME";
const char* ROUTER_WIFI_PASSWORD = "YOUR_WIFI_PASSWORD";
const char* SERVER_BASE_URL = "http://YOUR_LARAGON_LAN_IP";
const char* LORA_GATEWAY_TOKEN = "SET_THE_SAME_LORA_INGEST_TOKEN";
```

For local/offline-network use, include port `8000` in the Laragon computer's LAN address, for example `http://192.168.1.23:8000`. NODE_1 and the computer must be on the same router or phone hotspot. Do not use `localhost` or `127.0.0.1` because those addresses point back to the ESP32 itself. For an HTTPS deployment, set the HTTPS URL and configure `SERVER_ROOT_CA_CERT` with the trusted root certificate PEM; certificate checking is not disabled. Set the same `LORA_INGEST_TOKEN` value in Laravel. Keep real credentials out of source control.

### Current Laragon demo network

The verified local setup uses the laptop's Windows Mobile Hotspot as the stable network between NODE_1 and Laravel:

```text
Any upstream Wi-Fi or phone hotspot
            -> laptop
            -> Windows Mobile Hotspot
            -> NODE_1
            -> Laravel at http://192.168.137.1:8000
```

The laptop may change its upstream internet connection without changing the NODE_1 firmware. Keep the Windows Mobile Hotspot name and password unchanged, turn that hotspot on before powering NODE_1, and keep the Laravel server bound to `0.0.0.0:8000`. Windows Firewall must allow inbound TCP port `8000` from `192.168.137.0/24`. If Windows turns the mobile hotspot off while it has no clients, turn it on again before NODE_1 starts. Installation credentials remain only in the ignored `GatewayNode1/arduino_secrets.h` file.

For HTTPS, paste the trusted PEM as a C++ raw string:

```cpp
const char* SERVER_ROOT_CA_CERT = R"PEM(
-----BEGIN CERTIFICATE-----
PASTE_THE_TRUSTED_ROOT_CA_CERTIFICATE_HERE
-----END CERTIFICATE-----
)PEM";
```

NODE_1 also starts a captive portal on its `NODE_1_Gateway` Wi-Fi AP. Connect a phone to that network and open the page offered by the phone; if it does not open automatically, browse to `http://192.168.4.1`. The page shows the server route, nearby LoRa peers, and active-node count, and can submit an emergency from NODE_1 itself. NODE_1 stores that local report in ESP32 Preferences and retries it after the Laravel route returns. Its responder acknowledgment is shown in a popup and the report is cleared from the retry queue. The gateway uses the same LoRa pins and radio settings as the field nodes.

## Shared Radio Configuration

All active mesh boards must use the same radio configuration:

```text
Frequency: 433 MHz
Sync word: 0x34
CS/NSS: GPIO 5
SCK: GPIO 18
MISO: GPIO 19
MOSI: GPIO 23
RST: GPIO 27
DIO0: GPIO 26
Spreading factor: 7
Bandwidth: 125 kHz
Coding rate: 4/5
```

Use a 3.3 V supply for the SX1278/Ra-02/XL1278 and attach the antenna before transmitting.

## LoRa and emergency status LEDs

The confirmed wiring is active high: wire each GPIO through its own 330 Ohm
resistor to the LED anode (+), with the cathode (-) connected to common GND.
A separate 1 kOhm resistor per LED is also suitable, with lower brightness.
Do not connect a bare LED directly between GPIO and GND. Every generated field
sketch has a `led_config.h`; `STATUS_LED_ACTIVE_LOW=false` matches this wiring
on NODE_2 through NODE_10. The generator preserves each board's setting. Set
it to true only for deliberate wiring from 3.3 V through a resistor and LED
to the GPIO; NODE_1 retains its existing active-high implementation.

Field nodes test green, yellow, then red for 300 ms each before AP/radio startup.
The Serial Monitor prints the pins and polarity. Radio diagnostics show GPIO
drive levels, not a measurement of emitted light. If a commanded LED still does
not light during this test, check resistor, LED polarity, connections, and the
LED/GPIO hardware; firmware cannot establish that the physical LED works.

| Nodes | GPIO25 | GPIO32 | GPIO33 |
| --- | --- | --- | --- |
| NODE_1 | Green direct LoRa peer | Yellow Laravel / radio status | Red local emergency pending |
| NODE_2 through NODE_10 | Green direct LoRa peer | Yellow mesh status | Red local emergency pending |

On NODE_2 through NODE_10, green is solid when at least one direct peer is fresh
and off when none is fresh. GPIO25 is physically green on these boards. An
isolated board with no local pending report therefore has all three LEDs off.
Sending HELLO or receiving an unrecognized frame does not establish a peer;
green requires the existing direct peer discovery evidence and respects peer
expiry. Yellow stays off without a peer, including
unanswered HELLO transmissions; with a peer it slowly blinks at 600 ms on/off
without a fresh gateway route, or stays solid with a route. Confirmed routes
keep yellow solid during LoRa TX/RX. A 125 ms activity blink is used only while
a peer exists but server-route confirmation is unavailable.

The separate emergency red LED blinks at 600 ms on/off while this node has a
local report queued or awaiting responder acknowledgment. Its independent timer
is unaffected by mesh traffic. Relaying another node's SOS never sets the local
pending queue. A matching final `ACKNOWLEDGED` or `REJECTED` response from NODE_1
clears that queue and turns the indicator off; the existing dashboard popup and
latest response remain available. A pending report restored from NVS also
restores its indicator after reboot.

NODE_1 has three independent indicators. Green is solid only while at least one
direct LoRa peer is fresh, and off otherwise. Yellow is solid while a recent
authenticated Laravel API request succeeded with HTTP 2xx, or slowly blinks at
600 ms on/off when server availability is unconfirmed. Confirmed API access
keeps yellow solid during LoRa TX/RX; the 125 ms activity blink is used only
while API availability is unconfirmed.
Thus green plus solid yellow means both the radio peer and server connection
are confirmed; green alone does not confirm Laravel access. Router association
alone cannot make yellow solid. Red independently blinks at 600 ms on/off while
NODE_1's own local report awaits responder ACK, and stops when the established
ACK handler clears that pending queue. Forwarding field-node SOS/ACK packets
does not create a NODE_1 local pending report. The saved local pending report
also restores the red indicator after a reboot.

NODE_6 through NODE_10 use exactly the same green/yellow/red algorithm as
NODE_2 through NODE_5, including the independent local-emergency indicator.
Field nodes use a fresh gateway beacon for route confirmation. Sending HELLO
alone never establishes a peer, and server-reported node counts do not establish
direct reachability. Upload the matching regenerated sketch to each upgraded
board; its existing single-green firmware cannot drive the added yellow/red LEDs.

NODE_1 requires router association and an authenticated API success within the
last 30 seconds to confirm its server route. It publishes any due 5-second
gateway beacon immediately after each successful API request, before another
synchronous request can delay it. Field nodes retain route confirmation for
30 seconds after a gateway beacon, allowing short HTTPS delays or missed
beacons without false offline blinking. Confirmation expires if beacons stop;
peer presence alone cannot keep yellow solid.

All LED timing uses `millis()` subtraction across rollover and writes no LED
state to flash. The existing battery input is GPIO34; firmware builds reject an
enabled battery ADC configuration that conflicts with an active LED pin.
Run the clock/GPIO simulation checks with:

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\Arduino\test_led_indicators.ps1
node .\Arduino\tests\report_dashboard_test.cjs
```

These checks exercise the source LED functions without physical boards. Compile
and upload the matching sketch to every board whose LEDs have changed; verify
the real SOS/ACK round trip separately. Reopen Arduino IDE sketches after
regeneration so an old editor buffer cannot overwrite the updated firmware.

## Battery voltage: 3.7 V lithium cell and TPS63020

Measure the single-cell battery before the TPS63020, not its regulated 3.3 V
output. The installed 10000 mAh capacity does not determine the current voltage
or remaining charge. The software displays measured volts; it does not invent a
remaining percentage or mAh value.

For each ESP32 Dev Module, add this divider on the battery side of the regulator:

```text
Battery BAT+ --- 100k ohm R1 ---+--- GPIO34 (ADC1)
                              |
                            100k ohm R2
                              |
Battery BAT- -----------------+--- ESP32 GND

Also connect a 100 nF capacitor between GPIO34 and GND.
```

Use 1% resistors. A 4.2 V fully charged cell produces about 2.1 V at GPIO34 with
this divider. Never wire battery positive directly to GPIO34. Keep grounds
common and verify the divider voltage with a multimeter before connecting the
ADC input. This example is for one 3.7 V lithium cell/parallel pack only; a pack
with cells in series requires a different divider design. GPIO34 is ADC1, so
it can be used while Wi-Fi is running. The sampler uses calibrated
`analogReadMilliVolts`, 16 samples, and a 10-second cache.

Each uploadable sketch has `battery_config.h`, enabled on NODE_1 through NODE_10:

```cpp
static const bool BATTERY_MONITOR_ENABLED = true;
static const int BATTERY_ADC_PIN = 34;
static const float BATTERY_DIVIDER_RATIO = 2.0f;
static const float BATTERY_CALIBRATION = 1.0f;
```

Upload each board's matching sketch once to enable monitoring. The divider
can be connected later without another code change or upload. Both gateway
and field-node Serial Monitors report `Battery sensing: enabled` and GPIO34.
Until the divider is connected, a floating ADC can produce `NA` or an arbitrary
voltage; neither is a valid battery measurement. Near-zero or saturated readings
are rejected as `NA`, but software cannot reliably identify every unwired input.

If the wired display differs from a multimeter, set `BATTERY_CALIBRATION` to
the multimeter battery voltage divided by the displayed battery voltage.
`battery_monitor.h` is generated from `Arduino/Arduino/shared/`; the generator
preserves existing per-board `battery_config.h` files. New configs also default
to enabled. Measurements continue through the existing LoRa heartbeat and
gateway API to the online monitor once the board has a working server route.

## Measured node-to-website delay

The admin monitor shows **Node ↔ website delay (RTT)**, in milliseconds:

- NODE_1 times an authenticated HTTPS health request plus its complete response,
  including connection/TLS setup. The next heartbeat sends that real sample.
- NODE_2 through NODE_10 send a staggered `PING` about every 90 seconds. NODE_1 sends it
  to the authenticated `/api/v1/lora/probe` endpoint; only the returned website
  `PONG` is sent back over LoRa. The originating board measures the full round
  trip with its monotonic clock and includes it in subsequent heartbeats.
- RTT includes LoRa airtime, relay delays, gateway work, HTTPS, and the return
  path. It is not one-way delay, the age of the last heartbeat, or radio bitrate.
  No clock synchronization or arbitrary division of RTT by two is used.
- The website keeps the measurement timestamp for a repeated sample instead of
  making it fresh on every heartbeat. Samples expire after two minutes. A failed
  or unanswered probe does not become a zero-millisecond measurement.

Upload the new gateway firmware and each matching generated field-node sketch.
Old firmware continues to send heartbeats but cannot supply the new timing
sample or relay `PING`/`PONG`. Upgrade intermediate relay nodes as well as the
origin. No real SOS incident is created by timing probes. Duplicate heartbeat
routes are suppressed at the gateway to conserve the existing API request limit.

After the upload, check `/status` on a field node for `round_trip_ms`; allow the
first beacon/probe exchange and next 10-second heartbeat. The admin monitor
refreshes every five seconds. Firmware and physically wired measurements must
both be present before the corresponding values can appear.

## Website telemetry legend

The LoRa Mesh page shows approximate display bands, defined centrally in
`web_system/app/Support/LoraTelemetryGuide.php`:

- RTT: **Fast** up to 1,000 ms; **Moderate** 1,001–3,000 ms; **Slow** above 3,000 ms.
- RSSI: **Strong** at least -90 dBm; **Fair** -110 to below -90 dBm; **Weak** below -110 dBm.

These are project UI guides to refine using field measurements, not measured
test results or guaranteed delivery thresholds. Higher/less-negative RSSI means
stronger received power; link assessment also needs SNR and route conditions
([Semtech guidance](https://www.semtech.com/design-support/faq/faq-lora/P20)).
RSSI is measured at the gateway's last received radio hop, not every hop of an
originating node's route. Only recent measured values receive colored ratings.
Historical readings stay neutral as **Last reading**; RTT samples older than
120 seconds show **Expired**. A fresh heartbeat without an RSSI value does not
refresh the age of an older fallback report RSSI. Missing readings show a dash.

This display update does not change radio settings, reporting, retries, or ACKs.

## Laravel Gateway Endpoints

NODE_1 uses the shared `X-STITCH-LORA-TOKEN` header with these `/api/v1/lora` endpoints:

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/health` | Confirm the official Laravel gateway route is available |
| `POST` | `/alerts` | Receive a deduplicated SOS report |
| `POST` | `/heartbeat` | Record NODE_1 and relayed field-node health |
| `POST` | `/probe` | Echo a field timing probe without creating an incident or heartbeat |
| `GET` | `/network-summary` | Get the active NODE_1–NODE_10 count and bitmask |
| `GET` | `/acks/pending?gatewayId=NODE_1` | Poll for responder ACK packets |
| `POST` | `/acks/{msgId}/delivered` | Confirm NODE_1 broadcast the queued ACK |

The API maps node coordinates from the static registry. Heartbeats carry peers,
route, hop count, RSSI/SNR, optional measured battery volts, and optional timing
samples. Battery stays `NA` until sensing is wired and enabled.

## Laravel Environment

Set the same shared token in Laravel:

```env
LORA_INGEST_TOKEN=replace-with-a-long-random-token
```

For Render, add the same value to the `stitch-web-demo` environment variables.

Apply the new mesh state/ACK schema in the local Laravel app before connecting the gateway:

```powershell
cd "C:\laragon\www\TomasOppusRescue-main\web_system"
php artisan migrate
```

## Legacy Sketches

`Sender_GPS`, `Reciever`, and `sketch_may21a` are kept as historical references. Their older `ALERT|...` packet format and radio pin configuration do not interoperate with the active NODE_1–NODE_10 mesh firmware. Do not mix those boards into the active mesh.
