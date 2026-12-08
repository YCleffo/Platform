using System.IO.Pipes;
using System.Security.Principal;
using System.Text.Json;
using Platform.Agent;

namespace Platform.Agent.Ui;

internal static class AgentUiPipeClient
{
    internal static async Task<AgentIpcResponse> SendAsync(
        string command, string? code = null, string? sessionId = null)
    {
        await using var pipe = new NamedPipeClientStream(".", AgentIdentity.PipeName, PipeDirection.InOut,
            PipeOptions.Asynchronous, TokenImpersonationLevel.Impersonation);
        using var timeout = new CancellationTokenSource(TimeSpan.FromSeconds(8));
        await pipe.ConnectAsync(timeout.Token);
        AgentPipeIdentity.VerifyServer(pipe,
            Environment.GetEnvironmentVariable("PLATFORM_AGENT_ALLOW_CONSOLE_IPC") == "1");
        using var writer = new StreamWriter(pipe, leaveOpen: true) { AutoFlush = true };
        using var reader = new StreamReader(pipe, leaveOpen: true);
        var request = new AgentIpcRequest(1, Guid.NewGuid().ToString(), command, code, sessionId);
        await writer.WriteLineAsync(JsonSerializer.Serialize(request, AgentIpcHandler.JsonOptions).AsMemory(), timeout.Token);
        var line = await reader.ReadLineAsync(timeout.Token);
        if (line is null || line.Length > 16384) throw new IOException("Invalid service response.");
        var response = JsonSerializer.Deserialize<AgentIpcResponse>(line, AgentIpcHandler.JsonOptions);
        if (response is null || response.Version != request.Version || response.RequestId != request.RequestId)
            throw new IOException("Mismatched service response.");
        return response;
    }
}
