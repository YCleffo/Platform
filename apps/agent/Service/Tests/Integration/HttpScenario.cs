using System.Diagnostics;
using System.Text.Json;
using System.Text.RegularExpressions;

namespace Platform.Service.Tests.Integration;

internal static class HttpScenario
{
    public static async Task RunAsync(string fixturePath)
    {
        // Narrow, opt-in HTTP scenario. Teacher control is a CLI fixture; all agent and file
        // transfers use the production PHP actions and authentication middleware over HTTP.
        using var fixture = JsonDocument.Parse(File.ReadAllText(fixturePath));
        var config = fixture.RootElement;
        var url = config.GetProperty("baseUrl").GetString()!;
        if (url != "http://127.0.0.1:19762") throw new InvalidOperationException("Only the disposable local HTTP fixture is allowed.");
        var container = config.GetProperty("container").GetString() ?? "";
        if (!Regex.IsMatch(container, @"\A[A-Za-z0-9][A-Za-z0-9_.-]{0,127}\z"))
            throw new InvalidOperationException("Invalid classroom HTTP fixture container.");
        using var cancellation = new CancellationTokenSource(TimeSpan.FromMinutes(5));
        var containerProof = await Docker(cancellation.Token, "inspect", "--format",
            "{{.State.Running}} {{index .Config.Labels \"io.platform.test.classroom-http\"}} "
            + "{{range index .NetworkSettings.Ports \"18762/tcp\"}}{{.HostIp}}:{{.HostPort}}{{end}}", container);
        Require(containerProof.Trim() == "true 1 127.0.0.1:19762", "Only a running disposable classroom HTTP container with the isolated loopback port is allowed.");
        var temporary = Path.Combine(Path.GetTempPath(), "platform-http-scenario-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(temporary);
        var completed = false;
        var elapsed = Stopwatch.StartNew();
        var phase = "enroll";
        try
        {
            using var http = AgentApiClient.CreateHttpClient(url, true);
            var api = new AgentApiClient(http);
            var enrollment = await api.EnrollAsync(config.GetProperty("enrollmentCode").GetString()!, cancellation.Token);
            Require(enrollment.DeviceId == config.GetProperty("deviceId").GetString(), "Enrollment returned another device.");
            var state = StateJournal.Load(Path.Combine(temporary, "state"));
            state.BaseUrl = url;
            state.DeviceId = enrollment.DeviceId;
            state.CredentialId = enrollment.CredentialId;
            state.Credential = enrollment.Credential;
            state.Save();
            var profileDirectory = Path.Combine(temporary, "profiles");
            var loop = new AgentLoop(state, api, new TestSessionManager(profileDirectory));

            void Begin(string name)
            {
                phase = name;
                Console.WriteLine($"HTTP phase {phase} at {elapsed.Elapsed.TotalSeconds:F1}s");
            }

            async Task TickUntil(string target)
            {
                for (var count = 0; count < 25; count++)
                {
                    try { await loop.TickOnceAsync(cancellation.Token); }
                    catch (AgentTransportException) { } // The production loop retries transport failures from its durable journal.
                    if (state.SessionStatus == target) return;
                    if (state.SessionStatus is "RECOVERY_REQUIRED" or "FAILED"
                        || state.SessionStatus == "SYNC_PENDING" && state.LastError?.Code != "network_error")
                        throw new InvalidOperationException($"Unexpected {state.SessionStatus}: {state.LastError?.Code}");
                    await Task.Delay(50, cancellation.Token);
                }
                throw new InvalidOperationException($"Expected {target}, received {state.SessionStatus}.");
            }

            async Task Start(string student)
            {
                await loop.TickOnceAsync(cancellation.Token); // Explicit readiness before teacher assignment.
                await Control("assign", student);
                await TickUntil(SessionStateMachine.Active);
                Require(state.StudentId == config.GetProperty("students").GetProperty(student).GetProperty("id").GetString(), "Wrong student adopted.");
                Require(!state.WindowsLogonConfirmed, "The test adapter must not claim real Windows logon.");
            }

            async Task EndFromTeacher()
            {
                var root = state.DocumentsRoot!;
                await Control("end");
                await TickUntil(SessionStateMachine.Closed);
                Require(!Directory.Exists(root), "Profile remains after confirmed cleanup.");
            }

            async Task InterruptReceipt(string path, Func<JsonElement, bool> matches)
            {
                using var transport = new DropConfirmedResponse(path, matches);
                using var client = new HttpClient(transport, disposeHandler: false) { BaseAddress = http.BaseAddress };
                var interrupted = new AgentLoop(state, new AgentApiClient(client), new TestSessionManager(profileDirectory));
                await interrupted.TickOnceAsync(cancellation.Token);
                Require(transport.Dropped, "The expected successful response was never received.");
            }

            Begin("A initial session");
            await Start("A");
            var a = config.GetProperty("students").GetProperty("A");
            var aFile = ManifestEngine.ResolvePath(state.DocumentsRoot!, a.GetProperty("initialPath").GetString()!);
            Require(File.ReadAllText(aFile) == a.GetProperty("initialContent").GetString(), "A did not receive the server document.");
            File.WriteAllText(aFile, "A edited over actual HTTP");
            File.WriteAllText(Path.Combine(state.DocumentsRoot!, "A-notes.txt"), "A private notes");
            var aSession = state.SessionId!;
            var aRoot = state.DocumentsRoot!;
            await Control("end");
            await InterruptReceipt("/api/device-agent/storage/sync", data => data.GetProperty("confirmed").GetBoolean());
            Require(state.SessionStatus == SessionStateMachine.SyncPending && !state.StorageConfirmed && !state.CleanupDone,
                "A dropped receipt must not authorize cleanup.");
            Require(File.ReadAllText(aFile) == "A edited over actual HTTP" && File.ReadAllText(Path.Combine(aRoot, "A-notes.txt")) == "A private notes",
                "Journal recovery must preserve local Documents byte for byte.");
            state = StateJournal.Load(Path.Combine(temporary, "state"));
            Require(state.SessionId == aSession && state.PendingManifestVersion > 0, "The restarted agent lost the pending manifest.");
            loop = new AgentLoop(state, api, new TestSessionManager(profileDirectory));
            await TickUntil(SessionStateMachine.Closed);
            Require(!Directory.Exists(aRoot), "Profile remains after the verified receipt was recovered.");
            Console.WriteLine("PASS HTTP A: enrollment, restoration, lost Storage receipt, restart, verified retry and cleanup");

            Begin("B session");
            await Start("B");
            var b = config.GetProperty("students").GetProperty("B");
            Require(File.ReadAllText(ManifestEngine.ResolvePath(state.DocumentsRoot!, b.GetProperty("initialPath").GetString()!))
                == b.GetProperty("initialContent").GetString(), "B did not receive its own document.");
            Require(!File.Exists(Path.Combine(state.DocumentsRoot!, "A-notes.txt")), "B received A's document.");
            File.WriteAllText(Path.Combine(state.DocumentsRoot!, "B-notes.txt"), "B private notes");
            var bSession = state.SessionId!;
            var bRoot = state.DocumentsRoot!;
            await api.RequestEndSessionAsync(state.Credential!, bSession, cancellation.Token);
            await InterruptReceipt($"/api/device-agent/session/{bSession}/state", data =>
                data.GetProperty("sessionId").GetString() == bSession && data.GetProperty("status").GetString() == SessionStateMachine.Closed);
            state = StateJournal.Load(Path.Combine(temporary, "state"));
            Require(state.SessionId == bSession && state.CleanupDone && state.StorageConfirmed && !Directory.Exists(bRoot),
                "A lost CLOSED reply must preserve the identity of the cleaned session.");
            loop = new AgentLoop(state, api, new TestSessionManager(profileDirectory));
            await TickUntil(SessionStateMachine.Closed);
            Require(state.SessionId is null && state.RetryOperations.Count == 0, "A confirmed retry must release the journal.");
            Console.WriteLine("PASS HTTP B: isolated Documents, local end, lost CLOSED receipt, restart and verified release");

            Begin("A restored session");
            await Start("A");
            Require(File.ReadAllText(ManifestEngine.ResolvePath(state.DocumentsRoot!, a.GetProperty("initialPath").GetString()!))
                == "A edited over actual HTTP", "A's saved edit was not restored.");
            Require(File.ReadAllText(Path.Combine(state.DocumentsRoot!, "A-notes.txt")) == "A private notes", "A's saved notes were not restored.");
            Require(!File.Exists(Path.Combine(state.DocumentsRoot!, "B-notes.txt")), "A received B's document.");
            await EndFromTeacher();
            Console.WriteLine("PASS HTTP A again: server-persisted edits restored, B files excluded, empty diff confirmed");

            Begin("version conflict and recovery");
            await Start("A");
            var conflictingSession = state.SessionId!;
            File.WriteAllText(Path.Combine(state.DocumentsRoot!, "work.txt"), "A unique conflict edit");
            await Control("browser-edit", "A");
            await Control("end");
            await loop.TickOnceAsync(cancellation.Token);
            Require(state.SessionStatus == SessionStateMachine.RecoveryRequired && Directory.Exists(state.DocumentsRoot), "Unresolved conflict did not preserve local Documents.");
            var resolution = await Control("resolve");
            Require(resolution.GetProperty("resolved").GetInt32() == 1, "The fixture did not resolve exactly one conflict.");
            await Control("retry");
            state = StateJournal.Load(Path.Combine(temporary, "state"));
            Require(state.SessionId == conflictingSession && state.SessionStatus == SessionStateMachine.RecoveryRequired,
                "The restarted agent did not recover the durable state of the conflicted session.");
            loop = new AgentLoop(state, api, new TestSessionManager(profileDirectory));
            await TickUntil(SessionStateMachine.Closed);
            Console.WriteLine("PASS HTTP conflict: restarted agent resumed teacher-authorized rebase and uploaded the local copy before cleanup");

            Begin("restore both conflict versions");
            await Start("A");
            Require(File.ReadAllText(Path.Combine(state.DocumentsRoot!, "work.txt")) == "A browser conflict version", "The chosen browser version changed.");
            var conflictHash = ManifestEngine.HashBytes(System.Text.Encoding.UTF8.GetBytes("A unique conflict edit"));
            Require(File.ReadAllText(ManifestEngine.ResolvePath(state.DocumentsRoot!, $"Conflicts/{conflictingSession}/{conflictHash}.txt"))
                == "A unique conflict edit", "The unique student version was not restored from Storage.");
            await EndFromTeacher();
            Console.WriteLine("PASS HTTP conflict copies: both independent versions restored in the next session");

            Begin("revoke device credential");
            await Control("revoke");
            try { await api.HeartbeatAsync(state.Credential!, state.HeartbeatState(testAdapter: true), cancellation.Token); throw new InvalidOperationException("Revoked credential was accepted."); }
            catch (AgentApiException failure) when (failure.StatusCode == 401) { }
            Console.WriteLine("PASS HTTP revoked agent credential is rejected");
            Console.WriteLine($"HTTP scenario completed in {elapsed.Elapsed.TotalSeconds:F1}s.");
            completed = true;
        }
        catch (OperationCanceledException failure) when (cancellation.IsCancellationRequested)
        {
            throw new TimeoutException($"HTTP scenario exceeded its deadline during {phase} after {elapsed.Elapsed.TotalSeconds:F1}s.", failure);
        }
        finally
        {
            // This directory was generated immediately above and is confined to the system temp directory.
            var resolved = Path.GetFullPath(temporary);
            Require(resolved.StartsWith(Path.GetFullPath(Path.GetTempPath()), StringComparison.OrdinalIgnoreCase)
                && Path.GetFileName(resolved).StartsWith("platform-http-scenario-", StringComparison.Ordinal), "Unsafe test cleanup path.");
            if (completed && Directory.Exists(resolved)) Directory.Delete(resolved, true);
            else if (!completed) Console.Error.WriteLine("Failed scenario journal and Documents preserved at: " + resolved);
        }

        static void Require(bool condition, string message)
        {
            if (!condition) throw new InvalidOperationException(message);
        }

        async Task<JsonElement> Control(params string[] arguments)
        {
            var command = new[] { "exec", container, "php", "/classroom/tests/Classroom/http-fixture.php" };
            using var document = JsonDocument.Parse(await Docker(cancellation.Token, [.. command, .. arguments]));
            return document.RootElement.Clone();
        }

        static async Task<string> Docker(CancellationToken cancellation, params string[] arguments)
        {
            var start = new ProcessStartInfo("docker") { UseShellExecute = false, CreateNoWindow = true,
                RedirectStandardOutput = true, RedirectStandardError = true };
            foreach (var value in arguments)
                start.ArgumentList.Add(value);
            using var process = Process.Start(start) ?? throw new IOException("Could not start test fixture control.");
            var outputTask = process.StandardOutput.ReadToEndAsync();
            var errorTask = process.StandardError.ReadToEndAsync();
            try { await process.WaitForExitAsync(cancellation); }
            catch (OperationCanceledException)
            {
                try { if (!process.HasExited) process.Kill(entireProcessTree: true); }
                catch (InvalidOperationException) when (process.HasExited) { }
                await process.WaitForExitAsync();
                throw;
            }
            var output = await outputTask;
            var error = await errorTask;
            if (process.ExitCode != 0) throw new InvalidOperationException("Test fixture control failed: " + error);
            return output;
        }
    }
}

internal sealed class DropConfirmedResponse(string path, Func<JsonElement, bool> matches) : DelegatingHandler(new HttpClientHandler())
{
    public bool Dropped { get; private set; }

    protected override async Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellationToken)
    {
        var response = await base.SendAsync(request, cancellationToken);
        if (!Dropped && request.Method == HttpMethod.Post && request.RequestUri?.AbsolutePath == path
            && response.IsSuccessStatusCode)
        {
            using var receipt = JsonDocument.Parse(await response.Content.ReadAsStringAsync(cancellationToken));
            if (matches(receipt.RootElement.GetProperty("data")))
            {
                response.Dispose();
                Dropped = true;
                throw new HttpRequestException("Test interruption after a confirmed response.");
            }
        }
        return response;
    }
}
