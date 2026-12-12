using System.Security.Cryptography;

namespace Platform.Service;

public enum ManifestOperation { Add, Update, Delete }

/// <summary>One entry of a Documents manifest: relative path, operation, hash, size and optional baseline.</summary>
public sealed record ManifestEntry(string Path, ManifestOperation Operation, string Sha256, long Size,
    string? BaseSha256 = null, int? Version = null)
{
    public const int MaxEntryCount = 10000;
    public static long MaxEntrySize => AgentTransferOptions.FromEnvironment().MaxFileBytes;
    public const int MaxPathLength = 1024;
}

public sealed record ServerFileEntry(string Path, string Sha256, long Size, int Version);

/// <summary>
/// Builds manifests of a Documents root and computes the diff between two
/// manifests. Paths are relative and slash-normalized; only regular files
/// under the allowed root are considered, symlinks/reparse points are rejected.
/// </summary>
public static class ManifestEngine
{
    public static ManifestEntry[] Build(string root)
    {
        var absolute = Path.GetFullPath(root);
        if (!Directory.Exists(absolute))
        {
            return Array.Empty<ManifestEntry>();
        }
        ManagedPaths.RejectReparseTree(absolute);
        var files = new List<ManifestEntry>();
        foreach (var file in Directory.EnumerateFiles(absolute, "*", SearchOption.AllDirectories))
        {
            if ((File.GetAttributes(file) & FileAttributes.ReparsePoint) != 0)
            {
                throw new IOException("Reparse point is not allowed inside Documents.");
            }
            var info = new FileInfo(file);
            if (info.Length > ManifestEntry.MaxEntrySize)
            {
                throw new IOException("A file inside Documents exceeds the supported size.");
            }
            var relative = Normalize(Path.GetRelativePath(absolute, file));
            ValidateRelative(relative);
            files.Add(new ManifestEntry(relative, ManifestOperation.Add, HashFile(file), info.Length));
        }
        if (files.Count > ManifestEntry.MaxEntryCount)
        {
            throw new IOException("Too many files inside Documents.");
        }
        var duplicate = files.GroupBy(entry => entry.Path, StringComparer.OrdinalIgnoreCase)
            .FirstOrDefault(group => group.Count() > 1);
        if (duplicate is not null)
        {
            throw new IOException("Documents contain case-insensitive duplicate paths.");
        }
        return files.OrderBy(entry => entry.Path, StringComparer.OrdinalIgnoreCase).ToArray();
    }

    /// <summary>Diff from the last accepted manifest to the current one.</summary>
    public static ManifestEntry[] Diff(ManifestEntry[] previous, ManifestEntry[] current)
    {
        var previousByPath = previous.ToDictionary(entry => entry.Path, StringComparer.OrdinalIgnoreCase);
        var currentByPath = current.ToDictionary(entry => entry.Path, StringComparer.OrdinalIgnoreCase);
        var result = new List<ManifestEntry>();
        foreach (var entry in current)
        {
            if (!previousByPath.TryGetValue(entry.Path, out var before))
            {
                result.Add(entry with { Operation = ManifestOperation.Add, BaseSha256 = null, Version = null });
            }
            else if (!string.Equals(before.Sha256, entry.Sha256, StringComparison.OrdinalIgnoreCase)
                || before.Size != entry.Size)
            {
                result.Add(entry with
                {
                    Operation = ManifestOperation.Update,
                    BaseSha256 = before.Sha256,
                    Version = before.Version,
                });
            }
        }
        foreach (var before in previous)
        {
            if (!currentByPath.ContainsKey(before.Path))
            {
                result.Add(before with
                {
                    Operation = ManifestOperation.Delete,
                    BaseSha256 = before.Sha256,
                    Sha256 = before.Sha256,
                });
            }
        }
        return result.OrderBy(entry => entry.Path, StringComparer.OrdinalIgnoreCase).ToArray();
    }

    public static ManifestEntry[] Confirmed(ServerFileEntry[] files) =>
        files.Select(file => new ManifestEntry(Normalize(file.Path), ManifestOperation.Add,
                file.Sha256.ToLowerInvariant(), file.Size, null, file.Version))
            .OrderBy(entry => entry.Path, StringComparer.OrdinalIgnoreCase)
            .ToArray();

    public static bool SameEntries(ManifestEntry[] left, ManifestEntry[] right)
    {
        if (left.Length != right.Length)
        {
            return false;
        }
        var orderedLeft = left.OrderBy(entry => entry.Path, StringComparer.OrdinalIgnoreCase).ToArray();
        var orderedRight = right.OrderBy(entry => entry.Path, StringComparer.OrdinalIgnoreCase).ToArray();
        for (var index = 0; index < orderedLeft.Length; index++)
        {
            var a = orderedLeft[index];
            var b = orderedRight[index];
            if (!string.Equals(a.Path, b.Path, StringComparison.OrdinalIgnoreCase)
                || a.Operation != b.Operation
                || !string.Equals(a.Sha256, b.Sha256, StringComparison.OrdinalIgnoreCase)
                || a.Size != b.Size
                || !string.Equals(a.BaseSha256, b.BaseSha256, StringComparison.OrdinalIgnoreCase))
            {
                return false;
            }
        }
        return true;
    }

    public static string Normalize(string path) => path.Replace('\\', '/').TrimStart('/');

