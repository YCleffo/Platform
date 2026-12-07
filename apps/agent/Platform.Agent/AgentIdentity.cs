namespace Platform.Agent;

/// <summary>Canonical Windows identities shared by the service, UI and wire contracts.</summary>
public static class AgentIdentity
{
    public const string WireVersion = "platform-agent/1.1";
    public const string PipeName = "platform-agent";
    public const string LogonPipeName = "platform-agent-logon";
    public const string ServiceName = "PlatformAgent";
    public const string ExecutableName = "platform-agent";
}
