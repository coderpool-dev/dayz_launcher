using System.Diagnostics;
using System.Text.Json;
using PrepiskaLauncher.Core;
using PrepiskaLauncher.Services;

namespace PrepiskaLauncher.Tests;

public class LauncherReliabilityTests
{
    [Fact]
    public void ModFolderNames_KeepDistinctIdsWhenTitlesMatchOrAreTruncated()
    {
        var shared = new string('я', 180) + "-tail";
        var first = GameLauncher.ModFolderName(shared, "111111");
        var second = GameLauncher.ModFolderName(shared, "222222");
        var sameTitle = GameLauncher.ModFolderName("PODPIVAS", "1559212036");
        var sameTitleOther = GameLauncher.ModFolderName("PODPIVAS", "1564026768");

        Assert.NotEqual(first, second);
        Assert.NotEqual(sameTitle, sameTitleOther);
        Assert.EndsWith("_111111", first);
        Assert.EndsWith("_222222", second);
        Assert.EndsWith("_1559212036", sameTitle);
        Assert.EndsWith("_1564026768", sameTitleOther);
        Assert.True(first.Length <= 120);
        Assert.True(second.Length <= 120);
        Assert.StartsWith("@", first);
        Assert.DoesNotContain("tail", first);
    }

    [Theory]
    [InlineData("")]
    [InlineData("   ")]
    [InlineData("...")]
    [InlineData("@")]
    public void ModFolderName_EmptyTitleStillContainsTheId(string title)
    {
        var folder = GameLauncher.ModFolderName(title, "321");

        Assert.Equal("@mod_321", folder);
        Assert.NotNull(GameLauncher.ModLinkPath(Path.GetTempPath(), folder));
    }

    [Fact]
    public void ModFolderName_DropsPathCharactersAndKeepsALongId()
    {
        var folder = GameLauncher.ModFolderName("a/b\\c:d\"e|f", "42");
        var longId = new string('9', 130);

        Assert.DoesNotContain("/", folder);
        Assert.DoesNotContain("\\", folder);
        Assert.DoesNotContain(":", folder);
        Assert.EndsWith("_42", folder);
        Assert.Equal("@" + longId, GameLauncher.ModFolderName(new string('a', 40), longId));
    }

    [Fact]
    public void ModLinkPath_StaysADirectChild()
    {
        var root = Directory.CreateTempSubdirectory("prepiska-links-").FullName;
        try
        {
            var link = GameLauncher.ModLinkPath(root, "@Mod_42");

            Assert.Equal(Path.Combine(Path.GetFullPath(root), "@Mod_42"), link);
            Assert.Null(GameLauncher.ModLinkPath(root, ".."));
            Assert.Null(GameLauncher.ModLinkPath(root, "a/b"));
            Assert.Null(GameLauncher.ModLinkPath(root, "a\\b"));
        }
        finally
        {
            Directory.Delete(root, recursive: true);
        }
    }

    [Fact]
    public void FormatCmdArgument_QuotesWindowsPathsWithoutBreakingTheClosingQuote()
    {
        Assert.Equal("\"C:\\Games\\DayZ\\!dayzlauncher\\@Mod_1\"", GameLauncher.FormatCmdArgument("C:\\Games\\DayZ\\!dayzlauncher\\@Mod_1\\"));
        Assert.Equal("\"C:\\100%%\\@Mod_1\"", GameLauncher.FormatCmdArgument("C:\\100%\\@Mod_1"));
        Assert.Throws<InvalidOperationException>(() => GameLauncher.FormatCmdArgument("C:\\Mods\\\"@Bad"));
        Assert.Throws<InvalidOperationException>(() => GameLauncher.FormatCmdArgument("C:\\Mods\\@Bad\n"));
    }

