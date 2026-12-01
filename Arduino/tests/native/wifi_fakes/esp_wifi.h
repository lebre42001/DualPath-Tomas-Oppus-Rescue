#pragma once
constexpr int ESP_OK=0, WIFI_IF_AP=1;
constexpr int WIFI_PROTOCOL_11B=1, WIFI_PROTOCOL_11G=2, WIFI_PROTOCOL_11N=4;
inline int protocolInterface=0, protocolMask=0, protocolResult=ESP_OK;
inline int esp_wifi_set_protocol(int interface,int mask){protocolInterface=interface;protocolMask=mask;return protocolResult;}
