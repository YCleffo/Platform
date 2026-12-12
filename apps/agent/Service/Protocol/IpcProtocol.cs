using System.Text.Json;
using System.Text.Json.Serialization;

namespace Platform.Agent.Protocol;

public sealed record AgentIpcRequest(int Version, string RequestId, string Command, string? Code = null, string? SessionId = null);
public sealed record SessionProgress(string Stage, int Completed, int Total);
public sealed record SessionError(string Code, string Message, DateTimeOffset At);
public sealed record AgentStatus(string? DeviceId, string? DeviceNumber, string? ClassroomName, string EnrollmentState,
    string SessionStatus, string? SessionId, string? StudentId, bool ServerConnected, bool RecoveryPending,
    bool TestAdapter, bool CanEnroll, bool CanEndSession, SessionProgress? Progress, SessionError? LastError);
public sealed record AgentIpcResponse(int Version, string RequestId, bool Ok, string? Error, AgentStatus? State);

public static class IpcProtocol
{
    public const int Version = 1;
    public static readonly JsonSerializerOptions JsonOptions = new(JsonSerializerDefaults.Web)
    {
        UnmappedMemberHandling = JsonUnmappedMemberHandling.Disallow,
        MaxDepth = 8,
    };
}
