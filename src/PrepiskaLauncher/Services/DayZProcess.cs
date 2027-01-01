using System.Diagnostics;

namespace PrepiskaLauncher.Services;

/// <summary>Подтверждает, что после запуска действительно появился процесс игры.</summary>
public static class DayZProcess
{
    private const string GameProcessName = "DayZ_x64";

    /// <summary>Игра стартует через BattlEye или Steam, поэтому процесс появляется не сразу.</summary>
    public static readonly TimeSpan StartTimeout = TimeSpan.FromMinutes(3);
    private static readonly TimeSpan PollInterval = TimeSpan.FromSeconds(2);

    public static IReadOnlySet<int> RunningIds()
    {
        var processes = Process.GetProcessesByName(GameProcessName);
        try
        {
            return processes.Select(process => process.Id).ToHashSet();
        }
        finally
        {
            foreach (var process in processes)
                process.Dispose();
        }
    }

    /// <summary>Ждёт процесс, которого не было до запуска. Возвращает false, если игра так и не поднялась.</summary>
    public static async Task<bool> WaitForStartAsync(
        IReadOnlySet<int> before, Func<IReadOnlySet<int>>? runningIds = null, TimeSpan? timeout = null, TimeSpan? pollInterval = null)
    {
        runningIds ??= RunningIds;
        var watch = Stopwatch.StartNew();
        do
        {
            if (runningIds().Any(id => !before.Contains(id)))
                return true;
            await Task.Delay(pollInterval ?? PollInterval);
        }
        while (watch.Elapsed < (timeout ?? StartTimeout));

        return false;
    }
}
