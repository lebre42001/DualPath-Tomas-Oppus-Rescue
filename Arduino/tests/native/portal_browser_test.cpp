#include <cassert>
#include <fstream>
#include <iostream>
#include <iterator>
#define PROGMEM
#define FPSTR(value) value
#include "portal_browser.h"

std::string read(const char* path) {
  std::ifstream input(path); assert(input.good());
  return std::string(std::istreambuf_iterator<char>(input), std::istreambuf_iterator<char>());
}
size_t occurrences(const std::string& value, const std::string& needle) {
  size_t count=0, offset=0;
  while((offset=value.find(needle,offset))!=std::string::npos){++count;offset+=needle.length();}
  return count;
}
int main(int argc, char** argv) {
  assert(argc>=3);
  for(int index=1;index<argc;++index){
    const auto source=read(argv[index]);
    const std::string start="R\"rawliteral(";
    const auto from=source.find(start), to=source.find(")rawliteral\";",from);
    assert(from!=std::string::npos&&to!=std::string::npos);
    String page(source.substr(from+start.length(),to-from-start.length()));
    AksyResPortal::addBrowserPanel(page);
    const std::string html=page.c_str();
    assert(html.find("<!--NODE_BROWSER-->")==std::string::npos);
    assert(occurrences(html,"id=\"openNodeBrowser\"")==1);
    assert(occurrences(html,"id=\"nodeBrowserAddress\"")==1);
    assert(occurrences(html,"id=\"copyNodeAddress\"")==1);
    assert(occurrences(html,"const localUrl='http://192.168.4.1/';")==1);
    assert(html.find("href=\"http://192.168.4.1/\" target=\"_blank\"")!=std::string::npos);
    assert(html.find("const localUrl=")<html.find("</body>"));
    assert(html.find("<button id=\"send")!=std::string::npos); // Reporting controls survive composition.
  }
  WebServer server;
  AksyResPortal::redirectToDashboard(server);
  assert(server.code==302&&server.contentType=="text/html");
  assert(server.headers["Location"]=="http://192.168.4.1/");
  assert(server.headers["Cache-Control"].find("no-store")!=std::string::npos);
  assert(server.body.indexOf("href=\"http://192.168.4.1/\"")>=0);
  assert(server.body.indexOf("Open Browser")>=0);
  std::cout<<"PASS actual portal rendering for field/gateway/generated dashboards; local-only 302, no-cache headers and clickable fallback.\n";
}
