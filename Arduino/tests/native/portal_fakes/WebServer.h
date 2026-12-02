#pragma once
#include <Arduino.h>
struct WebServer {
  std::map<std::string, std::string> headers;
  int code = 0;
  String contentType, body;
  void sendHeader(const String& name, const String& value, bool = false) { headers[name.c_str()] = value.c_str(); }
  void send(int status, const String& type, const String& content) { code = status; contentType = type; body = content; }
};