    [Fact]
    public void VerifiedWorkshopDirectory_UsesOnlyALocalContentFolderForTheId()
    {
        var id = "1559212036";
        var first = CreateLibrary(id);
        var second = CreateLibrary(id);
        var empty = Directory.CreateTempSubdirectory("prepiska-empty-").FullName;
        var foreignRoot = Directory.CreateTempSubdirectory("prepiska-foreign-").FullName;
        var outside = Directory.CreateTempSubdirectory("prepiska-outside-").FullName;
        var foreign = Path.Combine(foreignRoot, "steamapps", "workshop", "content", "221100", id);
        Directory.CreateDirectory(foreign);
        Directory.CreateDirectory(Path.Combine(first, "steamapps", "workshop", "downloads", "221100", id));
        try
        {
            var firstContent = Content(first, id);
            var secondContent = Content(second, id);

            Assert.Equal(secondContent, SteamLibrary.FindVerifiedWorkshopContentDirectory(id, [first, second], secondContent));
            Assert.Equal(firstContent, SteamLibrary.FindVerifiedWorkshopContentDirectory(id, [first, second], outside));
            Assert.Equal(firstContent, SteamLibrary.FindVerifiedWorkshopContentDirectory(id, [first, second], null));
            Assert.NotNull(SteamLibrary.CanonicalWorkshopContentDirectory(foreign, id));
            Assert.Null(SteamLibrary.FindVerifiedWorkshopContentDirectory(id, [empty], foreign));
            Assert.Null(SteamLibrary.CanonicalWorkshopContentDirectory(Path.Combine(first, "steamapps", "workshop", "downloads", "221100", id), id));
            Assert.Null(SteamLibrary.CanonicalWorkshopContentDirectory(Path.Combine(firstContent, "..", "..", "..", "..", "outside"), id));
            Assert.Null(SteamLibrary.FindVerifiedWorkshopContentDirectory("not-an-id", [first], firstContent));
            Assert.Null(SteamLibrary.CanonicalWorkshopContentDirectory(firstContent, "0000000001"));
        }
        finally
        {
            Delete(first, second, empty, foreignRoot, outside);
        }
    }

    [Fact]
    public void VerifiedWorkshopDirectory_RejectsALinkWhoseFinalTargetLeavesTheModFolder()
    {
        var id = "1564026768";
        var root = CreateLibrary(id);
        var outside = Directory.CreateTempSubdirectory("prepiska-link-target-").FullName;
        var modFolder = Content(root, id);
        File.WriteAllText(Path.Combine(outside, "evil.txt"), "x");
        try
        {
            Directory.Delete(modFolder);
            try
            {
                Directory.CreateSymbolicLink(modFolder, outside);
            }
            catch (IOException) when (OperatingSystem.IsWindows())
            {
                return;
            }

            Assert.Null(SteamLibrary.CanonicalWorkshopContentDirectory(modFolder, id));
            Assert.Null(SteamLibrary.FindVerifiedWorkshopContentDirectory(id, [root], modFolder));
        }
        finally
        {
            try { Directory.Delete(modFolder); } catch { }
            Delete(root, outside);
        }
    }

    [Fact]
    public async Task AtomicWrite_ReplacesACompleteFileAndKeepsThePreviousOneOnFailure()
    {
        var root = Directory.CreateTempSubdirectory("prepiska-atomic-").FullName;
        try
        {
            var path = Path.Combine(root, "settings.json");
            File.WriteAllText(path, "OLD");
            AtomicFile.WriteAllText(path, "NEW");

            Assert.Equal("NEW", await File.ReadAllTextAsync(path));
            Assert.DoesNotContain(Directory.EnumerateFiles(root), file => file.EndsWith(".tmp", StringComparison.OrdinalIgnoreCase));

            File.WriteAllText(path, "OLD");
            using var cancelled = new CancellationTokenSource();
            cancelled.Cancel();
            await Assert.ThrowsAnyAsync<OperationCanceledException>(() => AtomicFile.WriteAllTextAsync(path, "NEW", cancelled.Token));
            Assert.Equal("OLD", await File.ReadAllTextAsync(path));
            Assert.DoesNotContain(Directory.EnumerateFiles(root), file => file.EndsWith(".tmp", StringComparison.OrdinalIgnoreCase));

            var blocked = Directory.CreateDirectory(Path.Combine(root, "blocked.json")).FullName;
            File.WriteAllText(Path.Combine(blocked, "keep.txt"), "OLD");
            Assert.ThrowsAny<Exception>(() => AtomicFile.WriteAllText(blocked, "NEW"));
            Assert.Equal("OLD", await File.ReadAllTextAsync(Path.Combine(blocked, "keep.txt")));
            Assert.DoesNotContain(Directory.EnumerateFiles(root), file => file.EndsWith(".tmp", StringComparison.OrdinalIgnoreCase));
        }
        finally
        {
            Delete(root);
        }
    }

