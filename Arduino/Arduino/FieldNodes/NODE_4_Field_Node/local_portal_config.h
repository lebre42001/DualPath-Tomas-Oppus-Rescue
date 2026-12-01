#pragma once
#include <stdint.h>

namespace AksyResPortal {
// Keep Wi-Fi admission and per-phone confirmation capacity in step.
constexpr uint8_t maxClients = 8;
constexpr uint8_t channelForNode(uint8_t node) {
  return node < 2 ? 1 : ((node - 2) % 3 == 0 ? 1 : (node - 2) % 3 == 1 ? 6 : 11);
}
}
