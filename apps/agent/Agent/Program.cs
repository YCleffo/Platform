using System.Text.Json;
using System.Windows.Forms;
using Platform.Agent.Protocol;

namespace Platform.Agent;

/// <summary>
/// Platform Agent desktop application.
/// Connects to the local service over the secure named pipe 'platform-agent'
/// to display live classroom device status, student session state, and enrollment dialog.
/// Also supports --console flag for headless environments.
/// </summary>
public static class Program
{
    [STAThread]
    public static async Task<int> Main(string[] args)
    {
        if (args.Contains("--console"))
        {
            return await RunConsoleLoopAsync();
        }

        Application.SetHighDpiMode(HighDpiMode.PerMonitorV2);
        Application.EnableVisualStyles();
        Application.SetCompatibleTextRenderingDefault(false);
        var themeArgument = args.FirstOrDefault(arg => arg.StartsWith("--theme=", StringComparison.Ordinal));
        var theme = themeArgument?["--theme=".Length..].ToLowerInvariant() switch
        {
            "system" => AgentTheme.System,
            "light" => AgentTheme.Light,
            "dark" => AgentTheme.Dark,
            _ => (AgentTheme?)null,
        };
        Application.Run(new MainForm(theme));
        return 0;
    }

    private static async Task<int> RunConsoleLoopAsync()
    {
        Console.WriteLine("Platform Agent Console");
        while (true)
        {
            try
            {
                var response = await ServicePipeClient.SendAsync("status");
                Console.WriteLine($"{DateTimeOffset.Now:HH:mm:ss} {JsonSerializer.Serialize(response, IpcProtocol.JsonOptions)}");
            }
            catch (OperationCanceledException)
            {
                Console.WriteLine("Service is not running (no response on the named pipe).");
            }
            catch (IOException)
            {
                Console.WriteLine("Service is not running.");
            }
            catch (Exception failure) when (failure is UnauthorizedAccessException or JsonException or System.ComponentModel.Win32Exception)
            {
                Console.WriteLine("The service identity or response could not be verified.");
            }
            await Task.Delay(TimeSpan.FromSeconds(5));
        }
    }
}
