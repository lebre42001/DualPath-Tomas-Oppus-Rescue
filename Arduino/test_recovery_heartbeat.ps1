param([string]$Compiler = '')
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
if (-not $Compiler) {
    $installed = Get-Command zig -ErrorAction SilentlyContinue
    $Compiler = if ($installed) { $installed.Source } else { Join-Path $repo 'tool/runtime/host-compiler/python/ziglang/zig.exe' }
}
$field = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'Arduino/FieldNode/FieldNode.ino') -Raw
$gateway = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'Arduino/GatewayNode1/GatewayNode1.ino') -Raw
$relay = [regex]::Match($field, '(?ms)^void handleHeartbeat\([^)]*\)\s*\{.*?^\}')
$parser = [regex]::Match($gateway, '(?ms)^String heartbeatBodyForPacket\([^)]*\)\s*\{.*?^\}')
if (-not $relay.Success -or -not $parser.Success) { throw 'Heartbeat firmware handlers are missing.' }
$harness = @'
#include <cassert>
#include <iostream>
#include "radio_profile.h"
#include "node_recovery.h"
#define MESH_TEST_KEYS_HEADER "test_keys.h"
#include "mesh_security.h"
String NODE_ID="NODE_9",lastSent;
int gatewayHopCount=8;
String getField(const String& text,int wanted){return meshField(text,wanted);}
bool routeHasNode(const String& route,const String& node){return (">"+route+">").indexOf(">"+node+">")>=0;}
String appendRoute(const String& route,const String& node){return route.length()?route+">"+node:node;}
bool heartbeatRelayAllowed(int distance){return distance>gatewayHopCount;}
bool recentlySeen(const String&){return false;}
void sendLoRaPacket(const String& packet){lastSent=packet;}
String appendGatewayToRoute(const String& route){return routeHasNode(route,"NODE_1")?route:appendRoute(route,"NODE_1");}
String jsonEscape(const String& text){return text;}
String peersAsJson(const String&){return "[]";}
int registeredMeshNodeNumber(const String& text){return meshNodeNumber(text);}
bool unsignedDecimal(const String& text){uint32_t n;return NodeRecovery::unsignedValue(text,n);}
// ACTUAL_HANDLERS
int main(){
  const String token="AR1:2:6:4294967295:4294967295";
  String packet="HB|NODE_10|4.20 V|0|12|NODE_10|NODE_9,NODE_8|4294967295|60000|ffffffff-4294967295|120000|4294967295|4294967295|ffffffff|9|SR1|"+token;
  for(int node=9;node>=2;--node){NODE_ID="NODE_"+String(node);gatewayHopCount=node-1;lastSent="";handleHeartbeat(packet);
    assert(lastSent.length()&&getField(lastSent,16)==token&&getField(lastSent,15)=="SR1");
    assert(meshCompact(lastSent).length()+34<=255);packet=lastSent;}
  const String json=heartbeatBodyForPacket(packet,-110,-12.5f);
  assert(json.indexOf("\"recovery_protocol\":\"watchdog-v1\"")>=0&&json.indexOf("\"recovery_state\":\"limited\"")>=0);
  assert(json.indexOf("\"reset_reason\":\"task_wdt\"")>=0&&json.indexOf("\"recovery_count\":4294967295")>=0);
  assert(json.indexOf("\"radio_recovery_count\":4294967295")>=0);
  const int marker=packet.indexOf("|AR1:");const String legacy=packet.substring(0,marker);
  assert(heartbeatBodyForPacket(legacy,-98,1).indexOf("recovery_protocol")<0);
  assert(heartbeatBodyForPacket(legacy+"|AR1:0:99:0:0",-98,1).indexOf("recovery_protocol")<0);
  assert(heartbeatBodyForPacket(legacy+"|AR1:0:0:4294967296:0",-98,1).indexOf("recovery_protocol")<0);
  std::cout<<"PASS actual NODE10-to-NODE2 heartbeat relays preserve AR1/SR1; gateway decodes uint32 telemetry, accepts legacy HB and ignores malformed recovery fields.\n";
}
'@
$harness = $harness.Replace('// ACTUAL_HANDLERS', ($relay.Value + "`n" + $parser.Value))
$testSource = Join-Path $repo 'tool/runtime/recovery_heartbeat_test.cpp'
[IO.File]::WriteAllText($testSource, $harness, [Text.UTF8Encoding]::new($false))
$binary = Join-Path $repo 'tool/runtime/recovery_heartbeat_test.exe'
& $Compiler c++ -std=c++17 -I (Join-Path $PSScriptRoot 'tests/native') -I (Join-Path $PSScriptRoot 'Arduino/shared') $testSource -lbcrypt -o $binary
if ($LASTEXITCODE -ne 0) { throw 'Recovery heartbeat compilation failed.' }
& $binary
if ($LASTEXITCODE -ne 0) { throw 'Recovery heartbeat regression failed.' }
