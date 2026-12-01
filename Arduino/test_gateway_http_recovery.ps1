param([string]$Compiler = '')
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
if (-not $Compiler) {
    $installed = Get-Command zig -ErrorAction SilentlyContinue
    $Compiler = if ($installed) { $installed.Source } else { Join-Path $repo 'tool/runtime/host-compiler/python/ziglang/zig.exe' }
}
$source = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'Arduino/GatewayNode1/GatewayNode1.ino') -Raw
$functions = foreach ($name in @('serviceLocalPortal', 'startGatewayApiWorker', 'requestApi', 'collectLateApiResult')) {
    $match = [regex]::Match($source, '(?ms)^(?:void|bool)\s+' + $name + '\([^)]*\)\s*\{.*?^\}')
    if (-not $match.Success) { throw "Missing runtime function: $name" }
    $match.Value
}
$harness = @'
#include <cassert>
#include <ctime>
#include <iostream>
#include "radio_profile.h"
#include "node_recovery.h"
#include "report_outbox.h"
struct GatewayApiWork {
  String method,path,body,response;int status=-1;uint32_t elapsedMs=0;
  inline static int alive=0,destroyed=0;
  GatewayApiWork(){++alive;}~GatewayApiWork(){--alive;++destroyed;}
};
struct FakeQueue {inline static int alive=0;FakeQueue(){++alive;}~FakeQueue(){--alive;}};
using QueueHandle_t=FakeQueue*;
FakeQueue workSlot,resultSlot;
QueueHandle_t apiWorkQueue=&workSlot,apiResultQueue=&resultSlot;
GatewayApiWork* inFlight=nullptr;GatewayApiWork* abandonedApiWork=nullptr;
bool apiRequestBusy=false,apiWorkerReady=true,taskCreationSucceeds=true,queueCreationSucceeds=true;
uint32_t apiRequestSequence=0,activeApiStartedMs=0,lastApiFinishedMs=0,lastWorkerStartMs=0;
uint8_t workerStartAttempts=0;
int lastApiStatusCode=0,completionStatus=200,radioPasses=0,portalPasses=0,dnsPasses=0;
uint32_t completionDelay=0,lastServerSuccessMs=0,websiteRoundTripAtMs=0;
long websiteRoundTripMs=-1;String gatewayStatus,websiteRoundTripSample;
const char* SERVER_BASE_URL="https://example.test";
constexpr int pdTRUE=1,pdPASS=1,WL_CONNECTED=3;
struct Wifi {int status(){return WL_CONNECTED;}} WiFi;
struct Dummy {void println(const String&){} } Serial;
struct FakeLocalServer {void handleClient(){++portalPasses;}} localServer;
struct FakeDns {void processNextRequest(){++dnsPasses;}} dnsServer;
struct HTTPClient {static String errorToString(int){return "unavailable";}};
bool isConfigured(){return true;}
String extractJsonString(const String&,const String&){return "";}
void updateLedIndicators(){}void sendGatewayBeaconIfNeeded(){}
void serviceGatewayRadio(){++radioPasses;}
void delay(uint32_t ms){fakeClock+=ms;}
void gatewayApiWorker(void*){}
QueueHandle_t xQueueCreate(int,size_t){return queueCreationSucceeds?new FakeQueue:nullptr;}
void vQueueDelete(QueueHandle_t queue){delete queue;}
int xTaskCreatePinnedToCore(void(*)(void*),const char*,int,void*,int,void*,int){return taskCreationSucceeds?pdPASS:0;}
int xQueueSend(QueueHandle_t,GatewayApiWork** work,int){if(inFlight)return 0;inFlight=*work;return pdTRUE;}
int xQueueReceive(QueueHandle_t,GatewayApiWork** work,int){
  if(!inFlight||uint32_t(millis()-activeApiStartedMs)<completionDelay)return 0;
  *work=inFlight;inFlight=nullptr;(*work)->status=completionStatus;(*work)->elapsedMs=millis()-activeApiStartedMs;return pdTRUE;
}
// ACTUAL_FUNCTIONS
void reset(uint32_t now=0){
  assert(!inFlight&&!abandonedApiWork&&GatewayApiWork::alive==0);
  fakeClock=now;apiRequestBusy=false;apiWorkerReady=true;apiRequestSequence=0;
  lastServerSuccessMs=0;lastApiStatusCode=0;completionStatus=200;completionDelay=0;radioPasses=portalPasses=dnsPasses=0;
}
int main(){
  String response;
  reset();completionDelay=14000;assert(requestApi("POST","/alerts","test",response));
  assert(fakeClock==14000&&radioPasses>=6000&&portalPasses==radioPasses&&dnsPasses==portalPasses&&GatewayApiWork::alive==0&&!apiRequestBusy);
  std::cout<<"PASS actual caller services radio, local HTTP and captive DNS during HTTP wait.\n";
  for(int failure:{-1,401,500}){reset();completionDelay=7000;completionStatus=failure;assert(!requestApi("POST","/alerts","test",response));
    assert(!apiRequestBusy&&!inFlight&&!NodeRecovery::workerStalled(fakeClock,apiRequestBusy,activeApiStartedMs));}
  reset();completionDelay=40000;assert(!requestApi("POST","/alerts","test",response));
  assert(fakeClock==15000&&GatewayApiWork::alive==1&&abandonedApiWork==inFlight&&apiRequestBusy);
  const uint32_t sequence=apiRequestSequence;assert(!requestApi("GET","/health","",response)&&apiRequestSequence==sequence);
  fakeClock=40000;collectLateApiResult();assert(!apiRequestBusy&&!abandonedApiWork&&!inFlight&&GatewayApiWork::alive==0&&lastServerSuccessMs==0);
  std::cout<<"PASS15s timeout keeps worker pointer alive, blocks overlapping work, and frees late completion once without claiming delivery.\n";
  reset(UINT32_MAX-5000);completionDelay=UINT32_MAX;const uint32_t started=fakeClock;
  assert(!requestApi("POST","/alerts","test",response)&&uint32_t(fakeClock-started)==15000);
  Preferences store;store.begin("http-recovery",false);NodeRecovery::Policy recovery;recovery.begin(store,NodeRecovery::PowerOn,started);recovery.radioResult(true,started);
  fakeClock=started+89999;recovery.workerFault(NodeRecovery::workerStalled(fakeClock,apiRequestBusy,activeApiStartedMs));assert(!recovery.prepareWorkerReboot(fakeClock));
  fakeClock=started+90000;recovery.workerFault(NodeRecovery::workerStalled(fakeClock,apiRequestBusy,activeApiStartedMs));assert(!recovery.prepareWorkerReboot(fakeClock));
  fakeClock=started+120000;assert(recovery.prepareWorkerReboot(fakeClock));
  assert(GatewayApiWork::alive==1);completionDelay=120000;collectLateApiResult();assert(GatewayApiWork::alive==0);
  std::cout<<"PASS90s active-worker fault and120s minimum reboot uptime cross rollover without freeing in-flight work.\n";
  reset();taskCreationSucceeds=false;apiWorkQueue=apiResultQueue=nullptr;const int initialQueues=FakeQueue::alive;
  assert(!startGatewayApiWorker()&&!apiWorkQueue&&!apiResultQueue&&FakeQueue::alive==initialQueues);
  queueCreationSucceeds=false;assert(!startGatewayApiWorker()&&FakeQueue::alive==initialQueues);
  std::cout<<"PASS failed HTTP worker/queue creation cleans partial handles for bounded later retries.\n";
}
'@
$harness = $harness.Replace('// ACTUAL_FUNCTIONS', ($functions -join "`n"))
$testSource = Join-Path $repo 'tool/runtime/gateway_http_recovery_test.cpp'
[IO.File]::WriteAllText($testSource, $harness, [Text.UTF8Encoding]::new($false))
$binary = Join-Path $repo 'tool/runtime/gateway_http_recovery_test.exe'
& $Compiler c++ -std=c++17 -I (Join-Path $PSScriptRoot 'tests/native') -I (Join-Path $PSScriptRoot 'Arduino/shared') $testSource -o $binary
if ($LASTEXITCODE -ne 0) { throw 'Gateway HTTP recovery compilation failed.' }
& $binary
if ($LASTEXITCODE -ne 0) { throw 'Gateway HTTP recovery regression failed.' }
