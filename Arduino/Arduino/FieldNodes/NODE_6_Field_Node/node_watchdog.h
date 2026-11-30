#pragma once
#include "node_recovery.h"
#include <esp_system.h>
#include <esp_task_wdt.h>
#include <esp_idf_version.h>

namespace NodeRecovery {
inline Reason resetReason() {
  switch (esp_reset_reason()) {
    case ESP_RST_POWERON: return PowerOn;
    case ESP_RST_EXT: return External;
    case ESP_RST_SW: return Software;
    case ESP_RST_PANIC: return Panic;
    case ESP_RST_INT_WDT: return IntWdt;
    case ESP_RST_TASK_WDT: return TaskWdt;
    case ESP_RST_WDT: return OtherWdt;
    case ESP_RST_BROWNOUT: return Brownout;
    case ESP_RST_DEEPSLEEP: return DeepSleep;
    default: return Unknown;
  }
}
class MainWatchdog {
public:
  bool active() const { return active_; }
  bool begin() {
    if (active_) return true;
#if ESP_IDF_VERSION_MAJOR >= 5
    esp_task_wdt_config_t config = {};
    config.timeout_ms = 45000;
    // Keep the SDK's configured idle-task monitoring. Never deinit the global
    // watchdog or delete another task/user subscription to install ours.
#if defined(CONFIG_ESP_TASK_WDT_CHECK_IDLE_TASK_CPU0) && CONFIG_ESP_TASK_WDT_CHECK_IDLE_TASK_CPU0
    config.idle_core_mask |= 1;
#endif
#if defined(CONFIG_ESP_TASK_WDT_CHECK_IDLE_TASK_CPU1) && CONFIG_ESP_TASK_WDT_CHECK_IDLE_TASK_CPU1
    config.idle_core_mask |= 2;
#endif
    config.trigger_panic = true;
    esp_err_t result = esp_task_wdt_init(&config);
    if (result == ESP_ERR_INVALID_STATE) result = esp_task_wdt_reconfigure(&config);
#else
    esp_err_t result = esp_task_wdt_init(45, true);
#endif
    if (result != ESP_OK) return false;
    const bool already = esp_task_wdt_status(nullptr) == ESP_OK;
    if (!already && esp_task_wdt_add(nullptr) != ESP_OK) return false;
    active_ = true; owned_ = !already; return true;
  }
  bool completedPass() { return !active_ || esp_task_wdt_reset() == ESP_OK; }
  bool stopOwned() {
    // SDK subscribers and interrupt/RTC protection remain in place even after
    // our persistent recovery budget is exhausted or NVS becomes unavailable.
    if (!active_ || !owned_) return true;
    if (esp_task_wdt_delete(nullptr) != ESP_OK) return false;
    active_ = false; owned_ = false; return true;
  }
private:
  bool active_ = false, owned_ = false;
};
}
