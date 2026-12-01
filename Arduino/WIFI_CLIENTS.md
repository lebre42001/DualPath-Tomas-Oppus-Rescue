# Multiple phones on a node

Firmware revision: `wifi-multiclient-20261201`.

This update explicitly allows up to **8 associated Wi-Fi devices per node**.
It also reduces dashboard polling and keeps the gateway's local portal serviced
while its server request is pending. These changes address connection capacity
and portal responsiveness. The Android phone that could not join NODE_4 still
needs a physical retest; a successful build does not prove that every phone,
power supply, antenna or board works.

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
Investigate `failed` or `check settings` before testing several phones.

## Android connection steps

1. Stand near the node. In Android Wi-Fi settings, **Forget** the old node
   network, then join it again. NODE_4 is `Node 4 Emergency`.
2. Choose **Stay connected**, **Use this network**, or the equivalent when Android
   warns that the node has no Internet. Local reporting does not require the
   phone to have Internet through the node.
3. Open Chrome and enter **`http://192.168.4.1`** explicitly if the captive portal
   does not open. Use HTTP for this local address.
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

Arrange a supervised test with clearly identified test incidents:

1. Join two phones to NODE_4, including the affected Android. Confirm separate
   DHCP addresses, `wifi_clients: 2`, and working portal access on both.
2. Prepare and confirm one report on each phone close together. Record the two
   different message IDs. Verify both reports reach the server and each receives
   its own matching receipt and admin response.
3. Repeat admission and reporting with up to eight devices. Include field nodes
   at different locations and check that IDs retain the correct originating node.
4. In a controlled offline test, fill the 16 unreceived slots. Verify the next
   report shows a storage-full failure and that all earlier reports remain saved.
   Restore the server connection and verify ordered delivery without duplication.
5. Test NODE_1 with slow/unavailable Internet. Other phones should still open the
   local portal while reports remain queued. Restore Internet and check every
   recorded message ID against its server receipt.
6. Test Wi-Fi disconnect/rejoin, phone background/foreground, node restart with
   saved reports, and the full end-to-end admin acknowledgment path.

Record the phones, firmware revision, channel, power source, client counts,
message IDs, delays and failures. Only those observations establish how this
hardware performs; the configured eight-device limit alone is not a throughput
or universal Android-compatibility result.
