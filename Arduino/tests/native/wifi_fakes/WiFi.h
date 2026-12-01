#pragma once
#include "Arduino.h"
#include <array>
struct IPAddress {
  std::array<int, 4> bytes;
  IPAddress(int a, int b, int c, int d) : bytes{a,b,c,d} {}
  bool operator==(const IPAddress& other) const { return bytes == other.bytes; }
};
constexpr int WIFI_AP=2, WIFI_AP_STA=3, WIFI_BW_HT20=20;
struct FakeWiFi {
  bool modeOK=true, configOK=true, startOK=true, bandwidthOK=true, sleepOK=true;
  int modeValue=0, channelValue=0, clientLimit=0, hidden=-1, starts=0;
  int stations=0, bandwidthValue=0;
  bool sleeping=true, open=false;
  String ssid, password;
  IPAddress address{0,0,0,0}, gateway{0,0,0,0}, subnet{0,0,0,0}, lease{0,0,0,0}, dns{0,0,0,0};
  bool mode(int value){modeValue=value;return modeOK;}
  bool softAPConfig(IPAddress a,IPAddress g,IPAddress s,IPAddress l,IPAddress d){
    address=a;gateway=g;subnet=s;lease=l;dns=d;return configOK;
  }
  bool softAP(const char* name,const char* key,int ch,int hide,int limit){
    starts++;ssid=name;password=key;open=!key||!key[0];channelValue=ch;hidden=hide;clientLimit=limit;return startOK;
  }
  bool softAPbandwidth(int value){bandwidthValue=value;return bandwidthOK;}
  bool setSleep(bool value){sleeping=value;return sleepOK;}
  int softAPgetStationNum(){return stations;}
  int channel(){return channelValue;}
};
inline FakeWiFi WiFi;