    public static void ValidateRelative(string relative)
    {
        if (relative.StartsWith('/') || relative.StartsWith('\\') || Path.IsPathRooted(relative))
        {
            throw new IOException("Documents path must be relative.");
        }
        var normalized = Normalize(relative);
        if (normalized.Length == 0 || normalized.Length > ManifestEntry.MaxPathLength
            || normalized.StartsWith('/') || normalized.EndsWith('/')
            || normalized.Contains('\0') || normalized.Contains(':')
            || normalized.Split('/').Any(IsUnsafeSegment))
        {
            throw new IOException("Unsafe Documents path.");
        }
    }

    // Windows trims trailing dots/spaces and maps DOS device names to devices.
    // Such entries would alias another manifest path or escape normal file I/O.
    private static bool IsUnsafeSegment(string segment)
    {
        if (segment is "" or "." or ".." || segment.EndsWith(' ') || segment.EndsWith('.'))
            return true;
        if (segment.Any(character => character < ' ' || character == '\u007f'
            || character is '<' or '>' or '"' or '|' or '?' or '*')) return true;
        var stem = segment.Split('.')[0];
        return stem.Equals("CON", StringComparison.OrdinalIgnoreCase)
            || stem.Equals("PRN", StringComparison.OrdinalIgnoreCase)
            || stem.Equals("AUX", StringComparison.OrdinalIgnoreCase)
            || stem.Equals("NUL", StringComparison.OrdinalIgnoreCase)
            || stem.Equals("CONIN$", StringComparison.OrdinalIgnoreCase)
            || stem.Equals("CONOUT$", StringComparison.OrdinalIgnoreCase)
            || stem.Equals("CLOCK$", StringComparison.OrdinalIgnoreCase)
            || stem.Length == 4 && (stem.StartsWith("COM", StringComparison.OrdinalIgnoreCase)
                || stem.StartsWith("LPT", StringComparison.OrdinalIgnoreCase))
                && stem[3] is >= '1' and <= '9';
    }

    /// <summary>Resolves a relative manifest path, rejecting traversal and reparse points.</summary>
    public static string ResolvePath(string root, string relative)
    {
        ValidateRelative(relative);
        var absoluteRoot = Path.GetFullPath(root);
        for (DirectoryInfo? parent = new DirectoryInfo(absoluteRoot); parent is not null; parent = parent.Parent)
            if (parent.Exists && (parent.Attributes & FileAttributes.ReparsePoint) != 0)
                throw new IOException("Documents root contains a reparse point.");
        var candidate = Path.GetFullPath(Path.Combine(absoluteRoot,
            Normalize(relative).Replace('/', Path.DirectorySeparatorChar)));
        if (candidate.Length > 32000) throw new IOException("Documents path exceeds the Windows limit.");
        var prefix = absoluteRoot.EndsWith(Path.DirectorySeparatorChar)
            ? absoluteRoot : absoluteRoot + Path.DirectorySeparatorChar;
        if (!candidate.StartsWith(prefix, StringComparison.OrdinalIgnoreCase))
        {
            throw new IOException("Documents path escapes the isolated root.");
        }
        var current = absoluteRoot;
        foreach (var segment in Normalize(relative).Split('/').SkipLast(1))
        {
            current = Path.Combine(current, segment);
            if (Directory.Exists(current)
                && (File.GetAttributes(current) & FileAttributes.ReparsePoint) != 0)
            {
                throw new IOException("Reparse point is not allowed inside Documents.");
            }
        }
        if (File.Exists(candidate) && (File.GetAttributes(candidate) & FileAttributes.ReparsePoint) != 0)
            throw new IOException("Documents target is a reparse point.");
        return candidate;
    }

    public static async Task CopyAtomicAsync(string root, string relative, string source, CancellationToken cancellation)
    {
        var target = ResolvePath(root, relative);
        var directory = Path.GetDirectoryName(target) ?? throw new IOException("Documents target has no parent directory.");
        Directory.CreateDirectory(directory);
        var temporary = target + ".platform-" + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            await using (var input = new FileStream(source, FileMode.Open, FileAccess.Read, FileShare.Read,
                AgentTransferOptions.BufferSize, FileOptions.Asynchronous | FileOptions.SequentialScan))
            await using (var output = new FileStream(temporary, FileMode.CreateNew, FileAccess.Write, FileShare.None,
                AgentTransferOptions.BufferSize, FileOptions.Asynchronous | FileOptions.WriteThrough))
            {
                await input.CopyToAsync(output, AgentTransferOptions.BufferSize, cancellation);
                await output.FlushAsync(cancellation);
                output.Flush(true);
            }
            File.Move(temporary, target, overwrite: true);
        }
        finally
        {
            if (File.Exists(temporary)) File.Delete(temporary);
        }
    }

    public static bool ContentMatches(string file, string sha256, long size)
    {
        var info = new FileInfo(file);
        return info.Exists && info.Length == size
            && string.Equals(HashFile(file), sha256, StringComparison.OrdinalIgnoreCase);
    }

    public static string HashFile(string file)
    {
        using var stream = new FileStream(file, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete);
        return Convert.ToHexStringLower(SHA256.HashData(stream));
    }

    public static string HashBytes(byte[] bytes) => Convert.ToHexStringLower(SHA256.HashData(bytes));
}
