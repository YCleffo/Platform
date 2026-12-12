using Platform.Agent.Protocol;

namespace Platform.Service;

public sealed record AgentIpcPeer(string Sid, bool IsAdministrator, bool IsLocalSystem);

/// <summary>The service supplies the OS-authenticated pipe peer; identity is never taken from JSON.</summary>
public sealed class AgentIpcHandler
{
    private readonly StateJournal _state;
    private readonly AgentApiClient _api;
    private readonly IWindowsSessionManager _sessions;
    private readonly SemaphoreSlim _gate;
    public AgentIpcHandler(StateJournal state, AgentApiClient api, IWindowsSessionManager sessions, SemaphoreSlim gate)
        => (_state, _api, _sessions, _gate) = (state, api, sessions, gate);

    public async Task<AgentIpcResponse> HandleAsync(AgentIpcRequest request, AgentIpcPeer peer, CancellationToken cancellation)
    {
        if (request.Version != IpcProtocol.Version || !Guid.TryParse(request.RequestId, out _) || string.IsNullOrEmpty(peer.Sid))
            return Reply(request, peer, "invalid_request");
        if (request.Command is "status" or "ping" or "progress" or "error" or "recovery")
            return Reply(request, peer);
        if (request.Command is not ("enroll" or "confirm_enrollment" or "end_session"))
            return Reply(request, peer, "unknown_command");
        var administrator = peer.IsAdministrator || peer.IsLocalSystem;
        if (request.Command is "enroll" or "confirm_enrollment" && !administrator)
            return Reply(request, peer, "forbidden");
        if (!await _gate.WaitAsync(TimeSpan.FromSeconds(2), cancellation)) return Reply(request, peer, "busy");
        try
        {
            if (request.Command == "enroll")
            {
                var revoked = _state.EnrollmentState == "revoked";
                if (_state.SessionId is not null || _state.HasUnfinishedDocuments || _state.RetryOperations.Count != 0
                    || (_state.Credential is not null && !revoked)) return Reply(request, peer, "enrollment_blocked");
                if (request.Code is not { Length: > 0 and <= 64 } code || code.Any(char.IsControl))
                    return Reply(request, peer, "invalid_code");
                var enrolled = await _api.EnrollAsync(code.Trim(), cancellation);
                _state.DeviceId = enrolled.DeviceId;
                _state.CredentialId = enrolled.CredentialId;
                _state.Credential = enrolled.Credential;
                _state.EnrollmentState = "confirmed"; // The enroll API atomically confirms the one-time code.
                _state.LastError = null;
                _state.Record("device.enrolled", "server_confirmed");
                _state.Save();
            }
            else if (request.Command == "confirm_enrollment")
            {
                if (_state.Credential is null) return Reply(request, peer, "not_enrolled");
                if (_state.EnrollmentState == "revoked") return Reply(request, peer, "enrollment_revoked");
                await _api.HeartbeatAsync(_state.Credential, cancellation, new
                {
                    version = AgentIdentity.WireVersion, testAdapter = _sessions.IsTestAdapter,
                    machineReady = _state.SessionId is null && !_state.HasUnfinishedDocuments && _state.RetryOperations.Count == 0,
                    hasUnfinishedDocuments = _state.HasUnfinishedDocuments || _state.RetryOperations.Count > 0,
                });
                _state.EnrollmentState = "confirmed";
                _state.ServerConnected = true;
                _state.Save();
            }
            else
            {
                if (_state.SessionId is null || request.SessionId != _state.SessionId)
                    return Reply(request, peer, "session_mismatch");
                if (!administrator && (string.IsNullOrEmpty(_sessions.ManagedSid) || _sessions.ManagedSid != peer.Sid))
                    return Reply(request, peer, "forbidden");
                if (_state.SessionStatus != SessionStateMachine.Active || _state.Credential is null)
                    return Reply(request, peer, "session_not_active");
                await _api.RequestEndSessionAsync(_state.Credential, _state.SessionId, cancellation);
                _state.DesiredStatus = SessionStateMachine.Ending;
                _state.Record("session.local_end", "server_confirmed", null, _state.SessionId);
                _state.Save();
            }
            return Reply(request, peer);
        }
        catch (AgentApiException failure)
        {
            if (failure.StatusCode == 401)
            {
                _state.EnrollmentState = "revoked";
                _state.Save();
            }
            return Reply(request, peer, failure.Reason);
        }
        catch (Exception failure) when (failure is AgentTransportException or IOException or UnauthorizedAccessException)
        {
            return Reply(request, peer, "service_operation_failed");
        }
        finally { _gate.Release(); }
    }

    private AgentIpcResponse Reply(AgentIpcRequest request, AgentIpcPeer peer, string? error = null)
    {
        var privileged = peer.IsAdministrator || peer.IsLocalSystem;
        var ownsSession = privileged || _sessions.ManagedSid == peer.Sid;
        var recovery = _state.RetryOperations.Count > 0 || _state.SessionStatus is "RECOVERY_REQUIRED" or "SYNC_PENDING" or "FAILED";
        var canEnroll = privileged && _state.SessionId is null && !_state.HasUnfinishedDocuments
            && _state.RetryOperations.Count == 0 && !recovery
            && (_state.Credential is null || _state.EnrollmentState == "revoked");
        return new(IpcProtocol.Version, request.RequestId, error is null, error, new AgentStatus(_state.DeviceId,
            _state.DeviceNumber, _state.ClassroomName, _state.EnrollmentState, _state.SessionStatus,
            ownsSession ? _state.SessionId : null, ownsSession ? _state.StudentId : null, _state.ServerConnected,
            recovery, _sessions.IsTestAdapter, canEnroll,
            ownsSession && _state.SessionId is not null && _state.SessionStatus == SessionStateMachine.Active,
            _state.Progress, ownsSession ? _state.LastError : null));
    }
}
