namespace Platform.Service.Tests.Recovery;

/// <summary>
/// Prevents a second Windows agent family from silently reappearing in the tree.
/// The only allowed historical names are the explicit upgrade-compatibility files.
/// </summary>
internal static class RepositoryHygiene
{
    private static readonly string LegacyAgent = string.Concat("Kiber", "One.", "Agent");
    private static readonly string LegacyProvider = string.Concat("Kiber", "One.", "CredentialProvider");
    private static readonly string LegacyPipe = string.Concat("kiber", "one-agent");
    private static readonly string LegacyEnvironment = string.Concat("KIBER", "ONE_AGENT");

    private static readonly HashSet<string> Allowed = new(StringComparer.OrdinalIgnoreCase)
    {
        "apps/agent/Service/Engine/LegacyInstallation.cs",
        "apps/agent/Service/Native/CredentialProvider/LegacyInstallation.h",
        "apps/agent/LegacyInstallation.ps1",
    };

    private static readonly HashSet<string> TextExtensions = new(StringComparer.OrdinalIgnoreCase)
    {
        ".cs", ".csproj", ".sln", ".vcxproj", ".props", ".targets", ".def", ".h", ".cpp",
        ".ps1", ".psm1", ".md", ".yml", ".yaml", ".json", ".xml", ".php", ".ts", ".vue",
        ".js", ".mjs", ".cjs", ".py", ".sh", ".cmd", ".bat", ".sql", ".txt", ".gitignore",
    };

    private static readonly HashSet<string> SkippedDirectories = new(StringComparer.OrdinalIgnoreCase)
    {
        ".git", "node_modules", "vendor", "bin", "obj", "dist", "screenshots", "coverage",
        "_output", "TestResults", "runtime", ".vite", ".idea", ".vs",
    };

    public static void Verify()
    {
        var root = FindRoot();
        var errors = new List<string>();
        var solutions = new List<string>();
        var projects = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
        foreach (var file in EnumerateFiles(root))
        {
            var relative = Path.GetRelativePath(root, file).Replace('\\', '/');
            var name = Path.GetFileName(file);
            if (name.Contains(LegacyAgent, StringComparison.OrdinalIgnoreCase)
                || name.Contains(LegacyProvider, StringComparison.OrdinalIgnoreCase))
            {
                errors.Add(relative + ": legacy agent file name");
                continue;
            }
            if (name.EndsWith(".sln", StringComparison.OrdinalIgnoreCase)
                && relative.StartsWith("apps/agent/", StringComparison.OrdinalIgnoreCase))
            {
                solutions.Add(relative);
            }
            if (relative.StartsWith("apps/agent/", StringComparison.OrdinalIgnoreCase)
                && Path.GetExtension(relative) is ".csproj" or ".vcxproj")
            {
                projects.Add(relative);
            }
            if (Allowed.Contains(relative) || !IsText(file) || new FileInfo(file).Length > 4 * 1024 * 1024)
            {
                continue;
            }
            var text = File.ReadAllText(file);
            if (text.Contains(LegacyAgent, StringComparison.Ordinal)
                || text.Contains(LegacyProvider, StringComparison.Ordinal)
                || text.Contains(LegacyPipe, StringComparison.Ordinal)
                || text.Contains(LegacyEnvironment, StringComparison.Ordinal))
            {
                errors.Add(relative + ": legacy agent reference");
            }
        }
        if (solutions.Count != 1 || !solutions[0].Equals("apps/agent/Platform.Agent.sln", StringComparison.OrdinalIgnoreCase))
        {
            errors.Add("apps/agent must contain exactly Platform.Agent.sln; found: " + string.Join(", ", solutions));
        }
        if (!projects.SetEquals([
                "apps/agent/Agent/Platform.Agent.csproj",
                "apps/agent/Service/Platform.Service.csproj",
                "apps/agent/Service/Native/CredentialProvider/Platform.CredentialProvider.vcxproj",
            ]))
        {
            errors.Add("Expected only Agent and Service with its native library; found: " + string.Join(", ", projects.Order()));
        }
        if (errors.Count > 0)
        {
            throw new InvalidOperationException(string.Join(Environment.NewLine, errors));
        }
    }

    internal static string FindRoot()
    {
        for (var directory = new DirectoryInfo(AppContext.BaseDirectory); directory is not null; directory = directory.Parent)
        {
            if (File.Exists(Path.Combine(directory.FullName, "apps", "agent", "Platform.Agent.sln")))
            {
                return directory.FullName;
            }
        }
        for (var directory = new DirectoryInfo(Directory.GetCurrentDirectory()); directory is not null; directory = directory.Parent)
        {
            if (File.Exists(Path.Combine(directory.FullName, "apps", "agent", "Platform.Agent.sln")))
            {
                return directory.FullName;
            }
        }
        throw new InvalidOperationException("Cannot locate the repository root for the canonical-agent check.");
    }

    private static IEnumerable<string> EnumerateFiles(string root)
    {
        var pending = new Stack<string>();
        pending.Push(root);
        while (pending.Count > 0)
        {
            var directory = pending.Pop();
            foreach (var child in Directory.EnumerateDirectories(directory))
            {
                var name = Path.GetFileName(child);
                if (SkippedDirectories.Contains(name)) continue;
                if ((File.GetAttributes(child) & FileAttributes.ReparsePoint) != 0) continue;
                pending.Push(child);
            }
            foreach (var file in Directory.EnumerateFiles(directory))
            {
                if ((File.GetAttributes(file) & FileAttributes.ReparsePoint) != 0) continue;
                yield return file;
            }
        }
    }

    private static bool IsText(string file)
    {
        var name = Path.GetFileName(file);
        if (name.Equals(".gitignore", StringComparison.OrdinalIgnoreCase)) return true;
        return TextExtensions.Contains(Path.GetExtension(file));
    }
}
