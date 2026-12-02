#pragma once
#include <Arduino.h>
#include <WebServer.h>

namespace AksyResPortal {
// Keep a plain HTTP link usable without JavaScript. Phone Wi-Fi settings and
// the captive-portal app decide whether an external browser may be launched.
const char browserPanel[] PROGMEM = R"portal(
<style>
header .portal-access{max-width:360px;margin:12px auto 0;font-size:13px}
header .portal-open{display:inline-block;padding:12px 22px;background:#fff;color:#116530;border-radius:10px;text-decoration:none;font-size:16px;font-weight:bold;min-height:44px;box-sizing:border-box}
header .portal-address{display:flex;gap:6px;align-items:center;margin-top:10px}
header .portal-address input{flex:1;min-width:0;background:transparent;border:1px solid #ffffff80;border-radius:8px;padding:10px;color:#fff;font-size:14px;min-height:44px;box-sizing:border-box}
header .portal-address button{width:auto;min-height:44px;padding:8px 10px;margin:0;background:#fff;color:#116530;border:0;font-size:13px;white-space:nowrap}
header .portal-access summary{cursor:pointer;margin-top:8px}header .portal-access p{margin:8px 0;line-height:1.4}
header .portal-access .portal-alternative{display:inline-block;color:#fff;margin:6px 0;padding:10px}
header .portal-access [hidden]{display:none}
header .portal-access :focus-visible{outline:3px solid #fff;outline-offset:3px}
</style>
<div class="portal-access" aria-label="Open node dashboard">
  <a id="openNodeBrowser" class="portal-open" href="http://192.168.4.1/" target="_blank" rel="noopener">Open Browser</a>
  <div class="portal-address">
    <input id="nodeBrowserAddress" aria-label="Dashboard address" value="http://192.168.4.1/" readonly>
    <button id="copyNodeAddress" type="button">Copy link</button>
  </div>
  <details><summary>Connection help</summary><p>Stay connected to this Wi-Fi, even without Internet. If the button does not open your browser, copy the address and open it there.</p><a id="openAndroidBrowser" class="portal-alternative" href="http://192.168.4.1/" hidden>Open another browser</a></details>
  <p id="nodeBrowserStatus" role="status" aria-live="polite"></p>
</div>
)portal";

const char browserScript[] PROGMEM = R"portaljs(
<script>
(()=>{
  const open=document.getElementById('openNodeBrowser');
  const address=document.getElementById('nodeBrowserAddress');
  const copy=document.getElementById('copyNodeAddress');
  const status=document.getElementById('nodeBrowserStatus');
  const android=document.getElementById('openAndroidBrowser');
  if(!open||!address||!copy||!status)return;
  const localUrl='http://192.168.4.1/';
  if(android&&/Android/i.test(navigator.userAgent||'')){
    // An actual tap can request a browser/chooser. Never auto-launch an intent
    // on page load or choose a browser package the phone might not have.
    // Keep the main HTTP link unchanged for browsers which reject intent URLs.
    android.href='intent://192.168.4.1/#Intent;scheme=http;action=android.intent.action.VIEW;category=android.intent.category.BROWSABLE;S.browser_fallback_url='+encodeURIComponent(localUrl)+';end';
    android.hidden=false;
  }
  open.addEventListener('click',()=>{
    status.textContent='If your browser stays closed, copy the address and open it there.';
  });
  copy.addEventListener('click',async()=>{
    let copied=false;
    try{
      if(navigator.clipboard&&navigator.clipboard.writeText){await navigator.clipboard.writeText(localUrl);copied=true;}
    }catch(error){}
    if(!copied){
      address.focus();address.select();address.setSelectionRange(0,address.value.length);
      try{copied=!!document.execCommand('copy');}catch(error){}
    }
    status.textContent=copied?'Link copied. Paste it in your browser.':'Address selected. Touch and hold it to copy, then open it in your browser.';
  });
})();
</script>
)portaljs";

inline void addBrowserPanel(String& page) {
  page.replace("<!--NODE_BROWSER-->", String(FPSTR(browserPanel)));
  page.replace("</body>", String(FPSTR(browserScript)) + "</body>");
}

inline void redirectToDashboard(WebServer& server) {
  server.sendHeader("Location", "http://192.168.4.1/", true);
  server.sendHeader("Cache-Control", "no-cache, no-store, must-revalidate");
  server.sendHeader("Pragma", "no-cache");
  server.sendHeader("Expires", "0");
  // A tap remains possible for clients which display rather than follow a 302.
  server.send(302, "text/html", "<!doctype html><html><head><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\"><title>Open node dashboard</title></head><body><h1>Node dashboard</h1><p><a href=\"http://192.168.4.1/\">Open Browser</a></p><p>Stay connected to this Wi-Fi. Dashboard: http://192.168.4.1/</p></body></html>");
}
}
