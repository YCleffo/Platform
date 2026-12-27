[CmdletBinding()]
param()

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$base = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
$temp = Join-Path $base ('platform-restore-gate-' + [guid]::NewGuid().ToString('N'))
$restore = Join-Path $temp 'restore-db.ps1'
$journal = Join-Path $temp 'fixture.journal'
$config = Join-Path $temp 'common.ps1'

function Assert-RestoreGate([string]$Target, [hashtable]$Extra, [string]$Expected) {
    try {
        & $restore -Target $Target -DumpPath 'synthetic.dump' -Force -AllowLiveRestore @Extra
    } catch {
        if ($_.Exception.Message -ne $Expected) { throw }
        return
    }
    throw 'Restore unexpectedly continued past the isolated guard.'
}

try {
    New-Item -ItemType Directory -Path $temp | Out-Null
    # The sentinel prevents configuration reads, Docker access and any real restore.
    Set-Content -LiteralPath $config -Value "throw 'configuration boundary'" -Encoding ascii
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot '../restore-db.ps1') -Destination $restore
    Set-Content -LiteralPath $journal -Value 'c3ludGhldGlj' -Encoding ascii
    $arguments = @{ ErasureJournalPath = $journal; JournalSha256 = (Get-FileHash -LiteralPath $journal -Algorithm SHA256).Hash }
    Assert-RestoreGate 'Control' @{} 'configuration boundary'
    Assert-RestoreGate 'Core' @{} 'Core restore requires the current external erasure journal and its trusted SHA-256.'
    Assert-RestoreGate 'Core' $arguments 'configuration boundary'
    Set-Content -LiteralPath $journal -Value 'dGFtcGVyZWQ=' -Encoding ascii
    Assert-RestoreGate 'Core' $arguments 'Erasure journal integrity mismatch.'
    Write-Host 'Core restore journal prerequisites passed.'
} finally {
    if ([IO.Path]::GetDirectoryName([IO.Path]::GetFullPath($temp)) -ne $base.TrimEnd([IO.Path]::DirectorySeparatorChar)) {
        throw 'Unexpected temporary path.'
    }
    foreach ($file in @($journal, $restore, $config, $temp)) {
        if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file }
    }
}
