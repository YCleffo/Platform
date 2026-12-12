namespace Platform.Service.Tests;

internal static class Verification
{
    public static async Task<int> RunAsync(string[] args)
    {
        switch (args)
        {
            case ["protocol"]:
                return Protocol.ProtocolChecks.Run();
            case ["recovery"]:
                return await Recovery.RecoveryChecks.RunAsync();
            case ["storage"]:
                return await Storage.StorageChecks.RunAsync();
            case ["http", var fixture]:
                await Integration.HttpScenario.RunAsync(fixture);
                return 0;
            default:
                Console.Error.WriteLine("Choose: protocol, recovery, storage, or http <isolated-fixture.json>.");
                return 2;
        }
    }
}
