#pragma once
#include <cstdint>
using esp_err_t=int;
constexpr int ESP_OK=0,ESP_FAIL=-1,ESP_ERR_INVALID_STATE=2;
struct esp_task_wdt_config_t {uint32_t timeout_ms=0,idle_core_mask=0;bool trigger_panic=false;};
inline bool fakeWdtInitialized=true,fakeWdtSubscribed=false,fakeWdtFailInit=false,fakeWdtFailAdd=false,fakeWdtFailFeed=false;
inline bool fakeWdtFailDelete=false;
inline int fakeWdtAdded=0,fakeWdtRemoved=0,fakeWdtFed=0,fakeOtherSubscribers=3;
inline uint32_t fakeWdtTimeout=0,fakeWdtIdleMask=1;
inline esp_err_t esp_task_wdt_init(const esp_task_wdt_config_t* config){if(fakeWdtFailInit)return ESP_FAIL;if(fakeWdtInitialized)return ESP_ERR_INVALID_STATE;fakeWdtInitialized=true;fakeWdtTimeout=config->timeout_ms;fakeWdtIdleMask=config->idle_core_mask;return ESP_OK;}
inline esp_err_t esp_task_wdt_reconfigure(const esp_task_wdt_config_t* config){if(fakeWdtFailInit)return ESP_FAIL;fakeWdtTimeout=config->timeout_ms;fakeWdtIdleMask=config->idle_core_mask;return ESP_OK;}
inline esp_err_t esp_task_wdt_init(int seconds,bool panic){if(fakeWdtFailInit||!panic)return ESP_FAIL;fakeWdtInitialized=true;fakeWdtTimeout=seconds*1000;return ESP_OK;}
inline esp_err_t esp_task_wdt_status(void*){return fakeWdtSubscribed?ESP_OK:ESP_FAIL;}
inline esp_err_t esp_task_wdt_add(void*){if(fakeWdtFailAdd)return ESP_FAIL;fakeWdtSubscribed=true;++fakeWdtAdded;return ESP_OK;}
inline esp_err_t esp_task_wdt_reset(){++fakeWdtFed;return fakeWdtFailFeed?ESP_FAIL:ESP_OK;}
inline esp_err_t esp_task_wdt_delete(void*){if(fakeWdtFailDelete)return ESP_FAIL;fakeWdtSubscribed=false;++fakeWdtRemoved;return ESP_OK;}
