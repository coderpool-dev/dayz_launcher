using PrepiskaLauncher.Core;
using PrepiskaLauncher.Models;
using PrepiskaLauncher.Services;

namespace PrepiskaLauncher.Tests;

public sealed class LaunchHistoryTests
{
    [Fact]
    public async Task RefusedModCheckDoesNotChangeHistoryOrSettings()
    {
        var settings = Settings();
        var launched = false;

        var preparation = await LaunchHistory.PrepareAsync(
            () => Task.FromResult(false),
            () =>
            {
                launched = true;
                return Task.FromResult(OperationResult.Success("не должно запуститься"));
            });

        Assert.False(launched);
        Assert.False(preparation.ModsAccepted);
        Assert.False(preparation.CanWaitForProcess);
        AssertUnchanged(settings);
    }

    [Fact]
    public async Task LaunchFailureDoesNotChangeHistoryOrSettings()
    {
        var settings = Settings();

        var preparation = await LaunchHistory.PrepareAsync(
            () => Task.FromResult(true),
            () => Task.FromResult(OperationResult.Failure("Исполняемый файл DayZ не найден")));

        Assert.True(preparation.ModsAccepted);
        Assert.False(preparation.LaunchOk);
        Assert.False(preparation.CanWaitForProcess);
        AssertUnchanged(settings);
    }

    [Fact]
    public async Task LaunchExceptionDoesNotChangeHistoryOrSettings()
    {
        var settings = Settings();

        await Assert.ThrowsAsync<InvalidOperationException>(() => LaunchHistory.PrepareAsync(
            () => Task.FromResult(true),
            () => throw new InvalidOperationException("steam")));

        AssertUnchanged(settings);
    }

    [Fact]
    public async Task SuccessfulPreparationStillWaitsForTheProcess()
    {
        var settings = Settings();

        var preparation = await LaunchHistory.PrepareAsync(
            () => Task.FromResult(true),
            () => Task.FromResult(OperationResult.Success("DayZ запущен.")));

        Assert.True(preparation.CanWaitForProcess);
        AssertUnchanged(settings);
    }

    [Fact]
    public async Task FailedLaunchDoesNotWaitForTheProcessOrChangeHistory()
    {
        var settings = Settings();
        var waited = false;

        var remembered = await LaunchHistory.RememberIfConfirmedAsync(
            settings,
            99,
            launchOk: false,
            () =>
            {
                waited = true;
                return Task.FromResult(true);
            });

        Assert.False(waited);
        Assert.False(remembered);
        AssertUnchanged(settings);
    }

    [Fact]
    public async Task ProcessTimeoutKeepsPreviousHistory()
    {
        var settings = Settings();

        var remembered = await LaunchHistory.RememberIfConfirmedAsync(
            settings,
            99,
            launchOk: true,
            () => Task.FromResult(false));

        Assert.False(remembered);
        AssertUnchanged(settings);
    }

    [Fact]
    public async Task ProcessWaitErrorKeepsPreviousHistory()
    {
        var settings = Settings();

        await Assert.ThrowsAsync<TimeoutException>(() => LaunchHistory.RememberIfConfirmedAsync(
            settings,
            99,
            launchOk: true,
            () => throw new TimeoutException("процесс не подтверждён")));

        AssertUnchanged(settings);
    }

    [Fact]
    public async Task ConfirmedProcessWritesServerOnceAtFront()
    {
        var settings = Settings();
        long[] duringWait = [];

        var remembered = await LaunchHistory.RememberIfConfirmedAsync(
            settings,
            22,
            launchOk: true,
            () =>
            {
                duringWait = settings.History.ToArray();
                return Task.FromResult(true);
            });

        Assert.True(remembered);
        Assert.Equal(new long[] { 11, 22, 33 }, duringWait);
        Assert.Equal(new long[] { 22, 11, 33 }, settings.History);
        Assert.Equal("Nick", settings.PlayerName);
        Assert.Equal(new long[] { 7 }, settings.Favorites);
        Assert.Equal(ModSources.Api, settings.ModSource);
        Assert.True(settings.QeLeanEnabled);
    }

    [Fact]
    public async Task ConfirmedProcessCapsHistoryAndDropsTheOldest()
    {
        var settings = Settings();
        settings.History = Enumerable.Range(1, LaunchHistory.MaxSize).Select(id => (long)id).ToList();

        Assert.True(await LaunchHistory.RememberIfConfirmedAsync(
            settings, 50, launchOk: true, () => Task.FromResult(true)));
        Assert.Equal(50, settings.History[0]);
        Assert.Equal(LaunchHistory.MaxSize, settings.History.Count);
        Assert.Equal(new long[] { 49 }, settings.History.TakeLast(1).ToArray());

        Assert.True(await LaunchHistory.RememberIfConfirmedAsync(
            settings, 999, launchOk: true, () => Task.FromResult(true)));
        Assert.Equal(999, settings.History[0]);
        Assert.Equal(50, settings.History[1]);
        Assert.Equal(LaunchHistory.MaxSize, settings.History.Count);
        Assert.Equal(48, settings.History[^1]);
        Assert.Equal(new long[] { 7 }, settings.Favorites);
    }

    private static AppSettings Settings() => new()
    {
        PlayerName = "Nick",
        ModSource = ModSources.Api,
        QeLeanEnabled = true,
        Favorites = [7],
        History = [11, 22, 33],
        SavedServers = [new DayZServer { Id = 11, Name = "Old" }],
        UnavailableWorkshopIds = new Dictionary<long, List<string>> { [11] = ["100"] }
    };

    private static void AssertUnchanged(AppSettings settings)
    {
        Assert.Equal(new long[] { 11, 22, 33 }, settings.History);
        Assert.Equal("Nick", settings.PlayerName);
        Assert.Equal(ModSources.Api, settings.ModSource);
        Assert.True(settings.QeLeanEnabled);
        Assert.Equal(new long[] { 7 }, settings.Favorites);
        Assert.Equal(11, settings.SavedServers[0].Id);
        Assert.Equal(["100"], settings.UnavailableWorkshopIds[11]);
    }
}
