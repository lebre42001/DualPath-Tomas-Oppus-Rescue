#pragma once
#include <WiFi.h>
#include <esp_wifi.h>
#include "local_portal_config.h"

namespace AksyResPortal {
struct WiFiStart {
  bool started = false;
  bool compatible = false;
};

inline WiFiStart startWiFi(uint8_t node, const char* ssid, const char* password = nullptr, bool gateway = false) {
  WiFiStart result;
  if (!WiFi.mode(gateway ? WIFI_AP_STA : WIFI_AP)) return result;
  const IPAddress ap(192, 168, 4, 1), leaseStart(192, 168, 4, 2);
  // DHCP supplies a separate address to each phone and advertises the local DNS.
  if (!WiFi.softAPConfig(ap, ap, IPAddress(255, 255, 255, 0), leaseStart, ap)) return result;
  if (!WiFi.softAP(ssid, password, channelForNode(node), 0, maxClients)) return result;
  result.started = true;
  // A 20 MHz b/g/n AP supports older 2.4 GHz phones too. NODE_1's AP channel
  // follows its router once the station connects; do not force it afterwards.
  const bool protocol = esp_wifi_set_protocol(WIFI_IF_AP, WIFI_PROTOCOL_11B | WIFI_PROTOCOL_11G | WIFI_PROTOCOL_11N) == ESP_OK;
  const bool bandwidth = WiFi.softAPbandwidth(WIFI_BW_HT20);
  const bool awake = WiFi.setSleep(false);
  result.compatible = protocol && bandwidth && awake;
  return result;
}

inline String statusFields() {
  return "\"wifi_clients\":" + String(WiFi.softAPgetStationNum()) +
    ",\"wifi_client_limit\":" + String(maxClients) + ",\"wifi_channel\":" + String(WiFi.channel()) + ",";
}
}
