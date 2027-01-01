using PrepiskaLauncher.Services;

namespace PrepiskaLauncher.Tests;

public sealed class DayZProcessTests
{
    private static readonly TimeSpan Tick = TimeSpan.FromMilliseconds(5);

    [Fact]
    public async Task NewProcessConfirmsTheStart()
    {
        var polls = 0;
        IReadOnlySet<int> Running() => ++polls < 3 ? new HashSet<int> { 10 } : new HashSet<int> { 10, 42 };

        Assert.True(await DayZProcess.WaitForStartAsync(new HashSet<int> { 10 }, Running, TimeSpan.FromSeconds(5), Tick));
    }

    [Fact]
    public async Task GameThatWasAlreadyRunningOrNeverAppearedIsNotAStart()
    {
        Assert.False(await DayZProcess.WaitForStartAsync(
            new HashSet<int> { 10 }, () => new HashSet<int> { 10 }, TimeSpan.FromMilliseconds(40), Tick));
        Assert.False(await DayZProcess.WaitForStartAsync(
            new HashSet<int>(), () => new HashSet<int>(), TimeSpan.FromMilliseconds(40), Tick));
    }
}
