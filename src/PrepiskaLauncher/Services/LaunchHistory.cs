using PrepiskaLauncher.Core;
using PrepiskaLauncher.Models;

namespace PrepiskaLauncher.Services;

/// <summary>
/// История запусков меняется только после подтверждённого старта процесса DayZ.
/// Отказ проверки модов, ошибка запуска и таймаут ожидания процесса список не трогают.
/// Телеметрия и остальные настройки здесь не меняются.
/// </summary>
public static class LaunchHistory
{
    public const int MaxSize = 50;

    /// <summary>Результат подготовки запуска: моды приняты и команда старта прошла без ошибки.</summary>
    public readonly record struct Preparation(bool ModsAccepted, bool LaunchOk)
    {
        public bool CanWaitForProcess => ModsAccepted && LaunchOk;
    }

    /// <summary>
    /// Проверяет моды и запускает игру. Историю не записывает даже при успешном старте команды:
    /// процесс DayZ ещё не подтверждён.
    /// </summary>
    public static async Task<Preparation> PrepareAsync(
        Func<Task<bool>> ensureModsReady,
        Func<Task<OperationResult>> launch)
    {
        if (!await ensureModsReady())
            return new Preparation(false, false);

        var result = await launch();
        return new Preparation(true, result.Ok);
    }

    /// <summary>
    /// Ставит сервер в начало истории, если запуск был принят и появился новый процесс DayZ.
    /// false — список и остальные настройки остаются прежними.
    /// </summary>
    public static async Task<bool> RememberIfConfirmedAsync(
        AppSettings settings,
        long serverId,
        bool launchOk,
        Func<Task<bool>> waitForProcess)
    {
        if (!launchOk || !await waitForProcess())
            return false;

        var history = settings.History;
        history.Remove(serverId);
        history.Insert(0, serverId);
        if (history.Count > MaxSize)
            history.RemoveRange(MaxSize, history.Count - MaxSize);

        return true;
    }
}
