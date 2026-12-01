#include <cassert>
#include <iostream>
#include "local_wifi.h"
int main(){
  for(uint8_t node=2;node<=10;++node){
    WiFi=FakeWiFi{};protocolResult=ESP_OK;
    const auto result=AksyResPortal::startWiFi(node,"Node test Emergency");
    assert(result.started&&result.compatible);
    assert(WiFi.modeValue==WIFI_AP&&WiFi.open&&WiFi.hidden==0);
    assert(WiFi.clientLimit==8&&WiFi.starts==1);
    assert(WiFi.channelValue==1||WiFi.channelValue==6||WiFi.channelValue==11);
    assert(WiFi.address==IPAddress(192,168,4,1));
    assert(WiFi.lease==IPAddress(192,168,4,2));
    assert(WiFi.dns==WiFi.address&&WiFi.gateway==WiFi.address);
    assert(WiFi.bandwidthValue==20&&!WiFi.sleeping);
    assert(protocolInterface==WIFI_IF_AP&&protocolMask==7);
    WiFi.stations=8;
    assert(AksyResPortal::statusFields().indexOf("\"wifi_clients\":8,\"wifi_client_limit\":8,")>=0);
  }
  WiFi=FakeWiFi{};
  assert(AksyResPortal::startWiFi(1,"NODE_1_Gateway","test-only-pass",true).started);
  assert(WiFi.modeValue==WIFI_AP_STA&&!WiFi.open&&WiFi.password=="test-only-pass");
  assert(WiFi.clientLimit==8);
  WiFi=FakeWiFi{};WiFi.modeOK=false;
  assert(!AksyResPortal::startWiFi(4,"Node test").started&&WiFi.starts==0);
  WiFi=FakeWiFi{};WiFi.configOK=false;
  assert(!AksyResPortal::startWiFi(4,"Node test").started&&WiFi.starts==0);
  WiFi=FakeWiFi{};WiFi.startOK=false;
  assert(!AksyResPortal::startWiFi(4,"Node test").started);
  WiFi=FakeWiFi{};protocolResult=-1;
  const auto partial=AksyResPortal::startWiFi(4,"Node test");
  assert(partial.started&&!partial.compatible); // An optional profile failure is visible, not a false AP failure.
  std::cout<<"PASS local Wi-Fi: all node channels, eight clients, DHCP/DNS, gateway credentials preserved, compatibility and startup failures.\n";
}
