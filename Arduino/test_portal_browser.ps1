param([string]$Compiler = '')
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
if (-not $Compiler) {
    $installed = Get-Command zig -ErrorAction SilentlyContinue
    $Compiler = if ($installed) { $installed.Source } else { Join-Path $repo 'tool/runtime/host-compiler/python/ziglang/zig.exe' }
}
$binary = Join-Path $repo 'tool/runtime/portal_browser_test.exe'
& $Compiler c++ -std=c++17 -I (Join-Path $PSScriptRoot 'tests/native/portal_fakes') -I (Join-Path $PSScriptRoot 'tests/native') -I (Join-Path $PSScriptRoot 'Arduino/shared') (Join-Path $PSScriptRoot 'tests/native/portal_browser_test.cpp') -o $binary
if ($LASTEXITCODE -ne 0) { throw 'Portal browser compilation failed.' }
$sketches = @((Join-Path $PSScriptRoot 'Arduino/FieldNode/FieldNode.ino'), (Join-Path $PSScriptRoot 'Arduino/GatewayNode1/GatewayNode1.ino'))
$sketches += 2..10 | ForEach-Object { Join-Path $PSScriptRoot "Arduino/FieldNodes/NODE_$($_)_Field_Node/NODE_$($_)_Field_Node.ino" }
& $binary @sketches
if ($LASTEXITCODE -ne 0) { throw 'Portal rendering or redirect check failed.' }
& node --test (Join-Path $PSScriptRoot 'tests/portal_browser.test.cjs')
if ($LASTEXITCODE -ne 0) { throw 'Portal browser behavior checks failed.' }
