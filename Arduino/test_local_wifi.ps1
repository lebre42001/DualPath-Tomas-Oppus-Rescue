param([string]$Compiler = '')
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
if (-not $Compiler) {
    $installed = Get-Command zig -ErrorAction SilentlyContinue
    $Compiler = if ($installed) { $installed.Source } else { Join-Path $repo 'tool/runtime/host-compiler/python/ziglang/zig.exe' }
}
$binary = Join-Path $repo 'tool/runtime/local_wifi_test.exe'
& $Compiler c++ -std=c++17 -I (Join-Path $PSScriptRoot 'tests/native/wifi_fakes') -I (Join-Path $PSScriptRoot 'tests/native') -I (Join-Path $PSScriptRoot 'Arduino/shared') (Join-Path $PSScriptRoot 'tests/native/local_wifi_test.cpp') -o $binary
if ($LASTEXITCODE -ne 0) { throw 'Local Wi-Fi compilation failed.' }
& $binary
if ($LASTEXITCODE -ne 0) { throw 'Local Wi-Fi profile checks failed.' }
foreach ($test in @('mesh_security_test', 'report_outbox_test')) {
    $binary = Join-Path $repo "tool/runtime/$test.exe"
    & $Compiler c++ -std=c++17 -I (Join-Path $PSScriptRoot 'tests/native') -I (Join-Path $PSScriptRoot 'Arduino/shared') (Join-Path $PSScriptRoot "tests/native/$test.cpp") -lbcrypt -o $binary
    if ($LASTEXITCODE -ne 0) { throw "$test compilation failed." }
    & $binary
    if ($LASTEXITCODE -ne 0) { throw "$test failed." }
}
