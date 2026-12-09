[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
& node (Join-Path $PSScriptRoot 'run-demo-fixture.mjs') catalog
if ($LASTEXITCODE -ne 0) { throw "Demo catalog seed exited with $LASTEXITCODE" }
