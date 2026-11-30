param([string]$Compiler = '')
$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
if (-not $Compiler) {
    $installed = Get-Command zig -ErrorAction SilentlyContinue
    $Compiler = if ($installed) { $installed.Source } else { Join-Path $repo 'tool/runtime/host-compiler/python/ziglang/zig.exe' }
}
$binary = Join-Path $repo 'tool/runtime/node_recovery_test.exe'
& $Compiler c++ -std=c++17 -I (Join-Path $PSScriptRoot 'tests/native') -I (Join-Path $PSScriptRoot 'Arduino/shared') (Join-Path $PSScriptRoot 'tests/native/node_recovery_test.cpp') -lbcrypt -o $binary
if ($LASTEXITCODE -ne 0) { throw 'Node recovery compilation failed.' }
& $binary
if ($LASTEXITCODE -ne 0) { throw 'Node recovery regression failed.' }
foreach ($idf in 4..5) {
    $binary = Join-Path $repo "tool/runtime/node_watchdog_idf$idf.exe"
    & $Compiler c++ -std=c++17 "-DESP_IDF_VERSION_MAJOR=$idf" -I (Join-Path $PSScriptRoot 'tests/native/watchdog_fakes') -I (Join-Path $PSScriptRoot 'tests/native') -I (Join-Path $PSScriptRoot 'Arduino/shared') (Join-Path $PSScriptRoot 'tests/native/node_watchdog_test.cpp') -o $binary
    if ($LASTEXITCODE -ne 0) { throw "IDF$idf watchdog compilation failed." }
    & $binary
    if ($LASTEXITCODE -ne 0) { throw "IDF$idf watchdog regression failed." }
}
