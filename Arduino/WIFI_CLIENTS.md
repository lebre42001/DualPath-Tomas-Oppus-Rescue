# Multiple phones on a node

Wi-Fi revision: `wifi-multiclient-20261201`.
Portal revision in this update: `portal-browser-20261202`.

This update explicitly allows up to **8 associated Wi-Fi devices per node**.
It also reduces dashboard polling and keeps the gateway's local portal serviced
while its server request is pending. These changes address connection capacity
and portal responsiveness. The Android phone that could not join NODE_4 still
needs a physical retest; a successful build does not prove that every phone,
power supply, antenna or board works. The target remains 2.4 GHz b/g/n at 20 MHz
with eight clients, rather than a guarantee that every phone can join.

## Wi-Fi configuration

| Setting | Current behavior |
| --- | --- |
| Client limit | 8 per access point, including connected laptops or other devices |
| Field-node network | Existing `Node N Emergency` network; open emergency access retained |
| Gateway network | Existing `NODE_1_Gateway` network and configured password retained |
| Wi-Fi mode | Field nodes use AP; NODE_1 uses AP+STA to keep its router connection |
| Compatibility | 2.4 GHz 802.11b/g/n, 20 MHz bandwidth |
| Wi-Fi sleep | Disabled; this can increase power consumption and reduce battery runtime |
| Portal, gateway and DNS address | `192.168.4.1` on subnet `255.255.255.0` |
| DHCP | Separate phone addresses, with leases starting at `192.168.4.2`; local DNS is advertised |

Field nodes distribute their preferred Wi-Fi channels as follows:

| Channel | Nodes |
| --- | --- |
| 1 | NODE_2, NODE_5, NODE_8 |
| 6 | NODE_3, NODE_6, NODE_9 |
| 11 | NODE_4, NODE_7, NODE_10 |

NODE_1 starts with channel 1, but its AP follows the upstream router's channel
when the station connects. Do not force a different AP channel after that
connection. These Wi-Fi channels are separate from the mesh's LoRa frequency;
this update does not change the LoRa radio profile or extend its measured range.

Espressif's [Arduino ESP32 Wi-Fi API](https://docs.espressif.com/projects/arduino-esp32/en/latest/api/wifi.html#softap)
documents a default `softAP` client limit of 4. This firmware explicitly supplies
8 instead of relying on that default.

## Joining Wi-Fi and opening the dashboard are separate

| Stage | What can prevent it | What to check |
| --- | --- | --- |
| Join the node and receive an address | Weak/interfered Wi-Fi, unstable node power, eight existing clients, an old saved network/password, a manual or duplicate phone IP, or the phone avoiding a network without Internet | Signal and power, client count, Forget/rejoin, correct gateway password, DHCP/Automatic, Stay connected |
| Show the dashboard after joining | The phone does not run or recognize a captive-portal probe; VPN, Private DNS or browser security settings may affect detection or navigation | Confirm the phone stayed on the node, tap its sign-in notification if offered, then use the numeric HTTP address |