    [Fact]
    public void SettingsSave_WritesTheSamePropertiesAtomically()
    {
        var root = Directory.CreateTempSubdirectory("prepiska-settings-").FullName;
        try
        {
            var path = Path.Combine(root, "settings.json");
            File.WriteAllText(path, "NOT JSON");
            var settings = new AppSettings
            {
                PlayerName = "Player",
                ModSource = ModSources.A2s,
                QeLeanEnabled = true,
                Favorites = [7],
                History = [8]
            };
            settings.UnavailableWorkshopIds[9] = ["1559212036"];

            settings.SaveTo(path);
            var text = File.ReadAllText(path);
            var loaded = JsonSerializer.Deserialize<AppSettings>(text);

            Assert.DoesNotContain("NOT JSON", text);
            Assert.Contains("\"PlayerName\"", text);
            Assert.Contains("\"ModSource\"", text);
            Assert.Contains("\"QeLeanEnabled\"", text);
            Assert.Contains("\"Favorites\"", text);
            Assert.Contains("\"History\"", text);
            Assert.Contains("\"SavedServers\"", text);
            Assert.Contains("\"UnavailableWorkshopIds\"", text);
            Assert.NotNull(loaded);
            Assert.Equal("Player", loaded.PlayerName);
            Assert.Equal(ModSources.A2s, loaded.ModSource);
            Assert.True(loaded.QeLeanEnabled);
            Assert.Equal([7L], loaded.Favorites);
            Assert.Equal(["1559212036"], loaded.UnavailableWorkshopIds[9]);
            Assert.DoesNotContain(Directory.EnumerateFiles(root), file => file.EndsWith(".tmp", StringComparison.OrdinalIgnoreCase));
        }
        finally
        {
            Delete(root);
        }
    }

    [Fact]
    public void OrdinaryBuildVersion_Is1_2_14WithoutATag()
    {
        Assert.Equal("1.2.14", AppInfo.Version);
        Assert.Matches("^[0-9]+\\.[0-9]+\\.[0-9]+$", AppInfo.Version);
    }

    [Fact]
    public void StopHelper_EndsTheChildAndIgnoresAFinishedProcess()
    {
        using var sleeper = StartProcess(sleep: true);
        try
        {
            WorkshopService.StopHelper(sleeper);
            Assert.True(sleeper.HasExited || sleeper.WaitForExit(3000));
        }
        finally
        {
            if (!sleeper.HasExited)
            {
                try { sleeper.Kill(entireProcessTree: true); } catch { }
            }
        }

        using var finished = StartProcess(sleep: false);
        Assert.True(finished.WaitForExit(3000));
        Assert.Null(Record.Exception(() => WorkshopService.StopHelper(finished)));
        Assert.Null(Record.Exception(() => WorkshopService.StopHelper(null)));
    }

    private static Process StartProcess(bool sleep)
    {
        var info = OperatingSystem.IsWindows()
            ? new ProcessStartInfo(
                Path.Combine(Environment.SystemDirectory, sleep ? "ping.exe" : "cmd.exe"),
                sleep ? "-n 40 127.0.0.1" : "/c exit 0")
            : new ProcessStartInfo(sleep ? "/bin/sleep" : "/bin/true", sleep ? "40" : "");
        info.UseShellExecute = false;
        info.CreateNoWindow = true;
        return Process.Start(info)!;
    }

    private static string CreateLibrary(string modId)
    {
        var root = Directory.CreateTempSubdirectory("prepiska-workshop-").FullName;
        Directory.CreateDirectory(Content(root, modId));
        return root;
    }

    private static string Content(string libraryRoot, string modId) =>
        Path.GetFullPath(Path.Combine(libraryRoot, "steamapps", "workshop", "content", "221100", modId));

    private static void Delete(params string[] paths)
    {
        foreach (var path in paths)
        {
            try { Directory.Delete(path, recursive: true); } catch { }
        }
    }
}
