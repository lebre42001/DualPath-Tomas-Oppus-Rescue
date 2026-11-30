#pragma once
#include <Arduino.h>
#include <Preferences.h>

// Local faults only. Signal level, peers, ACKs and internet availability are
// deliberately absent from this policy's inputs. All elapsed times wrap safely.
namespace NodeRecovery {
constexpr uint32_t RetryMs = 10000, LimitedRetryMs = 300000;
constexpr uint32_t RebootGraceMs = 120000, StableMs = 600000;
constexpr uint32_t CallerWaitMs = 15000, WorkerStallMs = 90000;
inline bool callerExpired(uint32_t now, uint32_t started) { return uint32_t(now - started) >= CallerWaitMs; }
inline bool workerStalled(uint32_t now, bool active, uint32_t started) { return active && uint32_t(now - started) >= WorkerStallMs; }
constexpr uint8_t MaxAttempts = 3, MaxRebootStreak = 2;
enum State : uint8_t { Ready, RadioRetry, Limited, WatchdogError, StorageError };
enum Reason : uint8_t { Unknown, PowerOn, External, Software, Panic, IntWdt, TaskWdt, OtherWdt, Brownout, DeepSleep };
inline const char* stateName(uint8_t value) {
  static const char* names[] = {"ready", "radio_retry", "limited", "watchdog_error", "storage_error"};
  return value <= StorageError ? names[value] : "storage_error";
}
inline const char* reasonName(uint8_t value) {
  static const char* names[] = {"unknown", "power_on", "external", "software", "panic", "int_wdt", "task_wdt", "other_wdt", "brownout", "deep_sleep"};
  return value <= DeepSleep ? names[value] : "unknown";
}
inline String part(const String& text, int wanted) {
  int start = 0;
  for (int i = 0; i < wanted; ++i) { start = text.indexOf(':', start); if (start < 0) return ""; ++start; }
  const int end = text.indexOf(':', start);
  return text.substring(start, end < 0 ? text.length() : end);
}
inline bool unsignedValue(const String& text, uint32_t& value) {
  if (!text.length() || text.length() > 10 || (text.length() > 1 && text[0] == '0')) return false;
  value = 0;
  for (size_t i = 0; i < text.length(); ++i) {
    if (text[i] < '0' || text[i] > '9' || value > (UINT32_MAX - uint32_t(text[i] - '0')) / 10) return false;
    value = value * 10 + uint32_t(text[i] - '0');
  }
  return true;
}
struct Snapshot {
  uint8_t state = Ready, reason = Unknown;
  uint32_t count = 0, radioAttempts = 0;
  String token() const { return "AR1:" + String(state) + ":" + String(reason) + ":" + String(count) + ":" + String(radioAttempts); }
  String json() const {
    return "\"recovery_protocol\":\"watchdog-v1\",\"recovery_state\":\"" + String(stateName(state)) +
      "\",\"reset_reason\":\"" + reasonName(reason) + "\",\"recovery_count\":" + String(count) +
      ",\"radio_recovery_count\":" + String(radioAttempts);
  }
};
inline bool decode(const String& token, Snapshot& result) {
  uint32_t state, reason, count, attempts;
    if (part(token, 0) != "AR1" ||
      !unsignedValue(part(token, 1), state) || state > StorageError ||
      !unsignedValue(part(token, 2), reason) || reason > DeepSleep ||
      !unsignedValue(part(token, 3), count) || !unsignedValue(part(token, 4), attempts)) return false;
  int separators = 0; for (size_t i = 0; i < token.length(); ++i) if (token[i] == ':') ++separators;
  if (separators != 4) return false;
  result.state = uint8_t(state); result.reason = uint8_t(reason); result.count = count; result.radioAttempts = attempts;
  return true;
}

class Policy {
public:
  void begin(Preferences& storage, Reason reason, uint32_t now, bool storageOpen = true) {
    storage_ = &storage; bootAt_ = lastAttempt_ = now; reason_ = reason;
    if (!storageOpen) { storageError_ = true; return; }
    const String saved = storage.getString("record", "");
    uint32_t streak = 0, pending = 0;
    int separators = 0; for (size_t i = 0; i < saved.length(); ++i) if (saved[i] == ':') ++separators;
    if (saved.length() && (separators != 3 || part(saved, 0) != "AR1" || !unsignedValue(part(saved, 1), count_) ||
        !unsignedValue(part(saved, 2), streak) || streak > MaxRebootStreak ||
        !unsignedValue(part(saved, 3), pending) || pending > 1 || part(saved, 4).length())) {
      storageError_ = true; return;
    }
    streak_ = uint8_t(streak);
    const bool automatic = reason == IntWdt || reason == TaskWdt || reason == OtherWdt || (reason == Software && pending == 1);
    if (automatic) { if (count_ != UINT32_MAX) ++count_; if (streak_ < MaxRebootStreak) ++streak_; }
    if (!saved.length() || automatic || pending) persist(false);
  }
  bool automaticAllowed() const { return !storageError_ && !watchdogError_ && streak_ < MaxRebootStreak && count_ < UINT32_MAX; }
  bool radioReady() const { return radioReady_; }
  void workerFault(bool failed) { workerFault_ = failed; }
  void watchdogFailed() { watchdogError_ = true; }
  void radioResult(bool healthy, uint32_t now) {
    if (!healthy && radioReady_) { attemptsInFault_ = 0; lastAttempt_ = now; }
    radioReady_ = healthy;
    if (healthy) { attemptsInFault_ = 0; badChecks_ = 0; }
    else stable_ = false;
  }
  bool checkDue(uint32_t now) {
    if (!radioReady_ || uint32_t(now - lastCheck_) < 1000) return false;
    lastCheck_ = now; return true;
  }
  void checked(bool healthy, uint32_t now) {
    if (healthy) badChecks_ = 0;
    else if (++badChecks_ >= 3) radioResult(false, now);
  }
  bool retryDue(uint32_t now) const {
    return !radioReady_ && uint32_t(now - lastAttempt_) >= (attemptsInFault_ < MaxAttempts ? RetryMs : LimitedRetryMs);
  }
  void retryStarted(uint32_t now) {
    lastAttempt_ = now;
    if (radioAttempts_ < UINT32_MAX) ++radioAttempts_;
    if (attemptsInFault_ < MaxAttempts) ++attemptsInFault_;
  }
  // Call only at the end of a completed main-loop pass. Network silence does
  // not prevent a useful loop, and can never itself cause a reboot.
  void completedPass(uint32_t now) {
    if (!radioReady_ || workerFault_) { stable_ = false; return; }
    if (!stable_) { stable_ = true; stableAt_ = now; }
    if (!storageError_ && streak_ && uint32_t(now - stableAt_) >= StableMs) {
      streak_ = 0; persist(false);
    }
  }
  bool prepareRadioReboot(uint32_t now) {
    return prepareReboot(now, !radioReady_ && attemptsInFault_ >= MaxAttempts);
  }
  bool prepareWorkerReboot(uint32_t now) { return prepareReboot(now, workerFault_); }
  bool prepareReboot(uint32_t now, bool localFault) {
    if (planned_ || !localFault || !automaticAllowed() || uint32_t(now - bootAt_) < RebootGraceMs) return false;
    // The next SOFTWARE boot counts this reboot. A failed write must never arm
    // a reboot whose streak limit could not survive loss of power.
    if (!persist(true)) return false;
    planned_ = true; return true;
  }
  Snapshot snapshot() const {
    Snapshot value;
    value.state = storageError_ ? StorageError : watchdogError_ ? WatchdogError :
      streak_ >= MaxRebootStreak || count_ == UINT32_MAX || workerFault_ || (!radioReady_ && attemptsInFault_ >= MaxAttempts) ? Limited : radioReady_ ? Ready : RadioRetry;
    value.reason = reason_; value.count = count_; value.radioAttempts = radioAttempts_; return value;
  }
private:
  Preferences* storage_ = nullptr;
  uint32_t count_ = 0, radioAttempts_ = 0, bootAt_ = 0, lastAttempt_ = 0, lastCheck_ = 0, stableAt_ = 0;
  uint8_t streak_ = 0, attemptsInFault_ = 0, badChecks_ = 0;
  Reason reason_ = Unknown;
  bool storageError_ = false, watchdogError_ = false, radioReady_ = false, planned_ = false, stable_ = false, workerFault_ = false;
  bool persist(bool pending) {
    const String record = "AR1:" + String(count_) + ":" + String(streak_) + ":" + String(pending ? 1 : 0);
    if (!storage_ || storage_->putString("record", record) != record.length()) { storageError_ = true; return false; }
    return true;
  }
};

// Check stable configuration registers, not mode==standby: healthy radios are
// normally in RX/TX. This reads hardware only, never interprets signal strength.
template<class Registers> bool registersHealthy(Registers& registers) {
  const uint8_t config1 = 0x70 | ((AksyResRadio::codingDenominator - 4) << 1);
  const uint8_t config2 = AksyResRadio::spreadingFactor << 4;
  constexpr bool lowDataRate = ((1UL << AksyResRadio::spreadingFactor) * 1000UL > AksyResRadio::bandwidth * 16UL);
  const uint8_t config3 = 0x04 | (lowDataRate ? 0x08 : 0);
  const uint8_t mode = registers.readRegister(0x01);
  const uint8_t operating = mode & 0x07;
  return registers.readRegister(0x42) == 0x12 && (mode & 0x80) == 0x80 &&
    (operating == 1 || operating == 5 || operating == 6) &&
    registers.readRegister(0x1d) == config1 && registers.readRegister(0x1e) == config2 &&
    (registers.readRegister(0x26) & 0x0c) == config3 && registers.readRegister(0x31) == 0xc3 &&
    registers.readRegister(0x37) == 0x0a && registers.readRegister(0x39) == AksyResRadio::syncWord &&
    registers.readRegister(0x20) == 0 && registers.readRegister(0x21) == 8;
}
}
