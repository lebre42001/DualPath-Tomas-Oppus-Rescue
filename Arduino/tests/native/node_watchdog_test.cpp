#include <cassert>
#include <iostream>
#include "radio_profile.h"
#include "node_watchdog.h"
int main(){
  NodeRecovery::MainWatchdog watchdog;
  assert(watchdog.begin()&&watchdog.active());assert(fakeWdtTimeout==45000&&fakeWdtIdleMask==1);
  assert(fakeWdtAdded==1&&fakeOtherSubscribers==3&&fakeWdtFed==0);
  assert(watchdog.completedPass()&&fakeWdtFed==1);
  fakeWdtFailFeed=true;assert(!watchdog.completedPass());fakeWdtFailFeed=false;
  watchdog.stopOwned();assert(!watchdog.active()&&fakeWdtRemoved==1&&fakeOtherSubscribers==3);
  fakeWdtSubscribed=true;NodeRecovery::MainWatchdog sdkExisting;assert(sdkExisting.begin());
  sdkExisting.stopOwned();assert(fakeWdtSubscribed&&fakeWdtRemoved==1&&sdkExisting.active());
  const int priorFeeds=fakeWdtFed;assert(sdkExisting.completedPass()&&fakeWdtFed==priorFeeds+1);
  fakeWdtSubscribed=false;NodeRecovery::MainWatchdog failedDelete;assert(failedDelete.begin());
  fakeWdtFailDelete=true;assert(!failedDelete.stopOwned()&&failedDelete.active()&&fakeWdtSubscribed);
  assert(failedDelete.completedPass());fakeWdtFailDelete=false;assert(failedDelete.stopOwned()&&!failedDelete.active());
  fakeWdtFailInit=true;NodeRecovery::MainWatchdog failedInit;assert(!failedInit.begin()&&!failedInit.active());fakeWdtFailInit=false;
  fakeWdtSubscribed=false;fakeWdtFailAdd=true;NodeRecovery::MainWatchdog failedAdd;assert(!failedAdd.begin()&&!failedAdd.active());fakeWdtFailAdd=false;
  fakeResetReason=ESP_RST_TASK_WDT;assert(NodeRecovery::resetReason()==NodeRecovery::TaskWdt);
  fakeResetReason=ESP_RST_SW;assert(NodeRecovery::resetReason()==NodeRecovery::Software);
  fakeResetReason=ESP_RST_BROWNOUT;assert(NodeRecovery::resetReason()==NodeRecovery::Brownout);
  std::cout<<"PASS IDF"<<ESP_IDF_VERSION_MAJOR<<" main-task watchdog45s, progress-only feeding, SDK subscribers preserved, own-subscription removal and setup/feed failures.\n";
}
