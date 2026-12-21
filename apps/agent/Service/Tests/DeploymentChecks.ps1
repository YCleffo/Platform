<# Offline checks only. The caller owns an isolated temporary directory. #>
[CmdletBinding()]
param([Parameter(Mandatory)][string]$TemporaryRoot)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '..\..\TestVmGuard.ps1')

function Assert-DeploymentRejected {
    param([Parameter(Mandatory)][scriptblock]$Operation, [Parameter(Mandatory)][string]$Reason)
    try { & $Operation }
    catch {
        if ($_.Exception.Message -like $Reason) { return }
        throw
    }
    throw "Expected a rejection matching '$Reason'."
}

# Do not read real service registrations, permits, user profile directories, or registry keys.
$state = Join-Path $TemporaryRoot ('journal-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $state | Out-Null
$path = Join-Path $state 'agent-state.json'
$backup = $path + '.bak'
$closed = '{"SessionStatus":"CLOSED","SessionId":null,"RetryOperations":[],"PendingManifest":[],"PendingManifestVersion":0,"Transfers":[]}'
Assert-PlatformAgentIdle -StateRoot $state
[IO.File]::WriteAllText($backup, $closed.Replace('"CLOSED"', '"ACTIVE"'))
Assert-DeploymentRejected { Assert-PlatformAgentIdle -StateRoot $state } 'Unfinished or invalid*'
[IO.File]::WriteAllText($path, $closed)
Assert-PlatformAgentIdle -StateRoot $state
[IO.File]::WriteAllText($backup, $closed)
foreach ($unresolved in @(
    '{"SessionStatus":"SYNC_PENDING","RetryOperations":[]}',
    '{"SessionStatus":"CLOSED","SessionId":"previous","RetryOperations":[]}',
    '{"SessionStatus":"CLOSED","RetryOperations":["session:previous"]}',
    '{"SessionStatus":"CLOSED","RetryOperations":[],"PendingManifestVersion":4}',
    '{"SessionStatus":"CLOSED","RetryOperations":[],"PendingManifestVersion":"0"}',
    '{"SessionStatus":"CLOSED","RetryOperations":[],"PendingManifest":[{"Path":"draft.txt"}]}',
    '{"SessionStatus":"CLOSED","RetryOperations":[],"RebasePlan":{"Version":3}}',
    '{"SessionStatus":"CLOSED","RetryOperations":[],"Transfers":[{"Direction":"upload","Status":"running"}]}'
)) {
    [IO.File]::WriteAllText($path, $unresolved)
    Assert-DeploymentRejected { Assert-PlatformAgentIdle -StateRoot $state } 'Unfinished or invalid*'
    if ([IO.File]::ReadAllText($path) -cne $unresolved) { throw 'Preflight changed the recovery journal.' }
}
[IO.File]::WriteAllText($path, $closed.Replace('"Transfers":[]', '"Transfers":[{"Direction":"upload","Status":"confirmed"}]'))
Assert-PlatformAgentIdle -StateRoot $state
Write-Output 'PASS deployment journal checks: backup, primary precedence, assignment, retries, manifests and transfers'

$exe = Join-Path $state 'Platform.Service.exe'
Assert-PlatformServicePath -Path ('"' + $exe + '"') -ManagedExecutables @($exe)
Assert-DeploymentRejected {
    Assert-PlatformServicePath -Path (Join-Path $state 'unrelated.exe') -ManagedExecutables @($exe)
} 'Service registration points outside*'
Assert-DeploymentRejected {
    Assert-PlatformServicePath -Path ('"' + $exe + '" --unexpected') -ManagedExecutables @($exe)
} 'Service registration points outside*'

$reply = '{"version":1,"requestId":"check","ok":true,"state":{"testAdapter":true,"serverConnected":false,"recoveryPending":false,"sessionStatus":"CLOSED"}}'
Assert-PlatformAgentStatusReply -Reply ($reply | ConvertFrom-Json) -RequestId 'check'
Assert-DeploymentRejected {
    Assert-PlatformAgentStatusReply -Reply ($reply | ConvertFrom-Json) -RequestId 'other'
} 'The service rejected*'
Assert-DeploymentRejected {
    Assert-PlatformAgentStatusReply -Reply ($reply.Replace('"ok":true', '"ok":"false"') | ConvertFrom-Json) -RequestId 'check'
} 'The service rejected*'
Assert-DeploymentRejected {
    Assert-PlatformAgentStatusReply -Reply ($reply.Replace('"testAdapter":true', '"testAdapter":"true"') | ConvertFrom-Json) -RequestId 'check'
} 'The service returned invalid*'
Assert-DeploymentRejected {
    Assert-PlatformAgentStatusReply -Reply ($reply | ConvertFrom-Json) -RequestId 'check' -ExpectNative
} 'The service is using the test adapter*'
Write-Output 'PASS deployment diagnostics: managed service path, request ID, typed status and native mode'