The node retains wildcard local DNS and HTTP `302` redirects for common
Android, Apple and Windows connectivity probes. These can prompt the phone's
sign-in screen after joining, but **the phone OS decides whether to display a
notification or open that screen**. The firmware cannot force it on every
Samsung, Android or iPhone. Android documents that probe-based detection can be
unreliable in its [captive portal documentation](https://developer.android.com/about/versions/11/features/captive-portal).
This firmware does not implement the separate HTTPS Captive Portal API or DHCP
option 114 described there.

### Open Browser and the manual address

After uploading this portal update, both the field-node and gateway dashboards
provide a prominent **Open Browser** control, display `http://192.168.4.1`, and
provide **Copy link**. Open Browser always uses an ordinary HTTP link with
`target="_blank"` on every phone; it is never changed to an Android intent.
The address remains usable even if the phone does not show a sign-in notification.

On Android only, the collapsed **Connection help** section also contains an
optional secondary **Open another browser** link. This uses a generic
`ACTION_VIEW` browser intent without naming a particular browser package, with
an ordinary HTTP fallback. It runs only after that link is tapped, never from
an automatic timer. Chrome's [Android intent documentation](https://developer.chrome.com/docs/android/intents)
explains the user-gesture requirement and fallback behavior. An OS sign-in
window or browser may still refuse to launch an external app; in that case,
copy or enter the displayed HTTP address in the phone's browser yourself.

**Open Browser is a button inside the node dashboard.** A web page cannot insert
a custom button into the phone's native Wi-Fi settings. Labels such as
Sign in to network, Join Network, Open in browser or Stay connected belong to
the OS and can differ between phones. The node also cannot guarantee that a
new browser app opens rather than the existing sign-in window.

## Install on the physical boards

A Git push or server deployment **does not flash an ESP32**. Upload the matching
updated sketch to each active board that needs this behavior.

For NODE_4, open this exact Arduino sketch:

```text
Arduino/Arduino/FieldNodes/NODE_4_Field_Node/NODE_4_Field_Node.ino
```

For NODE_1, use:

```text
Arduino/Arduino/GatewayNode1/GatewayNode1.ino
```

For another field node, use its matching `NODE_N_Field_Node` folder. Select the
correct board and USB port, keep that node's existing identity and provisioned
keys, and upload normally. **Do not erase flash/NVS, change the partition layout,
or regenerate keys for this update.** NVS holds report sequences, saved reports
and security state. Do not copy one node's private configuration onto another.

After restart, Serial should show `[WIFI] wifi-multiclient-20261201`, limit `8`
and compatibility `ready`. A field-node line also shows its actual channel.
The matching portal build should also print `portal-browser-20261202`.
Investigate `failed` or `check settings` before testing several phones. These
revision lines identify the running firmware; they do not certify a phone test.

## Android connection steps

1. Stand near the node. In Android Wi-Fi settings, **Forget** the old node
   network, then join it again. NODE_4 is `Node 4 Emergency`.
2. Choose **Stay connected**, **Use this network**, or the equivalent when Android
   warns that the node has no Internet. Local reporting does not require the
   phone to have Internet through the node.
3. If offered, tap **Sign in to network** or the equivalent. In the node's
   dashboard, tap **Open Browser** for the ordinary HTTP link. If needed on
   Android, expand **Connection help** and try **Open another browser**. Use
   **Copy link** or enter **`http://192.168.4.1`** explicitly in Chrome or your
   chosen browser if neither opens. Use HTTP for this local address.
4. If Android repeatedly leaves the node, temporarily disable only the relevant
   **switch to mobile data / avoid networks without Internet / intelligent Wi-Fi**
   option while using the portal. Names differ by phone; restore your preferred
   setting afterwards.
5. Leave IP assignment on **DHCP/Automatic**. Do not assign `192.168.4.1` to a
   phone or give several phones the same static address.

If that one phone still cannot join while others can, record its exact model,
Android version and error message: authentication failure, obtaining IP address,
saved but disconnected, or portal not opening. Check the station count and
stable node power before changing hardware or radio settings.

If Wi-Fi is connected but the dashboard is missing, first try the numeric HTTP
address directly. If a VPN, custom Private DNS or browser setting still appears
to interfere, compare once with that relevant setting temporarily paused and
restore it after the test. Do not treat a missing automatic popup as proof that
the phone failed to join Wi-Fi.

### iPhone/iPad

Join the node in Settings > Wi-Fi and wait for the welcome screen. If available,
use **Without Internet** to stay associated with this local network, then open
`http://192.168.4.1` in Safari if needed. Avoid cancelling the welcome screen
when the goal is to stay connected: Apple's [captive Wi-Fi instructions](https://support.apple.com/en-us/102554)
explain that Cancel can disconnect the device, while Without Internet retains
the connection. The Android browser intent is not used on iOS.

## Diagnostics and reporting limits

Open `http://192.168.4.1/status` while connected to the node:

| Field | Meaning |
| --- | --- |
| `wifi_clients` | Devices currently associated with this node's Wi-Fi |
| `wifi_client_limit` | Configured association limit, expected to be `8` |
| `wifi_channel` | Actual Wi-Fi channel; NODE_1 may follow its router |
| `queued_reports` | Reports currently retained in the node's local outbox |
| `outbox_full` | No slot is available for another unreceived report |

The portal polls once every two seconds per visible page, shares any pending
status request, and pauses polling while the page is hidden. Local HTTP requests
are handled in turns; eight connected devices do not mean eight simultaneous
radio transmissions.

Each accepted report gets its own `NODE_N-sequence` message ID and a durable
outbox slot. There are **16 local report slots per node**. A report confirmed as
received by the server can release its slot for reuse; an unreceived report is
never silently overwritten. There is no new-report cooldown, but full storage
rejects another report safely. Match the returned message ID to the shared
**Latest report on this node** and responder history; these are not private
per-phone histories.

LoRa airtime, relay traffic, interference and server connectivity remain shared
limits. **Saved on the node** means queued locally. **Received by server** is a
separate receipt; final admin review/acknowledgment is another stage.

## Physical acceptance test

These are acceptance steps, not recorded passes. Arrange a supervised test with
clearly identified test incidents:

1. Include the affected Samsung/Android, another Android from a different
   manufacturer, and an iPhone. Record exact models, OS versions and browsers.
   Forget/rejoin on each, record its assigned address, whether the sign-in screen
   appears automatically, and whether Open Browser or the manual address opens
   the dashboard. Test Copy link and remaining connected without Internet.
2. Join two phones to NODE_4 at the same time. Confirm separate DHCP addresses,
   `wifi_clients: 2`, and working portal access on both.
3. Prepare and confirm one report on each phone close together. Record the two
   different message IDs. Verify both reports reach the server and each receives
   its own matching receipt and admin response.
4. Repeat admission and reporting with up to eight devices. Include field nodes
   at different locations and check that IDs retain the correct originating node.
5. In a controlled offline test, fill the 16 unreceived slots. Verify the next
   report shows a storage-full failure and that all earlier reports remain saved.
   Restore the server connection and verify ordered delivery without duplication.
6. Test NODE_1 with slow/unavailable Internet. Other phones should still open the
   local portal while reports remain queued. Restore Internet and check every
   recorded message ID against its server receipt.
7. Repeat portal opening on NODE_1 as well as a field node, including a blocked
   external-app launch. The ordinary HTTP/manual-address path must remain usable.
8. Test Wi-Fi disconnect/rejoin, phone background/foreground, node restart with
   saved reports, and the full end-to-end admin acknowledgment path.

Record the phones, firmware revision, channel, power source, client counts,
message IDs, delays and failures. Only those observations establish how this
hardware performs; the configured eight-device limit alone is not a throughput
or universal Android-compatibility result.
