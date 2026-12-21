using System.IO.Pipes;
using System.Security.Principal;
using System.Text.Json;
using Platform.Agent.Protocol;

namespace Platform.Agent;

internal static class ServicePipeClient
{
    internal static async Task<AgentIpcResponse> SendAsync(
        string command, string? code = null, string? sessionId = null, CancellationToken cancellation = default)
    {
        await using var pipe = new NamedPipeClientStream(".", AgentIdentity.PipeName, PipeDirection.InOut,
            PipeOptions.Asynchronous, TokenImpersonationLevel.Impersonation);
        using var timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellation);
        timeout.CancelAfter(TimeSpan.FromSeconds(8));
        await pipe.ConnectAsync(timeout.Token);
        AgentPipeIdentity.VerifyServer(pipe,
            Environment.GetEnvironmentVariable("PLATFORM_AGENT_ALLOW_CONSOLE_IPC") == "1");
        using var writer = new StreamWriter(pipe, leaveOpen: true) { AutoFlush = true };
        using var reader = new StreamReader(pipe, leaveOpen: true);
        var request = new AgentIpcRequest(IpcProtocol.Version, Guid.NewGuid().ToString(), command, code, sessionId);
        await writer.WriteLineAsync(JsonSerializer.Serialize(request, IpcProtocol.JsonOptions).AsMemory(), timeout.Token);
        var line = await reader.ReadLineAsync(timeout.Token);
        if (line is null || line.Length > 16384) throw new IOException("Invalid service response.");
        var response = JsonSerializer.Deserialize<AgentIpcResponse>(line, IpcProtocol.JsonOptions);
        if (response is null || response.Version != request.Version || response.RequestId != request.RequestId)
            throw new IOException("Mismatched service response.");
        return response;
    }
}
