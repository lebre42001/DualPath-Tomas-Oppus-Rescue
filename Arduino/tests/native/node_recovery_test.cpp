#include <cassert>
#include <iostream>
#include "radio_profile.h"
#include "node_recovery.h"
#include "report_outbox.h"
#define MESH_TEST_KEYS_HEADER "test_keys.h"
#include "mesh_security.h"
using namespace NodeRecovery;
static void failedRetries(Policy& policy,uint32_t boot=0) {
  for(uint32_t n=1;n<=3;++n){const uint32_t now=boot+n*RetryMs;assert(policy.retryDue(now));policy.retryStarted(now);policy.radioResult(false,now);}
}
static Preferences store(const char* name){Preferences value;value.begin(name,false);return value;}
struct Registers {
  uint8_t bytes[128]={};
  Registers(){bytes[0x42]=0x12;bytes[0x01]=0x86;bytes[0x1d]=0x72;bytes[0x1e]=0x70;bytes[0x26]=4;bytes[0x31]=0xc3;bytes[0x37]=0x0a;bytes[0x39]=0x34;bytes[0x21]=8;}
  uint8_t readRegister(int address){return bytes[address];}
};
int main(){
  Preferences::strings.clear();Preferences::numbers.clear();
  {
    Registers registers;for(int mode:{0x81,0x85,0x86}){registers.bytes[1]=mode;assert(registersHealthy(registers));}
    for(int mode:{0x80,0x83,0x87,0x06,0xff}){registers.bytes[1]=mode;assert(!registersHealthy(registers));}
    for(int address:{0x42,0x1d,0x1e,0x26,0x31,0x37,0x39,0x20,0x21}){Registers broken;broken.bytes[address]=0xff;assert(!registersHealthy(broken));}
    auto flash=store("register-check");Policy policy;policy.begin(flash,PowerOn,0);policy.radioResult(true,0);
    policy.checked(false,1000);policy.checked(false,2000);assert(policy.radioReady());
    policy.checked(true,3000);policy.checked(false,4000);policy.checked(false,5000);assert(policy.radioReady());
    policy.checked(false,6000);assert(!policy.radioReady()&&!policy.retryDue(15999)&&policy.retryDue(16000));
  }
  {
    auto flash=store("limit");Policy first;first.begin(flash,PowerOn,0);failedRetries(first);
    assert(!first.prepareRadioReboot(RebootGraceMs-1));assert(first.prepareRadioReboot(RebootGraceMs));assert(!first.prepareRadioReboot(RebootGraceMs+1));
    Policy second;second.begin(flash,Software,0);assert(second.snapshot().count==1);failedRetries(second);assert(second.prepareRadioReboot(RebootGraceMs));
    Policy limited;limited.begin(flash,Software,0);assert(limited.snapshot().count==2&&!limited.automaticAllowed());failedRetries(limited);
    assert(!limited.prepareRadioReboot(RebootGraceMs));assert(limited.snapshot().state==Limited);
    assert(!limited.retryDue(3*RetryMs+LimitedRetryMs-1));assert(limited.retryDue(3*RetryMs+LimitedRetryMs));
    limited.retryStarted(3*RetryMs+LimitedRetryMs);limited.radioResult(true,3*RetryMs+LimitedRetryMs);limited.completedPass(3*RetryMs+LimitedRetryMs);
    limited.completedPass(3*RetryMs+LimitedRetryMs+StableMs-1);assert(!limited.automaticAllowed());
    limited.completedPass(3*RetryMs+LimitedRetryMs+StableMs);assert(limited.automaticAllowed()&&limited.snapshot().count==2);
  }
  {
    auto flash=store("wdt");Policy one;one.begin(flash,TaskWdt,0);assert(one.snapshot().count==1&&one.automaticAllowed());
    Policy two;two.begin(flash,IntWdt,0);assert(two.snapshot().count==2&&!two.automaticAllowed());
    Policy manual;manual.begin(flash,Software,0);assert(manual.snapshot().count==2);
    Policy panic;panic.begin(flash,Panic,0);assert(panic.snapshot().count==2);
    Policy brownout;brownout.begin(flash,Brownout,0);assert(brownout.snapshot().count==2);
  }
  {
    auto flash=store("rollover");const uint32_t boot=UINT32_MAX-5000;Policy policy;policy.begin(flash,PowerOn,boot);
    assert(!policy.retryDue(boot+RetryMs-1));failedRetries(policy,boot);
    assert(!policy.prepareRadioReboot(boot+RebootGraceMs-1));assert(policy.prepareRadioReboot(boot+RebootGraceMs));
    assert(callerExpired(boot+CallerWaitMs,boot));assert(!callerExpired(boot+CallerWaitMs-1,boot));
    assert(workerStalled(boot+WorkerStallMs,true,boot));assert(!workerStalled(boot+WorkerStallMs,false,boot));
  }
  {
    auto flash=store("failed-arm");Policy policy;policy.begin(flash,PowerOn,0);failedRetries(policy);
    Preferences::failWrites=true;assert(!policy.prepareRadioReboot(RebootGraceMs));
    assert(policy.snapshot().state==StorageError&&!policy.automaticAllowed());Preferences::failWrites=false;
    Policy reboot;reboot.begin(flash,Software,0);assert(reboot.snapshot().count==0);
    Preferences::failWrites=true;Policy failedBoot;failedBoot.begin(flash,TaskWdt,0);
    assert(failedBoot.snapshot().state==StorageError&&!failedBoot.automaticAllowed());Preferences::failWrites=false;
  }
  for(const auto& bad:{"AR1:0:0:0:","AR1:0:0:0::::","AR1:4294967296:0:0","AR1:0:3:0","AR1:0:0:2","garbage"}){
    auto flash=store("corrupt");flash.putString("record",bad);Policy policy;policy.begin(flash,PowerOn,0);
    assert(policy.snapshot().state==StorageError&&!policy.automaticAllowed());
  }
  {
    // Ten minutes with zero peers/ACKs/server response is still useful progress.
    auto flash=store("offline");Policy policy;policy.begin(flash,PowerOn,0);policy.radioResult(true,0);
    for(uint32_t now=0;now<1800000;now+=1000){policy.completedPass(now);assert(!policy.prepareRadioReboot(now));assert(!policy.prepareWorkerReboot(now));}
    assert(policy.snapshot().count==0&&policy.snapshot().state==Ready);
    policy.workerFault(true);assert(!policy.prepareWorkerReboot(RebootGraceMs-1));assert(policy.prepareWorkerReboot(RebootGraceMs));
  }
  {
    // Recovery writes only its own namespace; report IDs/content/receipt state
    // and the authentication high-water reserve survive both planned/WDT boots.
    auto reports=store("reports");ReportOutbox outbox;
    const String packet="SOS|NODE_6-8|NODE_6|1793145600|R|Collision|NA|0|12|NODE_6|Bridge|signed";
    assert(outbox.add(reports,packet));assert(reports.putULong64("seq",8)==8);
    auto security=store("mesh-auth-v2");security.putULong64("tx-limit",1024);
    auto recovery=store("preserve");Policy policy;policy.begin(recovery,PowerOn,0);failedRetries(policy);assert(policy.prepareRadioReboot(RebootGraceMs));
    Policy boot;boot.begin(recovery,Software,0);ReportOutbox restored;restored.restore(reports);
    assert(restored.nextPacket()==packet&&reports.getULong64("seq")==8&&security.getULong64("tx-limit")==1024);
  }
  {
    Snapshot value;assert(decode("AR1:4:9:4294967295:4294967295",value));assert(value.count==UINT32_MAX&&value.state==StorageError&&value.reason==DeepSleep);
    for(const auto& bad:{"AR1:5:0:0:0","AR1:0:10:0:0","AR1:0:0:4294967296:0","AR1:0:0:0:0:","AR1:00:0:0:0"})assert(!decode(bad,value));
    // Actual maximum field sizes: esp_random boot<=8 hex, RTT sample<=19,
    // uint32 counters, all nine peers and all ten route IDs. Auth adds34bytes.
    String route,peers;for(int n=10;n>=1;--n){if(route.length())route+='>';route+="NODE_"+String(n);if(n!=10){if(peers.length())peers+=',';peers+="NODE_"+String(n);}}
    const String heartbeat="HB|NODE_10|4.20 V|10|12|"+route+"|"+peers+"|4294967295|60000|ffffffff-4294967295|120000|4294967295|4294967295|ffffffff|10|SR1|AR1:4:9:4294967295:4294967295";
    const size_t bytes=meshCompact(heartbeat).length()+34;assert(bytes<=255);std::cout<<"PASS worst-case authenticated heartbeat "<<bytes<<"/255 bytes.\n";
  }
  std::cout<<"PASS recovery retry/grace/streak limits, later maintenance retry, healthy reset, watchdog reason counting, rollover, corrupt/failed NVS, offline safety and retained reports/IDs/security counters.\n";
}
